<?php

namespace App\Tests\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\WaterQualityService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class WaterQualityServiceTest extends TestCase
{
    public function testEmptyProviderResponseUsesTheSafeExcellentDefault(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())
            ->method('setValue')
            ->with(KeyValueKey::WaterQuality, ['score' => 10.0, 'status' => 'Excellente qualité']);

        $service = new WaterQualityService(
            new MockHttpClient(new MockResponse('{"data":[]}')),
            $repository,
        );

        $service->update();
    }

    public function testRepeatedUpdatesScoreBacteriaChemistryAndSensoryCategories(): void
    {
        $responses = [
            new MockResponse('{"data":[{"libelle_parametre":"Escherichia coli /100ml - MF","resultat_numerique":20}]}'),
            new MockResponse('{"data":[{"libelle_parametre":"pH","resultat_numerique":14}]}'),
            new MockResponse('{"data":[{"libelle_parametre":"Odeur (qualitatif)","resultat_numerique":null,"resultat_alphanumerique":"mauvaise"}]}'),
        ];
        $httpClient = new MockHttpClient($responses);
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::exactly(3))
            ->method('setValue')
            ->with(
                KeyValueKey::WaterQuality,
                self::callback(static fn (array $value): bool => in_array(
                    $value,
                    [
                        ['score' => 6.0, 'status' => 'Qualité moyenne'],
                        ['score' => 6.5, 'status' => 'Qualité moyenne'],
                        ['score' => 8.8, 'status' => 'Bonne qualité'],
                    ],
                    true,
                )),
            );

        $service = new WaterQualityService($httpClient, $repository);
        $service->update();
        $service->update();
        $service->update();
    }
}
