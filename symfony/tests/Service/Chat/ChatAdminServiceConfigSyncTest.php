<?php

namespace App\Tests\Service\Chat;

use App\Repository\KeyValueRepository;
use App\Service\Chat\ChatAdminService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Exception\TransportException;

/**
 * Couverture de ChatAdminService::syncConfig() : resynchronisation périodique
 * de la configuration du middleware (scheduler + app:chat:config:sync) et
 * détection de dérive avec le snapshot ChatLlmProfiles précédent. Le middleware
 * est simulé avec MockHttpClient ; aucun appel réseau réel.
 */
final class ChatAdminServiceConfigSyncTest extends TestCase
{
    public function testAucuneDericheQuandLaConfigurationEstIdentique(): void
    {
        $config = self::configFixture();
        $previous = ['profiles' => $config['profiles'], 'savedAt' => '2026-12-15T10:00:00+00:00'];

        $result = $this->service($config, $previous)->syncConfig();

        self::assertTrue($result['ok']);
        self::assertSame([], $result['drift']);
    }

    public function testDericheDetecteeEtDecriteChampParChamp(): void
    {
        $config = self::configFixture();
        $previous = ['profiles' => $config['profiles']];
        // Trois écarts types : valeur modifiée, effort modifié, profil supprimé.
        $previous['profiles']['local']['max_tokens'] = 3000;
        $previous['profiles']['office']['reasoning_effort'] = 'low';
        unset($previous['profiles']['classify_low']);

        $result = $this->service($config, $previous)->syncConfig();

        self::assertTrue($result['ok']);
        self::assertSame([
            'local.max_tokens : 3000 → 4096',
            'office.reasoning_effort : "low" → "medium"',
            'classify_low : profil ajouté côté middleware',
        ], $result['drift']);
    }

    public function testProfilSupprimeCoteMiddlewareEstSignale(): void
    {
        $config = self::configFixture();
        unset($config['profiles']['office']);
        $previous = ['profiles' => self::configFixture()['profiles']];

        $result = $this->service($config, $previous)->syncConfig();

        self::assertTrue($result['ok']);
        self::assertSame(['office : profil supprimé côté middleware'], $result['drift']);
    }

    public function testPremierPassageSansSnapshotInitialiseLaReference(): void
    {
        $config = self::configFixture();
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturn(null);
        $keyValues->expects(self::once())->method('setValue');

        $service = new ChatAdminService(
            new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode($config))),
            'http://127.0.0.1:8090',
            'token',
            $keyValues,
        );

        $result = $service->syncConfig();

        self::assertTrue($result['ok'], 'Un premier passage sans snapshot ne doit pas signaler toutes les dérives.');
        self::assertSame([], $result['drift']);
    }

    public function testMiddlewareInjoignableRetourneOkFalseSansException(): void
    {
        $http = new MockHttpClient(static function (): MockResponse {
            throw new TransportException('Connexion refusée');
        });
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturn(null);

        $service = new ChatAdminService($http, 'http://127.0.0.1:8090', 'token', $keyValues);

        $result = $service->syncConfig();

        self::assertFalse($result['ok']);
        self::assertSame([], $result['drift']);
    }

    /**
     * Configuration middleware complète (profils + serveur) attendue en réponse
     * à GET /admin/config ; deux profils suffisent à couvrir la comparaison.
     *
     * @return array{profiles: array<string, mixed>, server: array<string, mixed>}
     */
    private static function configFixture(): array
    {
        return [
            'profiles' => [
                'local' => ['max_tokens' => 4096, 'temperature' => 0.1, 'reasoning_effort' => 'low', 'extra' => []],
                'office' => ['max_tokens' => 4000, 'temperature' => 0.2, 'reasoning_effort' => 'medium', 'extra' => []],
                'classify_low' => ['max_tokens' => 1000, 'temperature' => 0.1, 'reasoning_effort' => 'low', 'extra' => []],
            ],
            'server' => ['model' => '/var/lib/local-research-agent/models/LFM2.5-8B-A1B-Q4_0.gguf', 'ctx' => 16384],
        ];
    }

    /**
     * Fabrique le service : GET /admin/config renvoie $config, le dépôt KeyValue
     * restitue $previous au snapshot lu et enregistre le snapshot frais.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed>|null $previous
     */
    private function service(array $config, ?array $previous): ChatAdminService
    {
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturn($previous);
        $keyValues->expects(self::once())->method('setValue');

        return new ChatAdminService(
            new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode($config))),
            'http://127.0.0.1:8090',
            'token',
            $keyValues,
        );
    }
}