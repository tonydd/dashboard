<?php

namespace App\Service\Solar;

use App\Enum\KeyValueKey;
use App\Exception\ChatMiddlewareException;
use App\Repository\KeyValueRepository;
use App\Service\Chat\ChatMiddlewareClient;
use App\Service\DashboardFeedService;
use Psr\Log\LoggerInterface;

/**
 * Prévision solaire journalière : une exécution par jour avant le lever du
 * soleil (04:45, message SolarForecastAdviceMessage routé sur async).
 *
 * Chaîne : modèle physique de ciel clair (SolarClearSkyModel) × ratio
 * empirique PR_clear (meilleure journée observée / ciel clair sur 14 jours)
 * × atténuation nuages/plui (OpenWeatherMap One Call 3.0), puis correction
 * bornée [0.6, 1.4] par facteur, demandée au LLM local (research-middleware,
 * profil « local », jamais Mistral). La base physique porte la précision ; le
 * LLM ne peut que la corriger dans une bande étroite, et une réponse hors
 * bornes est rejetée en entier (jamais clamée en silence).
 *
 * Dégradations explicites, jamais d'exception pour elles : météo
 * indisponible → payload available:false ; LLM injoignable → source
 * « baseline » ; LLM invalide → « baseline_llm_rejected ». Le handler ne doit
 * pas se faire retenter par Messenger sur ces cas (un appel LLM dure 5 min).
 *
 * Le system prompt est une constante (règle de cache KV, docs/PROMPT_CACHE.md) :
 * tout ce qui varie va dans le message user, le contrat JSON en toute fin.
 */
final readonly class SolarForecastAdviceService
{
    private const HORIZON_DAYS = 4;

    private const HISTORY_DAYS = 14;

    private const LLM_TIMEOUT_SECONDS = 300;

    private const LLM_MAX_TOKENS = 2048;

    /** Identifiant du modèle renvoyé dans le payload (jamais un secret). */
    private const LLM_MODEL = 'local';

    private const FACTOR_MIN = 0.6;

    private const FACTOR_MAX = 1.4;

    /** Ratio ciel clair par défaut quand l'historique est trop court. */
    private const PR_CLEAR_DEFAULT = 0.70;

    private const PR_CLEAR_MIN = 0.35;

    private const PR_CLEAR_MAX = 1.00;

    /** Jour exploitable pour calibrer PR_clear : ciel clair ≥ 1 kWh. */
    private const PR_CLEAR_MIN_DAY_KWH = 1.0;

    /** Sous ce nombre de jours exploitables, PR_clear vaut la valeur par défaut. */
    private const PR_CLEAR_MIN_DAYS = 5;

    private const CLOUD_ATTENUATION = 0.75;

    private const RAIN_ATTENUATION = 0.15;

    /** Plafond absolu : aucune prévision ne dépasse le ciel clair. */
    private const CEILING_RATIO = 1.05;

    private const COMMENT_MAX_LENGTH = 300;

    /** Fenêtre « même période l'an dernier » : [today−372 j, today−358 j]. */
    private const LAST_YEAR_FROM_OFFSET = 372;

    private const LAST_YEAR_TO_OFFSET = 358;

    /** System prompt constant (aucune valeur variable : cache KV llama.cpp). */
    private const SYSTEM_PROMPT = <<<'PROMPT'
        Tu es un analyste de production photovoltaïque pour une installation résidentielle
        située à 48,94 N / 7,88 E (4,25 kWc, inclinaison 35°, azimut 0 = plein sud).
        On te donne une prévision de référence calculée par un modèle physique, puis
        l'historique de production réelle et la météo prévue. Ta seule tâche est de
        fournir un facteur de correction par jour, entre 0.6 et 1.4, à appliquer à la
        prévision de référence. Un ciel couvert, de la pluie ou un ciel de neige
        justifie un facteur plus bas ; un ciel clair et froid un facteur proche de 1.
        Réponds uniquement avec un objet JSON, sans texte autour, sans balise de code.
        PROMPT;

    private SolarClearSkyModel $clearSky;

    public function __construct(
        private DashboardFeedService $feeds,
        private SolarDailyEnergy $energy,
        private SolarCapacityResolver $capacity,
        private KeyValueRepository $keyValues,
        private ChatMiddlewareClient $llm,
        private LoggerInterface $logger,
        private string $appTimezone,
        private string $openWeatherLat,
        private string $openWeatherLon,
        private float $solarForecastDeclination,
        private int $solarForecastAzimuth,
    ) {
        // Le modèle ciel clair prend des scalaires (même règle de repli que
        // SolarForecastService::coordinates()) : construit ici plutôt que
        // déclaré dans services.yaml, tous ces paramètres étant déjà bindés.
        $this->clearSky = new SolarClearSkyModel(
            (float) $this->openWeatherLat,
            (float) $this->openWeatherLon,
            $this->solarForecastDeclination,
            $this->solarForecastAzimuth,
        );
    }

    /**
     * Chaîne complète : météo → historique → base physique → LLM → KeyValue.
     * Ne lève pas d'exception pour les dégradations attendues (météo, LLM) ;
     * seules une panne de base ou un bug sont propagés.
     *
     * @param bool $dryRun true : calcule et retourne le payload sans écrire
     * @return array<string, mixed>|null null quand la prévision est impossible (météo indisponible)
     */
    public function update(bool $dryRun = false): ?array
    {
        $context = $this->buildContext();
        if ($context === null) {
            $this->markUnavailable('weather');

            return null;
        }

        $factors = null;
        $comment = '';
        $rejected = false;
        $llm = $this->askFactors($context, $factors, $comment, $rejected);

        $payload = $this->assemblePayload($context, $factors, $comment, $rejected, $llm);
        if (!$dryRun) {
            $this->keyValues->setValue(KeyValueKey::SolarForecastAdvice, $payload);
        }

        return $payload;
    }

    /**
     * Messages qui seraient envoyés au LLM (commande --show-prompt) : le
     * contexte est calculé, l'appel LLM non.
     *
     * @return array<int, array{role: string, content: string}>|null null si la météo est indisponible
     */
    public function buildPrompt(): ?array
    {
        $context = $this->buildContext();
        if ($context === null) {
            return null;
        }

        return $this->buildMessages($context);
    }

    /**
     * Payload indisponible (météo en panne) : même forme que
     * SolarForecastService::markUnavailable(), sans réécriture en boucle.
     */
    public function markUnavailable(string $reason): void
    {
        $current = $this->keyValues->getValue(KeyValueKey::SolarForecastAdvice);
        if (is_array($current) && ($current['available'] ?? null) === false) {
            return;
        }

        $this->keyValues->setValue(KeyValueKey::SolarForecastAdvice, [
            'ts' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'available' => false,
            'source' => 'none',
            'error' => $reason,
        ]);
    }

    /**
     * Contexte de calcul : météo, kWp, historique, PR_clear et jours à prévoir
     * avec leur base. null quand la météo est indisponible.
     *
     * @return array<string, mixed>|null
     */
    private function buildContext(): ?array
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone($this->appTimezone));
        $weather = $this->feeds->weather();
        if ($weather === null) {
            return null;
        }

        $capacity = $this->capacity->resolve();
        $kwp = $capacity['kwp'];
        $today = $now->setTime(0, 0);

        $history = $this->energy->dailyTotals(
            $today->modify('-'.self::HISTORY_DAYS.' days'),
            $today->modify('-1 day'),
        );
        if ($history === []) {
            // Collecte muette (collecteur arrêté) : la prévision part de la
            // seule base physique, PR_clear vaut sa valeur par défaut.
            $this->logger->warning('Prévision solaire : aucun historique de production, PR_clear par défaut.');
        }
        $yesterdayKwh = $this->energy->observedDay($today->modify('-1 day'));
        $lastYear = $this->energy->dailyTotals(
            $today->modify('-'.self::LAST_YEAR_FROM_OFFSET.' days'),
            $today->modify('-'.self::LAST_YEAR_TO_OFFSET.' days'),
        );

        $historyRows = [];
        $ratios = [];
        foreach ($history as $date => $kwh) {
            $clearSkyKwh = $this->clearSkyKwh((string) $date, $kwp);
            $historyRows[] = ['date' => (string) $date, 'kwh' => round($kwh, 1), 'clearSkyKwh' => round($clearSkyKwh, 1)];
            if ($clearSkyKwh >= self::PR_CLEAR_MIN_DAY_KWH) {
                $ratios[] = $kwh / $clearSkyKwh;
            }
        }
        // Maximum (et non moyenne) : sans archive météo historique, la
        // meilleure journée observée est le proxy d'une journée ciel clair.
        $prClear = count($ratios) >= self::PR_CLEAR_MIN_DAYS
            ? max(self::PR_CLEAR_MIN, min(self::PR_CLEAR_MAX, max($ratios)))
            : self::PR_CLEAR_DEFAULT;

        $lastYearRows = [];
        foreach ($lastYear as $date => $kwh) {
            $lastYearRows[] = ['date' => (string) $date, 'kwh' => round($kwh, 1), 'clearSkyKwh' => round($this->clearSkyKwh((string) $date, $kwp), 1)];
        }

        $days = [];
        for ($i = 0; $i < self::HORIZON_DAYS; $i++) {
            $dateStr = $today->modify('+'.((int) $i).' days')->format('Y-m-d');
            $clearSkyKwh = $this->clearSkyKwh($dateStr, $kwp);
            [$clouds, $pop] = $this->weatherFactors($weather, $dateStr);
            $baseline = $clearSkyKwh * $prClear
                * (1 - self::CLOUD_ATTENUATION * $clouds ** 3)
                * (1 - self::RAIN_ATTENUATION * $pop);
            $days[] = [
                'date' => $dateStr,
                'kwh' => 0.0,
                'baselineKwh' => round(max(0.0, $baseline), 1),
                'clearSkyKwh' => round($clearSkyKwh, 1),
                'clouds' => round($clouds, 2),
                'pop' => round($pop, 2),
                'factor' => null,
            ];
        }

        return [
            'now' => $now,
            'today' => $today,
            'kwp' => $kwp,
            'kwpEstimated' => $capacity['estimated'],
            'prClear' => $prClear,
            'days' => $days,
            'history' => $historyRows,
            'lastYear' => $lastYearRows,
            'yesterday' => $yesterdayKwh,
        ];
    }

    private function clearSkyKwh(string $date, float $kwp): float
    {
        $day = new \DateTimeImmutable($date.'T00:00:00', new \DateTimeZone($this->appTimezone));

        return $this->clearSky->clearSkyKwhPerKwp($day) * $kwp;
    }

    /**
     * Couverture nuageuse [0,1] et probabilité de pluie [0,1] d'une journée :
     * moyenne des entrées hourly entre lever et coucher quand la fenêtre
     * horaire couvre la journée, sinon clouds/100 du jour daily. Journée
     * absente de la météo → ciel dégagé (0, 0).
     *
     * @param array<string, mixed> $weather
     * @return array{0: float, 1: float}
     */
    private function weatherFactors(array $weather, string $dateStr): array
    {
        $appTz = new \DateTimeZone($this->appTimezone);
        $daily = null;
        foreach ($weather['daily'] ?? [] as $entry) {
            if (!is_array($entry) || !isset($entry['dt'])) {
                continue;
            }
            $entryDate = (new \DateTimeImmutable('@'.(int) $entry['dt']))->setTimezone($appTz)->format('Y-m-d');
            if ($entryDate === $dateStr) {
                $daily = $entry;
                break;
            }
        }
        if ($daily === null) {
            return [0.0, 0.0];
        }

        $pop = isset($daily['pop']) ? max(0.0, min(1.0, (float) $daily['pop'])) : 0.0;
        $sunrise = (int) ($daily['sunrise'] ?? 0);
        $sunset = (int) ($daily['sunset'] ?? 0);

        $sum = 0.0;
        $count = 0;
        if ($sunrise > 0 && $sunset > 0) {
            foreach ($weather['hourly'] ?? [] as $hour) {
                if (!is_array($hour) || !isset($hour['dt'], $hour['clouds'])) {
                    continue;
                }
                $dt = (int) $hour['dt'];
                if ($dt >= $sunrise && $dt <= $sunset) {
                    $sum += (float) $hour['clouds'];
                    ++$count;
                }
            }
        }
        if ($count > 0) {
            $clouds = max(0.0, min(1.0, ($sum / $count) / 100));
        } else {
            $clouds = isset($daily['clouds']) ? max(0.0, min(1.0, (float) $daily['clouds'] / 100)) : 0.0;
        }

        return [$clouds, $pop];
    }

    /**
     * Appel LLM et validation tout-ou-rien des facteurs. Ne lève jamais :
     * toute dégradation revient en valeurs nulles + raison courte.
     *
     * @param array<string, mixed> $context
     * @param array<string, float>|null $factors
     * @param bool $rejected true quand le modèle a répondu mais que la réponse est invalide
     * @return array{attempted: bool, ok: bool, durationMs: int, error: ?string}
     */
    private function askFactors(array $context, ?array &$factors, string &$comment, bool &$rejected): array
    {
        $llm = ['attempted' => true, 'ok' => false, 'durationMs' => 0, 'error' => null];
        $messages = $this->buildMessages($context);
        $startedAt = microtime(true);

        try {
            $answer = $this->llm->chat($messages, self::LLM_MAX_TOKENS, 0.1, null, self::LLM_TIMEOUT_SECONDS);
        } catch (ChatMiddlewareException $e) {
            $llm['error'] = substr($e->getMessage(), 0, 120);
            $this->logger->warning('Prévision solaire : LLM local indisponible, base physique seule.', ['reason' => $llm['error']]);

            return $llm;
        } catch (\Throwable $e) {
            $llm['error'] = $e::class;
            $this->logger->warning('Prévision solaire : appel LLM inattendu, base physique seule.', ['reason' => $llm['error']]);

            return $llm;
        }
        $llm['durationMs'] = (int) round((microtime(true) - $startedAt) * 1000);

        $expectedDates = array_column($context['days'], 'date');
        $error = null;
        $parsed = $this->parseAnswer($answer, $expectedDates, $error);
        if ($parsed === null) {
            $rejected = true;
            $llm['error'] = $error;
            $this->logger->warning('Prévision solaire : réponse LLM rejetée, base physique seule.', ['reason' => $error]);

            return $llm;
        }

        [$factors, $comment] = $parsed;
        $llm['ok'] = true;

        return $llm;
    }

    /**
     * Extrait et valide la réponse du modèle : retire les balises de code,
     * extrait le premier objet JSON, exige chaque date attendue avec un
     * facteur numérique dans [FACTOR_MIN, FACTOR_MAX]. Le commentaire est
     * tronqué, jamais rejecteur.
     *
     * @param list<string> $expectedDates
     * @return array{0: array<string, float>, 1: string}|null
     */
    private function parseAnswer(string $answer, array $expectedDates, ?string &$error): ?array
    {
        $stripped = str_replace(['```json', '```'], '', $answer);
        if (preg_match('/\{.*\}/s', $stripped, $matches) !== 1) {
            $error = 'aucun objet JSON dans la réponse';

            return null;
        }
        try {
            $data = json_decode($matches[0], true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $error = 'JSON invalide';

            return null;
        }
        if (!is_array($data) || !is_array($data['facteurs'] ?? null)) {
            $error = 'champ « facteurs » manquant';

            return null;
        }
        $factors = [];
        foreach ($expectedDates as $date) {
            $value = $data['facteurs'][$date] ?? null;
            if (!is_numeric($value)) {
                $error = 'facteur manquant ou non numérique pour '.$date;

                return null;
            }
            $factor = (float) $value;
            if ($factor < self::FACTOR_MIN || $factor > self::FACTOR_MAX) {
                $error = 'facteur hors ['.self::FACTOR_MIN.', '.self::FACTOR_MAX.'] pour '.$date;

                return null;
            }
            $factors[$date] = $factor;
        }

        $comment = '';
        if (isset($data['commentaire']) && is_string($data['commentaire'])) {
            $comment = mb_substr(trim($data['commentaire']), 0, self::COMMENT_MAX_LENGTH);
        }

        return [$factors, $comment];
    }

    /**
     * Messages LLM : system constant (constante de classe), user variable se
     * terminant par le contrat JSON (règle de cache KV, docs/PROMPT_CACHE.md —
     * l'injection de contexte côté middleware touche le premier message system,
     * le contrat en fin de user survit).
     *
     * @param array<string, mixed> $context
     * @return array<int, array{role: string, content: string}>
     */
    private function buildMessages(array $context): array
    {
        $lines = ['Date du jour : '.$context['today']->format('Y-m-d')];
        $lines[] = 'Jours à prévoir :';
        $lines[] = '| date | référence kWh | ciel clair kWh | nuages % | pluie % |';
        foreach ($context['days'] as $day) {
            $lines[] = sprintf(
                '| %s | %.1f | %.1f | %d | %d |',
                $day['date'],
                $day['baselineKwh'],
                $day['clearSkyKwh'],
                (int) round($day['clouds'] * 100),
                (int) round($day['pop'] * 100),
            );
        }

        $lines[] = self::HISTORY_DAYS.' derniers jours (production réelle) :';
        $lines[] = '| date | observé kWh | ciel clair kWh | ratio |';
        foreach ($context['history'] as $row) {
            $ratio = $row['clearSkyKwh'] > 0 ? sprintf('%.2f', $row['kwh'] / $row['clearSkyKwh']) : '—';
            $lines[] = sprintf('| %s | %.1f | %.1f | %s |', $row['date'], $row['kwh'], $row['clearSkyKwh'], $ratio);
        }

        $lines[] = 'Même période l\'an dernier :';
        $lines[] = '| date | observé kWh | ciel clair kWh |';
        if ($context['lastYear'] === []) {
            $lines[] = '(aucune donnée)';
        } else {
            foreach ($context['lastYear'] as $row) {
                $lines[] = sprintf('| %s | %.1f | %.1f |', $row['date'], $row['kwh'], $row['clearSkyKwh']);
            }
        }

        $lines[] = 'Format de réponse attendu, pour exactement les dates ci-dessus :';
        $lines[] = '{"facteurs": {"YYYY-MM-DD": 1.05}, "commentaire": "une phrase en français"}';

        return [
            ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
            ['role' => 'user', 'content' => implode("\n", $lines)],
        ];
    }

    /**
     * Payload stocké (schéma documenté dans docs/SOLAR_FORECAST.md) : énergies
     * en kWh arrondies au dixième, facteurs au centième, plafond
     * clearSky × CEILING_RATIO et plancher 0.0 sur chaque kwh.
     *
     * @param array<string, mixed> $context
     * @param array<string, float>|null $factors
     * @return array<string, mixed>
     */
    private function assemblePayload(array $context, ?array $factors, string $comment, bool $rejected, array $llm): array
    {
        foreach ($context['days'] as &$day) {
            $factor = $factors[$day['date']] ?? null;
            $day['factor'] = $factor !== null ? round($factor, 2) : null;
            $kwh = $factor !== null ? $day['baselineKwh'] * $factor : $day['baselineKwh'];
            $kwh = min($kwh, $day['clearSkyKwh'] * self::CEILING_RATIO);

            $day['kwh'] = round(max(0.0, $kwh), 1);
        }
        unset($day);

        $payload = [
            'ts' => (new \DateTimeImmutable('now', new \DateTimeZone($this->appTimezone)))->format(\DateTimeInterface::ATOM),
            'available' => true,
            'source' => $factors !== null ? 'llm' : ($rejected ? 'baseline_llm_rejected' : 'baseline'),
            'model' => self::LLM_MODEL,
            'comment' => $comment,
            'params' => [
                'kwp' => $context['kwp'],
                'tilt' => $this->solarForecastDeclination,
                'azimuth' => $this->solarForecastAzimuth,
                'prClear' => round($context['prClear'], 2),
                'historyDays' => self::HISTORY_DAYS,
            ],
            'days' => $context['days'],
            'llm' => $llm,
        ];

        if (is_float($context['yesterday'])) {
            $payload['yesterday'] = [
                'date' => $context['today']->modify('-1 day')->format('Y-m-d'),
                'kwh' => round($context['yesterday'], 1),
                'clearSkyKwh' => round($this->clearSkyKwh($context['today']->modify('-1 day')->format('Y-m-d'), $context['kwp']), 1),
            ];
        }
        $payload['history'] = $context['history'];
        $payload['lastYear'] = $context['lastYear'];

        return $payload;
    }
}