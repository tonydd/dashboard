<?php

namespace App\Service\Solar;

use Doctrine\DBAL\Connection;

/**
 * Intégration de solar_stat (échantillons de puissance W poussés par le
 * collecteur local) en énergie kWh par jour calendaire de l'application.
 *
 * Règle d'intégration : « intervalle arrière ». SolarService::recordProduction()
 * fusionne les valeurs identiques consécutives (la ligne existante voit son ts
 * avancé au lieu d'insérer un doublon), donc une ligne signifie « cette valeur
 * était encore courante à ts » : chaque ligne couvre [ts_précédent, ts] avec sa
 * propre valeur. Les intervalles au-delà de MAX_SAMPLE_INTERVAL_SECONDS sont
 * ignorés (trou nocturne laissé par le filtre > 0 W de
 * SolarService::recordMeasurement(), qui n'enregistre pas les 0 W de standby)
 * : mieux vaut sous-compter que inventer de la production.
 */
final readonly class SolarDailyEnergy
{
    /**
     * Fuseau de stockage de solar_stat.ts : UTC. Vérifié le 2026-12-16 sur la
     * base de dev : les pics de production tombent vers 11-12 h (2026-12-07 à
     * 11:39, 2026-12-08 à 12:03) soit le midi solaire de Paris, et MySQL
     * NOW() = UTC_TIMESTAMP() (aucun date.timezone configuré côté PHP).
     */
    private const STORAGE_TIMEZONE = 'UTC';

    /**
     * Plafond de l'intervalle imputable à une ligne. La fusion de doublons de
     * SolarService::recordProduction() fait qu'une période de puissance stable
     * ne produit qu'une seule ligne dont ts est avancé : un intervalle de
     * plusieurs minutes entre deux lignes est donc normal et doit compter.
     * 1800 s compte les périodes stables plausibles (cas de test : 30 min → 0.4 kWh)
     * et rejette les trous de collecte inconnus (cas de test : 45 min, nuit, week-end).
     */
    public const MAX_SAMPLE_INTERVAL_SECONDS = 1800;

    /** Garde-fou : au-delà, une requête scannerait des années de lignes. */
    public const MAX_RANGE_DAYS = 40;

    public function __construct(
        private Connection $connection,
        private string $appTimezone,
    ) {
    }

    /**
     * Énergie par jour calendaire (fuseau $appTimezone), ordre croissant.
     * Les journées sans échantillon sont absentes du tableau (jamais une valeur
     * 0 remplie) : l'appelant distingue ainsi « pas de données » et « 0 kWh ».
     *
     * @return array<string, float> « Y-m-d » => kWh (arrondi au Wh)
     *
     * @throws \InvalidArgumentException si la plage dépasse MAX_RANGE_DAYS jours
     */
    public function dailyTotals(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        if (($to->getTimestamp() - $from->getTimestamp()) / 86400 > self::MAX_RANGE_DAYS) {
            throw new \InvalidArgumentException(sprintf(
                'Plage de %d jours refusée (maximum %d).',
                (int) (($to->getTimestamp() - $from->getTimestamp()) / 86400),
                self::MAX_RANGE_DAYS,
            ));
        }

        $storageTz = new \DateTimeZone(self::STORAGE_TIMEZONE);
        $appTz = new \DateTimeZone($this->appTimezone);
        // Bornes : [premier instant de $from, premier instant après $to] en jours
        // de l'application, converties dans le fuseau de stockage.
        $startUtc = $from->setTimezone($appTz)->setTime(0, 0)->setTimezone($storageTz);
        $endUtc = $to->setTimezone($appTz)->modify('+1 day')->setTime(0, 0)->setTimezone($storageTz);

        $rows = $this->connection->fetchAllAssociative(
            'SELECT ts, production FROM solar_stat WHERE ts >= ? AND ts < ? ORDER BY ts ASC',
            [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')],
        );

        $energy = [];
        $prev = null;
        foreach ($rows as $row) {
            $ts = new \DateTimeImmutable((string) $row['ts'], $storageTz);
            $w = (float) $row['production'];
            if ($prev !== null) {
                $dt = $ts->getTimestamp() - $prev['ts']->getTimestamp();
                if ($dt > 0 && $dt <= self::MAX_SAMPLE_INTERVAL_SECONDS) {
                    $day = $prev['ts']->setTimezone($appTz)->format('Y-m-d');
                    // W·s → kWh.
                    $energy[$day] = ($energy[$day] ?? 0.0) + $w * $dt / 3_600_000;
                }
            }
            $prev = ['ts' => $ts, 'production' => $w];
        }

        ksort($energy);

        return array_map(static fn (float $v): float => round($v, 3), $energy);
    }

    /**
     * Énergie observée (kWh) d'une journée donnée, null si aucun échantillon.
     */
    public function observedDay(\DateTimeImmutable $day): ?float
    {
        $key = $day->setTimezone(new \DateTimeZone($this->appTimezone))->format('Y-m-d');

        return $this->dailyTotals($day, $day)[$key] ?? null;
    }
}