<?php

namespace App\Service\Chat;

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
 * maison (snapshots KeyValue + services de collecte), recherche de produits
 * (métamoteur shopping + SearXNG) et création de règles de notification
 * (seul outil d'écriture, cible tous les appareils actifs).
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
     * headless du serveur home, cf. docs/ARCHITECTURE.md) : prix structurés.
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
     * Recherche de produits : combine trois couches du serveur home (cf.
     * docs/ARCHITECTURE.md § pipeline shopping) — métamoteur Node/Chromium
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
