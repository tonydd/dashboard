<?php

namespace App\Service\Chat;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\LocalTransportService;
use App\Service\NotificationRuleManager;
use App\Service\NotificationSources;
use App\Service\WasteCollectionService;
use Doctrine\DBAL\Connection;

/**
 * Outils du mode Assistant du Minichat : lecture des données réelles de la
 * maison (snapshots KeyValue + services de collecte) et création de règles de
 * notification (seul outil d'écriture, cible tous les appareils actifs).
 *
 * Les outils retournent une charge utile compacte (JSON) consommable par le
 * LLM dans ChatToolLoopService : chaque exécution renvoie
 * ['ok' => true, 'data' => …] ou ['ok' => false, 'error' => message] — une
 * donnée indisponible n'est jamais une erreur de la boucle.
 */
final readonly class ChatHomeToolsService
{
    public function __construct(
        private KeyValueRepository $keyValues,
        private LocalTransportService $transport,
        private WasteCollectionService $waste,
        private NotificationSources $notificationSources,
        private NotificationRuleManager $ruleManager,
        private Connection $connection,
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
