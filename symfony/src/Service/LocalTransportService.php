<?php

namespace App\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class LocalTransportService
{
    private const URL = 'https://api.trainnomade.fr/gare/87213421.json';

    public function __construct(private HttpClientInterface $httpClient, private KeyValueRepository $keyValues)
    {
    }

    public function update(): void
    {
        $response = $this->httpClient->request('GET', self::URL, [
            'timeout' => 8,
            'max_duration' => 15,
            'headers' => ['User-Agent' => 'dashboard (https://github.com/tonydd/dashboard)'],
        ]);
        $data = $response->toArray();
        if (!isset($data['jour'], $data['collecte_le'], $data['perime_apres'], $data['noms'], $data['passages'])
            || !is_string($data['jour']) || !is_string($data['collecte_le']) || !is_string($data['perime_apres'])
            || !is_array($data['noms']) || !is_array($data['passages']) || !array_is_list($data['passages']) || !is_array($data['uics'] ?? null)
            || !in_array('87213421', $data['uics'], true)
            || !preg_match('/^\d{4}-\d{2}-\d{2}T/', $data['collecte_le'])
            || !preg_match('/^\d{4}-\d{2}-\d{2}T/', $data['perime_apres'])) {
            throw new \UnexpectedValueException('Invalid Train Nomade station response.');
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $data['jour'], new \DateTimeZone('Europe/Paris'));
        if ($day === false || $day->format('Y-m-d') !== $data['jour']) {
            throw new \UnexpectedValueException('Invalid Train Nomade service date.');
        }
        new \DateTimeImmutable($data['collecte_le']);
        new \DateTimeImmutable($data['perime_apres']);
        foreach ($data['passages'] as $passage) {
            if (!is_array($passage) || !is_string($passage['n'] ?? null)
                || (isset($passage['d']) && (!is_int($passage['d']) || $passage['d'] < 0 || $passage['d'] > 172800
                    || !is_string($passage['de'] ?? null)))
                || (isset($passage['rd']) && !is_int($passage['rd']))) {
                throw new \UnexpectedValueException('Invalid Train Nomade passage.');
            }
        }
        $this->keyValues->setValue(KeyValueKey::TrainDepartures, $data);
    }

    public function departures(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $data = $this->keyValues->getValue(KeyValueKey::TrainDepartures);
        if (!is_array($data) || !isset($data['jour'], $data['collecte_le'], $data['perime_apres'], $data['noms'], $data['passages'])
            || !is_string($data['jour']) || !is_string($data['collecte_le']) || !is_string($data['perime_apres'])
            || !is_array($data['noms']) || !is_array($data['passages'])
            || !preg_match('/^\d{4}-\d{2}-\d{2}T/', $data['collecte_le'])
            || !preg_match('/^\d{4}-\d{2}-\d{2}T/', $data['perime_apres'])) {
            return ['available' => false];
        }

        try {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $data['jour'], new \DateTimeZone('Europe/Paris'));
            if ($day === false || $day->format('Y-m-d') !== $data['jour']) {
                return ['available' => false];
            }
            $expires = new \DateTimeImmutable($data['perime_apres']);
            $collected = new \DateTimeImmutable($data['collecte_le']);
        } catch (\DateMalformedStringException) {
            return ['available' => false];
        }

        $stale = $expires <= $now;
        $departures = [];
        foreach ($data['passages'] as $passage) {
            if (!is_array($passage) || !isset($passage['d'], $passage['de'], $passage['n'])
                || !is_int($passage['d']) || $passage['d'] < 0 || $passage['d'] > 172800
                || !is_string($passage['de']) || !is_string($passage['n']) || !empty($passage['p'])) {
                continue;
            }
            $delay = isset($passage['rd']) && is_int($passage['rd']) ? $passage['rd'] : 0;
            $scheduled = $day->modify('+'.$passage['d'].' seconds');
            $estimated = $scheduled->modify(sprintf('%+d seconds', $delay));
            if (($stale || !empty($passage['nm']) ? $scheduled : $estimated) < $now) {
                continue;
            }
            $departures[] = [
                'number' => $passage['n'],
                'destination' => is_string($data['noms'][$passage['de']] ?? null) ? $data['noms'][$passage['de']] : $passage['de'],
                'scheduled' => $scheduled->format(DATE_ATOM),
                'estimated' => $estimated->format(DATE_ATOM),
                'delay' => $delay,
                'platform' => is_string($passage['v'] ?? null) ? $passage['v'] : null,
                'cancelled' => !empty($passage['an']) || !empty($passage['x']),
                'noRealtime' => !empty($passage['nm']),
            ];
        }
        usort($departures, static fn (array $a, array $b): int => strtotime($a['estimated']) <=> strtotime($b['estimated']));

        return [
            'available' => true,
            'stale' => $stale,
            'collectedAt' => $collected->format(DATE_ATOM),
            'departures' => array_slice($departures, 0, 3),
        ];
    }
}
