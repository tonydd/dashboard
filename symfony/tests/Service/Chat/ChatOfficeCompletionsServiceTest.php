<?php

namespace App\Tests\Service\Chat;

use App\Service\Chat\ChatOfficeCompletionsService;
use App\Service\Chat\MistralApiClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ChatOfficeCompletionsServiceTest extends TestCase
{
    public function testCompleteUsesMistralOnly(): void
    {
        $captured = [];
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured[] = [$method, $url, json_decode($options['body'], true)];
            return new MockResponse(json_encode([
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'Réponse Mistral.']]],
                'usage' => ['prompt_tokens' => 21, 'completion_tokens' => 8],
            ]));
        });

        $service = new ChatOfficeCompletionsService(
            new MistralApiClient($httpClient, 'key', 'mistral-large-latest'),
        );

        $response = $service->complete([
            'model' => 'minichat-office',
            'messages' => [
                ['role' => 'user', 'content' => 'Résume ce document.'],
            ],
            'max_tokens' => 900,
        ]);

        self::assertSame('Réponse Mistral.', $response['choices'][0]['message']['content']);
        self::assertSame('minichat-office', $response['model']);
        self::assertSame(21, $response['usage']['prompt_tokens']);
        self::assertCount(1, $captured);
        [$method, $url, $payload] = $captured[0];
        self::assertSame('POST', $method);
        self::assertSame('https://api.mistral.ai/v1/chat/completions', $url);
        self::assertSame(8900, $payload['max_tokens']);
        self::assertSame('medium', $payload['reasoning_effort']);
        self::assertStringContainsString('Minichat', $payload['messages'][0]['content']);
    }

    public function testCompletePreservesToolCalls(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(json_encode([
            'choices' => [[
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call-1',
                        'type' => 'function',
                        'function' => ['name' => 'search', 'arguments' => '{}'],
                    ]],
                ],
            ]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
        ])));

        $service = new ChatOfficeCompletionsService(
            new MistralApiClient($httpClient, 'key', 'mistral-large-latest'),
        );
        $response = $service->complete([
            'messages' => [[
                'role' => 'tool',
                'tool_call_id' => 'call-1',
                'content' => 'résultat',
            ]],
        ]);

        self::assertSame('tool_calls', $response['choices'][0]['finish_reason']);
        self::assertSame('call-1', $response['choices'][0]['message']['tool_calls'][0]['id']);
    }
}
