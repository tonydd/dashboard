# Chaîne de construction Windows du client de bureau.
#
# Le dépôt ne demande rien sur la machine hôte : l'image fournit Rust, le jeu d'outils MinGW-w64 et
# la cible `x86_64-pc-windows-gnu`, ce qui produit un `.exe` autonome (aucun runtime à installer côté
# Windows). La construction écrit dans `target/x86_64-pc-windows-gnu/release/`.
#
#   docker build -f docker/windows-build.Dockerfile -t minichat-windows-build docker
#   docker run --rm -v "$PWD":/w -w /w minichat-windows-build \
#     cargo build --release --target x86_64-pc-windows-gnu -p minichat-gui
FROM rust:1-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        gcc-mingw-w64-x86-64 \
        binutils-mingw-w64-x86-64 \
        zip \
    && rm -rf /var/lib/apt/lists/*

RUN rustup target add x86_64-pc-windows-gnu

ENV CARGO_TARGET_X86_64_PC_WINDOWS_GNU_LINKER=x86_64-w64-mingw32-gcc
