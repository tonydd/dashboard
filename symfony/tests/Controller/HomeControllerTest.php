<?php

namespace App\Tests\Controller;

use App\Entity\DashboardUser;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class HomeControllerTest extends WebTestCase
{
    private const TOKEN = 'test-home-push-token';

    protected function setUp(): void
    {
        parent::setUp();
        $_ENV['HOME_PUSH_TOKEN'] = self::TOKEN;
        putenv('HOME_PUSH_TOKEN='.self::TOKEN);
    }

    protected function tearDown(): void
    {
        unset($_ENV['HOME_PUSH_TOKEN']);
        putenv('HOME_PUSH_TOKEN');
        parent::tearDown();
    }

    public function testPushRequiresBearerToken(): void
    {
        $client = static::createClient();
        $client->request('POST', '/api/home/states', [], [], ['CONTENT_TYPE' => 'application/json'], '{"states": []}');

        self::assertResponseStatusCodeSame(401);
    }

    public function testPushIsRejectedWithWrongToken(): void
    {
        $client = static::createClient();
        $client->request('POST', '/api/home/states', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer wrong-token',
        ], content: json_encode($this->samplePayload(), JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(401);
    }

    public function testPushIsUnavailableWithoutConfiguredToken(): void
    {
        $_ENV['HOME_PUSH_TOKEN'] = '';
        putenv('HOME_PUSH_TOKEN=');

        $client = static::createClient();
        $client->request('POST', '/api/home/states', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN,
        ], content: json_encode($this->samplePayload(), JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(503);
    }

    public function testPushRejectsInvalidPayloads(): void
    {
        $client = static::createClient();

        foreach (
            [
                'not json' => 'garbage',
                'missing states' => '{}',
                'states not array' => '{"states": "x"}',
                'empty states' => '{"states": []}',
                'state without entity_id' => '{"states": [{"state": "heat"}]}',
                'state without dot in entity_id' => '{"states": [{"entity_id": "climate", "state": "heat"}]}',
                'state without state' => '{"states": [{"entity_id": "climate.salon"}]}',
                'attributes not object' => '{"states": [{"entity_id": "climate.salon", "state": "heat", "attributes": 3}]}',
            ] as $label => $content
        ) {
            $client->request('POST', '/api/home/states', server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN,
            ], content: $content);

            self::assertResponseStatusCodeSame(400, $label);
        }
    }

    public function testPushRecordsHeatingSummary(): void
    {
        $client = static::createClient();
        $client->request('POST', '/api/home/states', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN,
        ], content: json_encode($this->samplePayload(), JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(202);

        /** @var KeyValueRepository $keyValues */
        $keyValues = static::getContainer()->get(KeyValueRepository::class);
        $heating = $keyValues->getValue(KeyValueKey::Heating);
        self::assertIsArray($heating);
        self::assertSame(['Salon'], array_column($heating['rooms'], 'name'));
        self::assertTrue($heating['rooms'][0]['heating']);
    }

    public function testHeatingReadEndpointReturnsRecordedSummaryForViewers(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistViewer('heating-read-test'));

        /** @var KeyValueRepository $keyValues */
        $keyValues = static::getContainer()->get(KeyValueRepository::class);
        $keyValues->setValue(KeyValueKey::Heating, ['rooms' => [['name' => 'Salon', 'temperature' => 20.5]]]);

        $client->request('GET', '/api/heating');

        self::assertResponseIsSuccessful();
        $body = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('Salon', $body['rooms'][0]['name']);

        $client->request('GET', '/tablet');
        self::assertResponseIsSuccessful();
    }

    public function testTabletCalculatesThermorLevelForLegacyReading(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistViewer('thermor-legacy-tablet-test'));

        /** @var KeyValueRepository $keyValues */
        $keyValues = static::getContainer()->get(KeyValueRepository::class);
        $previous = $keyValues->getValue(KeyValueKey::Thermor);
        $keyValues->setValue(KeyValueKey::Thermor, [
            'waterTemperature' => 38.4,
            'available40Degrees' => 0,
            'heatingState' => false,
            'absenceMode' => false,
        ]);

        try {
            $client->request('GET', '/tablet');

            self::assertResponseIsSuccessful();
            self::assertSelectorExists('[data-thermor-tank][data-level="known"]');
            self::assertSelectorTextContains('[data-thermor-status]', '≈ 67 %');
            self::assertStringContainsString(
                '--thermor-level: 67%',
                $client->getCrawler()->filter('[data-thermor-tank]')->attr('style') ?? '',
            );
        } finally {
            if ($previous === null) {
                $keyValues->removeByKey(KeyValueKey::Thermor);
            } else {
                $keyValues->setValue(KeyValueKey::Thermor, $previous);
            }
        }
    }

    public function testHeatingEndpointsRequireAuthentication(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/heating');
        self::assertResponseStatusCodeSame(401);

        $client->request('GET', '/api/heating/stream');
        self::assertResponseStatusCodeSame(401);
    }

    private function samplePayload(): array
    {
        return [
            'states' => [
                [
                    'entity_id' => 'climate.salon',
                    'state' => 'heat',
                    'attributes' => [
                        'friendly_name' => 'Salon',
                        'current_temperature' => 20.4,
                        'temperature' => 21.0,
                        'hvac_action' => 'heating',
                    ],
                    'last_updated' => '2026-12-02T10:00:00+00:00',
                ],
            ],
        ];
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
