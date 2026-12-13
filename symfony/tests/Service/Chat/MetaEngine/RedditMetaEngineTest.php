<?php

namespace App\Tests\Service\Chat\MetaEngine;

use App\Enum\ChatMessageLevel;
use App\Service\Chat\ChatMiddlewareClient;
use App\Service\Chat\MetaEngine\RedditMetaEngine;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class RedditMetaEngineTest extends TestCase
{
    /** @var array<int, array{url: string, options: array<string, mixed>}> */
    private array $requests = [];

    /**
     * @param array<int, MockResponse> $responses
     */
    private function engine(array $responses): RedditMetaEngine
    {
        $requests = &$this->requests;
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, &$responses): MockResponse {
            $requests[] = ['url' => $url, 'options' => $options];

            return array_shift($responses);
        });

        return new RedditMetaEngine(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'));
    }

    private function harvest(RedditMetaEngine $engine, string $query = 'home assistant docker'): array
    {
        return $engine->harvest([$query], ChatMessageLevel::Standard, ['wikipedia.org', 'reddit.com']);
    }

    public function testDeuxFilsMaximumAvecContexteEtTexteDuPost(): void
    {
        $payload = ['results' => [
            [
                'title' => 'HA in Docker is actually amazing',
                'url' => 'https://www.reddit.com/r/homeassistant/comments/abc/ha_in_docker/',
                'subreddit' => 'homeassistant',
                'score' => 42,
                'comments' => 17,
                'content' => 'Retour d’expérience détaillé sur Home Assistant en Docker.',
            ],
            [
                'title' => 'Deuxième fil',
                'url' => 'https://www.reddit.com/r/selfhosted/comments/def/deuxieme/',
                'subreddit' => 'selfhosted',
                'score' => 5,
                'comments' => 2,
                'content' => '',
            ],
            [
                'title' => 'Troisième fil — écarté',
                'url' => 'https://www.reddit.com/r/selfhosted/comments/ghi/troisieme/',
                'subreddit' => 'selfhosted',
                'score' => 1,
                'comments' => 0,
                'content' => 'jamais retenu',
            ],
        ]];

        $sources = $this->harvest($this->engine([new MockResponse(json_encode($payload))]));

        self::assertCount(2, $sources, 'Deux sources Reddit au maximum, la troisième est écartée.');
        self::assertSame('HA in Docker is actually amazing', $sources[0]['title']);
        self::assertStringContainsString('r/homeassistant', $sources[0]['content']);
        self::assertStringContainsString('score 42', $sources[0]['content']);
        self::assertStringContainsString('17 commentaires', $sources[0]['content']);
        self::assertStringContainsString('Retour d’expérience', $sources[0]['content']);
        // Sans selftext, le contexte du fil reste seul (jamais une source vide).
        self::assertSame('Discussion Reddit (r/selfhosted, score 5, 2 commentaires).', $sources[1]['content']);

        $query = [];
        parse_str((string) parse_url($this->requests[0]['url'], PHP_URL_QUERY), $query);
        self::assertStringEndsWith('/reddit', (string) parse_url($this->requests[0]['url'], PHP_URL_PATH));
        self::assertSame('home assistant docker', $query['q']);
    }

    public function testUnFilSansTitreEstIgnore(): void
    {
        $payload = ['results' => [
            ['url' => 'https://www.reddit.com/r/x/comments/1/sans_titre/', 'content' => 'texte'],
            ['title' => 'Avec titre', 'url' => 'https://www.reddit.com/r/x/comments/2/avec/', 'content' => 'texte'],
        ]];

        $sources = $this->harvest($this->engine([new MockResponse(json_encode($payload))]));

        self::assertCount(1, $sources);
        self::assertSame('Avec titre', $sources[0]['title']);
    }

    public function testMiddlewareNonConfigureRenvoieAucuneSource(): void
    {
        $payload = ['detail' => 'Reddit OAuth non configuré : renseigner REDDIT_CLIENT_ID et REDDIT_CLIENT_SECRET.'];

        $sources = $this->harvest($this->engine([new MockResponse(json_encode($payload), ['http_code' => 503])]));

        self::assertSame([], $sources, 'Non configuré : le moteur est ignoré, la recherche web continue.');
    }

    public function testUnChampResultsAbsentNeCasseRien(): void
    {
        $sources = $this->harvest($this->engine([new MockResponse(json_encode(['query' => 'x']))]));

        self::assertSame([], $sources);
    }
}
