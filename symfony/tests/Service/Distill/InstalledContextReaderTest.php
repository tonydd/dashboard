<?php

namespace App\Tests\Service\Distill;

use App\Service\Distill\InstalledContextReader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Exception\TransportException;

/**
 * Lecture du bloc de contexte en service (GET /context du research-middleware) :
 * contrat strict — HTTP 200 ET enabled=true ET valid=true ET corps non vide,
 * sinon null (fail-closed : l'appelant ne doit jamais produire un brouillon
 * de remplacement).
 */
final class InstalledContextReaderTest extends TestCase
{
    private const URL = 'https://middleware.test';
    private const TOKEN = 'jeton-de-test-non-secret';

    /** @var array<int, array{method: string, url: string, headers: array<int, string>}> */
    private array $requests = [];

    private function reader(callable $handler): InstalledContextReader
    {
        $wrapped = function (string $method, string $url, array $options) use ($handler): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $options['headers'] ?? []];

            return $handler($method, $url, $options);
        };

        return new InstalledContextReader(new MockHttpClient($wrapped), self::URL, self::TOKEN);
    }

    private function payload(array $overrides = []): string
    {
        return json_encode(array_merge([
            'enabled' => true,
            'valid' => true,
            'body' => 'Bloc permanent déjà en service : règles de recherche.',
            'sha256' => 'abc123def456',
            'tokens' => 512,
        ], $overrides), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function testFetchReturnsBodySha256AndTokensWhenMiddlewareServesAValidBlock(): void
    {
        $reader = $this->reader(fn (string $method, string $url, array $options): MockResponse => new MockResponse($this->payload()));

        $result = $reader->fetch();

        self::assertNotNull($result, 'Un état sain du middleware renvoie le bloc.');
        self::assertSame('Bloc permanent déjà en service : règles de recherche.', $result['body']);
        self::assertSame('abc123def456', $result['sha256']);
        self::assertSame(512, $result['tokens']);

        // Route et authentification : GET {url}/context avec Bearer <token>.
        self::assertCount(1, $this->requests);
        self::assertSame('GET', $this->requests[0]['method']);
        self::assertSame('https://middleware.test/context', $this->requests[0]['url']);
        self::assertContains('Authorization: Bearer '.self::TOKEN, $this->requests[0]['headers'], 'La route /context est appelée avec le jeton du middleware.');
    }

    public function testFetchTrimsTrailingSlashFromMiddlewareUrl(): void
    {
        $reader = new InstalledContextReader(
            new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
                $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $options['headers'] ?? []];

                return new MockResponse($this->payload());
            }),
            'https://middleware.test/',
            self::TOKEN,
        );

        $reader->fetch();

        self::assertSame('https://middleware.test/context', $this->requests[0]['url']);
    }

    public function testFetchReturnsNullWhenBlockIsDisabled(): void
    {
        $reader = $this->reader(fn (string $method, string $url, array $options): MockResponse => new MockResponse($this->payload(['enabled' => false])));

        self::assertNull($reader->fetch(), 'Un bloc désactivé ne peut pas servir de base.');
    }

    public function testFetchReturnsNullWhenBlockIsInvalid(): void
    {
        $reader = $this->reader(fn (string $method, string $url, array $options): MockResponse => new MockResponse($this->payload(['valid' => false])));

        self::assertNull($reader->fetch(), 'Un bloc marqué invalide ne peut pas servir de base.');
    }

    public function testFetchReturnsNullWhenBodyIsMissing(): void
    {
        $reader = $this->reader(fn (string $method, string $url, array $options): MockResponse => new MockResponse($this->payload(['body' => null])));

        self::assertNull($reader->fetch());
    }

    public function testFetchReturnsNullWhenBodyIsEmpty(): void
    {
        $reader = $this->reader(fn (string $method, string $url, array $options): MockResponse => new MockResponse($this->payload(['body' => ''])));

        self::assertNull($reader->fetch(), 'Un corps vide est traité comme l\'absence de bloc.');
    }

    public function testFetchReturnsNullWhenBodyIsWhitespaceOnly(): void
    {
        $reader = $this->reader(fn (string $method, string $url, array $options): MockResponse => new MockResponse($this->payload(['body' => "  \n\t "])));

        self::assertNull($reader->fetch());
    }

    public function testFetchReturnsNullOnHttpError(): void
    {
        $reader = $this->reader(fn (string $method, string $url, array $options): MockResponse => new MockResponse('Erreur interne', ['http_code' => 500]));

        self::assertNull($reader->fetch(), 'Un statut non 200 renvoie null.');
    }

    public function testFetchReturnsNullWhenTransportFails(): void
    {
        $reader = $this->reader(function (string $method, string $url, array $options): MockResponse {
            throw new TransportException('middleware injoignable');
        });

        self::assertNull($reader->fetch(), 'Une erreur de transport est convertie en null.');
    }

    public function testFetchReturnsNullOnInvalidJson(): void
    {
        $reader = $this->reader(fn (string $method, string $url, array $options): MockResponse => new MockResponse('{pas-du-json'));

        self::assertNull($reader->fetch(), 'Une réponse non JSON renvoie null.');
    }
}
