<?php

namespace App\Service\Chat;

use App\Exception\ChatMiddlewareException;
use App\Exception\MistralApiException;

/**
 * Complétions IA « bureau » pour le document server Euro-Office : le plugin IA
 * de l'éditeur (sidebar, actions de texte, agent document) appelle l'endpoint
 * compatible OpenAI du dashboard via le /ai-proxy du document server, qui
 * relaie ici. Les messages du plugin — contexte du document et protocole
 * d'appel d'outils prompt-based — passent intacts : on ajoute seulement
 * l'identité du Minichat en tête.
 *
 * Le backend est sélectionné par OFFICE_AI_BACKEND : « local » (middleware
 * LLM, paramètres de la requête transmis tels quels, par défaut) ou « pro »
 * (Mistral). Un backend occupé ou indisponible n'est jamais une erreur HTTP :
 * la réponse OpenAI porte un message lisible dans la sidebar au lieu de
 * casser le panneau.
 */
final readonly class ChatOfficeCompletionsService
{
    public const BACKEND_LOCAL = 'local';
    public const BACKEND_PRO = 'pro';

    private const DEFAULT_MAX_TOKENS = 1500;
    private const DEFAULT_TEMPERATURE = 0.2;

    private const DEFAULT_SYSTEM_PROMPT = <<<'PROMPT'
Tu es le Minichat, l'assistant IA du domicile, connecté à l'éditeur de documents Euro-Office.
Réponds en français, sauf si les instructions en cours ou le contenu du document exigent une autre langue.
Suis strictement les instructions de format qui te sont données, notamment tout protocole d'appel d'outils :
quand un appel d'outil est demandé, réponds exactement dans le format demandé, sans texte autour.
PROMPT;

    public function __construct(
        private ChatMiddlewareClient $middleware,
        private MistralApiClient $mistral,
        private string $officeAiBackend,
    ) {
    }

    /**
     * Traite un corps de requête OpenAI (chat/completions, stream:false) et
     * renvoie une réponse au même format.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException requête mal formée (messages absents)
     */
    public function complete(array $body): array
    {
        $messages = $this->normalizeMessages($body['messages'] ?? null);
        $maxTokens = $this->clampInt($body['max_tokens'] ?? null, 256, 4000, self::DEFAULT_MAX_TOKENS);
        $temperature = $this->clampFloat($body['temperature'] ?? null, 0.0, 1.0, self::DEFAULT_TEMPERATURE);
        $model = is_string($body['model'] ?? null) && trim($body['model']) !== '' ? $body['model'] : 'minichat';

        // Identité du Minichat en tête, messages du plugin inchangés derrière.
        array_unshift($messages, ['role' => 'system', 'content' => self::DEFAULT_SYSTEM_PROMPT]);

        [$content, $usage] = $this->generate($messages, $maxTokens, $temperature);

        return [
            'id' => 'chatcmpl-minichat-'.bin2hex(random_bytes(8)),
            'object' => 'chat.completion',
            'created' => time(),
            'model' => $model,
            'choices' => [
                [
                    'index' => 0,
                    'message' => ['role' => 'assistant', 'content' => $content],
                    'finish_reason' => 'stop',
                ],
            ],
            'usage' => $usage,
        ];
    }

    /**
     * @return array{0: string, 1: array{prompt_tokens: int, completion_tokens: int}}
     */
    private function generate(array $messages, int $maxTokens, float $temperature): array
    {
        if ($this->officeAiBackend === self::BACKEND_PRO) {
            try {
                $reply = $this->mistral->chat($messages, $maxTokens, $temperature);

                return [$reply['content'], $reply['usage']];
            } catch (MistralApiException $e) {
                return $this->unavailableMessage('pro', $e->getMessage());
            }
        }

        try {
            // Pas de « level » : le middleware valide les profils contre une
            // liste blanche, et les paramètres de la requête du plugin IA
            // (max_tokens, température) passent tels quels au modèle.
            $content = $this->middleware->chat($messages, $maxTokens, $temperature);

            return [$content, ['prompt_tokens' => 0, 'completion_tokens' => 0]];
        } catch (ChatMiddlewareException $e) {
            if ($e->reason === ChatMiddlewareException::REASON_BUSY) {
                return ['Le Minichat local est occupé par une autre génération — réessaie dans un instant.', ['prompt_tokens' => 0, 'completion_tokens' => 0]];
            }

            return $this->unavailableMessage('local', $e->getMessage());
        }
    }

    /**
     * @return array{0: string, 1: array{prompt_tokens: int, completion_tokens: int}}
     */
    private function unavailableMessage(string $backend, string $detail): array
    {
        $hint = $backend === self::BACKEND_LOCAL
            ? ' (OFFICE_AI_BACKEND=pro permet de basculer sur le mode pro)'
            : '';

        return [
            sprintf('Le backend « %s » du Minichat est indisponible%s. Détail : %s', $backend, $hint, $detail),
            ['prompt_tokens' => 0, 'completion_tokens' => 0],
        ];
    }

    /**
     * Normalise les messages entrants : rôles system/user/assistant conservés,
     * tout autre rôle ramené à « user » ; contenu multimédia réduit au texte.
     *
     * @return array<int, array{role: string, content: string}>
     */
    private function normalizeMessages(mixed $raw): array
    {
        if (!is_array($raw) || $raw === []) {
            throw new \InvalidArgumentException('Le champ « messages » est requis et ne peut pas être vide.');
        }

        $messages = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $role = $entry['role'] ?? 'user';
            $role = in_array($role, ['system', 'user', 'assistant'], true) ? $role : 'user';
            $messages[] = ['role' => $role, 'content' => $this->textContent($entry['content'] ?? '')];
        }

        if ($messages === []) {
            throw new \InvalidArgumentException('Le champ « messages » est requis et ne peut pas être vide.');
        }

        return $messages;
    }

    /** Contenu texte d'un message : chaîne directe, ou parties « text » d'un tableau. */
    private function textContent(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }
        if (is_array($content)) {
            $texts = [];
            foreach ($content as $part) {
                if (is_string($part)) {
                    $texts[] = $part;
                } elseif (is_array($part) && ($part['type'] ?? null) === 'text' && is_string($part['text'] ?? null)) {
                    $texts[] = $part['text'];
                }
            }

            return implode("\n", $texts);
        }

        return '';
    }

    private function clampInt(mixed $value, int $min, int $max, int $default): int
    {
        if (!is_numeric($value)) {
            return $default;
        }

        return max($min, min($max, (int) $value));
    }

    private function clampFloat(mixed $value, float $min, float $max, float $default): float
    {
        if (!is_numeric($value)) {
            return $default;
        }

        return max($min, min($max, (float) $value));
    }
}
