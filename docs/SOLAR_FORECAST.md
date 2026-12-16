# Prévision solaire journalière (base physique + LLM local)

Calculée **une fois par jour avant le lever du soleil** (04:45), cette prévision
remplace l'appel horaire à `forecast.solar` (repli quotidien désormais, 04:30)
et alimente le widget « Solaire » du `/tablet` : prévision du jour en kWh et
production de la veille.

- Service : `symfony/src/Service/Solar/SolarForecastAdviceService`
- État : `KeyValueKey::SolarForecastAdvice` (payload documenté plus bas)
- Endpoint : `GET /api/solar/forecast/advice` (voir `docs/API_BACKEND.md`)
- Commande de relance : `app:solar:forecast:advice` (voir plus bas)

## Flux

```
04:30  SolarForecastMessage        → repli forecast.solar (SolarForecastService, Wh)
04:45  SolarForecastAdviceMessage  → transport async → SolarForecastAdviceService
                                     ├─ SolarDailyEnergy      (solar_stat → kWh/jour, jours de Paris)
                                     ├─ SolarClearSkyModel    (physique : kWh/m²/jour sur plan incliné)
                                     ├─ DashboardFeedService::weather()  (OpenWeatherMap One Call 3.0)
                                     ├─ SolarCapacityResolver (kWp, partagé avec forecast.solar)
                                     ├─ base = ciel clair × PR_clear × f(nuages) × f(pluie)
                                     ├─ ChatMiddlewareClient::chat (facteurs 0.6–1.4, JSON)
                                     └─ KeyValueKey::SolarForecastAdvice
tablet : premier rendu Twig depuis KeyValue + rafraîchissement JS toutes les 15 min
```

Le message part sur le transport `async` (routage `messenger.yaml`) : un appel
LLM de plusieurs minutes dans le worker `scheduler` séquentiel ferait sauter
les ticks d'autres tâches. Le handler **ne lève pas** d'exception sur les
dégradations attendues (le transport retenterait un appel LLM inutilement).

## Intégration de `solar_stat` (`SolarDailyEnergy`)

`solar_stat.ts` est stocké en **UTC** (vérifié le 2026-12-16 sur la base de dev :
les pics de production tombent vers 11-12 h UTC ≈ midi solaire de Paris —
2026-12-07 à 11:39, 2026-12-08 à 12:03 — et MySQL `NOW() = UTC_TIMESTAMP()`).
Constante `STORAGE_TIMEZONE` de `SolarDailyEnergy` ; si un jour le fuseau change,
seule cette constante bouge.

`SolarService::recordProduction()` fusionne les valeurs identiques consécutives
(elle avance le `ts` de la ligne existante au lieu d'insérer un doublon) : une
ligne signifie « cette valeur était encore courante à `ts` ». L'intégration est
donc un **intervalle arrière** — chaque ligne couvre `[ts_précédent, ts]` avec
sa propre valeur — avec un plafond d'intervalle de 1800 s
(`MAX_SAMPLE_INTERVAL_SECONDS`) : une période de puissance stable produit une
seule ligne longue (elle doit compter), un trou de collecte (nuit, collecteur
arrêté) ne produit rien d'imputable. Les journées sans échantillon sont
**absentes** des totaux (jamais un 0 rempli). Garde-fou : 40 jours max par
requête (`MAX_RANGE_DAYS`). Index `idx_solar_stat_ts` sur `ts`
(migration `Version20261216094500`).

## Modèle de base (physique)

`SolarClearSkyModel` (pur, sans I/O) : déclinaison de Spencer, intégration au
pas de 0.25° d'angle horaire (1 minute), irradiance globale horizontale de
Haurwitz `GHI = 1098 · sU · exp(−0.057 / sU)` W/m², fraction diffuse fixe 20 %,
transposition isotrope vers le plan des modules :

```
POA = DNI · max(0, cosAOI) + Hd · (1 + cosβ) / 2
```

Le piège unique et silencieux du modèle est la correspondance **angle/durée** :
`$stepDeg` degrés d'angle horaire = `$stepDeg / 15` heures. Les ancres de test
(lat 48.9374463, inclinaison 35°, azimut 0) le détectent :

| Jour | kWh/m²/jour (POA) | Longueur du jour |
|---|---|---|
| 2026-06-21 | 8.08 | 15.98 h |
| 2026-12-21 | 3.48 | 8.02 h |
| 2026-03-20 | 6.56 | — |

Invariant testé : inclinaison 0 ⇒ le POA se réduit exactement au GHI intégré.

**Le modèle n'est pas absolu** : son optimisme (juin ≈ 8 kWh/m²/j contre
≈ 6-7 observés, décembre ≈ 3.5 contre ≈ 1.5-2) est absorbé a posteriori par
`PR_clear`. Ne pas « corriger » le modèle empiriquement dans le code.

### PR_clear

Ratio empirique de performance ciel clair sur les `HISTORY_DAYS = 14` derniers
jours : pour chaque jour avec `ciel clair ≥ 1.0 kWh`, ratio
`observé / ciel clair` ; `PR_clear` = **maximum** des ratios, borné
`[0.35, 1.00]` ; **0.70** par défaut sous 5 jours exploitables.

Le maximum (et non la moyenne ou un percentile) : sans archive météo historique,
la meilleure journée observée est le proxy d'une journée ciel clair. Conséquence
documentée : une période entièrement nuageuse sous-estime `PR_clear` et donc la
prévision — c'est accepté, pas corrigé dans le code.

### Base d'un jour prévu

```
baseline = ciel clair(kWh/m²) × kWp × PR_clear × (1 − 0.75·nuages³) × (1 − 0.15·pluie)
```

- `nuages` : moyenne des entrées `hourly[].clouds/100` entre lever et coucher
  du jour quand la fenêtre horaire One Call le couvre, sinon `daily[].clouds/100` ;
- `pluie` : `daily[].pop` (0..1) ;
- `kWp` : `SolarCapacityResolver` — `SOLAR_FORECAST_KWP` si > 0, sinon
  `ceil(maxProduction/1000 / 0.25) × 0.25` (plancher 0.5), **le même resolver
  que `SolarForecastService`** : les deux prévisions ne peuvent pas diverger
  sur la taille de l'installation.

## Contrat LLM

Un seul appel par jour (`ChatMiddlewareClient::chat`, profil `local`,
`maxTokens 2048`, `temperature 0.1`, `level: null`, timeout 300 s — jamais
Mistral/cloud). Le `system` prompt est une **constante** de classe
(`SYSTEM_PROMPT`, aucune valeur variable : règle de cache KV,
`docs/PROMPT_CACHE.md`) ; tout ce qui varie va dans le message `user`
(tableaux date/référence/historique/météo), le contrat JSON étant répété en
toute fin du message `user` (l'injection de contexte côté middleware ne touche
que le premier message `system`).

Réponse attendue :

```json
{"facteurs": {"YYYY-MM-DD": 1.05}, "commentaire": "une phrase en français"}
```

Validation **tout-ou-rien** : balises de code retirées, premier objet `{…}`
extrait, chaque date attendue présente avec un facteur numérique dans
`[0.6, 1.4]`. Une seule anomalie ⇒ réponse rejetée en entier (jamais clamée ou
moyennée en silence) ; `commentaire` tronqué à 300 caractères, jamais
rejecteur.

### Modes de dégradation

| Situation | `source` | `available` | Effet |
|---|---|---|---|
| Tous les facteurs valides | `llm` | `true` | `kwh = baseline × facteur` |
| Réponse hors bornes / prose / JSON invalide | `baseline_llm_rejected` | `true` | base seule, `llm.error` = raison courte |
| Middleware 409/503/injoignable/timeout | `baseline` | `true` | base seule, warning loggué |
| Météo (OpenWeatherMap) injoignable | `none` | `false` | payload `{ts, available:false, source:"none", error:"weather"}` ; le widget retombe sur `forecast.solar` |

Aucun nombre LLM ne peut dépasser le plafond `ciel clair × 1.05` ; aucun `kwh`
négatif. Aucun secret, aucune URL, aucun token dans le payload ni les logs
(seulement `model`, durées, drapeaux booléens et raisons courtes).

## Payload (`KeyValueKey::SolarForecastAdvice`)

Énergies en **kWh** arrondies au dixième, ratios au centième. Schéma complet :
`docs/API_BACKEND.md` (§ `GET /api/solar/forecast/advice`). Le champ `history`
et `lastYear` sont portés dans le payload pour rendre la calibration auditable
sans nouvelle table.

## Planification

| Heure | Message | Rôle |
|---|---|---|
| 04:30 | `SolarForecastMessage` | repli `forecast.solar` (quota gratuit, un appel/jour) |
| 04:45 | `SolarForecastAdviceMessage` | prévision principale, transport `async` |

04:45 est avant le lever du soleil toute l'année à cette latitude (premier
lever ≈ 05:40 en juin), après la bascule de journée. Après un déploiement :
`docker compose restart messenger scheduler` (jamais de déploiement depuis un
agent).

## Relance manuelle (réglage du modèle local)

```
docker compose -f compose.yml exec php php bin/console app:solar:forecast:advice --dry-run --show-prompt
```

- `--show-prompt` : affiche les messages qui seraient envoyés au LLM, sans appel ;
- `--dry-run` : calcule et affiche le payload JSON sans écrire dans KeyValue ;
- sans option : calcule, appelle le LLM et écrit le payload.

En dev, la pile n'atteient généralement pas le middleware : la commande
exerce le chemin `baseline`. La météo doit être configurée
(`OPENWEATHERMAP_API_KEY` + coordonnées), sinon le payload est `available:false`.

## Boucle de précision

Chaque matin, comparer `days[0].kwh` (prévision de la veille faite à 04:45)
avec `yesterday.kwh` (production observée) : l'écart relatif donne une idée de
la justesse sans dashboard dédié. Les payloads `history`/`lastYear` stockés
permettent la même comparaison a posteriori. Suivis optionnels non implémentés :
re-jeu en milieu de journée, archive météo quotidienne pour calibrer sur de
vraies nuages historiques, vue de précision.

## Réglages

| Constante / env | Effet |
|---|---|
| `SOLAR_FORECAST_KWP` | kWp forcé (sinon estimation depuis la production max) |
| `SOLAR_FORECAST_DECLINATION` / `SOLAR_FORECAST_AZIMUT` | inclinaison/azimut des modules |
| `OPENWEATHERMAP_LAT/LON` | coordonnées (repli : maison, 48.9374463/7.8842704) |
| `HISTORY_DAYS` (14) | fenêtre de calibration `PR_clear` |
| `HORIZON_DAYS` (4) | jours prévus (widget : aujourd'hui seulement) |
| `FACTOR_MIN/MAX` (0.6/1.4) | bande de correction autorisée au LLM |
| `LLM_TIMEOUT_SECONDS` (300) | timeout de l'appel unique |
| `CLOUD_ATTENUATION` (0.75), `RAIN_ATTENUATION` (0.15) | pentes d'atténuation météo |
| `PR_CLEAR_DEFAULT/MIN/MAX` (0.70/0.35/1.00) | bornes du ratio empirique |

Tests ciblés : `tests/Service/Solar/SolarClearSkyModelTest.php` (ancres,
invariant tilt 0, longueurs de jour), `tests/Service/Solar/SolarDailyEnergyTest.php`
(intégration, base jetable), `tests/Service/Solar/SolarForecastAdviceServiceTest.php`
(6 scénarios d'orchestration), `tests/Controller/SolarForecastAdviceControllerTest.php`
(route + rendu widget). Suites complètes : CI uniquement.