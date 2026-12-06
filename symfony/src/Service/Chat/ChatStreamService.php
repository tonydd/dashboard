<?php

namespace App\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageStatus;
use App\Exception\ChatClientDisconnectedException;
use App\Exception\ChatMiddlewareException;
use App\Exception\MistralApiException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Génère la réponse assistant (mode pro : Mistral, mode local : pipeline
 * recherche du ChatResearchService) en émettant un flux d'événements via
 * $emit :
 *   - ('created', ['messageId' => int])
 *   - ('stage', ['stage' => string, 'message' => string, 'progress' => int])
 *   - ('token', ['text' => string, 'progress' => int, 'tokens_estimated' => int, 'eta_seconds' => int|null])
 *   - ('done', ['messageId' => int, 'status' => 'done', 'content' => string, 'sources' => array])
 *   - ('error', ['messageId' => int, 'message' => string])
 *
 * Unique implémentation de la génération : l'endpoint SSE du ChatController
 * passe son émetteur, et le transport Messenger (GenerateChatReplyHandler)
 * un émetteur no-op. Persiste le message en done (contenu + sources) ou
 * error à la fin. Si le client se déconnecte (émetteur SSE), la génération
 * est arrêtée et le message marqué en erreur (sinon il bloquerait
 * indéfiniment le verrou « une génération à la fois »).
 */
final readonly class ChatStreamService
{
    private const PRO_MAX_TOKENS = 4000;

    public function __construct(
        private EntityManagerInterface $em,
        private ChatContextBuilder $contextBuilder,
        private ChatResearchService $researchService,
        private MistralApiClient $mistralClient,
        private ChatProUsageService $proUsage,
    ) {
    }

    /**
     * @param callable(string, array<string, mixed>): void $emit émetteur SSE (lève
     *        ChatClientDisconnectedException si le navigateur est parti)
     */
    public function generate(ChatMessage $assistantMessage, callable $emit): void
    {
        $assistantMessage->setStatus(ChatMessageStatus::Running);
        $assistantMessage->setStartedAt(new \DateTimeImmutable());
        $this->em->flush();
        $emit('created', ['messageId' => $assistantMessage->getId()]);

        try {
            $conversation = $assistantMessage->getConversation();
            if ($assistantMessage->getMode() === 'pro') {
                $content = $this->generatePro($conversation, $conversation->getUser(), $emit);
            } else {
                $result = $this->researchService->runWithEvents($assistantMessage, $emit);
                $content = $result['content'];
                $assistantMessage->setSources($result['sources']);
            }
            if (trim($content) === '') {
                throw new ChatMiddlewareException(ChatMiddlewareException::REASON_ERROR, 'Le modèle a renvoyé une réponse vide.');
            }
            $assistantMessage->setContent($content);
            $assistantMessage->setStatus(ChatMessageStatus::Done);
            $this->em->flush();
            $emit('done', [
                'messageId' => $assistantMessage->getId(),
                'status' => ChatMessageStatus::Done->value,
                'content' => $content,
                'sources' => $assistantMessage->getSources() ?? [],
            ]);
        } catch (ChatClientDisconnectedException) {
            $assistantMessage->setStatus(ChatMessageStatus::Error);
            $assistantMessage->setError('Connexion interrompue : la génération a été arrêtée.');
            $this->em->flush();
            // Pas d'event 'error' : le client est déjà parti.
        } catch (ChatMiddlewareException | MistralApiException $e) {
            $assistantMessage->setStatus(ChatMessageStatus::Error);
            $assistantMessage->setError($e->getMessage());
            $this->em->flush();
            $emit('error', ['messageId' => $assistantMessage->getId(), 'message' => $e->getMessage()]);
        } catch (\Throwable) {
            $assistantMessage->setStatus(ChatMessageStatus::Error);
            $assistantMessage->setError('Erreur interne lors de la génération.');
            $this->em->flush();
            $emit('error', ['messageId' => $assistantMessage->getId(), 'message' => 'Erreur interne lors de la génération.']);
        } finally {
            $assistantMessage->setFinishedAt(new \DateTimeImmutable());
            $this->em->flush();
        }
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
        $usage = ['prompt_tokens' => 0, 'completion_tokens' => 0];
        foreach ($this->mistralClient->chatStream($prompt, self::PRO_MAX_TOKENS, 0.2) as $event) {
            if ($event['type'] === 'token') {
                $parts[] = $event['content'];
                $stats = ChatStreamProgress::compute(mb_strlen(implode('', $parts)), self::PRO_MAX_TOKENS, $startedAt);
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
