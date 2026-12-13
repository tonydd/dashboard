<?php

namespace App\Tests\Service\Chat;

use App\Exception\ChatGenerationStopped;
use App\Exception\ChatMiddlewareException;
use App\Service\Chat\ChatGenerationCancellation;
use App\Service\Chat\ChatMiddlewareClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ChatMiddlewareClientTest extends TestCase
{
    public function testExtractSendsUrlsAndMaxCharsAndReturnsExtracts(): void
    {
        $client = new ChatMiddlewareClient(
            new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
                self::assertSame('POST', $method);
                self::assertSame('http://127.0.0.1:8090/extract', $url);
                $headers = json_encode($options['headers'] ?? []);
                self::assertStringContainsString('Bearer secret-token', $headers);
                $body = json_decode((string) $options['body'], true);
                self::assertSame(['https://a.example', 'https://b.example'], $body['urls']);
                self::assertSame(2000, $body['max_chars']);
                self::assertEquals(60, $options['timeout']);

                return new MockResponse(json_encode(['extracts' => [
                    ['url' => 'https://a.example', 'ok' => true, 'text' => 'Texte principal.'],
                    ['url' => 'https://b.example', 'ok' => false],
                ]]));
            }),
            'http://127.0.0.1:8090',
            'secret-token',
        );

        $extracts = $client->extract(['https://a.example', 'https://b.example']);
        self::assertSame('https://a.example', $extracts[0]['url']);
        self::assertTrue($extracts[0]['ok']);
        self::assertSame('Texte principal.', $extracts[0]['text']);
        self::assertFalse($extracts[1]['ok']);
    }

    public function testExtractHttpErrorRaisesException(): void
    {
        $client = new ChatMiddlewareClient(
            new MockHttpClient(static fn (): MockResponse => new MockResponse('{"detail":"boom"}', ['http_code' => 500])),
            'http://127.0.0.1:8090',
            'token',
        );
        try {
            $client->extract(['https://a.example']);
            self::fail('Une erreur HTTP doit lever ChatMiddlewareException.');
        } catch (ChatMiddlewareException $e) {
            self::assertStringContainsString('HTTP 500', $e->getMessage());
        }
    }

    public function testChatReturnsContentAndSendsBearerAndPayload(): void
    {
        $client = new ChatMiddlewareClient(
            new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
                self::assertSame('POST', $method);
                self::assertSame('http://127.0.0.1:8090/v1/chat/completions', $url);
                $headers = json_encode($options['headers'] ?? []);
                self::assertStringContainsString('Bearer secret-token', $headers);
                $body = json_decode((string) $options['body'], true);
                self::assertFalse($body['stream']);
                self::assertSame(2000, $body['max_tokens']);
                self::assertSame(0.3, $body['temperature']);
                self::assertSame('user', $body['messages'][1]['role']);
                self::assertEquals(600, $options['timeout']);

                return new MockResponse(json_encode([
                    'choices' => [['message' => ['role' => 'assistant', 'content' => 'Bonjour !']]],
                ]));
            }),
            'http://127.0.0.1:8090',
            'secret-token',
        );

        $reply = $client->chat([
            ['role' => 'system', 'content' => 'system'],
            ['role' => 'user', 'content' => 'Salut'],
        ]);
        self::assertSame('Bonjour !', $reply);
    }

    public function testChat409RaisesBusyException(): void
    {
        $client = new ChatMiddlewareClient(
            new MockHttpClient(static fn (): MockResponse => new MockResponse('{"error":"locked"}', ['http_code' => 409])),
            'http://127.0.0.1:8090',
            'token',
        );
        try {
            $client->chat([['role' => 'user', 'content' => 'Salut']]);
            self::fail('Exception attendue.');
        } catch (ChatMiddlewareException $e) {
            self::assertSame(ChatMiddlewareException::REASON_BUSY, $e->reason);
        }
    }

    public function testChat503RaisesUnavailableException(): void
    {
        $client = new ChatMiddlewareClient(
            new MockHttpClient(static fn (): MockResponse => new MockResponse('unavailable', ['http_code' => 503])),
            'http://127.0.0.1:8090',
            'token',
        );
        try {
            $client->chat([['role' => 'user', 'content' => 'Salut']]);
            self::fail('Exception attendue.');
        } catch (ChatMiddlewareException $e) {
            self::assertSame(ChatMiddlewareException::REASON_UNAVAILABLE, $e->reason);
        }
    }

    public function testChatEmptyReplyRaisesErrorException(): void
    {
        $client = new ChatMiddlewareClient(
            new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
                'choices' => [['message' => ['role' => 'assistant', 'content' => '']]],
            ]))),
            'http://127.0.0.1:8090',
            'token',
        );
        $this->expectException(ChatMiddlewareException::class);
        $client->chat([['role' => 'user', 'content' => 'Salut']]);
    }

    public function testChatSendsLevelOnlyWhenProvided(): void
    {
        $bodies = [];
        $client = new ChatMiddlewareClient(
            new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies): MockResponse {
                $bodies[] = json_decode((string) $options['body'], true);

                return new MockResponse(json_encode([
                    'choices' => [['message' => ['role' => 'assistant', 'content' => 'ok']]],
                ]));
            }),
            'http://127.0.0.1:8090',
            'token',
        );

        $client->chat([['role' => 'user', 'content' => 'a']], level: 'deep');
        $client->chat([['role' => 'user', 'content' => 'b']]);

        self::assertSame('deep', $bodies[0]['level']);
        self::assertArrayNotHasKey('level', $bodies[1], 'Sans niveau explicite, le body est transmis tel quel.');
    }

    public function testSearchReturnsResultsAndSendsEnginesParam(): void
    {
        $client = new ChatMiddlewareClient(
            new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
                self::assertSame('GET', $method);
                self::assertStringStartsWith('http://127.0.0.1:8090/search', $url);
                self::assertStringContainsString('Bearer secret', json_encode($options['headers'] ?? []));
                parse_str((string) parse_url($url, PHP_URL_QUERY), $qs);
                self::assertSame('isolants combles', $qs['q']);
                self::assertSame('json', $qs['format']);
                self::assertSame('wikipedia,reddit', $qs['engines']);

                return new MockResponse(json_encode(['results' => [
                    ['title' => 'A', 'url' => 'https://a.example', 'content' => '…'],
                    ['title' => 'B', 'url' => 'https://b.example', 'content' => '…'],
                ]]));
            }),
            'http://127.0.0.1:8090',
            'secret',
        );

        $results = $client->search('isolants combles', 10, 'wikipedia,reddit');
        self::assertCount(2, $results);
        self::assertSame('https://a.example', $results[0]['url']);
    }

    public function testSearchSendsLanguageParamWhenProvided(): void
    {
        $seen = [];
        $client = new ChatMiddlewareClient(
            new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $qs);
                $seen[] = $qs;

                return new MockResponse(json_encode(['results' => []]));
            }),
            'http://127.0.0.1:8090',
            'token',
        );

        $client->search('PER tranche 11 %', 5, null, 'fr-FR');
        $client->search('retirement account', 5, null, 'en-US');
        $client->search('sans langue', 5);

        self::assertSame('fr-FR', $seen[0]['language'] ?? null);
        self::assertSame('en-US', $seen[1]['language'] ?? null);
        self::assertArrayNotHasKey('language', $seen[2], 'Sans langue explicite, le param est omis.');
    }

    public function testSearchSendsCategoriesParamWhenProvided(): void
    {
        $seen = [];
        $client = new ChatMiddlewareClient(
            new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $qs);
                $seen[] = $qs;

                return new MockResponse(json_encode(['results' => []]));
            }),
            'http://127.0.0.1:8090',
            'token',
        );

        $client->search('perceuse', 5, null, 'fr-FR', 'shopping');
        $client->search('perceuse', 5);

        self::assertSame('shopping', $seen[0]['categories'] ?? null);
        self::assertArrayNotHasKey('categories', $seen[1], 'Sans catégorie explicite, le param est omis.');
    }

    public function testShoppingSendsQuerySitesMaxAndReturnsPayload(): void
    {
        $client = new ChatMiddlewareClient(
            new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
                self::assertSame('GET', $method);
                self::assertStringStartsWith('http://127.0.0.1:8090/shopping', $url);
                self::assertStringContainsString('Bearer secret', json_encode($options['headers'] ?? []));
                parse_str((string) parse_url($url, PHP_URL_QUERY), $qs);
                self::assertSame('perceuse visseuse', $qs['q']);
                self::assertSame('amazon.fr,cdiscount.com', $qs['sites']);
                self::assertSame('6', $qs['max']);
                self::assertEquals(130, $options['timeout']);

                return new MockResponse(json_encode([
                    'query' => 'perceuse visseuse',
                    'results' => [
                        ['site' => 'amazon.fr', 'title' => 'Perceuse', 'price' => 46.79, 'priceText' => '46,79 €', 'url' => 'https://www.amazon.fr/dp/B1'],
                    ],
                    'sites' => [
                        ['site' => 'amazon.fr', 'ok' => true, 'count' => 1],
                        ['site' => 'cdiscount.com', 'ok' => false, 'count' => 0, 'error' => 'bloqué'],
                    ],
                    'cached' => false,
                    'tookMs' => 1234,
                ]));
            }),
            'http://127.0.0.1:8090',
            'secret',
        );

        $payload = $client->shopping('perceuse visseuse', ['amazon.fr', 'cdiscount.com'], 6);
        self::assertSame('https://www.amazon.fr/dp/B1', $payload['results'][0]['url']);
        self::assertTrue($payload['sites'][0]['ok']);
        self::assertFalse($payload['sites'][1]['ok']);
    }

    public function testShoppingHttpErrorRaisesException(): void
    {
        $client = new ChatMiddlewareClient(
            new MockHttpClient(static fn (): MockResponse => new MockResponse('{"detail":"boom"}', ['http_code' => 500])),
            'http://127.0.0.1:8090',
            'token',
        );
        try {
            $client->shopping('perceuse', ['amazon.fr']);
            self::fail('Une erreur HTTP doit lever ChatMiddlewareException.');
        } catch (ChatMiddlewareException $e) {
            self::assertStringContainsString('HTTP 500', $e->getMessage());
        }
    }

    public function testSearchWithoutEnginesOmitsParamAndHttpErrorRaises(): void
    {
        $seen = [];
        $client = new ChatMiddlewareClient(
            new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $qs);
                $seen[] = $qs;

                return new MockResponse('{"error":"boom"}', ['http_code' => 500]);
            }),
            'http://127.0.0.1:8090',
            'token',
        );

        try {
            $client->search('test');
            self::fail('Exception attendue.');
        } catch (ChatMiddlewareException $e) {
            self::assertSame(ChatMiddlewareException::REASON_ERROR, $e->reason);
        }
        self::assertArrayNotHasKey('engines', $seen[0]);
    }

    public function testChatStreamParsesSseChunksIntoTokenEvents(): void
    {
        $client = new ChatMiddlewareClient(
            new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
                self::assertSame('POST', $method);
                self::assertSame('http://127.0.0.1:8090/v1/chat/completions', $url);
                $body = json_decode((string) $options['body'], true);
                self::assertTrue($body['stream'], 'Le flux doit demander stream:true.');
                self::assertSame('deep', $body['level']);

                // Réponse SSE découpée en plusieurs chunks (comme llama.cpp).
                return new MockResponse([
                    "data: {\"choices\":[{\"delta\":{\"content\":\"Bon\"}}]}\n\n",
                    "data: {\"choices\":[{\"delta\":{\"content\":\"jour\"}}]}\n\ndata: {\"choices\":[{\"delta\":{},\"finish_reason\":\"stop\"}]}\n\n",
                    "data: [DONE]\n\n",
                ], ['response_headers' => ['Content-Type' => 'text/event-stream']]);
            }),
            'http://127.0.0.1:8090',
            'token',
        );

        $events = iterator_to_array($client->chatStream([['role' => 'user', 'content' => 'Salut']], 2000, 0.3, 'deep'), false);
        self::assertSame([
            ['type' => 'token', 'content' => 'Bon'],
            ['type' => 'token', 'content' => 'jour'],
            ['type' => 'finish', 'finish_reason' => 'stop'],
            ['type' => 'finish', 'finish_reason' => 'stop'], // [DONE]
        ], $events);
    }

    public function testChatStream409RaisesBusyException(): void
    {
        $client = new ChatMiddlewareClient(
            new MockHttpClient(static fn (): MockResponse => new MockResponse('{"detail":"locked"}', ['http_code' => 409])),
            'http://127.0.0.1:8090',
            'token',
        );
        try {
            iterator_to_array($client->chatStream([['role' => 'user', 'content' => 'Salut']]));
            self::fail('Exception attendue.');
        } catch (ChatMiddlewareException $e) {
            self::assertSame(ChatMiddlewareException::REASON_BUSY, $e->reason);
        }
    }

    public function testChatStreamIgnoresMalformedFrames(): void
    {
        $client = new ChatMiddlewareClient(
            new MockHttpClient(static fn (): MockResponse => new MockResponse([
                "data: pas du json\n\n",
                "event: message\ndata: {\"choices\":[]}\n\n",
                "data: {\"choices\":[{\"delta\":{\"content\":\"ok\"}}]}\n\n",
            ])),
            'http://127.0.0.1:8090',
            'token',
        );
        $events = iterator_to_array($client->chatStream([['role' => 'user', 'content' => 'Salut']]), false);
        self::assertSame([['type' => 'token', 'content' => 'ok']], $events);
    }

    public function testChatStreamExposesAndLogsCachedPromptTokens(): void
    {
        // Dernière frame du flux : usage + timings de llama.cpp, dont le nombre de
        // jetons de prompt réemployés depuis le cache KV.
        $usageFrame = 'data: '.json_encode([
            'choices' => [],
            'usage' => ['prompt_tokens' => 400, 'completion_tokens' => 12, 'prompt_tokens_details' => ['cached_tokens' => 336]],
            'timings' => ['prompt_n' => 400, 'prompt_ms' => 900.0, 'predicted_n' => 12, 'predicted_per_second' => 7.5],
        ])."\n\n";

        $logger = new class extends AbstractLogger {
            /** @var array<int, array{level: mixed, message: string, context: array<string, mixed>}> */
            public array $records = [];

            public function log($level, $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        $client = new ChatMiddlewareClient(
            new MockHttpClient(static fn (): MockResponse => new MockResponse([
                "data: {\"choices\":[{\"delta\":{\"content\":\"ok\"}}]}\n\n",
                $usageFrame,
            ])),
            'http://127.0.0.1:8090',
            'token',
            $logger,
        );

        $events = iterator_to_array($client->chatStream([['role' => 'user', 'content' => 'Salut']]), false);
        $usage = $events[count($events) - 1];
        self::assertSame('usage', $usage['type']);
        self::assertSame(400, $usage['prompt_tokens']);
        self::assertSame(336, $usage['cached_tokens'], 'Jetons de prompt réemployés exposés au client.');

        self::assertCount(1, $logger->records, 'Une ligne de journal par génération locale.');
        self::assertSame('info', $logger->records[0]['level']);
        self::assertSame(['cached' => 336, 'prompt' => 400], $logger->records[0]['context']);
    }

    public function testChatAbortsWhenCancellationSignalsOnFirstChunk(): void
    {
        $calls = 0;
        $cancellation = new ChatGenerationCancellation();
        $cancellation->arm(static function () use (&$calls): bool {
            ++$calls;

            return true;
        });

        // Corps découpé en plusieurs morceaux : la lecture par morceaux doit
        // consulter shouldAbort() avant même d'avoir complété la réponse.
        $chunks = static function (): array {
            $chunks = [];
            for ($i = 0; $i < 5; ++$i) {
                $chunks[] = '{"choices":[{"message":{"content":"part'.($i + 1).'"}}]}';
            }

            return $chunks;
        };
        $client = new ChatMiddlewareClient(
            new MockHttpClient(static fn (): MockResponse => new MockResponse($chunks())),
            'http://127.0.0.1:8090',
            'token',
            cancellation: $cancellation,
        );

        try {
            $client->chat([['role' => 'user', 'content' => 'Salut']]);
            self::fail('ChatGenerationStopped attendue dès le premier morceau.');
        } catch (ChatGenerationStopped) {
            self::assertSame(1, $calls, 'La sonde est interrogée au premier morceau.');
        }
    }

    public function testChatStreamAbortsWhenCancellationSignalsWhileIterating(): void
    {
        $calls = 0;
        $cancellation = new ChatGenerationCancellation();
        $cancellation->arm(static function () use (&$calls): bool {
            ++$calls;

            return true;
        });

        $chunks = static function (): \Generator {
            for ($i = 0; $i < 5; ++$i) {
                yield "data: {\"choices\":[{\"delta\":{\"content\":\"mot".($i + 1)."\"}}]}\n\n";
            }
            yield "data: [DONE]\n\n";
        };
        $client = new ChatMiddlewareClient(
            new MockHttpClient(static fn (): MockResponse => new MockResponse($chunks(), ['response_headers' => ['Content-Type' => 'text/event-stream']])),
            'http://127.0.0.1:8090',
            'token',
            cancellation: $cancellation,
        );

        try {
            iterator_to_array($client->chatStream([['role' => 'user', 'content' => 'Salut']]));
            self::fail("ChatGenerationStopped attendue pendant l'itération du flux.");
        } catch (ChatGenerationStopped) {
            self::assertSame(1, $calls, "Aucun morceau lu après la demande d'arrêt.");
        }
    }

    public function testChatWithoutCancellationBehavesNormally(): void
    {
        // Sans instance de signal d'annulation (défaut historique), le
        // comportement de chat() reste inchangé.
        $client = new ChatMiddlewareClient(
            new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'Bonjour !']]],
            ]))),
            'http://127.0.0.1:8090',
            'token',
        );

        self::assertSame('Bonjour !', $client->chat([['role' => 'user', 'content' => 'Salut']]));
    }
}
