# AGENTS.md — minichat-cli

Clients du chat IA « Minichat » exposé par le projet `dashboard` (Symfony) : cœur
recommandé réutilisable `minichat-core` (client HTTP, cookies, SSE, FFI), binaire CLI
`minichat`, interface de bureau egui `minichat-gui`, application Android via JNI.
Ce dépôt ne modifie pas le backend : toute évolution de contrat se décide côté `dashboard`
d'abord (`docs/API_BACKEND.md` § « Chat IA »).
**Registry id: `minichat-cli`** — fiche : `~/Workspace/architecture/registry/components.yaml`.

## Stack
- Rust workspace `crates/{minichat-core,minichat-cli,minichat-gui}` ; Cargo.lock versionné.
- Android : Kotlin/Compose dans `android/`, pont JNI (`crates/minichat-core/src/ffi.rs`).
- Aucune toolchain Rust sur le poste de dev : compiler/tester dans Docker (`rust:1`).

## Directory map
- `crates/minichat-core/src/` — `client.rs` (HTTP), `cookies.rs` (session + trusted-device), `sse.rs`, `config.rs` (base URL configurable), `ffi.rs`/`jni_bridge.rs`.
- `crates/minichat-cli/`, `crates/minichat-gui/src/` — binaires.
- `android/` — app Android (gradle), `docker/android-build.Dockerfile`, `docker/windows-build.Dockerfile`.
- `docs/ANDROID.md`, `docs/DESKTOP.md`, `README.md`. `scripts/check-jni.sh`.

## Build / run / test (exact)
- `docker run --rm -v "$PWD":/w -w /w rust:1 sh -c 'cargo build --workspace && cargo test --workspace'`
- `bash scripts/check-jni.sh` — pont Rust↔Kotlin sur JVM de bureau.
- APK Android : `docker build -f docker/android-build.Dockerfile .` ; desktop : `cargo build --release -p minichat-gui` dans `rust:1`.

## Déploiement
- Binaires construits manuellement par le propriétaire ; seconde copie locale dans `/home/anthony/Workspace/minichat-cli` (même disque, aucune copie off-host depuis la suppression du miroir Nextcloud le 2026-12-17).
- Dépôt git initialisé le 2026-12-11 (commit `3270e64`) ; **pas de remote** — ne pas pousser.

## Interfaces
- Contrat : `~/Workspace/architecture/interfaces/minichat-cli--dashboard--http-sse.md` — REST + SSE `/api/chat/*`, auth = session PHP + cookie jar + cookie trusted-device.

## Routing table (tâche → lire)
- Protocole chat/SSE → contrat ci-dessus + `dashboard/docs/API_BACKEND.md`.
- Client Rust → `crates/minichat-core/src/client.rs`, `sse.rs`. GUI → `crates/minichat-gui/`. Android → `docs/ANDROID.md`.
- Config (base URL) → `crates/minichat-core/src/config.rs`.
- Vue d'ensemble → `~/Workspace/architecture/registry/INDEX.md`.

## Règles critiques
- Ne jamais commiter `android/minichat-release.jks` ni `android/keystore.properties` (gitignorés ; `android/keystore.properties.example` documente les noms de variables).
- `target/`, `dist/`, builds Android : jamais versionnés.
- Ne pas modifier le backend dashboard depuis ce dépôt.

## Maintenance documentaire
- Contrat modifié → contrat d'interface + `registry/components.yaml` (entrée `minichat-cli`) + ce fichier.

## Conventions de code
- Voir `docs/CONVENTIONS.md` (observées, « as-is, non encore validées »).
