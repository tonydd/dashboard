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
            ->with(KeyValueKey::WaterQuality, ['score' => 10.0, 'status' => 'Excellente qualité', 'sampleCount' => 0, 'oldestSampleAt' => null]);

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
                        ['score' => 6.0, 'status' => 'Qualité moyenne', 'sampleCount' => 1, 'oldestSampleAt' => null],
                        ['score' => 6.5, 'status' => 'Qualité moyenne', 'sampleCount' => 1, 'oldestSampleAt' => null],
                        ['score' => 8.8, 'status' => 'Bonne qualité', 'sampleCount' => 1, 'oldestSampleAt' => null],
                    ],
                    true,
                )),
            );

        $service = new WaterQualityService($httpClient, $repository);
        $service->update();
        $service->update();
        $service->update();
    }

    public function testOldestSampleDateIsRecorded(): void
    {
        $response = '{"data":[{"libelle_parametre":"pH","resultat_numerique":7,"date_prelevement":"2026-03-10T12:00:00Z"},{"libelle_parametre":"pH","resultat_numerique":7,"date_prelevement":"2026-01-03T12:00:00Z"}]}';
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())->method('setValue')->with(
            KeyValueKey::WaterQuality,
            self::callback(static fn (array $value): bool => $value['oldestSampleAt'] === '2026-01-03' && $value['sampleCount'] === 2),
        );
        (new WaterQualityService(new MockHttpClient(new MockResponse($response)), $repository))->update();
    }
}
