#!/usr/bin/env bash
set -euo pipefail

# Télécharge le modèle LLM du chat (LFM3-1.7B Q4_K_M, même modèle que la
# production) pour la stack de test locale (compose.llm.yml). Le fichier vit
# dans Docker/llm/models/, ignoré par Git.
#
# Utilisation : scripts/fetch-llm-model.sh

MODEL_DIR="$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)/Docker/llm/models"
MODEL_FILE="LFM3-1.7B-Q4_K_M.gguf"
URL="https://huggingface.co/LiquidAI/LFM3-1.7B-GGUF/resolve/main/${MODEL_FILE}"
# sha256 du blob huggingface (oid LFS), identique au modèle servi sur 192.168.1.59.
SHA256="3793e1e6e2266919d6e015287221b41100175a98eddaba92e111aed3b05c93c4"

mkdir -p "${MODEL_DIR}"
TARGET="${MODEL_DIR}/${MODEL_FILE}"

if [[ -f "${TARGET}" ]] && echo "${SHA256}  ${TARGET}" | sha256sum -c --quiet -; then
    echo "Modèle déjà présent et valide : ${TARGET}"
    exit 0
fi

echo "Téléchargement de ${MODEL_FILE} (~1,1 Go)…"
curl --fail --location --continue-at - --output "${TARGET}.part" "${URL}"

echo "${SHA256}  ${TARGET}.part" | sha256sum -c -
mv "${TARGET}.part" "${TARGET}"
echo "Modèle prêt : ${TARGET}"
