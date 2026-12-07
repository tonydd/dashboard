<?php

namespace App\Tests\Service\Chat;

use App\Exception\ChatMiddlewareException;
use App\Service\Chat\ChatMiddlewareClient;
use App\Service\Chat\ChatOfficeCompletionsService;
use App\Service\Chat\MistralApiClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ChatOfficeCompletionsServiceTest extends TestCase
{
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

        // Une seule requête vers le middleware, sans « level » : les profils
        // sont validés par une liste blanche côté middleware, les paramètres
        // de la requête doivent passer tels quels.
        self::assertCount(1, $captured);
        [$method, $url, $payload] = $captured[0];
        self::assertSame('POST', $method);
        self::assertSame('http://127.0.0.1:8090/v1/chat/completions', $url);
        self::assertArrayNotHasKey('level', $payload);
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
    }

    public function testCompleteLocalBusyReturnsReadableMessage(): void
    {
        $httpClient = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 409]));

        $service = new ChatOfficeCompletionsService(
            new ChatMiddlewareClient($httpClient, 'http://127.0.0.1:8090', 'token'),
            new MistralApiClient(new MockHttpClient([]), 'key', 'mistral-large-latest'),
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
            ChatOfficeCompletionsService::BACKEND_LOCAL,
        );

        $response = $service->complete(['messages' => [['role' => 'user', 'content' => 'Bonjour']]]);

        self::assertStringContainsString('indisponible', $response['choices'][0]['message']['content']);
        self::assertStringContainsString('OFFICE_AI_BACKEND=pro', $response['choices'][0]['message']['content']);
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
            ChatOfficeCompletionsService::BACKEND_LOCAL,
        );

        $service->complete([
            'messages' => [
                ['role' => 'tool', 'content' => [['type' => 'text', 'text' => 'extrait du document']]],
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
            ChatOfficeCompletionsService::BACKEND_LOCAL,
        );

        $this->expectException(\InvalidArgumentException::class);
        $service->complete(['model' => 'x']);
    }
}
