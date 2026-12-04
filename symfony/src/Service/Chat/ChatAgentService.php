<?php

namespace App\Service\Chat;

use App\Entity\ChatMessage;
use App\Enum\ChatMessageStatus;
use App\Exception\ChatMiddlewareException;
use App\Exception\MistralApiException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Génère la réponse assistant d'un message, selon son mode :
 * - local : pipeline recherche web + LLM local via le middleware (planification
 *   des requêtes, SearXNG, synthèse citée), piloté par le niveau du message
 *   (rapide/standard/avancé) ; verrou middleware + 409 par user ;
 * - pro   : API Mistral hébergée (payante), usage cumulé enregistré dans
 *   KeyValue via ChatProUsageService. Dans les deux cas, l'historique de la
 *   conversation (fenêtre glissante) et la mémoire indexée (S4) sont injectés.
 * Persiste le résultat : done + contenu (+ sources en local), ou error + message lisible.
 */
final readonly class ChatAgentService
{
    public function __construct(
        private EntityManagerInterface $em,
        private ChatContextBuilder $contextBuilder,
        private ChatMiddlewareClient $middlewareClient,
        private ChatResearchService $researchService,
        private MistralApiClient $mistralClient,
        private ChatProUsageService $proUsage,
    ) {
    }

    public function generate(ChatMessage $assistantMessage): void
    {
        try {
            $conversation = $assistantMessage->getConversation();
            if ($assistantMessage->getMode() === 'pro') {
                $prompt = $this->contextBuilder->buildPro($conversation, $conversation->getUser());
                $result = $this->mistralClient->chat($prompt);
                $assistantMessage->setContent($result['content']);
                // Un 429 ne doit pas incrémenter l'usage : record() n'est
                // appelé qu'après un appel réussi.
                $this->proUsage->record($result['usage']['prompt_tokens'], $result['usage']['completion_tokens']);
            } else {
                // Tous les modes locaux passent par le pipeline recherche web,
                // avec le niveau du message (fast|standard|deep).
                $result = $this->researchService->run($assistantMessage);
                $assistantMessage->setContent($result['content']);
                $assistantMessage->setSources($result['sources']);
            }
            $assistantMessage->setStatus(ChatMessageStatus::Done);
        } catch (ChatMiddlewareException $e) {
            $assistantMessage->setStatus(ChatMessageStatus::Error);
            $assistantMessage->setError($e->getMessage());
        } catch (MistralApiException $e) {
            $assistantMessage->setStatus(ChatMessageStatus::Error);
            $assistantMessage->setError($e->getMessage());
        }
        $assistantMessage->setFinishedAt(new \DateTimeImmutable());
        $this->em->flush();
    }
}
