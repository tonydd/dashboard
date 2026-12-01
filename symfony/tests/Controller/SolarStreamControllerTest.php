<?php

namespace App\Tests\Controller;

use App\Entity\DashboardUser;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\SolarStream;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SolarStreamControllerTest extends WebTestCase
{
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
        self::assertSame("event: solar\ndata: {\"ts\":\"2026-12-01T12:00:00+00:00\",\"production\":1234}\n\n", $chunks[0]);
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
