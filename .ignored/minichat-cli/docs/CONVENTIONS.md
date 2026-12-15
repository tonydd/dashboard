# CONVENTIONS — minichat-cli (observed, as-is, not yet validated)

Header: coding conventions observed in this repo on 2026-12-11. When to read: before
writing code. Status: **as-is, not yet validated**.

- Rust workspace, `cargo build/test` dans Docker (`rust:1`) car pas de toolchain locale.
- Docs bilingues : README/docs en anglais ou français selon les fichiers ; conserver la langue du fichier modifié.
- L'URL du dashboard est configurable (`minichat-core/src/config.rs`), jamais en dur.
- Secrets Android (`*.jks`, `keystore.properties`) : local uniquement, gitignorés, `.example` pour les noms.
- `target/`, `dist/`, `android/build/` : jamais versionnés.
- Dépôt initialisé en git le 2026-12-11, sans remote.
