<?php

namespace App\Service\Distill;

/**
 * Fenêtre d'exécution du run nocturne et bornes de la journée locale ciblée.
 *
 * Isolé du runner pour être testable sans base ni réseau : une erreur de
 * conversion de fuseau ferait lire la mauvaise journée de conversations, ou
 * déborder le run sur le créneau du doc-classifier (00:00-02:00).
 */
final readonly class DistillWindow
{
    public function __construct(
        private string $timezone,
        private string $defaultDeadline,
    ) {
    }

    /**
     * Échéance du run : heure locale de fin de fenêtre. Une heure déjà passée
     * désigne le lendemain (un run démarré à 02:00 vise 04:00 le même jour).
     */
    public function deadline(?string $until, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $value = $until ?? $this->defaultDeadline;
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value)) {
            throw new \InvalidArgumentException('Heure d\'échéance invalide : '.$value.' (attendu HH:MM).');
        }
        [$hour, $minute] = array_map('intval', explode(':', $value));
        $deadline = $now->setTime($hour, $minute);
        if ($deadline <= $now) {
            $deadline = $deadline->modify('+1 day');
        }

        return $deadline;
    }

    /** Journée locale (AAAA-MM-JJ) d'un horodatage UTC. */
    public function localDateOf(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone($this->timezone))->format('Y-m-d');
    }

    /**
     * Bornes UTC de la journée locale ciblée, pour interroger la base sans
     * ambiguïté de fuseau (les colonnes DATETIME sont écrites en heure locale).
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    public function localDayBoundsUtc(string $targetDate, ?\DateTimeZone $timezone = null): array
    {
        $zone = $timezone ?? new \DateTimeZone($this->timezone);
        $start = new \DateTimeImmutable($targetDate.' 00:00:00', $zone);
        $utc = new \DateTimeZone('UTC');

        return [$start->setTimezone($utc), $start->modify('+1 day')->setTimezone($utc)];
    }
}
