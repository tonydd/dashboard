<?php

namespace App\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageLevel;
use App\Enum\ChatMessageStatus;
use App\Message\GenerateChatReply;
use App\Exception\ChatGenerationStopped;
use App\Exception\ChatMiddlewareException;
use App\Exception\MistralApiException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Génère la réponse assistant (mode pro : Mistral, mode local niveau `local` :
 * pipeline unique adaptatif du ChatLocalPipelineService, niveau Assistant :
 * consultation des données de la maison via ChatToolLoopService, niveaux
 * historiques standard/deep/research : pipeline recherche du
 * ChatResearchService, conservé pour le rejeu et les messages anciens) en
 * émettant un flux d'événements via $emit :
 *   - ('created', ['messageId' => int])
 *   - ('notice', ['message' => string]) accusé de réception des modes lents
 *     (local, assistant), émis avant le premier appel au modèle
 *   - ('stage', ['stage' => string, 'message' => string, 'progress' => int, 'eta_seconds' => int])
 *   - ('links', ['links' => array<int, array{id: int, title: string, url: string}>])
 *   - ('token', ['text' => string, 'progress' => int, 'tokens_estimated' => int, 'eta_seconds' => int|null])
 *   - ('waiting', ['messageId' => int, 'message' => string])
 *   - ('done', ['messageId' => int, 'status' => 'done', 'content' => string, 'sources' => array, 'payload' => ?array])
 *   - ('error', ['messageId' => int, 'message' => string])
 *   - ('stopped', ['messageId' => int, 'status' => 'stopped', 'message' => string, 'content' => string, 'payload' => ?array])
 *
 * `payload` (done/stopped, null en mode pro ou si aucun appel local) contient
 * les corps exactement envoyés au middleware LLM, dans l'ordre des appels :
 * les clients affichent ce que le modèle a reçu.
 *
 * Chaque étape porte un ETA du temps restant de la génération entière
 * (ChatProgressStats : durées réelles des étapes du profil + génération
 * attendue), et les étapes qui le savent émettent les liens consultés dès
 * qu'ils sont connus (sortie de SearXNG).
 *
 * Unique implémentation de la génération, appelée dans le worker Messenger
 * (GenerateChatReplyHandler) : l'émetteur publie sur le ChatEventBus, que le
 * navigateur écoute ou non — la génération ne dépend plus de la connexion.
 *
 * Si le modèle local est indisponible (middleware injoignable ou déjà en
 * génération) et que $canRetry est vrai, le message passe en Waiting : le
 * handler le redispatche avec délai pour une nouvelle tentative automatique.
 *
 * Annulation (bouton Stop) : l'endpoint de stop pose le statut Stopped en
 * base ; la boucle d'événements détecte l'annulation au premier point
 * d'émission suivant (token ou étape), conserve le texte partiel déjà
 * streamé et termine le message en Stopped.
 */
final readonly class ChatStreamService
{
    private const PRO_MAX_TOKENS = 4000;

    /**
     * Plafond utilisé pour la longueur attendue de l'ETA des étapes : les
     * moyennes glissantes restent très en dessous, le plafond ne sert que de
     * borne haute (profils locaux comme pro).
     */
    private const EXPECTED_MAX_TOKENS = 4000;

    public const WAITING_MESSAGE = 'Modèle indisponible, requête en attente, traitement automatique';

    /**
     * Contrôle de l'annulation par point d'émission : une lecture du statut
     * toutes les N émissions (les jetons affluent, la base ne doit pas être
     * martelée). Les appels réseau, eux, vérifient l'annulation à chaque
     * morceau reçu (ChatGenerationCancellation).
     */
    private const STOP_CHECK_INTERVAL = 16;

    /** Accusé de réception du mode local (émis avant le premier appel au modèle). */
    public const NOTICE_LOCAL = 'Mode local : votre question part à l\'agent privé, qui travaille entièrement sur la maison. '
        .'Comptez plusieurs minutes, c\'est normal : la réponse continue même si vous fermez cette page et vous recevrez une notification dès qu\'elle sera prête. '
        .'Besoin d\'une réponse tout de suite ? Le mode Pro répond en quelques secondes.';

    /** Accusé de réception du mode Assistant (boucle d\'outils sur les données de la maison). */
    public const NOTICE_ASSISTANT = 'Mode Assistant : l\'agent interroge les données réelles de la maison, entièrement en local. '
        .'Comptez une à deux minutes, c\'est normal : la réponse continue même si vous fermez cette page et vous recevrez une notification dès qu\'elle sera prête. '
        .'Besoin d\'une réponse tout de suite ? Le mode Pro répond en quelques secondes.';

    /** Texte de l\'accusé de réception du mode, ou null pour un mode rapide (pro). */
    private function slowModeNotice(ChatMessage $assistantMessage): ?string
    {
        if ($assistantMessage->getMode() === 'pro') {
            return null;
        }

        return match ($assistantMessage->getLevel()) {
            ChatMessageLevel::Local => self::NOTICE_LOCAL,
            ChatMessageLevel::Assistant => self::NOTICE_ASSISTANT,
            default => null,
        };
    }

    public function __construct(
        private EntityManagerInterface $em,
        private ChatContextBuilder $contextBuilder,
        private ChatResearchService $researchService,
        private ChatLocalPipelineService $localPipeline,
        private ChatToolLoopService $toolLoopService,
        private MistralApiClient $mistralClient,
        private ChatProUsageService $proUsage,
        private ChatReplyTokensStats $replyTokens,
        private ChatProgressStats $progressStats,
        private ChatMiddlewarePayloadLog $payloadLog,
        private ChatGenerationCancellation $cancellation,
    ) {
    }

    /**
     * @param callable(string, array<string, mixed>): void $emit émetteur d'événements
     * @param bool $canRetry vrai s'il reste un budget de tentatives (attente
     *        possible si le modèle local est indisponible)
     * @return ChatMessageStatus statut final du message (Done, Waiting, Stopped ou Error)
     */
    public function generate(ChatMessage $assistantMessage, callable $emit, bool $canRetry = true): ChatMessageStatus
    {
        $assistantMessage->setStatus(ChatMessageStatus::Running);
        $assistantMessage->setStartedAt(new \DateTimeImmutable());
        $this->em->flush();
        // Le worker est un processus longue durée : sans remise à zéro, les
        // payloads du message précédent seraient attribués à celui-ci.
        $this->payloadLog->reset();

        // Annulation coopérative : la sonde relit le statut du message et est
        // interrogée pendant chaque lecture réseau du middleware (au plus une
        // fois par 0,5 s), ce qui rend le bouton Stop quasi immédiat même
        // pendant la planification ou l'évaluation, qui durent des minutes.
        $this->cancellation->arm(function () use ($assistantMessage): bool {
            $this->em->refresh($assistantMessage);

            return $assistantMessage->getStatus() === ChatMessageStatus::Stopped;
        });

        // Wrapper du canal d'événements : accumule le texte partiel (pour
        // l'annulation), détecte le statut Stopped posé par l'endpoint de stop
        // (l'exception déroule la pile de génération, la fermeture du flux HTTP
        // vers le middleware libère son verrou), et chronomètre les étapes pour
        // calibrer l'ETA des générations suivantes.
        $partial = '';
        $events = 0;
        $profile = $assistantMessage->getMode() === 'pro' ? 'pro' : $assistantMessage->getLevel()->value;
        $expectedTokens = $this->replyTokens->expected($profile, self::EXPECTED_MAX_TOKENS);
        // Le mode local peut enchaîner plusieurs tours de recherche : son ETA
        // est plafonnée plus haut, sinon elle serait fausse dès les premières
        // secondes (les niveaux historiques routés vers le pipeline de
        // recherche gardent l'ancien plafond).
        $etaMaxSeconds = in_array($assistantMessage->getLevel(), [ChatMessageLevel::Local, ChatMessageLevel::Investigation], true) && $assistantMessage->getMode() !== 'pro'
            ? ChatStreamProgress::ETA_MAX_SECONDS_LOCAL
            : ChatStreamProgress::ETA_MAX_SECONDS;
        $stage = null;
        $stageStartedAt = null;
        // Dernière étape chronométrée en fin de génération : les événements
        // terminaux (done/error/stopped) passent par l'émetteur d'origine, pas
        // par le wrapper, et un abandon (Stop, erreur) ne doit pas perdre la
        // mesure de l'étape en cours.
        $closeStage = function () use (&$stage, &$stageStartedAt, $profile): void {
            if ($stage === null || $stageStartedAt === null) {
                return;
            }
            $this->progressStats->recordStage($profile, $stage, microtime(true) - $stageStartedAt);
            $stage = null;
            $stageStartedAt = null;
        };
        $wrappedEmit = function (string $event, array $payload) use ($emit, &$partial, &$events, &$stage, &$stageStartedAt, $assistantMessage, $profile, $expectedTokens, $etaMaxSeconds): null {
            if (++$events % self::STOP_CHECK_INTERVAL === 0 && $this->cancellation->probeNow()) {
                throw new ChatGenerationStopped();
            }
            // Après le contrôle d'annulation : le texte partiel correspond
            // exactement aux événements réellement émis.
            if ($event === 'token' && is_string($payload['text'] ?? null)) {
                $partial .= $payload['text'];
            }
            $now = microtime(true);
            if ($event === 'stage') {
                // Étape suivante : la précédente est terminée, sa durée réelle
                // enrichit la moyenne du profil.
                if ($stage !== null && $stageStartedAt !== null) {
                    $this->progressStats->recordStage($profile, $stage, $now - $stageStartedAt);
                }
                $stage = is_string($payload['stage'] ?? null) ? $payload['stage'] : null;
                $stageStartedAt = $now;
                if ($stage !== null) {
                    // ETA du temps restant : fin de l'étape courante puis étapes
                    // suivantes du pipeline (dont la génération attendue).
                    $payload['eta_seconds'] = $this->progressStats->remainingSeconds($profile, $stage, 0.0, $expectedTokens, $etaMaxSeconds);
                }
            }
            $emit($event, $payload);

            return null;
        };

        $wrappedEmit('created', ['messageId' => $assistantMessage->getId()]);

        // Accusé de réception immédiat des modes lents, avant tout appel au
        // modèle : la génération dure plusieurs minutes, l'utilisateur doit
        // savoir tout de suite qu'il n'a pas affaire à une erreur et qu'il sera
        // notifié. Texte fixe (aucun appel LLM), affiché par les clients et
        // rejoué par le relais SSE comme les autres événements.
        $notice = $this->slowModeNotice($assistantMessage);
        if ($notice !== null) {
            $wrappedEmit('notice', ['message' => $notice]);
        }

        try {
            $conversation = $assistantMessage->getConversation();
            if ($assistantMessage->getMode() === 'pro') {
                $content = $this->generatePro($conversation, $conversation->getUser(), $wrappedEmit);
            } elseif ($assistantMessage->getLevel() === ChatMessageLevel::Local) {
                // Mode local : pipeline unique adaptatif (un à quatre tours).
                $result = $this->localPipeline->runWithEvents($assistantMessage, $wrappedEmit);
                $content = $result['content'];
                $assistantMessage->setSources($result['sources']);
            } elseif ($assistantMessage->getLevel() === ChatMessageLevel::Assistant) {
                // Mode Assistant : consultation des données réelles de la maison.
                $result = $this->toolLoopService->runWithEvents($assistantMessage, $wrappedEmit);
                $content = $result['content'];
                $assistantMessage->setSources($result['sources']);
            } else {
                $result = $this->researchService->runWithEvents($assistantMessage, $wrappedEmit);
                $content = $result['content'];
                $assistantMessage->setSources($result['sources']);
            }
            if (trim($content) === '') {
                throw new ChatMiddlewareException(ChatMiddlewareException::REASON_ERROR, 'Le modèle a renvoyé une réponse vide.');
            }
            $assistantMessage->setContent($content);
            $assistantMessage->setStatus(ChatMessageStatus::Done);
            $assistantMessage->setError(null);
            $payloads = $this->collectMiddlewarePayloads();
            $assistantMessage->setMiddlewarePayload($payloads);
            $this->em->flush();
            $emit('done', [
                'messageId' => $assistantMessage->getId(),
                'status' => ChatMessageStatus::Done->value,
                'content' => $content,
                'sources' => $assistantMessage->getSources() ?? [],
                'payload' => $payloads,
            ]);

            return ChatMessageStatus::Done;
        } catch (ChatGenerationStopped) {
            // Annulation demandée via le bouton Stop : le statut Stopped est
            // déjà posé par l'endpoint ; on conserve le texte partiel déjà
            // streamé et on informe les flux attachés (l'émetteur d'origine,
            // pas le wrapper, pour ne pas re-déclencher la détection).
            $assistantMessage->setContent($partial);
            $assistantMessage->setStatus(ChatMessageStatus::Stopped);
            $assistantMessage->setError(null);
            $payloads = $this->collectMiddlewarePayloads();
            $assistantMessage->setMiddlewarePayload($payloads);
            $this->em->flush();
            $emit('stopped', [
                'messageId' => $assistantMessage->getId(),
                'status' => ChatMessageStatus::Stopped->value,
                'message' => 'Génération arrêtée.',
                'content' => $partial,
                'payload' => $payloads,
            ]);

            return ChatMessageStatus::Stopped;
        } catch (ChatMiddlewareException $e) {
            if ($canRetry && in_array($e->reason, [ChatMiddlewareException::REASON_BUSY, ChatMiddlewareException::REASON_UNAVAILABLE], true)) {
                $assistantMessage->setStatus(ChatMessageStatus::Waiting);
                $assistantMessage->setError(self::WAITING_MESSAGE);
                $this->em->flush();
                $emit('waiting', [
                    'messageId' => $assistantMessage->getId(),
                    'message' => self::WAITING_MESSAGE,
                    'retry_seconds' => GenerateChatReply::RETRY_DELAY_SECONDS,
                ]);

                return ChatMessageStatus::Waiting;
            }
            $error = $canRetry
                ? $e->getMessage()
                : 'Modèle local indisponible après plusieurs tentatives, la requête a été abandonnée.';
            $this->fail($assistantMessage, $emit, $error);

            return ChatMessageStatus::Error;
        } catch (MistralApiException $e) {
            $this->fail($assistantMessage, $emit, $e->getMessage());

            return ChatMessageStatus::Error;
        } catch (\Throwable) {
            $this->fail($assistantMessage, $emit, 'Erreur interne lors de la génération.');

            return ChatMessageStatus::Error;
        } finally {
            $this->cancellation->disarm();
            $status = $assistantMessage->getStatus();
            // Seules les générations menées à terme alimentent les moyennes :
            // une attente du modèle ou une étape interrompue (Stop, erreur)
            // fausserait la durée observée de l'étape.
            if ($status !== ChatMessageStatus::Waiting) {
                if ($status === ChatMessageStatus::Done) {
                    $closeStage();
                }
                $assistantMessage->setFinishedAt(new \DateTimeImmutable());
                $this->em->flush();
            }
        }
    }

    /**
     * @param callable(string, array<string, mixed>): void $emit
     */
    private function fail(ChatMessage $assistantMessage, callable $emit, string $error): void
    {
        $assistantMessage->setStatus(ChatMessageStatus::Error);
        $assistantMessage->setError($error);
        // Un échec du middleware reste à diagnostiquer : on garde ce qui a été
        // envoyé avant l'erreur.
        $assistantMessage->setMiddlewarePayload($this->collectMiddlewarePayloads());
        $this->em->flush();
        $emit('error', ['messageId' => $assistantMessage->getId(), 'message' => $error]);
    }

    /**
     * Payloads du middleware accumulés pendant cette génération, ou null s'il
     * n'y en a aucun (mode pro, réponse servie sans appel local).
     *
     * @return list<array<string, mixed>>|null
     */
    private function collectMiddlewarePayloads(): ?array
    {
        $payloads = $this->payloadLog->all();

        return $payloads === [] ? null : $payloads;
    }

    /**
     * @param callable(string, array<string, mixed>): void $emit
     */
    private function generatePro(ChatConversation $conversation, ?DashboardUser $user, callable $emit): string
    {
        $prompt = $this->contextBuilder->buildPro($conversation, $user);
        $emit('stage', [
            'stage' => 'synthesis',
            'message' => 'Génération de la réponse (Mistral)…',
            'progress' => ChatStreamProgress::BASE_PROGRESS,
        ]);
        $parts = [];
        $startedAt = microtime(true);
        $firstTokenAt = null;
        $lastTokenAt = null;
        $tokens = 0;
        $expectedTokens = $this->replyTokens->expected('pro', self::PRO_MAX_TOKENS);
        $calibration = $this->progressStats->calibration('pro', ChatStreamProgress::promptChars($prompt));
        $usage = ['prompt_tokens' => 0, 'completion_tokens' => 0];
        foreach ($this->mistralClient->chatStream($prompt, self::PRO_MAX_TOKENS, 0.2) as $event) {
            if ($event['type'] === 'token') {
                $lastTokenAt = microtime(true);
                $firstTokenAt ??= $lastTokenAt;
                ++$tokens;
                $parts[] = $event['content'];
                $stats = $calibration->compute($tokens, $expectedTokens, $startedAt, $firstTokenAt);
                $emit('token', ['text' => $event['content'], ...$stats]);
            } elseif ($event['type'] === 'usage') {
                $usage = [
                    'prompt_tokens' => (int) $event['prompt_tokens'],
                    'completion_tokens' => (int) $event['completion_tokens'],
                ];
            }
        }
        // L'usage n'est enregistré que s'il a été reçu (stream_options include_usage).
        if ($usage['prompt_tokens'] > 0 || $usage['completion_tokens'] > 0) {
            $this->proUsage->record($usage['prompt_tokens'], $usage['completion_tokens']);
        }
        // Débit observé côté client (Mistral ne renvoie pas de `timings`) :
        // alimente l'ETA des générations pro suivantes.
        $observedRate = $usage['completion_tokens'] > 0 && $firstTokenAt !== null && $lastTokenAt !== null && $lastTokenAt > $firstTokenAt
            ? $usage['completion_tokens'] / ($lastTokenAt - $firstTokenAt)
            : null;
        $this->progressStats->recordGeneration(
            'pro',
            mb_strlen(implode('', $parts)),
            $usage['completion_tokens'] > 0 ? $usage['completion_tokens'] : $tokens,
            $usage['prompt_tokens'] > 0 ? $usage['prompt_tokens'] : null,
            null,
            $observedRate,
        );
        $this->replyTokens->record('pro', max(1, $usage['completion_tokens'] > 0 ? $usage['completion_tokens'] : $tokens));

        return implode('', $parts);
    }
}
