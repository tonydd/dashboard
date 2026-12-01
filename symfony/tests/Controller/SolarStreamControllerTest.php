<?php

namespace App\Tests\Controller;

use App\Entity\DashboardUser;
use App\Entity\SolarStat;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\SolarStream;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SolarStreamControllerTest extends WebTestCase
{
    private const TOKEN = 'test-solar-push-token';

    protected function setUp(): void
    {
        parent::setUp();
        $_ENV['SOLAR_PUSH_TOKEN'] = self::TOKEN;
        putenv('SOLAR_PUSH_TOKEN='.self::TOKEN);
    }

    protected function tearDown(): void
    {
        unset($_ENV['SOLAR_PUSH_TOKEN']);
        putenv('SOLAR_PUSH_TOKEN');
        parent::tearDown();
    }

    public function testStreamRequiresAuthentication(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/solar/stream');

        self::assertResponseStatusCodeSame(401);
    }

    public function testStreamEmitsCurrentProductionThenCloses(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistViewer('solar-stream-test'));

        $keyValueRepository = static::getContainer()->get(KeyValueRepository::class);
        $keyValueRepository->setValue(KeyValueKey::Solar, ['production' => 1234, 'ts' => '2026-12-01T12:00:00+00:00']);

        $client->request('GET', '/api/solar/stream');

        self::assertResponseIsSuccessful();
        $response = $client->getResponse();
        self::assertStringStartsWith('text/event-stream', $response->headers->get('Content-Type') ?? '');
        self::assertStringContainsString('no-cache', $response->headers->get('Cache-Control') ?? '');

        // BrowserKit cannot capture the StreamedResponse output (its callback
        // flushes past any output buffer), so exercise the loop directly: the
        // test container shrinks the stream lifetimes to 0, see services.yaml
        // when@test. It must emit the current value exactly once, then stop.
        $chunks = [];
        static::getContainer()->get(SolarStream::class)->run(
            function (string $chunk) use (&$chunks): void {
                $chunks[] = $chunk;
            },
        );
        self::assertCount(1, $chunks);
        self::assertStringStartsWith("event: solar\ndata: ", $chunks[0]);
        self::assertEquals(
            ['ts' => '2026-12-01T12:00:00+00:00', 'production' => 1234],
            json_decode(substr($chunks[0], strlen("event: solar\ndata: ")), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testUnavailableAndZeroProductionAreDistinct(): void
    {
        $client = static::createClient();
        $keyValues = static::getContainer()->get(KeyValueRepository::class);
        $keyValues->setValue(KeyValueKey::Solar, ['production' => 123, 'ts' => '2026-12-01T12:00:00+00:00']);
        $count = static::getContainer()->get('doctrine')->getRepository(SolarStat::class)->count([]);
        $client->loginUser($this->persistViewer('solar-availability-test'));
        $client->request('GET', '/tablet');
        self::assertSelectorTextContains('[data-widget="solar"] strong', '123 W');

        $client->request('POST', '/api/solar/measurements', server: [
            'CONTENT_TYPE' => 'application/json',
        ], content: '{"available":false}');
        self::assertResponseStatusCodeSame(401);

        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN];
        foreach (['{', '{"available":"false"}', '{"available":false,"ac_power":0}', '{"available":true,"ac_power":"1e9999"}'] as $invalid) {
            $client->request('POST', '/api/solar/measurements', server: $headers, content: $invalid);
            self::assertResponseStatusCodeSame(400);
        }

        $client->request('POST', '/api/solar/measurements', server: $headers, content: '{"available":false}');
        self::assertResponseStatusCodeSame(202);
        $state = static::getContainer()->get(KeyValueRepository::class)->getValue(KeyValueKey::Solar);
        self::assertFalse($state['available']);
        self::assertNull($state['production']);
        self::assertSame($count, static::getContainer()->get('doctrine')->getRepository(SolarStat::class)->count([]));

        $chunks = [];
        static::getContainer()->get(SolarStream::class)->run(function (string $chunk) use (&$chunks): void {
            $chunks[] = $chunk;
        });
        self::assertStringStartsWith("event: solar\ndata: ", $chunks[0]);
        self::assertEquals($state, json_decode(substr($chunks[0], strlen("event: solar\ndata: ")), true, flags: JSON_THROW_ON_ERROR));

        $client->request('GET', '/tablet');
        self::assertSelectorTextContains('[data-widget="solar"] strong', 'Indisponible');

        $client->request('POST', '/api/solar/measurements', server: $headers, content: '{"available":true,"ac_power":0}');
        self::assertResponseStatusCodeSame(202);
        $status = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['status'];
        if ($status === 'current') {
            self::assertSame($count, static::getContainer()->get('doctrine')->getRepository(SolarStat::class)->count([]));
        } else {
            self::assertSame('recorded', $status);
        }
        $state = static::getContainer()->get(KeyValueRepository::class)->getValue(KeyValueKey::Solar);
        self::assertEquals(0, $state['production']);
        self::assertArrayNotHasKey('available', $state);

        $client->request('GET', '/tablet');
        self::assertSelectorTextContains('[data-widget="solar"] strong', '0 W');
    }

    private function persistViewer(string $username): DashboardUser
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $repository = $entityManager->getRepository(DashboardUser::class);
        $user = $repository->findOneBy(['username' => $username]) ?? new DashboardUser($username);

        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }
}
