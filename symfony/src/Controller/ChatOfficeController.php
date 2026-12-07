<?php

namespace App\Controller;

use App\Service\Chat\ChatOfficeCompletionsService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Complétions IA « bureau » pour le document server Euro-Office : son plugin
 * IA (sidebar, actions de texte, agent document) relaie via son /ai-proxy
 * vers cet endpoint au format OpenAI chat/completions. Machine à machine :
 * bearer token OFFICE_AI_TOKEN vérifié ici, même modèle d'accès que les
 * ingestions solaire/home (access_control PUBLIC_ACCESS + token).
 *
 * Deux chemins acceptés : le document server joint soit l'URL complète
 * …/chat/completions, soit une base …/completions selon sa convention de
 * configuration des providers.
 */
#[Route('/api/chat/office')]
final class ChatOfficeController extends AbstractController
{
    public function __construct(
        private readonly string $officeAiToken,
    ) {
    }

    #[Route('/chat/completions', name: 'api_chat_office_completions', methods: ['POST'])]
    #[Route('/completions', methods: ['POST'])]
    public function completions(Request $request, ChatOfficeCompletionsService $completions): JsonResponse
    {
        if (($error = $this->authorize($request)) !== null) {
            return $error;
        }

        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return $this->json(['error' => ['message' => 'Invalid JSON body.']], JsonResponse::HTTP_BAD_REQUEST);
        }

        try {
            return $this->json($completions->complete($body));
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => ['message' => $e->getMessage()]], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    private function authorize(Request $request): ?JsonResponse
    {
        if ($this->officeAiToken === '') {
            return $this->json(['error' => 'Office AI completions are not configured.'], JsonResponse::HTTP_SERVICE_UNAVAILABLE);
        }

        $authorization = $request->headers->get('Authorization', '');
        if (!preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)
            || !hash_equals($this->officeAiToken, $matches[1])
        ) {
            return $this->json(
                ['error' => 'A valid Bearer token is required.'],
                JsonResponse::HTTP_UNAUTHORIZED,
                ['WWW-Authenticate' => 'Bearer'],
            );
        }

        return null;
    }
}
