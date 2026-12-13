<?php

namespace App\Tests\Service\Chat\MetaEngine;

use App\Service\Chat\ChatMiddlewareClient;
use App\Service\Chat\MetaEngine\SiteScopedSearch;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SiteScopedSearchTest extends TestCase
{
    private function queryOf(array $request): array
    {
        parse_str((string) parse_url($request['url'], PHP_URL_QUERY), $qs);

        return $qs;
    }

    public function testLaRequeteEmiseContientSiteLangueEtFormatJson(): void
    {
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse(json_encode(['results' => [
                ['title' => 'Page officielle', 'url' => 'https://service-public.fr/fiche-1', 'content' => 'Démarche officielle.'],
            ]]));
        });
        $client = new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token');
        $search = new SiteScopedSearch($client, new ArrayAdapter());

        $sources = $search->search(['service-public.fr'], 'carte d’identité', 3);

        self::assertCount(1, $requests);
        $qs = $this->queryOf($requests[0]);
        self::assertSame('site:service-public.fr carte d’identité', $qs['q'], 'Requête « site:<domaine> <question> » envoyée à SearXNG.');
        self::assertSame('fr-FR', $qs['language'] ?? null);
        self::assertSame('json', $qs['format'] ?? null);
        // Résultat du domaine demandé conservé.
        self::assertCount(1, $sources);
        self::assertSame('https://service-public.fr/fiche-1', $sources[0]['url']);
        self::assertSame('Page officielle', $sources[0]['title']);
    }

    public function testUnResultatHorsDomaineEstFiltre(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode(['results' => [
            ['title' => 'Fiche du domaine', 'url' => 'https://www.service-public.fr/fiche-1', 'content' => 'OK.'],
            // Sous-domaine du domaine demandé : gardé (str_ends_with « .domaine »).
            ['title' => 'Sous-domaine', 'url' => 'https://professionnels.service-public.fr/fiche-2', 'content' => 'OK aussi.'],
            // Un moteur qui ignore « site: » renvoie du bruit hors domaine.
            ['title' => 'Bruit hors domaine', 'url' => 'https://forum.example/carte-identite', 'content' => 'hors sujet'],
            ['title' => 'Autre bruit', 'url' => 'https://service-public.fr.evil.example/arnaque', 'content' => 'hôte différent'],
        ]])));
        $search = new SiteScopedSearch(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), new ArrayAdapter());

        $sources = $search->search(['service-public.fr'], 'passeport', 3);

        self::assertSame(
            ['https://www.service-public.fr/fiche-1', 'https://professionnels.service-public.fr/fiche-2'],
            array_column($sources, 'url'),
            'Seuls les hôtes du domaine demandé (sous-domaines inclus) sont gardés.',
        );
    }

    public function testLeSecondAppelIdentiqueLitLeCacheSansNouvelAppelHttp(): void
    {
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse(json_encode(['results' => [
                ['title' => 'Page', 'url' => 'https://legifrance.gouv.fr/article-1', 'content' => 'Texte.'],
            ]]));
        });
        $cache = new ArrayAdapter();
        $search = new SiteScopedSearch(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), $cache);

        $premier = $search->search(['legifrance.gouv.fr'], 'durée du préavis', 3);
        $second = $search->search(['legifrance.gouv.fr'], 'durée du préavis', 3);

        self::assertCount(1, $requests, 'Second appel identique : servi depuis le cache, aucun nouvel appel HTTP.');
        self::assertSame($premier, $second);
        // Une autre question ou un autre domaine relance bien un appel HTTP.
        $search->search(['legifrance.gouv.fr'], 'période d’essai', 3);
        self::assertCount(2, $requests, 'Question différente : cache manqué, nouvel appel.');
    }

    public function testUneErreurHttpDuLotNeFaitPasEchouerLAppel(): void
    {
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse('{"detail": "SearXNG en pause"}', ['http_code' => 500]);
        });
        $search = new SiteScopedSearch(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), new ArrayAdapter());

        $sources = $search->search(['service-public.fr'], 'carte vitale', 3);

        self::assertSame([], $sources, 'Erreur HTTP du middleware : tableau vide, aucune exception propagée.');
        self::assertCount(1, $requests, 'L’appel a bien été tenté.');
    }

    public function testUneIndisponibiliteTransportNeFaitPasEchouerLAppel(): void
    {
        // Le middleware est entièrement injoignable : ChatMiddlewareClient::
        // searchBatch avale l'exception de transport et SiteScopedSearch rend [].
        $http = new MockHttpClient(static function (): never {
            throw new class('middleware injoignable') extends \RuntimeException implements \Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface {
            };
        });
        $search = new SiteScopedSearch(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), new ArrayAdapter());

        self::assertSame([], $search->search(['service-public.fr'], 'impôts', 3));
    }

    public function testLesLimitesParTourEtParDomaineSontRespectees(): void
    {
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse(json_encode(['results' => []]));
        });
        $search = new SiteScopedSearch(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), new ArrayAdapter());

        // 8 domaines demandés : MAX_CALLS_PER_TURN = 6 appels maximum.
        $search->search(['d1.example', 'd2.example', 'd3.example', 'd4.example', 'd5.example', 'd6.example', 'd7.example', 'd8.example'], 'question', 10);
        self::assertCount(SiteScopedSearch::MAX_CALLS_PER_TURN, $requests, 'Un seul tour : au plus 6 appels, tous domaines confondus.');
    }
}
