<?php

namespace App\Tests\Service\Chat;

use App\Exception\MistralApiException;
use App\Service\Chat\MistralApiClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class MistralApiClientTest extends TestCase
{
    public function testChatParsesContentAndUsageAndSendsBearerAndModel(): void
    {
        $client = new MistralApiClient(
            new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
                self::assertSame('POST', $method);
                self::assertSame('https://api.mistral.ai/v1/chat/completions', $url);
                $headers = json_encode($options['headers'] ?? []);
                self::assertStringContainsString('Bearer sk-test', $headers);
                $body = json_decode((string) $options['body'], true);
                // La clé ne doit jamais fuiter dans le corps de la requête.
                self::assertStringNotContainsString('sk-test', (string) $options['body']);
                self::assertSame('mistral-large-latest', $body['model']);
                self::assertFalse($body['stream']);
                self::assertSame('user', $body['messages'][0]['role']);
                self::assertEquals(120, $options['timeout']);

                return new MockResponse(json_encode([
                    'choices' => [['message' => ['role' => 'assistant', 'content' => 'Réponse pro.']]],
                    'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 45],
                ]));
            }),
            'sk-test',
            'mistral-large-latest',
        );

        $result = $client->chat([['role' => 'user', 'content' => 'Question pointue']]);
        self::assertSame('Réponse pro.', $result['content']);
        self::assertSame(['prompt_tokens' => 120, 'completion_tokens' => 45], $result['usage']);
    }

    public function testChatHandlesContentPartsArrayAndSkipsThinking(): void
    {
        $client = new MistralApiClient(
            new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
                'choices' => [['message' => ['role' => 'assistant', 'content' => [
                    ['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'raisonnement interne']]],
                    ['type' => 'text', 'text' => 'La capitale de l’Australie est Canberra.'],
                ]]]],
                'usage' => ['prompt_tokens' => 31, 'completion_tokens' => 138],
            ]))),
            'sk-test',
            'mistral-large-latest',
        );

        $result = $client->chat([['role' => 'user', 'content' => 'Capitale de l’Australie ?']]);
        self::assertSame('La capitale de l’Australie est Canberra.', $result['content']);
        self::assertSame(31, $result['usage']['prompt_tokens']);
    }

    public function testChatSendsReasoningEffortOnlyWhenProvided(): void
    {
        $bodies = [];
        $timeouts = [];
        $client = new MistralApiClient(
            new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies, &$timeouts): MockResponse {
                $bodies[] = json_decode((string) $options['body'], true);
                $timeouts[] = $options['timeout'];

                return new MockResponse(json_encode([
                    'choices' => [['message' => ['role' => 'assistant', 'content' => 'OK.']]],
                    'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1],
                ]));
            }),
            'sk-test',
            'mistral-large-latest',
        );

        $messages = [['role' => 'user', 'content' => 'Question']];

        $client->chat($messages);
        self::assertArrayNotHasKey('reasoning_effort', $bodies[0]);
        self::assertEquals(120, $timeouts[0]);

        $client->chat($messages, 9500, 0.2, 'medium', 600);
        self::assertSame('medium', $bodies[1]['reasoning_effort']);
        self::assertSame(9500, $bodies[1]['max_tokens']);
        self::assertEquals(600, $timeouts[1]);
    }

    public function testChatReturnsToolCallsWithoutTextContent(): void
    {
        $client = new MistralApiClient(
            new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
                'choices' => [[
                    'finish_reason' => 'tool_calls',
                    'message' => [
                        'role' => 'assistant',
                        'content' => [['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'raisonnement']]]],
                        'tool_calls' => [[
                            'id' => 'call1',
                            'type' => 'function',
                            'function' => ['name' => 'writeMacro', 'arguments' => '{"code": "..."}'],
                        ]],
                    ],
                ]],
                'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 20],
            ]))),
            'sk-test',
            'mistral-large-latest',
        );

        $result = $client->chat([['role' => 'user', 'content' => 'Modifie le document']]);

        // Un appel d'outils natif n'est pas une réponse vide : le thinking
        // seul dans content est légitime tant que tool_calls est présent.
        self::assertNull($result['content']);
        self::assertSame('writeMacro', $result['tool_calls'][0]['function']['name']);
        self::assertSame('tool_calls', $result['finish_reason']);
        self::assertSame(50, $result['usage']['prompt_tokens']);
    }

    public function testEmptyApiKeyIsRefusedBeforeAnyCall(): void
    {
        $calls = 0;
        $client = new MistralApiClient(
            new MockHttpClient(static function () use (&$calls): MockResponse {
                ++$calls;

                return new MockResponse('{}');
            }),
            '',
            'mistral-large-latest',
        );
        try {
            $client->chat([['role' => 'user', 'content' => 'Salut']]);
            self::fail('Exception attendue.');
        } catch (MistralApiException $e) {
            self::assertSame(MistralApiException::REASON_MISSING_KEY, $e->reason);
            self::assertStringNotContainsString('MISTRAL_API_KEY=', $e->getMessage());
        }
        self::assertSame(0, $calls, 'Aucun appel réseau ne doit avoir lieu sans clé.');
    }

    public function test429RaisesRateLimitException(): void
    {
        $client = new MistralApiClient(
            new MockHttpClient(static fn (): MockResponse => new MockResponse('{"error":"rate_limited"}', ['http_code' => 429])),
            'sk-test',
            'mistral-large-latest',
        );
        try {
            $client->chat([['role' => 'user', 'content' => 'Salut']]);
            self::fail('Exception attendue.');
        } catch (MistralApiException $e) {
            self::assertSame(MistralApiException::REASON_RATE_LIMIT, $e->reason);
            self::assertStringContainsString('rate-limit', $e->getMessage());
        }
    }

    public function testEmptyModelReplyRaisesError(): void
    {
        $client = new MistralApiClient(
            new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
                'choices' => [['message' => ['content' => '']]],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 0],
            ]))),
            'sk-test',
            'mistral-large-latest',
        );
        try {
            $client->chat([['role' => 'user', 'content' => 'Salut']]);
            self::fail('Exception attendue.');
        } catch (MistralApiException $e) {
            self::assertSame(MistralApiException::REASON_ERROR, $e->reason);
        }
    }

    public function testChatStreamParsesSseTokensAndUsage(): void
    {
        $client = new MistralApiClient(
            new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
                self::assertSame('POST', $method);
                self::assertSame('https://api.mistral.ai/v1/chat/completions', $url);
                $body = json_decode((string) $options['body'], true);
                self::assertTrue($body['stream']);
                self::assertSame(['include_usage' => true], $body['stream_options']);
                // La clé ne doit jamais fuiter dans le corps de la requête.
                self::assertStringNotContainsString('sk-test', (string) $options['body']);
                self::assertStringContainsString('Bearer sk-test', json_encode($options['headers']));

                return new MockResponse([
                    "data: {\"choices\":[{\"delta\":{\"content\":\"Bon\"}}]}\n\n",
                    "data: {\"choices\":[{\"delta\":{\"content\":\"jour \"}}]}\n\n",
                    "data: {\"choices\":[{\"delta\":{\"content\":\"!\"}}],\"usage\":null}\n\n",
                    "data: {\"choices\":[],\"usage\":{\"prompt_tokens\":11,\"completion_tokens\":3}}\n\n",
                    "data: [DONE]\n\n",
                ], ['response_headers' => ['Content-Type' => 'text/event-stream']]);
            }),
            'sk-test',
            'mistral-large-latest',
        );

        $events = iterator_to_array($client->chatStream([['role' => 'user', 'content' => 'Salut']]), false);
        self::assertSame([
            ['type' => 'token', 'content' => 'Bon'],
            ['type' => 'token', 'content' => 'jour '],
            ['type' => 'token', 'content' => '!'],
            ['type' => 'usage', 'prompt_tokens' => 11, 'completion_tokens' => 3],
            ['type' => 'finish', 'finish_reason' => 'stop'],
        ], $events);
    }

    public function testChatStreamWithoutKeyRaisesMissingKeyBeforeAnyCall(): void
    {
        $calls = 0;
        $client = new MistralApiClient(
            new MockHttpClient(static function () use (&$calls): MockResponse {
                ++$calls;

                return new MockResponse('{}');
            }),
            '',
            'mistral-large-latest',
        );
        try {
            iterator_to_array($client->chatStream([['role' => 'user', 'content' => 'Salut']]));
            self::fail('Exception attendue.');
        } catch (MistralApiException $e) {
            self::assertSame(MistralApiException::REASON_MISSING_KEY, $e->reason);
        }
        self::assertSame(0, $calls, 'Aucun appel réseau ne doit avoir lieu sans clé.');
    }

    public function testChatStream429RaisesRateLimit(): void
    {
        $client = new MistralApiClient(
            new MockHttpClient(static fn (): MockResponse => new MockResponse('{"error":"rate limited"}', ['http_code' => 429])),
            'sk-test',
            'mistral-large-latest',
        );
        try {
            iterator_to_array($client->chatStream([['role' => 'user', 'content' => 'Salut']]));
            self::fail('Exception attendue.');
        } catch (MistralApiException $e) {
            self::assertSame(MistralApiException::REASON_RATE_LIMIT, $e->reason);
        }
    }
}
