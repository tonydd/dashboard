<?php

namespace App\Tests\Service\Chat;

use App\Exception\ChatMiddlewareException;
use App\Service\Chat\ChatMiddlewareClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ChatMiddlewareClientTest extends TestCase
{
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
                self::assertEquals(300, $options['timeout']);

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
}
