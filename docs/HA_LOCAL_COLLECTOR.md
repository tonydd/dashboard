# Collecteur Home Assistant local (ha-collector)

Document déplacé : la conception du collecteur Home Assistant (Wiser,
chauffage) est maintenue dans le dossier transverse `architecture/`
(`collecteur-home-assistant.md`), chargé dans la session avec
`vibe --add-dir ~/Workspace/architecture`. Sommaire : `architecture/index.md`.

Côté dépôt, l'ingestion reste décrite dans `docs/API_BACKEND.md`
(`POST /api/home/states`). Le code du collecteur vit sur le serveur home
(dossier `ha-collector/` de ce dépôt, déployé sur `.59`).
