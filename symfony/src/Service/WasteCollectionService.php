<?php

namespace App\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use Psr\Log\LoggerInterface;

final readonly class WasteCollectionService
{
    public function __construct(private KeyValueRepository $keyValues, private LoggerInterface $logger)
    {
    }

    public function nextCollections(?\DateTimeImmutable $now = null): array
    {
        $today = ($now ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d');
        $data = $this->keyValues->getValue(KeyValueKey::WasteCollections);
        $next = [];
        foreach (['household', 'recycling'] as $type) {
            $next[$type] = null;
            if (!is_array($data) || !is_array($data[$type] ?? null)) {
                if ($data !== null) {
                    $this->logger->warning('Invalid stored waste collection calendar.', ['type' => $type]);
                }
                continue;
            }
            foreach ($data[$type] as $date) {
                if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                    $this->logger->warning('Invalid stored waste collection date.', ['type' => $type]);
                    $next[$type] = null;
                    break;
                }
                $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
                if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
                    $this->logger->warning('Invalid stored waste collection date.', ['type' => $type]);
                    $next[$type] = null;
                    break;
                }
                if ($date >= $today
                    && ($next[$type] === null || $date < $next[$type])) {
                    $next[$type] = $date;
                }
            }
        }

        return $next;
    }
}
