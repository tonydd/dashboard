# Snapshot minichat-cli (2026-12-15)

Copie figée du code source de `/home/anthony/Workspace/minichat-cli` (Rust :
crates minichat-core / minichat-cli / minichat-gui + client Android), archivée
ici avant le sunset du minichat. Repo d'origine supprimé ensuite ; la seule autre
copie est locale, sur le même disque : `/home/anthony/Workspace/minichat-cli` (le
miroir Nextcloud a été supprimé le 2026-12-17, plus aucune copie off-site).

- Head au snapshot : commit `ca27df6` (branche `main`, 6 commits depuis `3270e64` du 2026-12-11)
- Historique : `snip -- git -C /home/anthony/Workspace/minichat-cli log --oneline`
- Exclus : `.git`, `target/`, `build/`, `dist/`, `.gradle/`, `*.apk`, `*.jks`,
  `keystore.properties`, `local.properties`, `.env*` (secrets de signature Android exclus).