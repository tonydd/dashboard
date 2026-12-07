<?php

namespace App\Service\Chat;

use App\Enum\KeyValueKey;
use App\Exception\ChatMiddlewareException;
use App\Exception\MistralApiException;
use App\Repository\KeyValueRepository;

/**
 * Complétions IA « bureau » pour le document server Euro-Office : le plugin IA
 * de l'éditeur (sidebar, actions de texte, agent document) appelle l'endpoint
 * compatible OpenAI du dashboard via le /ai-proxy du document server, qui
 * relaie ici. Les messages du plugin — contexte du document et échanges
 * d'appel d'outils (prompt-based ou natifs : assistant tool_calls, rôle
 * « tool ») — passent intacts : on ajoute seulement l'identité du Minichat
 * en tête, et les tool_calls natifs de la réponse sont relayés au plugin
 * (Mistral les émet de lui-même face à un historique d'agent).
 *
 * Le backend est lu à chaque requête : valeur « local » ou « pro » de la clef
 * KeyValue OfficeAiBackend (bascule à chaud depuis l'admin « Chat IA »), à
 * défaut OFFICE_AI_BACKEND (env, défaut « local » : middleware LLM). Un
 * backend occupé ou indisponible n'est jamais une erreur HTTP : la réponse
 * OpenAI porte un message lisible dans la sidebar au lieu de casser le panneau.
 */
final readonly class ChatOfficeCompletionsService
{
    public const BACKEND_LOCAL = 'local';
    public const BACKEND_PRO = 'pro';

    private const DEFAULT_MAX_TOKENS = 1500;
    private const DEFAULT_TEMPERATURE = 0.2;

    /**
     * Mistral Large est un modèle de raisonnement : les tokens de thinking
     * comptent dans max_tokens et peuvent consommer tout le budget d'une
     * requête de sidebar (réponse vide). On ajoute une marge dédiée au
     * raisonnement au-dessus du budget demandé par le plugin, pour qu'il
     * puisse analyser de gros documents sans sacrifier le texte final.
     */
    private const PRO_REASONING_ALLOWANCE = 8000;
    private const PRO_REASONING_EFFORT = 'medium';
    /**
     * Le raisonnement d'un modèle de raisonnement sur un document entier peut
     * durer plusieurs minutes ; l'ai-proxy du document server tolère 10 min.
     */
    private const PRO_TIMEOUT_SECONDS = 600;

    private const DEFAULT_SYSTEM_PROMPT = <<<'PROMPT'
Tu es le Minichat, l'assistant IA du domicile, connecté à l'éditeur de documents Euro-Office.
Réponds en français, sauf si les instructions en cours ou le contenu du document exigent une autre langue.
Suis strictement les instructions de format qui te sont données, notamment tout protocole d'appel d'outils :
quand un appel d'outil est demandé, réponds exactement dans le format demandé, sans texte autour.
PROMPT;

    public function __construct(
        private ChatMiddlewareClient $middleware,
        private MistralApiClient $mistral,
        private KeyValueRepository $keyValues,
        private string $officeAiBackend,
    ) {
    }

    /**
     * Backend effectif de cette requête : la clef KeyValue prime si elle vaut
     * « local » ou « pro » (toute autre valeur stockée est ignorée), sinon le
     * défaut OFFICE_AI_BACKEND.
     */
    public function resolveBackend(): string
    {
        $stored = $this->keyValues->getValue(KeyValueKey::OfficeAiBackend);

        return in_array($stored, [self::BACKEND_LOCAL, self::BACKEND_PRO], true)
            ? $stored
            : $this->officeAiBackend;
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

        [$content, $usage, $toolCalls] = $this->generate($messages, $maxTokens, $temperature);

        $message = ['role' => 'assistant', 'content' => $content ?? ''];
        if ($toolCalls !== null) {
            $message['tool_calls'] = $toolCalls;
        }

        return [
            'id' => 'chatcmpl-minichat-'.bin2hex(random_bytes(8)),
            'object' => 'chat.completion',
            'created' => time(),
            'model' => $model,
            'choices' => [
                [
                    'index' => 0,
                    'message' => $message,
                    'finish_reason' => $toolCalls !== null ? 'tool_calls' : 'stop',
                ],
            ],
            'usage' => $usage,
        ];
    }

    /**
     * @return array{0: ?string, 1: array{prompt_tokens: int, completion_tokens: int}, 2: ?array}
     *         contenu textuel (null si appel d'outils natif), usage, tool_calls
     */
    private function generate(array $messages, int $maxTokens, float $temperature): array
    {
        if ($this->resolveBackend() === self::BACKEND_PRO) {
            try {
                $reply = $this->mistral->chat(
                    $messages,
                    $maxTokens + self::PRO_REASONING_ALLOWANCE,
                    $temperature,
                    self::PRO_REASONING_EFFORT,
                    self::PRO_TIMEOUT_SECONDS,
                );

                return [$reply['content'], $reply['usage'], $reply['tool_calls']];
            } catch (MistralApiException $e) {
                return [...$this->unavailableMessage('pro', $e->getMessage()), null];
            }
        }

        try {
            // Profil « office » du middleware (raisonnement léger, budget
            // large) : ses valeurs fixent max_tokens/température/top_p pour
            // la requête, comme tout profil « level ».
            $content = $this->middleware->chat(
                $messages,
                $maxTokens,
                $temperature,
                ChatMiddlewareClient::PROFILE_OFFICE,
            );

            return [$content, ['prompt_tokens' => 0, 'completion_tokens' => 0], null];
        } catch (ChatMiddlewareException $e) {
            if ($e->reason === ChatMiddlewareException::REASON_BUSY) {
                return ['Le Minichat local est occupé par une autre génération — réessaie dans un instant.', ['prompt_tokens' => 0, 'completion_tokens' => 0], null];
            }

            return [...$this->unavailableMessage('local', $e->getMessage()), null];
        }
    }

    /**
     * @return array{0: string, 1: array{prompt_tokens: int, completion_tokens: int}}
     */
    private function unavailableMessage(string $backend, string $detail): array
    {
        $hint = $backend === self::BACKEND_LOCAL
            ? ' (le mode pro peut être activé à chaud dans l\'admin « Chat IA »)'
            : '';

        return [
            sprintf('Le backend « %s » du Minichat est indisponible%s. Détail : %s', $backend, $hint, $detail),
            ['prompt_tokens' => 0, 'completion_tokens' => 0],
        ];
    }

    /**
     * Normalise les messages entrants : rôles system/user/assistant conservés,
     * tout autre rôle ramené à « user » — sauf « tool » (résultat d'un appel
     * d'outils natif du tour courant du plugin, transmis tel quel avec son
     * tool_call_id) ; contenu multimédia réduit au texte. Les tool_calls d'un
     * message assistant passent intacts : le modèle peut enchaîner la boucle
     * d'agent nativement (Mistral le fait même sans paramètre tools).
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
            $message = [
                'role' => in_array($role, ['system', 'user', 'assistant', 'tool'], true) ? $role : 'user',
                'content' => $this->textContent($entry['content'] ?? ''),
            ];
            if ($message['role'] === 'assistant' && is_array($entry['tool_calls'] ?? null) && $entry['tool_calls'] !== []) {
                $message['tool_calls'] = $entry['tool_calls'];
            }
            if ($message['role'] === 'tool' && is_string($entry['tool_call_id'] ?? null)) {
                $message['tool_call_id'] = $entry['tool_call_id'];
            }
            $messages[] = $message;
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
