<?php

namespace App\Tests\Controller;

use App\Entity\DashboardUser;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\HeatingStream;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class HeatingStreamControllerTest extends WebTestCase
{
    public function testStreamRequiresAuthentication(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/heating/stream');

        self::assertResponseStatusCodeSame(401);
    }

    public function testStreamEmitsCurrentHeatingSummaryThenCloses(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistViewer('heating-stream-test'));

        $keyValueRepository = static::getContainer()->get(KeyValueRepository::class);
        $keyValueRepository->setValue(KeyValueKey::Heating, [
            'updatedAt' => '2026-12-02T10:00:00+00:00',
            'heatingRooms' => 1,
            'rooms' => [['name' => 'Salon', 'temperature' => 20.4, 'heating' => true]],
        ]);

        $client->request('GET', '/api/heating/stream');

        self::assertResponseIsSuccessful();
        $response = $client->getResponse();
        self::assertStringStartsWith('text/event-stream', $response->headers->get('Content-Type') ?? '');
        self::assertStringContainsString('no-cache', $response->headers->get('Cache-Control') ?? '');

        // BrowserKit cannot capture the StreamedResponse output (its callback
        // flushes past any output buffer), so exercise the loop directly: the
        // test container shrinks the stream lifetimes to 0, see services.yaml
        // when@test. It must emit the current value exactly once, then stop.
        $chunks = [];
        static::getContainer()->get(HeatingStream::class)->run(
            function (string $chunk) use (&$chunks): void {
                $chunks[] = $chunk;
            },
        );
        self::assertCount(1, $chunks);
        self::assertStringStartsWith("event: heating\ndata: ", $chunks[0]);
        self::assertStringEndsWith("\n\n", $chunks[0]);
        $payload = json_decode(substr($chunks[0], strlen("event: heating\ndata: ")), true, flags: JSON_THROW_ON_ERROR);
        // Key order is not stable across the cache round-trip.
        $canonicalize = static function (array $value) use (&$canonicalize): array {
            ksort($value);

            return array_map(
                static fn (mixed $item): mixed => is_array($item) ? $canonicalize($item) : $item,
                $value,
            );
        };
        self::assertSame(
            $canonicalize([
                'updatedAt' => '2026-12-02T10:00:00+00:00',
                'heatingRooms' => 1,
                'rooms' => [['name' => 'Salon', 'temperature' => 20.4, 'heating' => true]],
            ]),
            $canonicalize($payload),
        );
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
