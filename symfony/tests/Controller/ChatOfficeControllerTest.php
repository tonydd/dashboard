<?php

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ChatOfficeControllerTest extends WebTestCase
{
    private const TOKEN = 'test-office-ai-token';

    /** Port fermé : le backend local échoue proprement, sans dépendre d'un middleware lancé. */
    private const MIDDLEWARE_URL = 'http://127.0.0.1:1';

    protected function setUp(): void
    {
        parent::setUp();
        $_ENV['OFFICE_AI_TOKEN'] = self::TOKEN;
        putenv('OFFICE_AI_TOKEN='.self::TOKEN);
        $_ENV['RESEARCH_MIDDLEWARE_URL'] = self::MIDDLEWARE_URL;
        putenv('RESEARCH_MIDDLEWARE_URL='.self::MIDDLEWARE_URL);
    }

    protected function tearDown(): void
    {
        unset($_ENV['OFFICE_AI_TOKEN'], $_ENV['RESEARCH_MIDDLEWARE_URL']);
        putenv('OFFICE_AI_TOKEN');
        putenv('RESEARCH_MIDDLEWARE_URL');
        parent::tearDown();
    }

    public function testCompletionsRequireBearerToken(): void
    {
        $client = static::createClient();

        $body = json_encode(['messages' => [['role' => 'user', 'content' => 'Bonjour']]]);
        $client->request('POST', '/api/chat/office/chat/completions', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
        self::assertResponseStatusCodeSame(401);

        $client->request('POST', '/api/chat/office/completions', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer wrong-token'], content: $body);
        self::assertResponseStatusCodeSame(401);
    }

    public function testCompletionsReturnsOpenAiShapeWhenBackendUnavailable(): void
    {
        $client = static::createClient();

        $client->request(
            'POST',
            '/api/chat/office/chat/completions',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN],
            content: json_encode([
                'model' => 'minichat-office',
                'messages' => [['role' => 'user', 'content' => 'Complète ce paragraphe.']],
            ]),
        );

        self::assertResponseIsSuccessful();
        $body = json_decode($client->getResponse()->getContent(), true);
        self::assertSame('chat.completion', $body['object']);
        self::assertSame('minichat-office', $body['model']);
        self::assertSame('assistant', $body['choices'][0]['message']['role']);
        // Le backend local (port fermé) est indisponible : la réponse porte un
        // message lisible au lieu d'une erreur HTTP qui casserait la sidebar.
        self::assertStringContainsString('indisponible', $body['choices'][0]['message']['content']);
        self::assertArrayHasKey('usage', $body);
    }

    public function testCompletionsRejectsInvalidBody(): void
    {
        $client = static::createClient();

        $client->request(
            'POST',
            '/api/chat/office/completions',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN],
            content: json_encode(['model' => 'x']),
        );
        self::assertResponseStatusCodeSame(400);

        $client->request(
            'POST',
            '/api/chat/office/completions',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN],
            content: 'not json',
        );
        self::assertResponseStatusCodeSame(400);
    }

    public function testCompletionsUnconfiguredReturns503(): void
    {
        $_ENV['OFFICE_AI_TOKEN'] = '';
        putenv('OFFICE_AI_TOKEN=');

        $client = static::createClient();
        $client->request(
            'POST',
            '/api/chat/office/chat/completions',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN],
            content: json_encode(['messages' => [['role' => 'user', 'content' => 'Bonjour']]]),
        );

        self::assertResponseStatusCodeSame(503);
    }
}
