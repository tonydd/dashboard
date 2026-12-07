<?php

namespace App\Tests\Service\Chat;

use App\Enum\KeyValueKey;
use App\Exception\ChatMiddlewareException;
use App\Repository\KeyValueRepository;
use App\Service\Chat\ChatMiddlewareClient;
use App\Service\Chat\ChatOfficeCompletionsService;
use App\Service\Chat\MistralApiClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ChatOfficeCompletionsServiceTest extends TestCase
{
    /**
     * Dépôt KeyValue stubbé : la clef OfficeAiBackend renvoie $value
     * (null = absente, un backend stocké invalide doit être ignoré).
     */
    private function keyValues(mixed $value): KeyValueRepository
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->method('getValue')->with(self::callback(
            static fn (KeyValueKey $key): bool => $key === KeyValueKey::OfficeAiBackend,
        ))->willReturn($value);

        return $repository;
    }

    public function testCompleteRelaysToMiddlewareWithMinichatIdentity(): void
    {
        $captured = [];
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured[] = [$method, $url, json_decode($options['body'], true)];

            return new MockResponse(json_encode([
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'Complétion du paragraphe.']]],
            ]));
        });

        $service = new ChatOfficeCompletionsService(
            new ChatMiddlewareClient($httpClient, 'http://127.0.0.1:8090', 'token'),
            new MistralApiClient(new MockHttpClient([]), 'key', 'mistral-large-latest'),
            $this->keyValues(null),
            ChatOfficeCompletionsService::BACKEND_LOCAL,
        );

        $response = $service->complete([
            'model' => 'minichat-office',
            'messages' => [
                ['role' => 'system', 'content' => 'Protocole du plugin.'],
                ['role' => 'user', 'content' => 'Complète le paragraphe courant.'],
            ],
            'max_tokens' => 900,
        ]);

        self::assertSame('chat.completion', $response['object']);
        self::assertSame('minichat-office', $response['model']);
        self::assertSame('Complétion du paragraphe.', $response['choices'][0]['message']['content']);
        self::assertSame('assistant', $response['choices'][0]['message']['role']);
        self::assertSame('stop', $response['choices'][0]['finish_reason']);
        self::assertArrayHasKey('usage', $response);

        // Une seule requête vers le middleware, avec le profil « office »
        // (raisonnement léger dédié aux complétions bureau) : ses valeurs
        // priment sur celles de la requête du plugin côté middleware.
        self::assertCount(1, $captured);
        [$method, $url, $payload] = $captured[0];
        self::assertSame('POST', $method);
        self::assertSame('http://127.0.0.1:8090/v1/chat/completions', $url);
        self::assertSame('office', $payload['level']);
        self::assertSame(900, $payload['max_tokens']);
        self::assertFalse($payload['stream']);
        // Identité du Minichat en tête, messages du plugin intacts derrière.
        self::assertSame('system', $payload['messages'][0]['role']);
        self::assertStringContainsString('Minichat', $payload['messages'][0]['content']);
        self::assertSame('Protocole du plugin.', $payload['messages'][1]['content']);
        self::assertSame('Complète le paragraphe courant.', $payload['messages'][2]['content']);
    }

    public function testCompleteUsesMistralInProBackend(): void
    {
        $captured = [];
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured[] = [$url, json_decode($options['body'], true)];

            return new MockResponse(json_encode([
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'Réponse pro.']]],
                'usage' => ['prompt_tokens' => 21, 'completion_tokens' => 8],
            ]));
        });

        $service = new ChatOfficeCompletionsService(
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            new MistralApiClient($httpClient, 'key', 'mistral-large-latest'),
            $this->keyValues(null),
            ChatOfficeCompletionsService::BACKEND_PRO,
        );

        $response = $service->complete([
            'messages' => [['role' => 'user', 'content' => 'Résume ce document.']],
        ]);

        self::assertSame('Réponse pro.', $response['choices'][0]['message']['content']);
        self::assertSame(21, $response['usage']['prompt_tokens']);
        self::assertSame(8, $response['usage']['completion_tokens']);

        self::assertCount(1, $captured);
        [$url, $payload] = $captured[0];
        self::assertSame('https://api.mistral.ai/v1/chat/completions', $url);
        self::assertSame('system', $payload['messages'][0]['role']);
        self::assertSame('user', $payload['messages'][1]['role']);
        // Le raisonnement compte dans max_tokens : budget du plugin (défaut
        // 1500) + marge dédiée, et effort de raisonnement « medium ».
        self::assertSame(1500 + 8000, $payload['max_tokens']);
        self::assertSame('medium', $payload['reasoning_effort']);
    }

    public function testCompleteLocalBusyReturnsReadableMessage(): void
    {
        $httpClient = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 409]));

        $service = new ChatOfficeCompletionsService(
            new ChatMiddlewareClient($httpClient, 'http://127.0.0.1:8090', 'token'),
            new MistralApiClient(new MockHttpClient([]), 'key', 'mistral-large-latest'),
            $this->keyValues(null),
            ChatOfficeCompletionsService::BACKEND_LOCAL,
        );

        $response = $service->complete(['messages' => [['role' => 'user', 'content' => 'Bonjour']]]);

        self::assertStringContainsString('occupé', $response['choices'][0]['message']['content']);
    }

    public function testCompleteLocalUnavailableMentionsProSwitch(): void
    {
        $httpClient = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 503]));

        $service = new ChatOfficeCompletionsService(
            new ChatMiddlewareClient($httpClient, 'http://127.0.0.1:8090', 'token'),
            new MistralApiClient(new MockHttpClient([]), 'key', 'mistral-large-latest'),
            $this->keyValues(null),
            ChatOfficeCompletionsService::BACKEND_LOCAL,
        );

        $response = $service->complete(['messages' => [['role' => 'user', 'content' => 'Bonjour']]]);

        self::assertStringContainsString('indisponible', $response['choices'][0]['message']['content']);
        self::assertStringContainsString('admin « Chat IA »', $response['choices'][0]['message']['content']);
    }

    public function testBackendOverrideFromKeyValueWinsOverEnvDefault(): void
    {
        $captured = [];
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured[] = $url;

            return new MockResponse(json_encode([
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'Réponse pro.']]],
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1],
            ]));
        });

        // Défaut env « local », mais la clef KeyValue dit « pro » : Mistral doit
        // servir la requête — bascule à chaud sans redéploiement.
        $service = new ChatOfficeCompletionsService(
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            new MistralApiClient($httpClient, 'key', 'mistral-large-latest'),
            $this->keyValues(ChatOfficeCompletionsService::BACKEND_PRO),
            ChatOfficeCompletionsService::BACKEND_LOCAL,
        );

        self::assertSame(ChatOfficeCompletionsService::BACKEND_PRO, $service->resolveBackend());
        $response = $service->complete(['messages' => [['role' => 'user', 'content' => 'Bonjour']]]);
        self::assertSame('Réponse pro.', $response['choices'][0]['message']['content']);
        self::assertSame('https://api.mistral.ai/v1/chat/completions', $captured[0]);
    }

    public function testBackendIgnoresInvalidStoredValue(): void
    {
        $service = new ChatOfficeCompletionsService(
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            new MistralApiClient(new MockHttpClient([]), 'key', 'mistral-large-latest'),
            $this->keyValues('bogus'),
            ChatOfficeCompletionsService::BACKEND_LOCAL,
        );

        self::assertSame(ChatOfficeCompletionsService::BACKEND_LOCAL, $service->resolveBackend());
    }

    public function testCompleteRelaysMistralNativeToolCalls(): void
    {
        $toolCalls = [[
            'id' => 'call1',
            'type' => 'function',
            'function' => ['name' => 'writeMacro', 'arguments' => '{"code": "Api..."}'],
        ]];
        $httpClient = new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
            // Mistral répond par un appel d'outils natif : thinking seul,
            // pas de partie texte — ce n'est pas une réponse vide.
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => [['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'je vais corriger le run']]]],
                    'tool_calls' => $toolCalls,
                ],
            ]],
            'usage' => ['prompt_tokens' => 40, 'completion_tokens' => 12],
        ])));

        $service = new ChatOfficeCompletionsService(
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            new MistralApiClient($httpClient, 'key', 'mistral-large-latest'),
            $this->keyValues(null),
            ChatOfficeCompletionsService::BACKEND_PRO,
        );

        $response = $service->complete(['messages' => [['role' => 'user', 'content' => 'Mets le titre en rouge']]]);

        self::assertSame('tool_calls', $response['choices'][0]['finish_reason']);
        self::assertSame('', $response['choices'][0]['message']['content']);
        self::assertSame($toolCalls, $response['choices'][0]['message']['tool_calls']);
    }

    public function testCompletePreservesNativeToolHistory(): void
    {
        $captured = [];
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured[] = json_decode($options['body'], true);

            return new MockResponse(json_encode([
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'Terminé.']]],
            ]));
        });

        $service = new ChatOfficeCompletionsService(
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            new MistralApiClient($httpClient, 'key', 'mistral-large-latest'),
            $this->keyValues(null),
            ChatOfficeCompletionsService::BACKEND_PRO,
        );

        $service->complete([
            'messages' => [
                ['role' => 'system', 'content' => 'Protocole.'],
                ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                    ['id' => 'call1', 'type' => 'function', 'function' => ['name' => 'writeMacro', 'arguments' => '{}']],
                ]],
                ['role' => 'tool', 'tool_call_id' => 'call1', 'content' => '{"ok": true}'],
            ],
        ]);

        $messages = $captured[0]['messages'];
        // Identité du Minichat en tête (index 0), protocole du plugin ensuite.
        self::assertSame('system', $messages[0]['role']);
        self::assertSame('Protocole.', $messages[1]['content']);
        $assistant = $messages[2];
        self::assertSame('assistant', $assistant['role']);
        self::assertSame('writeMacro', $assistant['tool_calls'][0]['function']['name']);
        $tool = $messages[3];
        self::assertSame('tool', $tool['role']);
        self::assertSame('call1', $tool['tool_call_id']);
        self::assertSame('{"ok": true}', $tool['content']);
    }

    public function testCompleteNormalizesUnknownRolesAndTextParts(): void
    {
        $captured = [];
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured[] = json_decode($options['body'], true);

            return new MockResponse(json_encode([
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'OK']]],
            ]));
        });

        $service = new ChatOfficeCompletionsService(
            new ChatMiddlewareClient($httpClient, 'http://127.0.0.1:8090', 'token'),
            new MistralApiClient(new MockHttpClient([]), 'key', 'mistral-large-latest'),
            $this->keyValues(null),
            ChatOfficeCompletionsService::BACKEND_LOCAL,
        );

        $service->complete([
            'messages' => [
                ['role' => 'function', 'content' => [['type' => 'text', 'text' => 'extrait du document']]],
                ['content' => 'sans rôle'],
                ['role' => 'user', 'content' => null],
            ],
        ]);

        $messages = $captured[0]['messages'];
        self::assertSame('user', $messages[1]['role']);
        self::assertSame('extrait du document', $messages[1]['content']);
        self::assertSame('user', $messages[2]['role']);
        self::assertSame('sans rôle', $messages[2]['content']);
        self::assertSame('user', $messages[3]['role']);
        self::assertSame('', $messages[3]['content']);
    }

    public function testCompleteRequiresMessages(): void
    {
        $service = new ChatOfficeCompletionsService(
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            new MistralApiClient(new MockHttpClient([]), 'key', 'mistral-large-latest'),
            $this->keyValues(null),
            ChatOfficeCompletionsService::BACKEND_LOCAL,
        );

        $this->expectException(\InvalidArgumentException::class);
        $service->complete(['model' => 'x']);
    }
}
