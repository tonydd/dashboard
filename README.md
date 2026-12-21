# Dashboard

Dashboard domestique rendu côté serveur avec Symfony 7/Twig, accompagné de ses API métier.

## Etat local

- Le backend requiert PHP 8.4+/Symfony 7.4 sur le port `8000`.
- Docker Compose fournit aussi MySQL 8 sur le port hôte `33061`.
- Symfony a été validé dans le conteneur Docker local; Docker Compose fournit PHP, MySQL et les dépendances Symfony.

Le projet n’est pas prêt à être lancé en mode zéro configuration : il nécessite une configuration locale pour les clés/API externes et une base MySQL initialisée. Avec Docker installé, les services peuvent être démarrés puis initialisés en suivant le guide.

## Démarrage rapide

```sh
cp .env.example .env
docker compose up --build -d
docker compose exec php sh -c 'cd /var/www/html && php bin/console doctrine:migrations:migrate --no-interaction'
docker compose exec php sh -c 'cd /var/www/html && php bin/console app:dashboard:set-password'
```

- Dashboard/Twig : `http://localhost:8000/tablet`
- Diaporama : `http://localhost:8000/slideshow`
- Caméra : `http://localhost:8000/camera`
- API : `http://localhost:8000/api`
- Le mot de passe est demandé de façon interactive et son hash est conservé en base ; aucun mot de passe n'est configuré dans le front.
- Le compte tablette est en lecture seule ; les routes de création, modification et suppression sont réservées au rôle `ROLE_ADMIN`.
- Le délai de retour automatique tablette → diaporama se règle via `POST /api/dashboard/settings/slideshow-return` avec `{"seconds": 900}`, un compte `ROLE_ADMIN` et le jeton CSRF de `/api/session`. Valeurs autorisées : 60 à 86 400 secondes; défaut : 900 secondes.
- En production, expose l'interface et l'API uniquement en HTTPS pour protéger le cookie de session.

## Tablette et diaporama

- `/tablet` et `/slideshow` rendent une même scène (`stage.html.twig`) dans le même document : les bascules sont animées en place, dans les deux sens, sans rechargement ni navigation (fondu du contenu 500 ms, fondu du fond 800 ms).
- L'en-tête (horloge, date, météo) reste fixe pendant les transitions et toujours blanc sur `/tablet` ; sur `/slideshow`, sa couleur blanc ou sombre est calculée depuis la luminance des zones derrière l'horloge et la météo, sans contour ni ombre de texte.
- Le fond de `/tablet` est un dégradé CSS dynamique dérivé de l'heure (aube/jour/crépuscule/nuit) et de la météo courante ; l'image tablette enregistrée (`KeyValueKey::TabletBackground`) n'est ni lue ni affichée par `/tablet` (sa page d'administration et son API restent fonctionnelles). Des effets animés en CSS pur (neige, orage avec éclair, brume, vent, soleil) s'ajoutent au-dessus via les jetons de l'attribut `data-fx` calculés par `weatherEffects` dans `tabletLogic.js` ; la couche `.weather-fx` suit les fondus tablette/diaporama et est masquée avec `prefers-reduced-motion`. La pluie (bruine comprise) n'a pas d'animation au premier plan : seules les barres grises statiques du fond restent.
- Les animations des radiateurs en chauffe, du chauffe-eau en chauffe et de la production solaire restent visibles en mode soir/nuit lorsque l'équipement est actif ; `prefers-reduced-motion` les désactive.
- Police Outfit auto-hébergée (`symfony/public/fonts/`, licence OFL) ; aucun appel à Google Fonts à l'exécution.
- Les notifications push de `/tablet` et `/slideshow` utilisent des cartes sombres assorties au revamp et une pulsation chaude en boucle, désactivée avec `prefers-reduced-motion`.
- Les délais d'affichage existants sont conservés : retour automatique tablette → diaporama 900 s par défaut (`POST /api/dashboard/settings/slideshow-return`) et durée du diaporama 1200 s par défaut (`POST /api/dashboard/settings/slideshow-duration`), réglables de 60 à 86 400 secondes avec un compte `ROLE_ADMIN`.

## Caméra (WebRTC)

Le diaporama, les pages nœud caméra et la tablette exposent leur caméra WebRTC via un serveur de signalisation WebSocket dédié.

1. `/slideshow` demande l'accès caméra (`getUserMedia`, sans audio) au chargement de la page, y compris en accès direct alors que son image est indisponible, puis ouvre la connexion de signalisation, sans mémoriser ce choix ; `/camera-node` fait de même pour un téléphone Android dédié qui ne sert qu'à publier, sans aperçu ni interaction. Sur `/tablet`, rien n'est branché au chargement : le widget `Caméra` démarre le partage au clic et mémorise ce choix dans `localStorage`. La bascule `/tablet` ↔ `/slideshow` se faisant dans le même document, le retour à `/tablet` arrête le flux acquis en « headless » uniquement quand le partage manuel est OFF (si le partage manuel est ON, le flux existant est conservé) ; aucune éviction par rechargement n'est utilisée et un seul socket de publication est conservé entre les vues. Un heartbeat applicatif (`{"type":"ping"}`, réponse `pong`, 15 s / 10 s d'attente) détecte les coupures silencieuses et la page se reconnecte et ré-acquiert la caméra automatiquement.
2. La page `/camera`, protégée par le même mot de passe, liste les caméras enregistrées (healthcheck toutes les 5 s ; seules les caméras réellement connectées avec le partage `ON` sont sélectionnables) et affiche le flux de celle qu'on choisit, depuis n'importe quel appareil connecté.
3. Le serveur de signalisation (`php bin/console app:camera:ws`, service Docker `webcam-ws`) relaie uniquement les offres/réponses SDP et les candidats ICE ; le flux vidéo circule en peer-to-peer, chiffré par WebRTC.

Plusieurs publishers peuvent publier simultanément : chacun porte un nom (persisté, dérivé d'un identifiant aléatoire, ou forcé via `/slideshow?name=Cuisine`). La bascule entre `/tablet` et `/slideshow` ayant lieu dans le même document, elle ne provoque ni éviction ni ré-enregistrement par rechargement.

Authentification WebSocket : `/api/camera/token` (session + CSRF, rôle `ROLE_VIEWER`) délivre un jeton HMAC courte durée qui autorise une connexion de signalisation en tant que `publisher` (diaporama, nœud caméra ou tablette) ou `viewer` (page caméra). Plusieurs publishers peuvent être connectés en même temps.

Développement : le service `webcam-ws` écoute sur le port hôte 8081 et l'URL injectée par défaut dans les pages est `ws://{host}:8081` (`{host}` est remplacé par le nom d'hôte courant, ce qui fonctionne aussi depuis un autre appareil du réseau). En production, la route `/camera-ws` est routée par Caddy vers ce service ; le reverse proxy externe doit donc transmettre l'upgrade WebSocket (`Upgrade`/`Connection`) sans tampon de réponse pour ce chemin.
- Le mot de passe est demandé de façon interactive et son hash est conservé en base ; aucun mot de passe n'est configuré dans le front.
- Le compte tablette est en lecture seule ; les routes de création, modification et suppression sont réservées au rôle `ROLE_ADMIN`.
- Le délai de retour automatique tablette → diaporama se règle via `POST /api/dashboard/settings/slideshow-return` avec `{"seconds": 900}`, un compte `ROLE_ADMIN` et le jeton CSRF de `/api/session`. Valeurs autorisées : 60 à 86 400 secondes; défaut : 900 secondes.
- En production, expose l'interface et l'API uniquement en HTTPS pour protéger le cookie de session.

Avant le premier démarrage, créer `symfony/.env.local` avec l’URL MySQL Docker décrite dans [docs/LOCAL_SETUP.md](docs/LOCAL_SETUP.md).

## Documentation

- [Installation locale, Docker et base de données](docs/LOCAL_SETUP.md)
- [Déploiement Docker en production](docs/PRODUCTION_DEPLOYMENT.md)
- Architecture transverse (hors dépôt) : dossier `architecture/`, chargé avec
  `vibe --add-dir ~/Workspace/architecture`

## Commandes utiles

Backend :

```sh
cd symfony
composer install
php bin/console about
php bin/console doctrine:migrations:migrate
php bin/console debug:router
```
