# Tests

## PHPUnit

Les tests backend utilisent PHPUnit, WebTestCase et BrowserKit dans `symfony/tests/`. La base PHPUnit est `symfony_test`, distincte de la base applicative par le suffixe Doctrine `_test`.

Avec le service PHP local démarré :

```sh
docker compose exec php sh -c 'cd /var/www/html && php bin/console doctrine:database:create --if-not-exists --env=test && php bin/console doctrine:migrations:migrate --no-interaction --env=test && php bin/phpunit'
```

Pour afficher la couverture de lignes avec l’extension Xdebug du conteneur :

```sh
docker compose exec php sh -c 'cd /var/www/html && XDEBUG_MODE=coverage php bin/phpunit --coverage-text'
```

Les tests JavaScript des inscriptions, rappels, du service worker, de la logique tablette et de l'éditeur de caméra utilisent le runner intégré à Node.js 22 :

```sh
cd symfony
node --test tests/Frontend/notifications.test.cjs tests/Frontend/notification-worker.test.cjs tests/Frontend/reminders.test.cjs tests/Frontend/rule-status.test.cjs tests/Frontend/tablet-logic.test.cjs tests/Frontend/camera-publisher.test.cjs
```

`tablet-logic.test.cjs` couvre les fonctions pures de `tabletLogic.js` (catégorie météo OpenWeather, jetons d'effets animés `weatherEffects` avec bornes des ids et seuil de vent, période du jour aube/jour/crépuscule/nuit, mode actif/soir, choix du contraste du header, différences de jours calendaires sûres DST, température, état et niveau de chauffe du chauffe-eau). `camera-publisher.test.cjs` couvre le partage caméra de la scène partagée `/tablet` + `/slideshow` (partage automatique au slideshow sans écraser la préférence manuelle, retour tablette).

Ils sont exécutés en CI et simulent les API navigateur ; ils ne prouvent pas la réception d'une notification par le système. `HomeControllerTest` et `ThermorControllerTest` couvrent aussi le rendu `/tablet` et `GET /api/thermor` avec un ancien payload sans `heatPercent` ni `targetTemperature` : le niveau est recalculé avec la cible par défaut, sans ajouter de température cible au payload.

## Parcours E2E Playwright

Pré-requis : Docker Compose et Node.js 22+. Playwright démarre Symfony dans un conteneur de test dédié sur `http://127.0.0.1:8001`, crée/migre `dashboard_e2e_test`, puis y prépare les comptes `e2e-admin` et `e2e-viewer`. Ce conteneur n’hérite ni des secrets d’intégration ni du montage du socket Docker. Il partage le serveur MySQL local mais pas la base PHPUnit ou applicative.

```sh
cd e2e
npm ci
npx playwright install chromium
npm test
```

Les tests UI s’exécutent en Chromium sur un viewport desktop et tablette. Les appels vers l’image externe du slideshow sont simulés. L’application et les données de test restent isolées; ne modifie pas `DATABASE_URL` du conteneur E2E vers une base contenant des données réelles. Le serveur E2E est arrêté par Playwright après les tests; la base de test est conservée pour éviter toute suppression de volumes Compose.

Le conteneur E2E désactive Xdebug (`XDEBUG_MODE=off`) : l’image l’active avec `xdebug.start_with_request=yes`, ce qui faisait attendre le timeout de connexion au debugger (200 ms) à chaque requête HTTP. Il donne aussi `PHP_CLI_SERVER_WORKERS=8` au serveur PHP intégré, qui est mono-thread par défaut et sérialisait donc les requêtes d’une même page. Ces deux réglages font passer `/api/session` de 230 ms à 8 ms et permettent à Playwright de tourner sur deux workers. Les tests d’un même fichier restent séquentiels : ils partagent la base et la session, donc seul le parallélisme par fichier est utilisé. Les tests de débordement horizontal ne tournent que dans le projet `chromium`, puisque le test impose lui-même son viewport.

Le parcours ciblé `npx playwright test tests/notifications.spec.js` teste l'inscription avec un service worker réel mais un abonnement et les API d'appareil et d'envoi simulés, puis crée et supprime un rappel et une règle désactivés via l'API réelle. Il ne prouve ni la livraison push ni la réception Android ou iOS/iPadOS.

`/tablet` et `/slideshow` rendent un document unique et partagé (`stage.html.twig`) avec deux vues initiales. Le fond est un dégradé CSS dynamique dérivé de l'heure (aube/jour/crépuscule/nuit) et de la météo (`/api/weather`), complété par la couche d'effets animés `.weather-fx` pilotée par l'attribut `data-fx` (masquée en diaporama et avec `prefers-reduced-motion`) ; l'image de fond tablette stockée n'est ni lue ni demandée par `/tablet` (aucune requête vers `/api/tablet-background/image`). L'en-tête (horloge, date, météo) reste fixe pendant les transitions animées entre les deux vues (fondu du contenu puis crossfade du fond, et inversement), avec une couleur d'en-tête adaptative (blanc sur `/tablet`, noir ou blanc selon la luminance des zones derrière l'horloge et la météo sur `/slideshow`), sans contour ni ombre de texte. Les tests Playwright de `screens.spec.js` couvrent l'ordre des phases de transition, le header persistant, l'historique (auto/manual/popstate), `prefers-reduced-motion: reduce` (transitions immédiates, animations désactivées) et l'échec de chargement de l'image du slideshow (aucune transition vers une image non prête, repli sur `/api/background`, dégradation en arrière-plan météo).

Le parcours `stage-animations.spec.js` force le mode nuit avec un radiateur, un chauffe-eau et une production solaire actifs : il vérifie que `tablet-heat-up`, `tablet-tank-heat`, `tablet-turn` (solaire) et `tablet-flow-go` restent appliqués, que le rond conserve son niveau de 43 %, que le statut indique seulement `en chauffe`, puis vérifie hors chauffe `Inactif · prochaine chauffe demain 00:00` sans animation du chauffe-eau, tout en conservant la variante « Solaire hier ».

Les overlays de notifications de `/tablet` et `/slideshow` sont testés pour leur style sombre, leur pulsation `notification-pulse` et sa désactivation avec `prefers-reduced-motion`.

## Matrice de couverture

| Écran / domaine | Couverture |
|---|---|
| Connexion, session et accès API | PHPUnit (session, refus sans session, authentification réussie); Playwright (connexion, erreur d’identifiants) |
| Tablette / dashboard | Node (`tablet-logic.test.cjs` : catégorie météo, jetons d'effets animés, période du jour, mode, jours calendaires, température/niveau du chauffe-eau); WebTestCase (accès anonyme, image de fond stockée ignorée); Playwright (scène partagée `/tablet` + `/slideshow`, fond CSS dynamique heure/météo, transitions, header fixe, minuteur, carrousel des actus) |
| Chauffage Home Assistant (Wiser) | WebTestCase (ingestion 401/503/400/202, synthèse, SSE, lecture /api/heating); Playwright (rejet sans token, push 202, mise à jour du widget Chauffage par SSE) |
| Slideshow | Document partagé avec `/tablet` (`stage.html.twig`) ; WebTestCase (accès anonyme) ; Playwright (rendu, image externe simulée, transitions animées dans les deux sens, mouvements réduits, échec d'image, historique) |
| Caméra et caméra-node | WebTestCase (accès anonyme et contrat caméra-node); Node (`camera-publisher.test.cjs` : partage automatique slideshow sans persistance, retour tablette); Playwright (rendu des écrans; signalisation/WebRTC réel hors périmètre) |
| Statut | WebTestCase (accès anonyme et API protégée); Playwright (rendu, API de statut et changement de période d’historique) |
| Appareils de confiance | WebTestCase (rôles, cookie, confiance/révocation); Playwright (rendu administrateur) |
| Notifications | PHPUnit (API, migration, livraisons, rappels et règles); Node (interfaces et worker simulés); Playwright (inscription simulée, rappels et règles, overlays du stage, style et animation réduite) |
| Image de fond tablette | WebTestCase (authentification, sauvegarde, endpoint API intact); Playwright (rendu administrateur). L'image stockée est conservée et son admin/API restent fonctionnels, mais `/tablet` ne la lit plus : le fond est un dégradé CSS dynamique heure/météo et aucune requête `/api/tablet-background/image` n'est émise |
| Solaire, carburant, qualité de l’eau | WebTestCase (JSON protégé pour les endpoints de lecture); WaterQualityServiceTest et tests de données Docker/serveur |
| Recettes | WebTestCase (listes, ressource inconnue, refus viewer, cycle création/lecture/suppression admin) |
| Ingrédients, unités et tags | WebTestCase (listes, pagination, autocomplete et JSON) |
| Intégrations fournisseurs externes | Tests de services avec clients/réponses simulés; aucun appel réel en E2E |
| Prompts LLM locaux / cache KV | PHPUnit (`PromptCacheStabilityTest`: placeholders des system prompts, stabilité octet pour octet du préfixe) |

Le relevé initial avant l’ajout de ces cas était de **68 tests / 211 assertions** avec **20,78 % de lignes** couvertes (Xdebug, 30 novembre 2026). La suite compte maintenant **83 tests / 294 assertions** et atteint **33,92 % de lignes** couvertes; elle reste pilotée par la matrice fonctionnelle, sans seuil global arbitraire.
