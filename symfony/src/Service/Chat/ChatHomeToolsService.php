<?php

namespace App\Service\Chat;

use App\Enum\FuelType;
use App\Enum\KeyValueKey;
use App\Exception\ChatMiddlewareException;
use App\Repository\KeyValueRepository;
use App\Service\LocalTransportService;
use App\Service\NotificationRuleManager;
use App\Service\NotificationSources;
use App\Service\WasteCollectionService;
use Doctrine\DBAL\Connection;

/**
 * Outils du mode Assistant du Minichat : lecture des données réelles de la
 * maison (snapshots KeyValue + services de collecte), historique des relevés
 * enregistrés en base (tables *_stat), recherche de produits (métamoteur
 * shopping + SearXNG) et création de règles de notification (seul outil
 * d'écriture, cible tous les appareils actifs).
 *
 * Les outils retournent une charge utile compacte (JSON) consommable par le
 * LLM dans ChatToolLoopService : chaque exécution renvoie
 * ['ok' => true, 'data' => …] ou ['ok' => false, 'error' => message] — une
 * donnée indisponible n'est jamais une erreur de la boucle.
 */
final readonly class ChatHomeToolsService
{
    /**
     * Sites du métamoteur shopping du middleware (service Node + Chromium
     * headless du serveur home, cf. architecture/serveur-home-59.md) : prix structurés.
     */
    private const SHOPPING_METASEARCH_SITES = ['amazon.fr', 'cdiscount.com'];

    /**
     * Sites couverts par la couche SearXNG (catégorie « shopping » : moteurs
     * XPath produits) — prix parfois présents dans l'extrait du résultat.
     */
    private const SHOPPING_CATEGORY = 'shopping';

    /**
     * Sites restants de la liste supportée, couverts par une restriction
     * `site:` sur les moteurs généraux : titres et liens, sans prix structuré
     * (anti-bot direct infranchissable — cf. plan shopping).
     */
    private const SHOPPING_FALLBACK_SITES = ['fnac.com', 'darty.com'];

    /** Résultats SearXNG max par requête pour les couches catégorie/site:. */
    private const SHOPPING_MAX_PER_QUERY = 4;

    /**
     * Sources d'historique interrogées par l'outil measurements_history : les
     * noms sont ceux des outils « valeur actuelle » correspondants, pour que le
     * modèle n'ait qu'un vocabulaire à retenir.
     */
    private const HISTORY_SOURCES = ['room_temperature', 'solar_production', 'water_heater', 'fuel_prices'];

    /** Fenêtre par défaut (jours) et borne haute (rétention des relevés chauffage). */
    private const HISTORY_DEFAULT_DAYS = 7;
    private const HISTORY_MAX_DAYS = 30;

    /** Conversion des paliers de puissance solaire (W × durée) en kWh. */
    private const SECONDS_PER_HOUR = 3600;

    /**
     * Intervalle maximal intégré entre deux paliers solaires : au-delà, le
     * collecteur s'est arrêté et étaler la puissance sur le trou inventerait
     * des kWh.
     */
    private const SOLAR_MAX_STEP_SECONDS = 1800;

    public function __construct(
        private KeyValueRepository $keyValues,
        private LocalTransportService $transport,
        private WasteCollectionService $waste,
        private NotificationSources $notificationSources,
        private NotificationRuleManager $ruleManager,
        private Connection $connection,
        private ChatMiddlewareClient $middleware,
    ) {
    }

    /**
     * Descriptions des outils injectées dans le prompt de décision du mode
     * Assistant (une ligne par outil, format compact pour le petit modèle).
     *
     * @return array<string, string> nom de l'outil => description
     */
    public function definitions(): array
    {
        return [
            'weather' => 'Température extérieure actuelle (°C) et heure d\'observation. Aucun argument.',
            'room_temperature' => 'Température des pièces de la maison (°C). Argument optionnel "room" (nom exact d\'une pièce) pour une seule pièce.',
            'water_heater' => 'Chauffe-eau : température de l\'eau (°C), disponibilité, mode absence, créneau de chauffe. Aucun argument.',
            'solar_production' => 'Production solaire actuelle (W) et fraîcheur de la mesure. Aucun argument.',
            'solar_forecast' => 'Prévision de production solaire : Wh attendus par jour et pic prévu. Aucun argument.',
            'fuel_prices' => 'Prix des carburants à la station suivie (€/L : Gazole, SP95-E10, SP98) et fraîcheur. Aucun argument.',
            'water_quality' => 'Qualité de l\'eau du robinet : score /10 et date du dernier prélèvement. Aucun argument.',
            'air_quality' => 'Qualité de l\'air extérieur : score /10, statut, AQI et polluants. Aucun argument.',
            'next_trains' => 'Prochains départs de train : heure, destination, retard ou suppression éventuelle. Aucun argument.',
            'waste_collections' => 'Prochaines dates de collecte des poubelles (ménagères, recyclage). Aucun argument.',
            'reminders' => 'Rappels actifs : titre, message et prochaine échéance. Aucun argument.',
            'measurements_history' => 'Historique des relevés enregistrés en base — et non la valeur actuelle : moyennes, minimums, maximums, consommations et séries par jour sur les derniers jours. Argument obligatoire "source" parmi '.implode('|', self::HISTORY_SOURCES).'. Arguments optionnels : "days" (1 à 30, défaut 7) et "room" (nom exact d\'une pièce, source room_temperature). À utiliser pour toute question sur une évolution, un cumul, une moyenne ou une valeur passée.',
            'product_search' => 'Recherche de produits sur des sites e-commerce (Amazon, Cdiscount, AliExpress, Fnac, Darty) : titres, prix quand disponibles, liens boutiques. Argument obligatoire "query" (recherche produit précise et autonome, compréhensible seule). Utile pour comparer des prix ou trouver où acheter un article.',
            'create_notification_rule' => 'Crée une règle de notification push déclenchée par une donnée de la maison (envoyée à tous les appareils actifs). Arguments obligatoires : "name" (nom court), "title", "message" (texte de la notification), "source", "operator" (lt/lte/eq/gte/gt), "threshold" (nombre). Argument optionnel "parameter" (si la source l\'exige), "repeat_interval_seconds" (répétition en secondes, 60 minimum). Sources valides : '.$this->ruleSourcesDescription(),
        ];
    }

    /**
     * Exécute un outil à partir des arguments validés du LLM.
     *
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string}
     */
    public function execute(string $name, array $args): array
    {
        try {
            $data = match ($name) {
                'weather' => $this->weather(),
                'room_temperature' => $this->roomTemperature(is_string($args['room'] ?? null) ? trim($args['room']) : null),
                'water_heater' => $this->waterHeater(),
                'solar_production' => $this->solarProduction(),
                'solar_forecast' => $this->solarForecast(),
                'fuel_prices' => $this->fuelPrices(),
                'water_quality' => $this->waterQuality(),
                'air_quality' => $this->airQuality(),
                'next_trains' => $this->nextTrains(),
                'waste_collections' => $this->wasteCollections(),
                'reminders' => $this->reminders(),
                'measurements_history' => $this->measurementsHistory($args),
                'product_search' => $this->productSearch(is_string($args['query'] ?? null) ? trim($args['query']) : ''),
                'create_notification_rule' => $this->createNotificationRule($args),
                default => null,
            };
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'L\'outil « '.$name.' » a échoué.'];
        }
        if ($data === null) {
            return ['ok' => false, 'error' => 'Outil inconnu : '.$name.'.'];
        }

        return ['ok' => true, 'data' => $data];
    }

    /**
     * @return array<string, mixed>
     */
    private function weather(): array
    {
        $data = $this->keyValues->getValue(KeyValueKey::Weather);
        if (!is_array($data)) {
            return ['available' => false];
        }

        return [
            'available' => true,
            'temperatureCelsius' => $data['temperatureCelsius'] ?? null,
            'observedAt' => $data['observedAt'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function roomTemperature(?string $room): array
    {
        $data = $this->keyValues->getValue(KeyValueKey::Heating);
        $rooms = is_array($data['rooms'] ?? null) ? $data['rooms'] : [];
        $list = [];
        foreach ($rooms as $entry) {
            if (!is_array($entry) || !is_string($entry['name'] ?? null)) {
                continue;
            }
            $list[] = ['name' => $entry['name'], 'temperature' => $entry['temperature'] ?? null];
        }
        if ($room !== null) {
            $found = null;
            foreach ($list as $entry) {
                if (mb_strtolower($entry['name']) === mb_strtolower($room)) {
                    $found = $entry;
                    break;
                }
            }
            if ($found === null || $found['temperature'] === null) {
                return ['available' => false, 'reason' => 'pièce inconnue ou sans mesure', 'knownRooms' => array_column($list, 'name')];
            }

            return ['available' => true, 'room' => $found['name'], 'temperature' => $found['temperature']];
        }

        return ['available' => $list !== [], 'rooms' => $list];
    }

    /**
     * @return array<string, mixed>
     */
    private function waterHeater(): array
    {
        $data = $this->keyValues->getValue(KeyValueKey::Thermor);
        if (!is_array($data)) {
            return ['available' => false];
        }

        return [
            'available' => true,
            'waterTemperature' => $data['waterTemperature'] ?? null,
            'available40Degrees' => $data['available40Degrees'] ?? null,
            'absenceMode' => (bool) ($data['absenceMode'] ?? false),
            'heatingState' => (bool) ($data['heatingState'] ?? false),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function solarProduction(): array
    {
        $data = $this->keyValues->getValue(KeyValueKey::Solar);
        if (!is_array($data)) {
            return ['available' => false];
        }
        if (($data['available'] ?? true) === false) {
            return ['available' => false];
        }

        return ['available' => true, 'productionWatts' => $data['production'] ?? null, 'ts' => $data['ts'] ?? null];
    }

    /**
     * @return array<string, mixed>
     */
    private function solarForecast(): array
    {
        $data = $this->keyValues->getValue(KeyValueKey::SolarForecast);
        if (!is_array($data) || ($data['available'] ?? true) === false) {
            return ['available' => false];
        }

        return [
            'available' => true,
            'daily' => $data['daily'] ?? [],
            'peakWatts' => $data['peakWatts'] ?? null,
            'peakHour' => $data['peakHour'] ?? null,
            'params' => $data['params'] ?? null,
            'ts' => $data['ts'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fuelPrices(): array
    {
        $data = $this->keyValues->getValue(KeyValueKey::Fuel);
        if (!is_array($data)) {
            return ['available' => false];
        }
        $prices = [];
        foreach ($data as $type => $stat) {
            if (is_array($stat) && isset($stat['price'])) {
                $prices[$type] = ['price' => $stat['price'], 'ts' => $stat['ts'] ?? null];
            }
        }

        return ['available' => $prices !== [], 'prices' => $prices];
    }

    /**
     * @return array<string, mixed>
     */
    private function waterQuality(): array
    {
        $data = $this->keyValues->getValue(KeyValueKey::WaterQuality);
        if (!is_array($data)) {
            return ['available' => false];
        }

        return [
            'available' => true,
            'score' => $data['score'] ?? null,
            'sampleCount' => $data['sampleCount'] ?? null,
            'latestSampleAt' => $data['latestSampleAt'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function airQuality(): array
    {
        $data = $this->keyValues->getValue(KeyValueKey::AirQuality);
        if (!is_array($data)) {
            return ['available' => false];
        }

        return [
            'available' => true,
            'score' => $data['score'] ?? null,
            'status' => $data['status'] ?? null,
            'aqi' => $data['aqi'] ?? null,
            'pm25' => $data['pm25'] ?? null,
            'pm10' => $data['pm10'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function nextTrains(): array
    {
        $data = $this->transport->departures(new \DateTimeImmutable());
        if (empty($data['available'])) {
            return ['available' => false];
        }
        $departures = [];
        foreach (array_slice($data['departures'] ?? [], 0, 4) as $train) {
            if (!is_array($train)) {
                continue;
            }
            $departures[] = [
                'scheduledAt' => $train['scheduled'] ?? null,
                'destination' => $train['destination'] ?? null,
                'delaySeconds' => $train['delay'] ?? 0,
                'cancelled' => (bool) ($train['cancelled'] ?? false),
            ];
        }

        return ['available' => true, 'departures' => $departures];
    }

    /**
     * @return array<string, mixed>
     */
    private function wasteCollections(): array
    {
        $next = $this->waste->nextCollections(new \DateTimeImmutable());

        return [
            'available' => $next['household'] !== null || $next['recycling'] !== null,
            'household' => $next['household'] ?? null,
            'recycling' => $next['recycling'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reminders(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT title, message, next_due_at FROM notification_reminder WHERE enabled = 1 AND next_due_at IS NOT NULL ORDER BY next_due_at LIMIT 10',
        );
        $zone = new \DateTimeZone('Europe/Paris');
        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'title' => $row['title'],
                'message' => $row['message'],
                'nextDueAt' => (new \DateTimeImmutable($row['next_due_at'], new \DateTimeZone('UTC')))->setTimezone($zone)->format('d/m/Y H:i'),
            ];
        }

        return ['available' => $list !== [], 'reminders' => $list];
    }

    /**
     * Historique des relevés enregistrés en base (tables *_stat), par
     * opposition aux outils qui lisent le snapshot KeyValue de la valeur
     * actuelle : agrégats sur une fenêtre de jours, plus une série quotidienne
     * quand le résultat ne porte que sur une seule série.
     *
     * Lecture en SQL brut (comme les rappels ci-dessus) plutôt qu'en entités :
     * ces tables enregistrent un relevé par changement (production solaire
     * toutes les minutes), soit des dizaines de milliers de lignes pour la
     * fenêtre maximale — les agrégats seuls sont nécessaires ici, et seules
     * quelques colonnes sont utiles.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function measurementsHistory(array $args): array
    {
        $source = is_string($args['source'] ?? null) ? mb_strtolower(trim($args['source'])) : '';
        if (!in_array($source, self::HISTORY_SOURCES, true)) {
            return ['available' => false, 'reason' => 'source inconnue', 'sources' => self::HISTORY_SOURCES];
        }

        $days = is_numeric($args['days'] ?? null) ? (int) $args['days'] : self::HISTORY_DEFAULT_DAYS;
        $days = max(1, min(self::HISTORY_MAX_DAYS, $days));
        $since = (new \DateTimeImmutable())->sub(new \DateInterval(sprintf('P%dD', $days)));
        $room = is_string($args['room'] ?? null) ? trim($args['room']) : null;

        $data = match ($source) {
            'room_temperature' => $this->roomTemperatureHistory($since, $room),
            'solar_production' => $this->solarHistory($since),
            'water_heater' => $this->waterHeaterHistory($since),
            'fuel_prices' => $this->fuelHistory($since),
        };

        return ['source' => $source, 'days' => $days] + $data;
    }

    /**
     * Températures passées des pièces (table heating_stat) : min/max/moyenne,
     * part des relevés en chauffe et consommation des actionneurs ; série
     * quotidienne quand une seule pièce est concernée.
     *
     * @return array<string, mixed>
     */
    private function roomTemperatureHistory(\DateTimeImmutable $since, ?string $room): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT entity_id, ts, temperature, energy_kwh, hvac_action FROM heating_stat WHERE ts >= ? ORDER BY ts',
            [$since->format('Y-m-d H:i:s')],
        );
        if ($rows === []) {
            return ['available' => false, 'reason' => 'aucun relevé sur la période'];
        }

        $names = [];
        $snapshot = $this->keyValues->getValue(KeyValueKey::Heating);
        foreach (is_array($snapshot['rooms'] ?? null) ? $snapshot['rooms'] : [] as $entry) {
            if (is_string($entry['entityId'] ?? null) && is_string($entry['name'] ?? null)) {
                $names[$entry['entityId']] = $entry['name'];
            }
        }

        $series = [];
        foreach ($rows as $row) {
            $entityId = (string) ($row['entity_id'] ?? '');
            if ($entityId !== '') {
                $series[$entityId][] = $row;
            }
        }
        ksort($series);

        $rooms = [];
        foreach ($series as $entityId => $samples) {
            $name = $names[$entityId] ?? $entityId;
            if ($room !== null && mb_strtolower($name) !== mb_strtolower($room)) {
                continue;
            }

            $temperatures = [];
            $daily = [];
            $heatingSamples = 0;
            $previousEnergy = null;
            $consumedKwh = 0.0;
            foreach ($samples as $sample) {
                if (($sample['hvac_action'] ?? null) === 'heating') {
                    $heatingSamples++;
                }
                // Compteur cumulatif : la consommation est la somme des hausses.
                $energy = $sample['energy_kwh'] === null ? null : (float) $sample['energy_kwh'];
                if ($energy !== null) {
                    if ($previousEnergy !== null && $energy > $previousEnergy) {
                        $consumedKwh += $energy - $previousEnergy;
                    }
                    $previousEnergy = $energy;
                }
                if ($sample['temperature'] === null) {
                    continue;
                }
                $temperature = (float) $sample['temperature'];
                $temperatures[] = $temperature;
                $daily[$this->dayLabel(new \DateTimeImmutable((string) $sample['ts']))][] = $temperature;
            }
            if ($temperatures === []) {
                continue;
            }

            $rooms[] = [
                'name' => $name,
                'minTemperature' => min($temperatures),
                'maxTemperature' => max($temperatures),
                'avgTemperature' => round(array_sum($temperatures) / count($temperatures), 1),
                'heatingPercent' => round(100 * $heatingSamples / count($samples), 1),
                'consumedKwh' => round($consumedKwh, 2),
                'readings' => count($samples),
                'daily' => $this->dailyTemperatureAggregates($daily),
            ];
        }

        if ($rooms === []) {
            return [
                'available' => false,
                'reason' => $room !== null ? 'pièce inconnue ou sans relevé' : 'aucune pièce avec relevé',
                'knownRooms' => array_values($names),
            ];
        }
        // Plusieurs pièces : résumés seulement, la charge utile reste compacte.
        if (count($rooms) > 1) {
            foreach (array_keys($rooms) as $index) {
                unset($rooms[$index]['daily']);
            }
        }

        return ['available' => true, 'rooms' => array_values($rooms)];
    }

    /**
     * Production solaire passée (table solar_stat) : chaque ligne porte la
     * puissance d'un palier qui court jusqu'à son horodatage, d'où une énergie
     * par intégration (W × durée) regroupée par jour.
     *
     * @return array<string, mixed>
     */
    private function solarHistory(\DateTimeImmutable $since): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT ts, production FROM solar_stat WHERE ts >= ? ORDER BY ts',
            [$since->format('Y-m-d H:i:s')],
        );
        if ($rows === []) {
            return ['available' => false, 'reason' => 'aucun relevé sur la période'];
        }

        $daily = [];
        $totalKwh = 0.0;
        $peakWatts = null;
        $previousTs = null;
        $lastTs = null;
        $lastProduction = null;
        foreach ($rows as $row) {
            $production = (float) ($row['production'] ?? 0.0);
            $peakWatts = $peakWatts === null ? $production : max($peakWatts, $production);

            $ts = new \DateTimeImmutable((string) $row['ts']);
            if ($previousTs !== null) {
                $seconds = $ts->getTimestamp() - $previousTs;
                if ($seconds > 0 && $seconds <= self::SOLAR_MAX_STEP_SECONDS) {
                    $kwh = $production * $seconds / (self::SECONDS_PER_HOUR * 1000);
                    $totalKwh += $kwh;
                    $day = $this->dayLabel($ts);
                    $daily[$day] = ($daily[$day] ?? 0) + $kwh;
                }
            }
            $previousTs = $ts->getTimestamp();
            $lastTs = $ts;
            $lastProduction = $production;
        }

        $series = [];
        foreach ($daily as $date => $kwh) {
            $series[] = ['date' => $date, 'kwh' => round($kwh, 2)];
        }

        return [
            'available' => true,
            'totalKwh' => round($totalKwh, 2),
            'peakWatts' => $peakWatts,
            'readings' => count($rows),
            'lastReading' => [
                'productionWatts' => $lastProduction,
                'ts' => $this->timestampLabel($lastTs),
            ],
            'daily' => $series,
        ];
    }

    /**
     * Chauffe-eau passé (table water_heater_stat) : températures d'eau
     * min/max/moyenne, consommation électrique déduite du compteur cumulatif et
     * dernier état connu.
     *
     * @return array<string, mixed>
     */
    private function waterHeaterHistory(\DateTimeImmutable $since): array
    {
        $sinceValue = $since->format('Y-m-d H:i:s');
        $rows = $this->connection->fetchAllAssociative(
            'SELECT ts, wh, available40_degrees, heating_state, water_temperature, absence_mode FROM water_heater_stat WHERE ts >= ? ORDER BY ts',
            [$sinceValue],
        );
        if ($rows === []) {
            return ['available' => false, 'reason' => 'aucun relevé sur la période'];
        }
        // Le dernier relevé antérieur amorce le compteur cumulatif : sans lui,
        // une fenêtre qui ne contient qu'un relevé afficherait 0 kWh.
        $baseline = $this->connection->fetchAssociative(
            'SELECT wh FROM water_heater_stat WHERE ts < ? ORDER BY id DESC LIMIT 1',
            [$sinceValue],
        );

        $temperatures = [];
        $previousWh = is_array($baseline) && $baseline['wh'] !== null ? (int) $baseline['wh'] : null;
        $consumedKwh = 0.0;
        foreach ($rows as $row) {
            if ($row['water_temperature'] !== null) {
                $temperatures[] = (float) $row['water_temperature'];
            }
            // Compteur cumulatif : les baisses (remise à zéro) ne comptent pas.
            $wh = $row['wh'] === null ? null : (int) $row['wh'];
            if ($wh !== null) {
                if ($previousWh !== null && $wh > $previousWh) {
                    $consumedKwh += ($wh - $previousWh) / 1000;
                }
                $previousWh = $wh;
            }
        }

        $last = $rows[count($rows) - 1];

        return [
            'available' => $temperatures !== [],
            'minWaterTemperature' => $temperatures !== [] ? min($temperatures) : null,
            'maxWaterTemperature' => $temperatures !== [] ? max($temperatures) : null,
            'avgWaterTemperature' => $temperatures !== [] ? round(array_sum($temperatures) / count($temperatures), 1) : null,
            'consumedKwh' => round($consumedKwh, 2),
            'readings' => count($rows),
            'lastReading' => [
                'waterTemperature' => $last['water_temperature'] === null ? null : (float) $last['water_temperature'],
                'available40Degrees' => $last['available40_degrees'] === null ? null : (int) $last['available40_degrees'],
                'heating' => (bool) $last['heating_state'],
                'absenceMode' => (bool) $last['absence_mode'],
                'ts' => $this->timestampLabel(new \DateTimeImmutable((string) $last['ts'])),
            ],
        ];
    }

    /**
     * Prix des carburants passés (table fuel_stat) : premier et dernier prix de
     * la période, minimum et maximum par carburant.
     *
     * @return array<string, mixed>
     */
    private function fuelHistory(\DateTimeImmutable $since): array
    {
        $series = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT ts, type, price FROM fuel_stat WHERE ts >= ? ORDER BY ts',
            [$since->format('Y-m-d H:i:s')],
        ) as $row) {
            $type = $row['type'] === null ? null : (string) $row['type'];
            if ($type === null || $row['price'] === null) {
                continue;
            }
            $series[$type][] = $row;
        }
        if ($series === []) {
            return ['available' => false, 'reason' => 'aucun relevé sur la période'];
        }

        $fuels = [];
        foreach ($series as $type => $samples) {
            $prices = array_map(static fn (array $row): float => (float) $row['price'], $samples);
            $first = $samples[0];
            $last = $samples[count($samples) - 1];
            $fuels[] = [
                'fuel' => FuelType::tryFrom((string) $type)?->name ?? (string) $type,
                'firstPrice' => (float) $first['price'],
                'firstAt' => $this->timestampLabel(new \DateTimeImmutable((string) $first['ts'])),
                'lastPrice' => (float) $last['price'],
                'lastAt' => $this->timestampLabel(new \DateTimeImmutable((string) $last['ts'])),
                'minPrice' => min($prices),
                'maxPrice' => max($prices),
                'readings' => count($samples),
            ];
        }

        return ['available' => true, 'fuels' => $fuels];
    }

    /**
     * @param array<string, list<float>> $samples valeurs groupées par jour
     * @return list<array{date: string, min: float, max: float, avg: float}>
     */
    private function dailyTemperatureAggregates(array $samples): array
    {
        $daily = [];
        foreach ($samples as $date => $values) {
            $daily[] = [
                'date' => $date,
                'min' => min($values),
                'max' => max($values),
                'avg' => round(array_sum($values) / count($values), 1),
            ];
        }

        return $daily;
    }

    /** Jour local (Europe/Paris) d'un horodatage de relevé. */
    private function dayLabel(\DateTimeInterface $ts): string
    {
        return \DateTimeImmutable::createFromInterface($ts)
            ->setTimezone(new \DateTimeZone('Europe/Paris'))
            ->format('d/m/Y');
    }

    /** Date et heure locales (Europe/Paris) d'un horodatage de relevé. */
    private function timestampLabel(?\DateTimeInterface $ts): ?string
    {
        return $ts === null
            ? null
            : \DateTimeImmutable::createFromInterface($ts)
                ->setTimezone(new \DateTimeZone('Europe/Paris'))
                ->format('d/m/Y H:i');
    }

    /**
     * Recherche de produits : combine trois couches du serveur home (cf.
     * architecture/minichat-conception.md § pipeline shopping) — métamoteur Node/Chromium
     * (prix structurés), catégorie SearXNG « shopping » (AliExpress, Geizhals)
     * et restriction `site:` sur moteurs généraux (Fnac, Darty). Chaque couche
     * est best effort : une couche indisponible est listée dans "siteErrors"
     * sans faire échouer l'outil.
     *
     * @return array<string, mixed>
     */
    private function productSearch(string $query): array
    {
        if ($query === '') {
            return ['available' => false, 'reason' => 'requête vide'];
        }
        $products = [];
        $seenUrls = [];
        $siteErrors = [];
        $collect = function (array $product) use (&$products, &$seenUrls): void {
            $url = (string) ($product['url'] ?? '');
            if ($url === '' || mb_strlen($url) < 15 || isset($seenUrls[$url])) {
                return;
            }
            $seenUrls[$url] = true;
            $products[] = $product;
        };

        // 1. Métamoteur shopping (Node + Chromium headless) : prix structurés.
        try {
            $shopping = $this->middleware->shopping($query, self::SHOPPING_METASEARCH_SITES, 6);
            foreach ($shopping['results'] as $result) {
                if (!is_array($result)) {
                    continue;
                }
                $collect([
                    'site' => (string) ($result['site'] ?? ''),
                    'title' => mb_substr((string) ($result['title'] ?? ''), 0, 120),
                    'price' => $result['priceText'] ?? ($result['price'] ?? null),
                    'url' => (string) ($result['url'] ?? ''),
                ]);
            }
            foreach ($shopping['sites'] as $site) {
                if (is_array($site) && ($site['ok'] ?? false) === false) {
                    $siteErrors[] = ($site['site'] ?? '?').' indisponible';
                }
            }
        } catch (ChatMiddlewareException) {
            $siteErrors[] = 'métamoteur shopping indisponible';
        }

        // 2. Catégorie « shopping » SearXNG (AliExpress, Geizhals).
        try {
            foreach ($this->middleware->search($query, self::SHOPPING_MAX_PER_QUERY, null, 'fr-FR', self::SHOPPING_CATEGORY) as $result) {
                if (!is_array($result) || !is_string($result['url'] ?? null)) {
                    continue;
                }
                $collect([
                    'site' => parse_url($result['url'], PHP_URL_HOST) ?: '',
                    'title' => mb_substr((string) ($result['title'] ?? ''), 0, 120),
                    'price' => $this->priceFromSnippet((string) ($result['content'] ?? '')),
                    'url' => $result['url'],
                ]);
            }
        } catch (ChatMiddlewareException) {
            $siteErrors[] = 'catégorie shopping SearXNG indisponible';
        }

        // 3. Restriction `site:` sur moteurs généraux : titres et liens.
        foreach (self::SHOPPING_FALLBACK_SITES as $domain) {
            try {
                foreach ($this->middleware->search($query.' site:'.$domain, self::SHOPPING_MAX_PER_QUERY, null, 'fr-FR') as $result) {
                    if (!is_array($result) || !is_string($result['url'] ?? null)) {
                        continue;
                    }
                    $collect([
                        'site' => $domain,
                        'title' => mb_substr((string) ($result['title'] ?? ''), 0, 120),
                        'price' => $this->priceFromSnippet((string) ($result['content'] ?? '')),
                        'url' => $result['url'],
                    ]);
                }
            } catch (ChatMiddlewareException) {
                $siteErrors[] = $domain.' indisponible';
            }
        }

        if ($products === []) {
            return [
                'available' => false,
                'reason' => 'aucun produit trouvé',
                'siteErrors' => $siteErrors !== [] ? $siteErrors : null,
            ];
        }

        // Produits avec prix d'abord (comparaison utile), puis les autres.
        usort($products, static fn (array $a, array $b): int => ($b['price'] !== null ? 1 : 0) <=> ($a['price'] !== null ? 1 : 0));

        return [
            'available' => true,
            'products' => array_slice($products, 0, 14),
            'siteErrors' => $siteErrors !== [] ? $siteErrors : null,
        ];
    }

    /** Extrait un prix texte (ex. « 42,45€ ») d'un extrait de résultat SearXNG. */
    private function priceFromSnippet(string $snippet): ?string
    {
        return preg_match('/(\d{1,3}(?:[ \s]?\d{3})*,\d{2}\s?€)/u', $snippet, $m) === 1 ? $m[1] : null;
    }

    /**
     * Outil d'écriture unique : crée une règle de notification via le même
     * validateur que l'API admin (NotificationRuleManager::prepare). La règle
     * est active immédiatement et cible tous les appareils push actifs.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function createNotificationRule(array $args): array
    {
        $prepared = $this->ruleManager->prepare([
            'name' => $args['name'] ?? null,
            'title' => $args['title'] ?? null,
            'message' => $args['message'] ?? null,
            'source' => $args['source'] ?? null,
            'condition' => [
                'operator' => $args['operator'] ?? null,
                'threshold' => $args['threshold'] ?? null,
                'parameter' => $args['parameter'] ?? null,
            ],
            'repeatIntervalSeconds' => $args['repeat_interval_seconds'] ?? null,
            'enabled' => true,
            'targetAll' => true,
            'targets' => [],
        ]);
        $id = $this->ruleManager->save(null, $prepared, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

        return ['id' => $id, 'name' => $prepared['name']];
    }

    /**
     * Sources mesurables du système de notification, formatées pour le prompt
     * (le paramètre éventuel et les opérateurs valides sont listés).
     */
    private function ruleSourcesDescription(): string
    {
        $parts = [];
        foreach ($this->notificationSources->definitions() as $name => $definition) {
            $part = $name.' (« '.$definition['label'].' », opérateurs : '.implode('|', $definition['operators']).')';
            if (isset($definition['parameters']) && is_array($definition['parameters'])) {
                $part .= ' — parameter requis parmi : '.implode('|', array_keys($definition['parameters']));
            }
            $parts[] = $part;
        }

        return implode(' ; ', $parts);
    }
}
