# Architecture du projet dashboard

Ce fichier ne couvre que ce qui est propre à ce dépôt. La conception transverse
(environnements et flux, topologie des serveurs, conception du chat IA,
collecteurs domotiques) vit dans le dossier `architecture/`, maintenu hors du
dépôt et chargé dans la session avec `vibe --add-dir ~/Workspace/architecture`
(sommaire : `architecture/index.md`).

Documents de ce dépôt : déploiement production
[PRODUCTION_DEPLOYMENT.md](PRODUCTION_DEPLOYMENT.md) ; contrat des API consommées
par l'application cliente (Android) [API_BACKEND.md](API_BACKEND.md) et
[CAMERA_WEBSERVICE.md](CAMERA_WEBSERVICE.md) ; installation locale
[LOCAL_SETUP.md](LOCAL_SETUP.md) et [TESTING.md](TESTING.md).

## 1. Poste de dev (local)

- Le code vit dans `~/Workspace/dashboard` (ce dépôt) ; aucun PHP/Composer
  n'est installé sur la machine, tout passe par Docker (`compose.yml`).
- `php` : Symfony 7.4 servi par `php -S` sur `http://localhost:8000`,
  `composer install` au démarrage du conteneur.
- `db` : MySQL 8.0 (`localhost:33061`), volume `database_data`.
- `valkey` : cache, sessions, transports Messenger (`127.0.0.1:6379`).
- `webcam-ws` : serveur de signalisation caméra (`app:camera:ws`, port 8081).
- Test de l'endpoint solaire local : `SOLAR_PUSH_TOKEN` lu à la racine du
  `.env` racine, route `POST http://localhost:8000/api/solar/measurements`.
- Voir [LOCAL_SETUP.md](LOCAL_SETUP.md) et [TESTING.md](TESTING.md).

## 2. Renvois transverses

| Sujet | Où |
|---|---|
| Environnements, flux, règles de sécurité transverses | `architecture/environnements.md` |
| Serveur home 192.168.1.59 (services Docker) | `architecture/serveur-home-59.md` |
| Serveur public 217.154.14.130 | `architecture/serveur-public.md` |
| Chat IA « Minichat » (pipeline, streaming, mémoire) | `architecture/minichat-conception.md` |
| Collecte solaire | `architecture/collecteur-solaire.md` |
| Collecteur Home Assistant | `architecture/collecteur-home-assistant.md` |
