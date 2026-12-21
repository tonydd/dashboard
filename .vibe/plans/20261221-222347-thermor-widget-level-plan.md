# Plan — Widget chauffe-eau tablette : température + niveau de chauffe recalculé

- **Timestamp :** 2026-12-21 22:23 UTC
- **Project root :** `/home/anthony/Workspace/dashboard` (registry id `dashboard`)
- **Branch :** `main` — worktree : `symfony/assets/styles/tablet.css` modifié (non commité, ne pas toucher)
- **Status :** Draft — awaiting user approval
- **Choix utilisateur validé :** valeur principale = température mesurée, jauge de chauffe recalculée en % depuis les températures (fini le « 0 % » trompeur). Le V40 appareil reste visible sur la page admin comme estimation.

## 1. Objective and scope

### Desired outcome
Sur la tablette (`/tablet`), le widget chauffe-eau affiche aujourd'hui `round(V40 * 100 / 200)` : quand la température de l'eau passe sous ~40 °C, l'appareil Thermor rapporte `core:RemainingHotWaterState = 0` et le widget affiche « 0 % », donnant l'impression que le ballon est vide alors qu'il contient encore ~150-200 L d'eau à 38-40 °C (utilisable pour une douche).

Comportement cible :
- Valeur principale du widget = **température d'eau mesurée** (ex. « 38,5 °C »).
- Ligne de statut = **niveau de chauffe recalculé en %** à partir des températures (`heatPercent`), préfixé à l'état existant (en chauffe / Inactif / prochaine chauffe).
- Page admin `/ornithorynque/chauffe-eau` : affiche température, % recalculé, température cible, température de fond de cuve ; le V40 appareil est conservé mais présenté comme estimation.

### Non-goals
- Ne pas modifier la collecte Overkiz elle-même (fréquence, authentification, rate limiting).
- Ne pas utiliser `core:V40WaterVolumeEstimationState` (compteur cumulatif de consommation, `total_increasing`, déborde à 65536 — vérifié via pyoverkiz/HA) ni `core:NumberOfShowerRemainingState` (estimation appareil tout aussi conservative que le V40).
- Ne pas faire confiance à `modbuslink:DHWCapacityState` (150) comme dénominateur : sur les Thermor Malicio les états capacité/V40 rapportés sont connus pour être faux (Home Assistant issue #126948 : modèle 65 L rapporté 140 L). Le dénominateur 200 en dur disparaît au profit du calcul par températures.
- Pas de refactoring du reste du widget tablette ni des autres widgets.

### Acceptance criteria (observables)
1. Avec les données prod actuelles (milieu 38,5 °C, cible 50 °C), le widget tablette affiche « 38,5 °C » et un statut du type « ≈ 67 % · Inactif · … » au lieu de « 0 % ».
2. `GET /api/thermor` expose `waterTemperature`, `targetTemperature`, `bottomTemperature`, `heatPercent` (en plus des champs existants, inchangés).
3. Plus aucune occurrence du dénominateur 200 en dur pour le chauffe-eau (dashboard.js, stage.html.twig, WaterHeaterAdminController).
4. `heatPercent` vaut 100 quand la température atteinte la cible, 0 sous la référence froide, et n'est jamais affiché comme « 0 % » tant que l'eau est tiède (> ~20 °C).

## 2. Repository context and state

- Symfony 7 / PHP 8.4 (`symfony/`), templates Twig, JS vanilla (AssetMapper, pas de build Vite pour ces fichiers), tests PHPUnit + tests Node (`node --test`, fichiers `.cjs`).
- Instructions : `AGENTS.md` racine (règles critiques : KeyValue pour l'état, pas de secrets, doc maintenance), `docs/CONVENTIONS.md`, `docs/TESTING.md`.
- Worktree : `symfony/assets/styles/tablet.css` modifié non commité (travail utilisateur — à préserver, ne pas écraser).
- Chaîne de données vérifiée de bout en bout :
  `ScheduleProvider` (cron `*/15 * * * *`, `ThermorMessage`) → `ThermorHandler` → `ThermorService::update()` → `ThermorStateParser::extract()` → entité `WaterHeaterStat` → normalisée dans KeyValue `thermor` → `GET /api/thermor` (`ThermorController::__invoke`, session ROLE_VIEWER) → widget tablette (`stage.html.twig` + `dashboard.js:842-856`, rafraîchi toutes les 120 s) ; page admin via `WaterHeaterAdminController::currentReading()` qui relit la même KeyValue.

## 3. Existing implementation (verified facts)

### Mesures produit (prod, relevé 2026-12-21 21:15 UTC, lecture seule)
- KeyValue `thermor` : `waterTemperature: 38.5`, `available40Degrees: 0`, `heatingState: false`, `absenceMode: true`, `wh: 1943573`.
- Historique `water_heater_stat` (40 dernières lignes) : le V40 suit la température milieu et **s'effondre à 0 sous ~39,5-40 °C** (46 °C → 180 L ; 44 °C → 140 L ; 40,0 °C → 109 L ; 39,5 °C → 0 L ; 38,5 °C → 0 L).
- États Overkiz bruts du ballon (`thermorData.json` du conteneur scheduler, appareil `modbuslink:AtlanticDomesticHotWaterProductionMBLComponent`, NameState = MALICIO) :
  - parsés aujourd'hui : `core:HeatingStatusState`, `modbuslink:MiddleWaterTemperatureState` (38,5), `core:RemainingHotWaterState` (0), `modbuslink:DHWAbsenceModeState`, `core:ElectricEnergyConsumptionState` (device capteur séparé) ;
  - **non parsés mais disponibles** : `core:BottomTankWaterTemperatureState` (31), `core:TargetDHWTemperatureState` / `core:WaterTargetTemperatureState` (50), `modbuslink:DHWCapacityState` (150), `core:NumberOfShowerRemainingState` (0), `core:V40WaterVolumeEstimationState` (47726, compteur cumulatif — à ne pas utiliser).

### Code existant (fichiers et lignes)
- `symfony/src/Service/ThermorStateParser.php` — `extract()` retourne `heatingState`, `waterTemperature`, `V40Capacity`, `absenceMode`, `electricalConsumption` ;retourne `null` si un état requis manque.
- `symfony/src/Entity/WaterHeaterStat.php` — colonnes `ts`, `wh`, `available40Degrees`, `heatingState`, `waterTemperature`, `absenceMode` ; `currentValueKey()` = `KeyValueKey::Thermor`.
- `symfony/src/Service/ThermorService.php:336-372` — `update()` : dédoublonnage (compare les 5 mesures, sinon nouvelle ligne), persist, puis `keyValueRepository->setValue(..., $this->serializer->normalize($waterHeaterStat))`. Le serializer injecté est le serializer framework par défaut (ObjectNormalizer) : les getters de l'entité deviennent des clés JSON (vérifié : les clés normalisées actuelles correspondent aux getters).
- `symfony/assets/dashboard.js:842-856` — `refreshThermor` : `value.textContent = ${Math.round(data.available40Degrees * 100 / 200)} %` ; statut = en chauffe / Inactif · prochaine chauffe / chauffe à HH:MM / —.
- `symfony/templates/dashboard/stage.html.twig:71-83` — bloc `thermor-status` : `<p data-thermor-value>{{ ((thermor.available40Degrees * 100) / 200)|round }} %</p>` + `<small data-thermor-status>` (même logique côté serveur pour le premier rendu).
- `symfony/src/Controller/WaterHeaterAdminController.php:29,106-146` — `V40_FULL_LITERS = 200`, `currentReading()` calcule `v40Percent = round(v40Liters * 100 / 200)` borné 0-100.
- `symfony/templates/dashboard/water_heater.html.twig:28-30` — hero admin : `reading.v40Percent ~ ' %'` + « eau chaude disponible · X L à 40 °C » ; facts : température de l'eau, consommation, heures creuses, prochaine levée ; table d'historique (Date/Eau/V40/Cumul/Chauffe/Absence).
- `symfony/assets/dashboard.js:46-50` — helpers `formatNumber` / `formatTemperature` (`formatTemperature` produit « 38,5° », sans « C »).
- `symfony/assets/tabletLogic.js` — module UMD (`globalThis.TabletLogic`, require-able en Node) pour la logique pure testable ; `dashboard.js` l'importe (ligne 1) ; testé par `symfony/tests/Frontend/tablet-logic.test.cjs`.
- Consommateurs à ne pas casser : `NotificationSources.php:127` lit `waterTemperature` de la KeyValue `thermor` (règles de notification) ; `StatusController` expose l'âge de la clé.
- Docs : `docs/API_BACKEND.md` § `GET /api/thermor` (ligne ~1660) documente les champs, dont `available40Degrees` (« 0 à ~200 pour la cuve installée » — à corriger). Aucun contrat `~/Workspace/architecture/interfaces/*` ne référence les champs thermor (vérifié par rg) .
- Déploiement : `scripts/deploy-prod.sh:117` exécute `doctrine:migrations:migrate --no-interaction --allow-no-migration --env=prod` → une nouvelle migration sera appliquée automatiquement au prochain déploiement manuel par le propriétaire.

### Inferences (à valider en implémentation)
- Le serializer injecté dans `ThermorService` est bien un ObjectNormalizer qui inclura un nouveau getter calculé `getHeatPercent()` dans le JSON normalisé. **Vérification obligatoire en dev** (dump de la KeyValue après `update()`) ; sinon, fallback : ajouter explicitement `heatPercent` dans le tableau normalisé dans `ThermorService::update()`.

## 4. Recommended technical design

### principe
Ne plus afficher le V40 appareil en pourcentage (métrique écodesign « litres d'eau mélangée à 40 °C », non fiable sur ce modèle Malicio et qui s'effondre à 0 sous 40 °C). Afficher la **température mesurée** (fiable, déjà collectée) et un **niveau de chauffe recalculé** depuis les températures.

### Formule `heatPercent` (source unique, côté PHP)
```
heatPercent = clamp(round((T_mid - T_COLD) / (T_target - T_COLD) * 100), 0, 100)
```
- `T_mid` = `waterTemperature` (sonde milieu de cuve) ; si null → `heatPercent` null.
- `T_target` = `targetTemperature` (nouveau champ) ; si null → défaut **50,0 °C** (constante documentée, correspond au réglage actuel de l'appareil et au minimum mode manuel).
- `T_COLD` = **15,0 °C** (constante de référence « eau froide », documentée ; assumption utilisateur-validée implicitement via le choix d'option).
- Exemples : 50 °C/50 → 100 % ; 38,5/50 → 67 % ; 32,5/50 → 50 % ; ≤15 °C → 0 %.

### Placement (single source of truth)
- **NEW FILE** `symfony/src/Service/WaterHeaterLevel.php` : `final class` avec méthodes statiques pures `heatPercent(?float $middleTemp, ?float $targetTemp): ?int` + constantes `COLD_REFERENCE_C = 15.0`, `DEFAULT_TARGET_C = 50.0`. Logique métier dans un service, convention du projet.
- `WaterHeaterStat` : nouveau getter calculé `getHeatPercent(): ?int` qui délègue à `WaterHeaterLevel::heatPercent($this->waterTemperature, $this->targetTemperature)`. Grâce à l'ObjectNormalizer, `heatPercent` apparaît automatiquement dans le JSON de la KeyValue `thermor`, donc dans `GET /api/thermor`, dans le `thermor` de `stage.html.twig` (DashboardController:132) et dans `WaterHeaterAdminController::currentReading()` — zéro câblage supplémentaire, et la valeur est toujours recalculée depuis les colonnes (jamais stockée, donc jamais périmée).

### Nouveaux champs collectés (mesures fiables, actuellement ignorées)
- `targetTemperature` (float nullable) ← `core:TargetDHWTemperatureState` (fallback `core:WaterTargetTemperatureState`).
- `bottomTemperature` (float nullable) ← `core:BottomTankWaterTemperatureState`.
- Ces deux états sont **optionnels** dans le parser : leur absence ne doit pas faire échouer `extract()` (contrairement aux 5 états requis actuels). Colonnes nullable en base ; les lignes historiques existantes auront null → `heatPercent` utilise le défaut 50 °C, affichage dégradé propre.
- `bottomTemperature` n'entre pas dans la formule (pas de sonde haut de cuve ; la sonde milieu reste le proxy principal) mais est stockée et affichée sur la page admin (stratification).

### Affichage tablette (choix utilisateur)
- Valeur principale : « 38,5 °C » (température milieu, format fr-FR 1 décimale).
- Ligne de statut : « ≈ 67 % · » préfixé au texte de statut existant (en chauffe / Inactif · prochaine chauffe … / chauffe à … / —). Si `heatPercent` null → statut existant inchangé.
- L'icône `.tank` et son animation (rotation quand `data-state='alert'`) restent inchangées.

### Alternatives rejected
- **Corriger seulement le dénominateur (200 → 150)** : ne résout pas le « 0 % » sous 40 °C, et la capacité rapportée est elle-même douteuse sur Malicio.
- **Pourcentage basé sur le V40 avec plancher** : conserve une métrique appareil non fiable.
- **Stocker `heatPercent` en colonne** : donnée dérivée qui périme si la formule change ; préfère le getter calculé.
- **`V40WaterVolumeEstimationState` / `NumberOfShowerRemainingState`** : compteur cumulatif / estimation conservative, inadaptés (vérifié via pyoverkiz et issues Home Assistant).

## 5. Ordered implementation steps

### Step 1 — Parser : extraire les deux nouveaux états (optionnels)
- **Target :** `symfony/src/Service/ThermorStateParser.php`, méthode `extract()`.
- **Change :** lire `core:TargetDHWTemperatureState` (fallback `core:WaterTargetTemperatureState`) et `core:BottomTankWaterTemperatureState` sur le device heater ; ajouter au tableau retourné les clés `targetTemperature` (?float) et `bottomTemperature` (?float). Ne **pas** les ajouter aux conditions de nullité (états optionnels).
- **Reuse :** helper privé existant `stateValue()`.
- **Validation :** étendre `symfony/tests/Service/ThermorStateParserTest.php` — fixture enrichie (assert des nouvelles clés), + cas « états optionnels absents → extract() retourne quand même un tableau avec null ».

### Step 2 — Entité + migration
- **Target :** `symfony/src/Entity/WaterHeaterStat.php`.
- **Change :** ajouter propriétés `?float $targetTemperature = null` et `?float $bottomTemperature = null` (colonnes `target_temperature`, `bottom_temperature`, nullable) avec getters/setters ; ajouter le getter calculé `getHeatPercent(): ?int` déléguant à `WaterHeaterLevel::heatPercent($this->waterTemperature, $this->targetTemperature)`.
- **NEW FILE** migration générée via `docker compose -f compose.yml exec php php bin/console make:migration` (vérifier que le SQL ne fait qu'ajouter les deux colonnes nullable).
- **Validation :** `docker compose -f compose.yml exec php php bin/console doctrine:schema:validate` ; **NEW FILE** `symfony/tests/Entity/WaterHeaterStatTest.php` (getter `getHeatPercent` : délégation, null si température null, défaut cible 50).

### Step 3 — NEW FILE service de calcul
- **Target :** `symfony/src/Service/WaterHeaterLevel.php` (**NEW FILE**).
- **Change :** `final class WaterHeaterLevel` avec `public const COLD_REFERENCE_C = 15.0;`, `public const DEFAULT_TARGET_C = 50.0;`, `public static function heatPercent(?float $middleTemp, ?float $targetTemp): ?int` implémentant la formule bornée (retour null si `$middleTemp === null` ; cible null → `DEFAULT_TARGET_C` ; `round` puis `max(0, min(100, …))`).
- **Validation :** **NEW FILE** `symfony/tests/Service/WaterHeaterLevelTest.php` — cas limites : temp ≥ cible → 100 ; temp ≤ 15 → 0 ; 38,5/50 → 67 ; 32,5/50 → 50 ; temp null → null ; cible null → défaut 50 ; au-dessus de 100 borné.

### Step 4 — ThermorService::update() : persister les nouveaux champs
- **Target :** `symfony/src/Service/ThermorService.php`, méthode `update()` (lignes ~336-372).
- **Change :** sur nouvelle ligne, `setTargetTemperature($out['targetTemperature'])` / `setBottomTemperature($out['bottomTemperature'])` (setters acceptant null) ; ajouter les deux champs à la comparaison de dédoublonnage (même style `===` que l'existant).
- **Impact :** les lignes d'historique distinctes apparaîtront aussi quand cible/fond changent — comportement cohérent avec l'existant.
- **Validation :** vérifier en dev que la KeyValue `thermor` normalisée contient bien `heatPercent`, `targetTemperature`, `bottomTemperature` (dump via `dbal:run-sql` sur `key_value` après un `app:thermor` / `ThermorCommand`) — **c'est la vérification de l'inférence serializer** ; si `heatPercent` manque, ajouter explicitement la clé dans le tableau passé à `setValue()`.
- **Tests :** étendre `symfony/tests/Service/ThermorServiceTest.php` si `update()` y est couvert (à vérifier à l'implémentation).

### Step 5 — Widget tablette : température + % recalculé
- **Target :** `symfony/templates/dashboard/stage.html.twig` (bloc `thermor-status`, lignes 71-83) et `symfony/assets/dashboard.js` (`refreshThermor`, lignes 842-856).
- **Change :**
  - Twig : `<p data-thermor-value>` affiche `thermor.waterTemperature|number_format(1, ',', ' ') ~ ' °C'` (ou « — » si absent) au lieu du pourcentage V40 ; `<small data-thermor-status>` préfixe `≈ {{ thermor.heatPercent }} % · ` au texte de statut existant quand `heatPercent` est défini.
  - JS : `value.textContent = formatNumber(data.waterTemperature) + ' °C'` (helper `formatNumber` existant, dashboard.js:41) ; statut = `` `${data.heatPercent} % · ${statutExistant}` `` quand `data.heatPercent` est un nombre, sinon statut existant. Supprimer le calcul `available40Degrees * 100 / 200`.
  - La construction du texte de statut (préfixe % + en chauffe/Inactif/prochaine chauffe) est de la logique pure : la placer dans `symfony/assets/tabletLogic.js` (ex. `thermorStatus(data)` retournant `{ value, status }`) pour la tester en Node, et l'utiliser depuis `dashboard.js` via `globalThis.TabletLogic` (pattern UMD existant). Le rendu Twig initial duplique minimalement le même formatage (pattern déjà existant aujourd'hui).
- **Validation :** étendre `symfony/tests/Frontend/tablet-logic.test.cjs` (cas : heatPercent présent/absent, heatingState, absenceMode + nextHeatingSlot, températures null) ; `node --test tests/Frontend/tablet-logic.test.cjs` depuis `symfony/` ; `docker compose -f compose.yml exec php php bin/console lint:twig templates/dashboard/stage.html.twig`.

### Step 6 — Page admin
- **Target :** `symfony/src/Controller/WaterHeaterAdminController.php` (`currentReading()`, constante `V40_FULL_LITERS`) et `symfony/templates/dashboard/water_heater.html.twig`.
- **Change :**
  - `currentReading()` : supprimer `V40_FULL_LITERS` et `v40Percent` ; ajouter à le tableau `reading` : `heatPercent` (depuis `$data['heatPercent']`), `targetTemperature`, `bottomTemperature` ; conserver `v40Liters`.
  - Twig hero : valeur principale = `reading.waterTemperature` en °C ; ligne de détail = « chauffe ≈ X % » + « · Y L à 40 °C (estimation appareil) » quand `v40Liters` disponible. Facts : ajouter « Température cible » et « Fond de cuve » (— si null). Conserver les badges absence/chauffe et le reste de la page.
  - Table d'historique : inchangée (le V40 y reste comme colonne informative).
- **Validation :** `lint:twig` sur le template ; vérification visuelle en dev (`/ornithorynque/chauffe-eau`).

### Step 7 — Documentation
- **Target :** `docs/API_BACKEND.md` § `GET /api/thermor` (~ligne 1660) .
- **Change :** mettre à jour l'exemple JSON et la table des champs : ajouter `targetTemperature` (float|null, `core:TargetDHWTemperatureState`), `bottomTemperature` (float|null, `core:BottomTankWaterTemperatureState`), `heatPercent` (int|null, **calculé** dashboard : `(T_mid − 15) / (T_cible − 15)` borné 0-100, cible défaut 50 °C) ; réécrire la description de `available40Degrees` : estimation de l'appareil (V40 écodesign), non fiable sur Thermor Malicio, vaut 0 sous ~40 °C de température milieu — n'est plus utilisé pour le pourcentage du widget. Chercher aussi dans `docs/BACKLOG.md` et autres docs toute mention du « 200 L »/pourcentage du widget chauffe-eau et aligner.
- **Contrats/registry :** aucun fichier `~/Workspace/architecture/interfaces/*` ne couvre `/api/thermor` (vérifié) ; passer `sync-docs` en fin de session pour confirmation + `registry/validate.sh`.

### Order & dependencies
1 → 2/3 (indépendants entre eux) → 4 (dépend de 1-3) → 5/6 (dépendent de 4 pour les données, mais le code frontend peut être écrit en parallèle) → 7 (après stabilisation). La migration (step 2) doit exister avant tout déploiement.

## 6. Acceptance criteria and validation

### Functional
- [ ] Widget tablette : « 38,5 °C » + « ≈ 67 % · … » avec les données prod actuelles (plus jamais « 0 % » avec une eau à 38 °C).
- [ ] `GET /api/thermor` contient `heatPercent`, `targetTemperature`, `bottomTemperature` en plus des champs existants inchangés (compatibilité ascendante : seuls des champs s'ajoutent).
- [ ] `NotificationSources` (règles `water_heater` sur `waterTemperature`) inchangé et fonctionnel.
- [ ] Page admin : température, % recalculé, cible, fond de cuve visibles ; V40 présenté comme estimation appareil.

### Commands (targeted only — full suites = CI)
```bash
# PHP (depuis la racine du repo)
docker compose -f compose.yml exec php php bin/phpunit tests/Service/ThermorStateParserTest.php
docker compose -f compose.yml exec php php bin/phpunit tests/Service/WaterHeaterLevelTest.php
docker compose -f compose.yml exec php php bin/phpunit tests/Entity/WaterHeaterStatTest.php
docker compose -f compose.yml exec php php bin/phpunit tests/Service/ThermorServiceTest.php
docker compose -f compose.yml exec php php bin/console doctrine:schema:validate
docker compose -f compose.yml exec php php bin/console lint:twig templates/dashboard/stage.html.twig templates/dashboard/water_heater.html.twig
# Frontend (depuis symfony/)
node --test tests/Frontend/tablet-logic.test.cjs
# Après modif de code, selon AGENTS.md (dev)
docker compose restart messenger scheduler
docker compose -f compose.yml exec php php bin/console asset-map:compile
```
Résultats attendus : tous verts ; `doctrine:schema:validate` OK (mapping + base synchronisée après `doctrine:migrations:migrate` en dev).

### Non exécuté localement
Suites PHPUnit complètes et E2E Playwright (CI GitHub Actions uniquement, selon AGENTS.md).

### Post-déploiement prod (propriétaire, manuel)
- La migration s'appliquera toute seule via `deploy-prod.sh` (`doctrine:migrations:migrate --allow-no-migration`).
- Vérification lecture seule : `docker exec dashboard-prod-php-1 php bin/console dbal:run-sql "SELECT value FROM key_value WHERE key_name='thermor'"` doit montrer les nouveaux champs ; `/tablet` affiche la température.

## 7. Risks, assumptions, and open questions

| Risque | Impact | Probabilité | Mitigation |
|---|---|---|---|
| Le serializer injecté n'inclut pas le getter calculé `heatPercent` dans le JSON KeyValue | `heatPercent` absent de `/api/thermor` | Faible-moyen | Vérification explicite en dev (step 4) ; fallback documenté : ajout manuel de la clé dans `ThermorService::update()` |
| Sémantique de `heatPercent` (référence froide 15 °C arbitraire) | Métrique synthetic perfectible | Moyen (assumption assumée) | Constantes documentées dans le code + `docs/API_BACKEND.md` ; ajustement ultérieur trivial (une constante) |
| États optionnels absents un jour de la réponse Overkiz | `targetTemperature`/`bottomTemperature` null | Faible | Parser tolérant (null, pas d'échec) ; défaut cible 50 °C |
| Migration en prod | Colonnes manquantes si deploy sans migrate | Faible | `deploy-prod.sh` exécute déjà `doctrine:migrations:migrate --allow-no-migration` |
| Régression d'affichage tablette (CSS) | Widget cassé visuellement | Faible | `tablet.css` est en cours de modification par l'utilisateur — coordinate : ne pas y toucher sauf nécessité, vérifier le rendu |

**Assumptions explicites :** référence eau froide = 15 °C ; cible par défaut = 50 °C ; la sonde milieu est le proxy de température affiché (pas de moyenne avec le fond) ; le libellé « ≈ » signale que le % est une estimation.

**Open questions :** aucune bloquante. (Personnalisation fine du libellé « ≈ X % » possible en follow-up.)

## 8. Confidence and handoff

**Confidence : Good** — chaîne de données tracée de bout en bout dans le code, données prod réelles inspectées (lecture seule), états Overkiz bruts inventoriés, choix d'affichage validé par l'utilisateur. Reste une inférence à vérifier en implémentation (comportement exact du serializer pour le getter calculé) avec fallback prévu, et la métrique `heatPercent` repose sur une constante de référence froide assumée.

### Handoff
- Plan sauvegardé : `.vibe/plans/20261221-222347-thermor-widget-level-plan.md` (relatif) / `/home/anthony/Workspace/dashboard/.vibe/plans/20261221-222347-thermor-widget-level-plan.md` (absolu) — existence vérifiée par relecture.
- **Aucun fichier d'implémentation n'a été modifié ; l'implémentation n'a pas commencé.** Seuls fichiers écrits : ce plan + scripts temporaires dans `/tmp` (nettoyés).
- Le prochain agent doit : lire ce plan avant d'agir, vérifier que le repo n'a pas matériellement changé depuis (notamment `symfony/assets/styles/tablet.css` modifié par l'utilisateur — ne pas l'écraser), puis suivre les steps dans l'ordre. Ne pas inventer de décisions manquantes ; s'arrêter et signaler si un blocker ou une divergence matérielle apparaît (en particulier si la vérification serializer du step 4 échoue sans que le fallback ne suffise).

## Revision — 2026-12-21: implementation

Implémentation réalisée après approbation de l’opérateur selon les 7 steps. Le widget tablette affiche la température mesurée et le pourcentage recalculé ; la page admin expose aussi la cible, le fond de cuve et conserve le V40 comme estimation appareil. La migration `Version20261221223000` ajoute les deux colonnes nullable.

Validations ciblées réussies : PHPUnit parser/calcul/entité/service/controller/scheduler, tests Node 24 `tablet-logic.test.cjs`, lint Twig, mapping Doctrine et normalisation du serializer du kernel (`heatPercent: 67`). `doctrine:schema:validate --env=test` valide le mapping mais signale un écart de synchronisation préexistant hors `water_heater_stat` ; `doctrine:schema:update --dump-sql --env=test` ne propose aucune différence sur cette entité. Registry : `RESULT: PASS`.

## Revision — 2026-12-21: Thermor tank level and idle target

- **Timestamp:** 2026-12-21 21:35 UTC
- **Project root:** `/home/anthony/Workspace/dashboard` (registry id `dashboard`)
- **Branch/state:** `main`, clean and synchronized with `origin/main`; commit `24b26a4` contains the previous temperature implementation.
- **Status:** Draft — awaiting user approval
- **Operator decision:** the heating setpoint (`targetTemperature`, currently 50 °C) is the 100% reference for the small tank. “Fixe” is interpreted as `heatingState === false`, including absence mode.

### 1. Objective and scope

#### Desired outcome
On `/tablet` and `/slideshow`, the Thermor widget must show both the measured water temperature and a truthful temperature-based level in the small circular tank:

- When the heater is not heating, the status explicitly includes the setpoint at which it is expected to heat the water, for example `consigne 50,0 °C`.
- The tank fill height is proportional to the measured middle-tank temperature over the existing thermal range, with the target/setpoint representing 100%.
- When the heater is heating, the same fill height is retained and the heating animation is applied to that fill; the animation must not rotate or translate the water level away from the measured temperature.

#### Scope and non-goals
- Reuse the existing `waterTemperature`, `targetTemperature`, and calculated `heatPercent` API fields. No new Overkiz state, database column, migration, API field, or admin-page change is required.
- Do not change `WaterHeaterLevel::heatPercent()`: its existing formula already uses the target as the upper reference, a 15 °C cold reference, a 50 °C fallback target, rounding, and 0–100 clamping.
- Do not use `available40Degrees`/V40 for the tank or percentage.
- Do not change collection frequency, Thermor authentication, rate limiting, notifications, or production deployment.

#### Observable acceptance criteria
1. Idle payload with `waterTemperature: 38.5`, `targetTemperature: 50`, `heatPercent: 67`, `heatingState: false`, `absenceMode: false` renders `38,5 °C`, status `≈ 67 % · consigne 50,0 °C`, and a 67% tank fill without the heating animation.
2. The same temperatures with `heatingState: true` renders `≈ 67 % · en chauffe`, keeps the 67% fill, and applies the new tank heating animation.
3. A measured temperature equal to the target gives 100%; values above the target remain clamped at 100%; values at or below 15 °C give 0%. Missing/invalid level data produces no percentage label and an unknown/empty tank, never a fabricated V40-based 0%.
4. Existing absence and next-heating-slot information remains present when applicable.

### 2. Repository context and state

- Symfony 7 / PHP 8.4, Twig, vanilla JavaScript with AssetMapper, CSS in `symfony/assets/styles/`.
- The current worktree is clean. The previous plan and implementation are committed; this revision must preserve them.
- Relevant instructions are the root `AGENTS.md`, `docs/CONVENTIONS.md`, and `docs/TESTING.md`. French is used for user-visible labels.
- No cross-project interface contract covers `/api/thermor`; this revision does not change its schema.

### 3. Existing implementation (verified)

- Data flow: `ThermorService::update()` → `WaterHeaterStat` normalization in KeyValue `thermor` → `GET /api/thermor` and `DashboardController::dashboardData()` → `stage.html.twig` / `dashboard.js`.
- `symfony/src/Service/WaterHeaterLevel.php:10-26` computes:
  `round((middleTemp - 15) / (targetTemp - 15) * 100)`, clamped to 0–100; null target uses 50 °C, and null middle temperature or target ≤15 °C returns null.
- `symfony/src/Entity/WaterHeaterStat.php:130-132` exposes that calculation as `getHeatPercent()`, so the normalized KeyValue and `/api/thermor` already carry `heatPercent` and `targetTemperature` after the previous implementation.
- `symfony/assets/tabletLogic.js:131-154` currently returns only `{ value, status }` from `thermorStatus()`; it does not expose a tank level.
- `symfony/assets/dashboard.js:842-854` updates the value, status, and `data-state`, but never updates the tank. Its guard still requires `available40Degrees`, even though V40 is no longer used for display.
- `symfony/templates/dashboard/stage.html.twig:71-83` renders the initial value/status and `<div class="tank"><i></i></div>`.
- `symfony/assets/styles/tablet.css:510-529` currently makes `.tank i` a large rotating blob; `:569-570` applies `tablet-turn` only when the widget has `data-state="alert"` (heating). There is no fill-height binding.
- `e2e/tests/stage-animations.spec.js:23-24,65-66` mocks only V40/heating state and expects `tablet-turn` on the tank; it must be updated with temperature fields and the new animation expectation.

### 4. Recommended technical design

#### Single source of truth
Use the existing API `heatPercent` as `levelPercent`; do not duplicate the PHP formula in JavaScript. The frontend only validates, rounds, and clamps a finite numeric value for defensive rendering. If the field is absent or invalid, return `null` and render the unknown state. The next Thermor collection will normalize the entity again; old payloads must degrade gracefully rather than inventing a level.

#### Pure frontend contract
Extend `TabletLogic.thermorStatus(data)` in `symfony/assets/tabletLogic.js` to return:

```text
{ value: string, status: string, levelPercent: number | null }
```

`levelPercent` is a finite numeric `heatPercent`, rounded and clamped to 0–100, otherwise null. `value` remains the existing measured-temperature formatter.

Build `status` by joining non-empty parts with ` · `:
1. `≈ N %` when `levelPercent` is non-null.
2. If `heatingState` is true: `en chauffe` (do not add the setpoint in this state).
3. If not heating and `targetTemperature` is a finite number greater than 15: `consigne ` followed by the existing one-decimal `thermorValue(targetTemperature)` formatter (for example `consigne 50,0 °C`).
4. In the non-heating branch only, append the existing status information in its current form: `Inactif` and optional `prochaine chauffe …` for absence mode, or `chauffe à …` for a next slot. Do not append a second `en chauffe` label in the heating branch. If no parts remain, use `—`.

Thus an idle reading with a target and no other state is `≈ 67 % · consigne 50,0 °C`; an idle absence reading retains both the setpoint and `Inactif · prochaine chauffe …`. A missing target is not displayed as though it were a measured setpoint, although the existing backend fallback can still calculate `heatPercent`.

#### Initial render and refresh
- In `stage.html.twig`, mirror the same status-part ordering and French formatting for the server-rendered first paint. Add a tank hook such as `data-thermor-tank` and an inline custom property `--thermor-level: N%`; use `0%` plus `data-level="unknown"` when the level is null. Keep the existing measured-temperature value and status hooks.
- In `dashboard.js`, use the object returned by `thermorStatus()` to update value, status, and the scoped tank’s `--thermor-level` property and `data-level` state. Continue updating `data-state` from `absenceMode`/`heatingState`. Remove the V40-only availability guard; validate that the payload is an object instead, so a temperature-only payload can render.

#### Tank CSS and animation
- Change `.tank i` from the oversized rotating blob to a bottom-anchored fill: `left: 0`, `bottom: 0`, `width: 100%`, `height: var(--thermor-level, 0%)`, with a short height transition. The circle’s `overflow: hidden` remains the clipping boundary.
- Replace only the Thermor heating selector’s `tablet-turn` animation with `tablet-tank-heat`. Keep `tablet-turn` for the solar rays.
- Define `tablet-tank-heat` as a subtle brightness/surface pulse on the fill (for example brightness 1 → 1.18 → 1). It must animate the fill’s appearance, not its `height`, `top`, or `transform`, so the displayed level always remains the temperature-derived level in both idle and heating states.
- `data-level="unknown"` disables the heating animation and uses no fill; a known 0% remains a known empty level. The existing `prefers-reduced-motion` rule already targets `.tank i` and must continue to disable the new animation.

### 5. Ordered implementation steps

1. **Pure logic and unit tests** — `symfony/assets/tabletLogic.js:139-154`, `symfony/tests/Frontend/tablet-logic.test.cjs:228-256`.
   Add `levelPercent` to the return contract, implement the status-part algorithm above, and update existing deep-equal expectations. Add idle-target, heating, missing-target, missing/invalid-level, and absence/next-slot cases. No PHP changes are needed in this step.
   Validation: `cd symfony && node --test tests/Frontend/tablet-logic.test.cjs` — expected all tests pass.

2. **Initial Twig rendering** — `symfony/templates/dashboard/stage.html.twig:71-83`.
   Add the tank level hook/custom property and mirror the pure-logic status ordering for the first render. Reuse the existing Twig number formatting and null handling; do not introduce a second temperature calculation.
   Validation: `docker compose -f compose.yml exec php php bin/console lint:twig templates/dashboard/stage.html.twig` — expected exit 0.

3. **Live refresh** — `symfony/assets/dashboard.js:842-854`.
   Consume `levelPercent`, update the tank custom property and `data-level`, retain the existing widget state updates, and remove the V40-only guard.
   Validation: rerun the Node test and compile assets with `docker compose -f compose.yml exec php php bin/console asset-map:compile` — expected exit 0.

4. **Tank presentation** — `symfony/assets/styles/tablet.css:510-529,569-570,587-591`.
   Implement the bottom-anchored fill and `tablet-tank-heat`; leave the solar `tablet-turn` rule and reduced-motion behavior intact.
   Validation: compile assets again and inspect the computed custom property/animation in the targeted Playwright coverage below.

5. **E2E and documentation** — `e2e/tests/stage-animations.spec.js`, `docs/API_BACKEND.md` (`GET /api/thermor`, around lines 1660-1700), `docs/TESTING.md` (tablet logic and `stage-animations` descriptions).
   Mock `waterTemperature`, `targetTemperature`, and `heatPercent`; assert the 67% custom property and `tablet-tank-heat` while heating, and add/check an idle case showing `consigne 50,0 °C` without that animation. Document that target = 100%, the fill is temperature-based rather than liters, and missing level data is unknown.
   Validation: run the targeted Playwright spec if the E2E environment is available; otherwise CI must run it. Run `snip -- bash ~/Workspace/architecture/registry/validate.sh` after documentation updates and require `RESULT: PASS`.

### 6. Acceptance criteria and validation

- [ ] Node tests cover both idle and heating statuses, the `levelPercent` return value, and null/invalid data.
- [ ] Twig lint passes and the initial HTML contains the same level/status information as the refreshed widget.
- [ ] The tank at 38.5 °C with a 50 °C target has a 67% fill in both states; heating changes only the animation, not the fill height.
- [ ] Target 50 °C gives 100%; over-target values clamp to 100%; ≤15 °C gives 0%; missing data does not display a fabricated percentage.
- [ ] Existing absence/next-slot text is preserved.
- [ ] Targeted existing PHPUnit regression checks, if run, remain green:
  `docker compose -f compose.yml exec php php bin/phpunit tests/Service/WaterHeaterLevelTest.php tests/Entity/WaterHeaterStatTest.php tests/Service/ThermorStateParserTest.php`.
- [ ] Full PHPUnit and Playwright suites are left to CI, per repository policy; no production deployment or server call is part of this task.

### 7. Risks, assumptions, and open questions

| Risk/assumption | Impact | Mitigation |
|---|---|---|
| An old KeyValue payload lacks `heatPercent` until the next collection | Tank is unknown briefly | Explicit null/unknown rendering; no V40 fallback or fabricated 0%. |
| “Fixe” could mean a distinct device mode rather than `heatingState=false` | Wrong state classification | The current API exposes only the boolean; this plan explicitly uses `heatingState === false`. No new raw-state parsing is introduced. |
| The target is a thermal reference, not a measured water volume | Tank is approximate | Keep the `≈` label and document that it is not liters. |
| Long idle status with setpoint + absence + next slot | Possible wrapping in the status strip | Preserve all information and verify the targeted tablet rendering; do not remove existing status details. |

No blocking open question remains: the operator selected the heating setpoint, not `MaximalTemperatureManualModeState`, as the 100% reference.

### 8. Confidence and handoff

**Confidence: Good** — the required fields and calculation already exist and their call sites were inspected. The remaining work is confined to the existing pure-JS/Twig/CSS rendering path and its tests; no schema or external API verification is needed.

- Plan path: `.vibe/plans/20261221-222347-thermor-widget-level-plan.md`
- Absolute path: `/home/anthony/Workspace/dashboard/.vibe/plans/20261221-222347-thermor-widget-level-plan.md`
- Saving is verified by reading the appended revision back after writing.
- No implementation files were changed and implementation has not started in this planning revision; only this plan artifact was updated.
- The next agent must read this revision, verify that the repository has not materially changed since planning, and follow steps 1–5 in order. It must not invent a new formula, API field, migration, or deployment step; stop and report if the current code no longer matches the inspected contracts.

## Revision — 2026-12-21: implementation of tank level

Implemented the approved revision: idle readings now include the heating setpoint, `thermorStatus()` exposes `levelPercent`, the initial and refreshed tank use `--thermor-level`, and the heating animation is a brightness pulse on the temperature-derived fill. No backend, schema, API-field, or deployment changes were made. `docs/API_BACKEND.md`, `docs/TESTING.md`, the Node tests, and the Playwright scenario were updated.

Validation completed:
- Docker Node 24 `tablet-logic.test.cjs`: 15 tests passed, exit 0.
- Twig lint for `stage.html.twig`: exit 0.
- Targeted PHPUnit `WaterHeaterLevelTest`, `WaterHeaterStatTest`, and `ThermorStateParserTest`: 9 tests / 24 assertions, exit 0.
- Filtered authenticated `/tablet` rendering in `HomeControllerTest`: 1 test / 3 assertions, exit 0.
- `asset-map:compile`: exit 0; JavaScript syntax checks for `dashboard.js` and the Playwright spec: exit 0; `git diff --check`: exit 0.

Not run locally: Playwright. `docker compose -f compose.e2e.yml ps` returned exit 1 because `php-e2e` depends on an undefined `valkey` service. Full PHPUnit and Playwright suites remain for CI after push; no production deployment was performed.

## Revision — 2026-12-21: legacy payload fallback

Read-only production inspection confirmed that the existing KeyValue payload could lack `heatPercent` and `targetTemperature`; the new tank correctly rendered unknown instead of inventing a level, but the operator requested a fallback. Added `WaterHeaterLevel::withHeatPercent()` and wired it into both `ThermorController::__invoke()` and `DashboardController::dashboardData()`. It calculates only a missing/invalid `heatPercent` from the measured temperature and optional target, using the existing 50 °C default; it does not add a target field or write to the database. `docs/API_BACKEND.md`, `docs/TESTING.md`, and this plan were updated.

Validation after the fallback: `WaterHeaterLevelTest` 4 tests / 14 assertions, the new legacy tablet test 1 test / 5 assertions, the new legacy API test 1 test / 3 assertions, and the complete targeted `HomeControllerTest` + `ThermorControllerTest` run 21 tests / 47 assertions, all exit 0. PHP syntax checks passed for the three changed source files. `ThermorController.php` retains its historical CRLF line endings; whitespace validation uses `git -c core.whitespace=cr-at-eol diff --check`. The previous commit `6b92b14` and its CI run `50905522581` were successful; the fallback commit and its CI still need to be pushed and checked.

## Revision — 2026-12-21: 22 °C scale and state-only status

The operator first proposed 18 °C and then explicitly raised the practical cold reference to 22 °C. The final formula is `round((waterTemperature - 22) / (targetTemperature - 22) * 100)`, clamped to 0–100; a missing target still defaults to 50 °C and a target ≤22 °C returns null. With a 50 °C target, 38.5 °C and 38.4 °C both produce 59%, while 32.5 °C produces 38%. The status text is now state-only in both heating and idle states: `en chauffe`, `Inactif` with its optional next slot, `chauffe à …`, or `—`. Percentage and setpoint text are removed; `levelPercent` remains available exclusively for the tank fill.

Updated `WaterHeaterLevel.php`, `tabletLogic.js`, `stage.html.twig`, the Node/PHPUnit/Playwright tests, `docs/API_BACKEND.md`, `docs/TESTING.md`, and this plan. Validation: Node 24 15 tests passed; targeted PHPUnit 33 tests / 110 assertions passed; Twig lint passed; asset compilation and JavaScript syntax checks passed; whitespace validation passed with `cr-at-eol`. Playwright remains for CI because the local E2E Compose configuration is invalid. These refinement changes are intentionally not committed or pushed yet; explicit operator approval is required for publication.

## Revision — 2026-12-21: 30 °C practical zero

The operator subsequently requested 30 °C as the practical zero, superseding the 22 °C revision. The formula is now `round((waterTemperature - 30) / (targetTemperature - 30) * 100)`, clamped to 0–100, with the existing 50 °C default target and null result for targets ≤30 °C. With a 50 °C target, 38.4 °C produces 42%, 38.5 °C produces 43%, and 32.5 °C produces 13%. The state-only status behavior from the previous revision is unchanged. Tests, E2E fixtures, API documentation, testing documentation, and this plan are being updated locally; no commit or push has been authorized for this 30 °C revision yet.
