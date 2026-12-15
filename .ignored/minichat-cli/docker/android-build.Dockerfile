# Image de build de l'application Android : JDK 17, SDK Android (API 36), NDK et
# chaîne Rust (cibles Android + cargo-ndk), pour que `./gradlew :app:assembleDebug`
# fonctionne sans rien installer sur la machine hôte.
#
# Construction (le contexte est le dossier docker/ : rien du dépôt n'est nécessaire,
# et cela évite de lire target/, propriété de root après un build en conteneur) :
#   docker build -f docker/android-build.Dockerfile -t minichat-android-build docker
# Utilisation (voir docs/ANDROID.md) :
#   docker run --rm -v "$PWD":/w -w /w/android \
#     -v minichat-gradle-home:/opt/gradle-home \
#     -v minichat-debug-keystore:/root/.android \
#     -v minichat-cargo-registry:/usr/local/cargo/registry \
#     minichat-android-build ./gradlew :app:assembleDebug
FROM rust:1-bookworm

ENV DEBIAN_FRONTEND=noninteractive \
    ANDROID_SDK_ROOT=/opt/android-sdk \
    ANDROID_HOME=/opt/android-sdk \
    ANDROID_NDK_HOME=/opt/android-sdk/ndk/27.2.12479018 \
    JAVA_HOME=/usr/lib/jvm/java-17-openjdk-amd64 \
    GRADLE_USER_HOME=/opt/gradle-home

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        openjdk-17-jdk-headless \
        unzip \
        curl \
        ca-certificates \
    && rm -rf /var/lib/apt/lists/*

# Outils en ligne de commande du SDK : nécessaires à sdkmanager/avdmanager.
ARG CMDLINE_TOOLS_ZIP=commandlinetools-linux-11076708_latest.zip
RUN mkdir -p "$ANDROID_SDK_ROOT/cmdline-tools" \
    && curl -fsSL -o /tmp/cmdline-tools.zip \
        "https://dl.google.com/android/repository/$CMDLINE_TOOLS_ZIP" \
    && unzip -q /tmp/cmdline-tools.zip -d /tmp/cmdline-tools \
    && mv /tmp/cmdline-tools/cmdline-tools "$ANDROID_SDK_ROOT/cmdline-tools/latest" \
    && rm -rf /tmp/cmdline-tools.zip /tmp/cmdline-tools

ENV PATH=$PATH:$ANDROID_SDK_ROOT/cmdline-tools/latest/bin:$ANDROID_SDK_ROOT/platform-tools

# Plateforme et outils exigés par app/build.gradle.kts (compileSdk = 36), plus le NDK
# utilisé par cargo-ndk pour produire les .so des trois ABI déclarées.
RUN yes | sdkmanager --licenses > /dev/null \
    && sdkmanager --install \
        "platform-tools" \
        "platforms;android-36" \
        "build-tools;36.0.0" \
        "ndk;27.2.12479018" > /dev/null

# Cibles Rust de l'application et le pont vers le NDK.
RUN rustup target add \
        aarch64-linux-android \
        armv7-linux-androideabi \
        x86_64-linux-android \
    && cargo install cargo-ndk --locked
