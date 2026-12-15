#!/usr/bin/env bash
# Harnais JNI sans Gradle : construit libminichat_core.so (pont JNI) dans Docker, compile le
# harnais Java puis l'exécute contre la bibliothèque native.
set -euo pipefail

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BUILD_DIR="$REPO/build/jni-harness"

die() {
  echo "check-jni : $*" >&2
  exit 1
}

command -v docker >/dev/null 2>&1 || die "docker est introuvable : la toolchain Rust n'existe pas sur l'hôte, la bibliothèque doit être construite dans l'image rust:1."
command -v javac >/dev/null 2>&1 || die "javac est introuvable : installez un JDK (>= 11, pour com.sun.net.httpserver)."
command -v java >/dev/null 2>&1 || die "java est introuvable : installez un JRE."

echo "== 1/3 construction de libminichat_core.so (caractéristique jni) dans rust:1 =="
docker run --rm \
  -v "$REPO":/w \
  -v minichat-cargo:/usr/local/cargo/registry \
  -w /w \
  rust:1 \
  cargo build --features minichat-core/jni

LIB="$REPO/target/debug/libminichat_core.so"
[ -f "$LIB" ] || die "bibliothèque native absente : $LIB"

echo "== 2/3 compilation du harnais Java =="
rm -rf "$BUILD_DIR"
mkdir -p "$BUILD_DIR"
javac -d "$BUILD_DIR" \
  "$REPO/android/jni-harness/src/com/anthony/minichat/core/NativeBridge.java" \
  "$REPO/android/jni-harness/src/MinichatJniHarness.java"

echo "== 3/3 exécution du harnais =="
cd "$BUILD_DIR"
java -Djava.library.path="$REPO/target/debug" -cp "$BUILD_DIR" MinichatJniHarness
