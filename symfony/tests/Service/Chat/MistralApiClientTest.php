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
}
