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
 * Génère la réponse assistant (mode pro : Mistral, mode local niveau
 * Investigation : boucle multi-tours du ChatInvestigationService, niveau
 * Assistant : consultation des données de la maison via ChatToolLoopService,
 * autres niveaux : pipeline recherche du ChatResearchService) en émettant un
 * flux d'événements via $emit :
 *   - ('created', ['messageId' => int])
 *   - ('stage', ['stage' => string, 'message' => string, 'progress' => int])
 *   - ('token', ['text' => string, 'progress' => int, 'tokens_estimated' => int, 'eta_seconds' => int|null])
 *   - ('waiting', ['messageId' => int, 'message' => string])
 *   - ('done', ['messageId' => int, 'status' => 'done', 'content' => string, 'sources' => array])
 *   - ('error', ['messageId' => int, 'message' => string])
 *   - ('stopped', ['messageId' => int, 'status' => 'stopped', 'message' => string, 'content' => string])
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
     * Vérification de l'annulation : une lecture DB toutes les N événements —
     * les tokens affluent, la requête de rafraîchissement doit rester rare.
     */
    private const STOP_CHECK_INTERVAL = 16;

    public const WAITING_MESSAGE = 'Modèle indisponible, requête en attente, traitement automatique';

    public function __construct(
        private EntityManagerInterface $em,
        private ChatContextBuilder $contextBuilder,
        private ChatResearchService $researchService,
        private ChatInvestigationService $investigationService,
        private ChatToolLoopService $toolLoopService,
        private MistralApiClient $mistralClient,
        private ChatProUsageService $proUsage,
        private ChatReplyTokensStats $replyTokens,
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

        // Wrapper du canal d'événements : accumule le texte partiel (pour
        // l'annulation) et détecte le statut Stopped posé par l'endpoint de
        // stop — l'exception déroule la pile de génération, la fermeture du
        // flux HTTP vers le middleware libère son verrou de génération.
        $partial = '';
        $events = 0;
        $wrappedEmit = function (string $event, array $payload) use ($emit, &$partial, &$events, $assistantMessage): null {
            if (++$events % self::STOP_CHECK_INTERVAL === 0) {
                $this->em->refresh($assistantMessage);
                if ($assistantMessage->getStatus() === ChatMessageStatus::Stopped) {
                    throw new ChatGenerationStopped();
                }
            }
            // Après le contrôle d'annulation : le texte partiel correspond
            // exactement aux événements réellement émis.
            if ($event === 'token' && is_string($payload['text'] ?? null)) {
                $partial .= $payload['text'];
            }
            $emit($event, $payload);

            return null;
        };

        $wrappedEmit('created', ['messageId' => $assistantMessage->getId()]);

        try {
            $conversation = $assistantMessage->getConversation();
            if ($assistantMessage->getMode() === 'pro') {
                $content = $this->generatePro($conversation, $conversation->getUser(), $wrappedEmit);
            } elseif ($assistantMessage->getLevel() === ChatMessageLevel::Investigation) {
                // Mode Investigation : boucle multi-tours à haute fiabilité.
                $result = $this->investigationService->runWithEvents($assistantMessage, $wrappedEmit);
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
            // Longueur réelle intégrée à la moyenne glissante du profil : la
            // prochaine génération du même profil s'en sert d'attendu.
            $this->replyTokens->record(
                $assistantMessage->getMode() === 'pro' ? 'pro' : $assistantMessage->getLevel()->value,
                max(1, intdiv(mb_strlen($content), 4)),
            );
            $assistantMessage->setError(null);
            $this->em->flush();
            $emit('done', [
                'messageId' => $assistantMessage->getId(),
                'status' => ChatMessageStatus::Done->value,
                'content' => $content,
                'sources' => $assistantMessage->getSources() ?? [],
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
            $this->em->flush();
            $emit('stopped', [
                'messageId' => $assistantMessage->getId(),
                'status' => ChatMessageStatus::Stopped->value,
                'message' => 'Génération arrêtée.',
                'content' => $partial,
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
            if ($assistantMessage->getStatus() !== ChatMessageStatus::Waiting) {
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
        $this->em->flush();
        $emit('error', ['messageId' => $assistantMessage->getId(), 'message' => $error]);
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
        $expectedTokens = $this->replyTokens->expected('pro', self::PRO_MAX_TOKENS);
        $usage = ['prompt_tokens' => 0, 'completion_tokens' => 0];
        foreach ($this->mistralClient->chatStream($prompt, self::PRO_MAX_TOKENS, 0.2) as $event) {
            if ($event['type'] === 'token') {
                $firstTokenAt ??= microtime(true);
                $parts[] = $event['content'];
                $stats = ChatStreamProgress::compute(mb_strlen(implode('', $parts)), $expectedTokens, $startedAt, $firstTokenAt);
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

        return implode('', $parts);
    }
}
