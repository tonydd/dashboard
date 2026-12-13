#!/usr/bin/env python3
"""Émulation locale du research-middleware pour la stack de test (compose.llm.yml).

Reproduit uniquement les contrats consommés par le dashboard Symfony
(ChatMiddlewareClient, ChatAdminService, ChatResearchService), en remplaçant
les dépendances host de la vraie pile (~/Nextcloud/Logiciels/local-research-agent) :

- llama-server reste réel (conteneur `llm`), mais sans superviseur CPU/iGPU :
  LLM_BASE_URL pointe directement dessus ;
- SearXNG et trafilatura sont remplacés par des réponses déterministes en dur
  (SEARCH_BACKEND=canned), suffisantes pour tester le pipeline recherche ;
- PUT /admin/config persiste la configuration (profils appliqués dès la
  requête suivante) mais ne redémarre jamais le backend : les paramètres de
  démarrage du conteneur `llm` sont fixés par compose.llm.yml.

Contrats exposés (tous derrière `Authorization: Bearer <MIDDLEWARE_TOKEN>`) :
- GET  /health                 -> {"status", "llm", "searxng", "busy"}
- GET  /search                 -> résultats SearXNG en dur
- GET  /shopping               -> produits en dur (émulation du métamoteur
                                  Node + Chromium headless du serveur home)
- POST /extract                -> extraits en dur ({"urls", "max_chars"})
- POST /v1/chat/completions    -> proxy llama-server, verrou fichier (409),
                                  champ "level" (fast|fast_low|local|standard|deep|
                                  research|assistant|office|classify|classify_low)
- GET/PUT /admin/config        -> profils + section serveur (persistés en JSON)
"""
from __future__ import annotations

import asyncio
import fcntl
import json
import logging
import os
from contextlib import asynccontextmanager
from pathlib import Path
from typing import Any

import httpx
from fastapi import FastAPI, Request
from fastapi.responses import JSONResponse, Response, StreamingResponse

logging.basicConfig(level=os.getenv("LOG_LEVEL", "INFO"))
log = logging.getLogger("middleware-stub")

MIDDLEWARE_TOKEN = os.getenv("MIDDLEWARE_TOKEN", "")
if not MIDDLEWARE_TOKEN:
    raise RuntimeError("MIDDLEWARE_TOKEN est obligatoire : refuser de démarrer sans token.")

MIDDLEWARE_HOST = os.getenv("MIDDLEWARE_HOST", "0.0.0.0")
MIDDLEWARE_PORT = int(os.getenv("MIDDLEWARE_PORT", "8090"))
LLM_BASE_URL = os.getenv("LLM_BASE_URL", "http://127.0.0.1:8081").rstrip("/")
SEARCH_BACKEND = os.getenv("SEARCH_BACKEND", "canned")  # seul mode : canned
STUB_STATE_DIR = Path(os.getenv("STUB_STATE_DIR", "/var/lib/middleware-stub"))
CONFIG_PATH = STUB_STATE_DIR / "llm-config.json"
LOCK_PATH = STUB_STATE_DIR / "research.lock"

# Vraies valeurs de ~/Nextcloud/Logiciels/local-research-agent/llm_config.py,
# pour que l'admin « Chat IA » du dashboard se comporte comme en production.
PROFILE_NAMES = (
    "fast", "fast_low", "local", "standard", "deep", "research",
    "assistant", "office", "classify", "classify_low",
)
REASONING_EFFORTS = {"none", "low", "medium", "high"}
DEFAULT_PROFILES: dict[str, dict[str, Any]] = {
    "fast": {
        "max_tokens": 350, "temperature": 0.15, "top_p": 0.9,
        "reasoning_effort": "none", "top_k": None, "repeat_penalty": None, "extra": {},
    },
    # Planification des relances (dès le 2e message) : raisonnement léger pour
    # décider si une nouvelle recherche web est nécessaire. max_tokens élargi :
    # les tokens de raisonnement comptent dans le budget.
    "fast_low": {
        "max_tokens": 800, "temperature": 0.15, "top_p": 0.9,
        "reasoning_effort": "low", "top_k": None, "repeat_penalty": None, "extra": {},
    },
    # Niveau unique du chat public, issu de la fusion de standard, deep et
    # investigation : un seul profil pour l'évaluation multi-tours et la
    # synthèse finale. Raisonnement élevé (recoupement) et budget large, la
    # lenteur étant assumée (génération en arrière-plan + notification).
    "local": {
        "max_tokens": 4096, "temperature": 0.1, "top_p": 0.9,
        "reasoning_effort": "high", "top_k": None, "repeat_penalty": None, "extra": {},
    },
    # Niveaux fusionnés : plus sélectionnés par le chat, conservés pour les
    # clients non mis à jour, le rejeu des messages historiques et la
    # distillation nocturne.
    "standard": {
        "max_tokens": 700, "temperature": 0.15, "top_p": 0.9,
        "reasoning_effort": "none", "top_k": None, "repeat_penalty": None, "extra": {},
    },
    "deep": {
        "max_tokens": 3000, "temperature": 0.15, "top_p": 0.9,
        "reasoning_effort": "high", "top_k": None, "repeat_penalty": None, "extra": {},
    },
    "research": {
        "max_tokens": 8000, "temperature": 0.1, "top_p": 0.9,
        "reasoning_effort": "high", "top_k": None, "repeat_penalty": None, "extra": {},
    },
    # Mode Assistant : boucle d'outils (décision JSON + réponse finale) —
    # raisonnement léger pour des décisions fiables sur le petit modèle.
    "assistant": {
        "max_tokens": 2000, "temperature": 0.15, "top_p": 0.9,
        "reasoning_effort": "low", "top_k": None, "repeat_penalty": None, "extra": {},
    },
    # Complétions « bureau » Euro-Office (plugin IA, /api/chat/office) :
    # raisonnement léger, budget large (le raisonnement compte dans max_tokens).
    "office": {
        "max_tokens": 4000, "temperature": 0.2, "top_p": 0.9,
        "reasoning_effort": "low", "top_k": None, "repeat_penalty": None, "extra": {},
    },
    # Classifieur documentaire nocturne (doc-classifier sur .59) : sortie JSON
    # courte et contrainte, raisonnement coupé (avec le raisonnement actif,
    # LFM3 renvoie un contenu vide).
    "classify": {
        "max_tokens": 500, "temperature": 0.1, "top_p": 0.9,
        "reasoning_effort": "none", "top_k": 50, "repeat_penalty": 1.1, "extra": {},
    },
    # 2e essai du classifieur : raisonnement faible pour fiabiliser le JSON.
    "classify_low": {
        "max_tokens": 1000, "temperature": 0.1, "top_p": 0.9,
        "reasoning_effort": "low", "top_k": 50, "repeat_penalty": 1.1, "extra": {},
    },
}
DEFAULT_SERVER: dict[str, Any] = {
    "model": "LiquidAI/LFM3-1.7B-GGUF:Q4_K_M",
    "ctx": 32768, "threads": 4, "threads_batch": 4, "parallel": 1,
    "temp": 0.1, "top_k": 50, "repeat_penalty": 1.1,
    "reasoning": "auto", "reasoning_budget": 256,
    "extra_args": [],
}

CANNED_SEARCH_RESULTS = [
    {
        "url": "https://example.org/guide/chat-local",
        "title": "Guide pratique du chat local",
        "content": (
            "Guide de référence couvrant la mise en place d'un assistant conversationnel local : "
            "choix du modèle, paramètres d'échantillonnage, mémoire de conversation et résumés. "
            "Les sections décrivent le pipeline complet, de la question de l'utilisateur à la "
            "réponse de l'agent, en passant par la recherche de sources et leur extraction."
        ),
        "engine": "stub",
    },
    {
        "url": "https://example.net/notes/pipeline-asynchrone",
        "title": "Notes sur le pipeline asynchrone d'un chat",
        "content": (
            "Retour d'expérience sur un pipeline de génération asynchrone : file de messages, "
            "worker unique pour le modèle local, résumé différé des échanges et renommage "
            "automatique des conversations à partir d'un titre court généré par le modèle."
        ),
        "engine": "stub",
    },
    {
        "url": "https://example.com/faq/summarize",
        "title": "FAQ : résumés et mots-clés",
        "content": (
            "Questions fréquentes sur la production de résumés en JSON strict, l'extraction de "
            "mots-clés couvrant la question et la réponse, et la consolidation d'un profil "
            "utilisateur durable au fil des conversations."
        ),
        "engine": "stub",
    },
]

app = FastAPI(title="Middleware Stub (test local)", version="0.1.0", docs_url=None, redoc_url=None)


class BearerAuthMiddleware:
    """Rejette toute requête sans `Authorization: Bearer <MIDDLEWARE_TOKEN>` (401)."""

    def __init__(self, app):
        self.app = app

    async def __call__(self, scope, receive, send):
        if scope["type"] != "http":
            await self.app(scope, receive, send)
            return
        headers = dict(
            (k.decode("latin-1").lower(), v.decode("latin-1"))
            for k, v in scope.get("headers", [])
        )
        if headers.get("authorization", "") != f"Bearer {MIDDLEWARE_TOKEN}":
            response = JSONResponse({"detail": "Non autorisé."}, status_code=401)
            await response(scope, receive, send)
            return
        await self.app(scope, receive, send)


app.add_middleware(BearerAuthMiddleware)


def _try_lock() -> int | None:
    """Acquiert le verrou partagé (non bloquant). Retourne le fd, ou None si occupé."""
    STUB_STATE_DIR.mkdir(parents=True, exist_ok=True)
    fd = os.open(LOCK_PATH, os.O_CREAT | os.O_RDWR | os.O_CLOEXEC, 0o600)
    try:
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        os.close(fd)
        return None
    return fd


class ConfigError(ValueError):
    pass


def _normalize_profiles(raw: Any) -> dict[str, dict[str, Any]]:
    if not isinstance(raw, dict):
        raise ConfigError("Section « profiles » invalide (objet attendu).")
    unknown = sorted(set(raw) - set(PROFILE_NAMES))
    if unknown:
        raise ConfigError(f"Profil inconnu : {', '.join(unknown)} ({'|'.join(PROFILE_NAMES)}).")
    profiles: dict[str, dict[str, Any]] = {}
    for name in PROFILE_NAMES:
        data = raw.get(name)
        if data is None:
            data = DEFAULT_PROFILES[name]
        if not isinstance(data, dict):
            raise ConfigError(f"Profil « {name} » invalide (objet attendu).")
        effort = data.get("reasoning_effort", DEFAULT_PROFILES[name]["reasoning_effort"])
        if effort not in REASONING_EFFORTS:
            raise ConfigError(f"Profil « {name} » : reasoning_effort doit être parmi {sorted(REASONING_EFFORTS)}.")
        try:
            max_tokens = int(data.get("max_tokens", DEFAULT_PROFILES[name]["max_tokens"]))
            temperature = float(data.get("temperature", DEFAULT_PROFILES[name]["temperature"]))
            top_p = float(data.get("top_p", DEFAULT_PROFILES[name]["top_p"]))
        except (TypeError, ValueError) as exc:
            raise ConfigError(f"Profil « {name} » : valeur numérique invalide ({exc}).") from exc
        extra = data.get("extra") or {}
        if not isinstance(extra, dict):
            raise ConfigError(f"Profil « {name} » : « extra » doit être un objet.")
        profiles[name] = {
            "max_tokens": max_tokens,
            "temperature": temperature,
            "top_p": top_p,
            "reasoning_effort": effort,
            "top_k": data.get("top_k"),
            "repeat_penalty": data.get("repeat_penalty"),
            "extra": dict(extra),
        }
    return profiles


def _normalize_server(raw: Any) -> dict[str, Any]:
    if not isinstance(raw, dict):
        raise ConfigError("Section « server » invalide (objet attendu).")
    merged = {**DEFAULT_SERVER, **{k: v for k, v in raw.items() if v is not None}}
    extra_args = merged.get("extra_args") or []
    if not isinstance(extra_args, list):
        raise ConfigError("server.extra_args doit être une liste.")
    merged["extra_args"] = [str(a) for a in extra_args]
    return merged


def load_config() -> dict[str, Any]:
    if CONFIG_PATH.exists():
        try:
            raw = json.loads(CONFIG_PATH.read_text())
        except (json.JSONDecodeError, OSError):
            log.warning("Config illisible (%s), valeurs par défaut.", CONFIG_PATH)
        else:
            try:
                return {"profiles": _normalize_profiles(raw.get("profiles")), "server": _normalize_server(raw.get("server"))}
            except ConfigError as exc:
                log.warning("Config invalide (%s), valeurs par défaut.", exc)
    return {
        "profiles": {name: dict(data) for name, data in DEFAULT_PROFILES.items()},
        "server": dict(DEFAULT_SERVER),
    }


def save_config(config: dict[str, Any]) -> None:
    STUB_STATE_DIR.mkdir(parents=True, exist_ok=True)
    CONFIG_PATH.write_text(json.dumps(config, ensure_ascii=False, indent=2))


def profile_payload_params(level: str) -> dict[str, Any] | None:
    profile = load_config()["profiles"].get(level)
    if profile is None:
        return None
    params: dict[str, Any] = {}
    for key in ("max_tokens", "temperature", "top_p", "reasoning_effort", "top_k", "repeat_penalty"):
        if profile.get(key) is not None:
            params[key] = profile[key]
    params.update(profile.get("extra") or {})
    return params


async def _dependency_ok(url: str, timeout: float = 3.0) -> bool:
    try:
        async with httpx.AsyncClient(timeout=timeout) as client:
            resp = await client.get(url)
            return resp.status_code < 500
    except httpx.HTTPError:
        return False


@app.get("/health")
async def health() -> dict[str, Any]:
    llm_ok = await _dependency_ok(f"{LLM_BASE_URL}/health")
    fd = _try_lock()
    busy = fd is None
    if fd is not None:
        os.close(fd)
    # Recherche en dur : toujours disponible côté dashboard (pas de SearXNG local).
    return {"status": "ok", "llm": llm_ok, "searxng": True, "busy": busy, "backend": SEARCH_BACKEND}


@app.get("/search")
async def search(request: Request):
    query = request.query_params.get("q", "")
    results = [
        {**result, "content": f"[{query}] {result['content']}" if query else result["content"]}
        for result in CANNED_SEARCH_RESULTS
    ]
    return {"query": query, "results": results}


@app.get("/shopping")
async def shopping(request: Request):
    """Métamoteur shopping en dur (émulation : pas de Chromium en local).

    Contrat du vrai service (Node + Chromium headless du serveur home) :
    {query, results: [{site, title, price, priceText, url}], sites:
    [{site, ok, count, error?}], cached, tookMs} — cdiscount échoue
    volontairement pour tester le repli par site côté pipeline.
    """
    query = request.query_params.get("q", "")
    return {
        "query": query,
        "results": [
            {
                "site": "amazon.fr",
                "title": "Perceuse-visseuse sans fil 18 V (émulation)",
                "price": 59.99,
                "priceText": "59,99 €",
                "url": "https://www.amazon.fr/dp/STUB0001",
            },
            {
                "site": "amazon.fr",
                "title": "Perceuse à percussion 750 W (émulation)",
                "price": 89.9,
                "priceText": "89,90 €",
                "url": "https://www.amazon.fr/dp/STUB0002",
            },
        ],
        "sites": [
            {"site": "amazon.fr", "ok": True, "count": 2},
            {"site": "cdiscount.com", "ok": False, "count": 0, "error": "bloqué (anti-bot) — émulation"},
        ],
        "cached": False,
        "tookMs": 1200,
    }


@app.post("/extract")
async def extract(request: Request):
    try:
        payload = await request.json()
    except (json.JSONDecodeError, UnicodeDecodeError):
        return JSONResponse({"detail": "Corps JSON invalide."}, status_code=400)
    urls = payload.get("urls") if isinstance(payload, dict) else None
    if not isinstance(urls, list) or not all(isinstance(u, str) for u in urls):
        return JSONResponse({"detail": "« urls » doit être une liste de chaînes."}, status_code=400)
    try:
        max_chars = int(payload.get("max_chars", 2000))
    except (TypeError, ValueError):
        return JSONResponse({"detail": "« max_chars » doit être un entier."}, status_code=400)
    max_chars = max(100, min(max_chars, 2500))
    extracts = [
        {
            "url": url,
            "final_url": url,
            "ok": True,
            "text": (
                f"Texte principal extrait (émulation) de {url}. Contenu déterministe : il décrit "
                "la page source avec suffisamment de mots pour que le pipeline de recherche du "
                "dashboard le citationne, sans dépendre du réseau. "
                "Il inclut quelques phrases pour remplir l'extrait complet."
            )[:max_chars],
        }
        for url in urls
    ]
    return {"extracts": extracts}


class CancellableStreamingResponse(StreamingResponse):
    """Propage la déconnexion client à l'upstream (libère le verrou fichier)."""

    async def stream_response(self, send):
        try:
            await super().stream_response(send)
        finally:
            await self.body_iterator.aclose()

    async def __call__(self, scope, receive, send):
        stream = asyncio.create_task(self.stream_response(send))
        disconnect = asyncio.create_task(self.listen_for_disconnect(receive))
        try:
            done, _ = await asyncio.wait((stream, disconnect), return_when=asyncio.FIRST_COMPLETED)
            for task in done:
                task.result()
        finally:
            for task in (stream, disconnect):
                if not task.done():
                    task.cancel()
            await asyncio.gather(stream, disconnect, return_exceptions=True)
        if self.background is not None:
            await self.background()


@app.post("/v1/chat/completions")
async def chat_completions(request: Request):
    """Proxy llama-server : verrou fichier (409 si occupé), champ « level » traduit en paramètres."""
    fd = _try_lock()
    if fd is None:
        return JSONResponse(
            {"detail": "Une génération est déjà en cours. Réessaie lorsqu'elle sera terminée."},
            status_code=409,
        )
    try:
        raw_body = await request.body()
        try:
            payload = json.loads(raw_body)
        except (json.JSONDecodeError, UnicodeDecodeError):
            return JSONResponse({"detail": "Corps JSON invalide."}, status_code=400)
        if not isinstance(payload, dict):
            return JSONResponse({"detail": "Corps JSON invalide."}, status_code=400)
        level = payload.pop("level", None)
        if level is not None:
            params = profile_payload_params(level)
            if params is None:
                return JSONResponse({"detail": f"Niveau inconnu ({'|'.join(PROFILE_NAMES)})."}, status_code=400)
            payload.update(params)
        body = json.dumps(payload).encode()
        try:
            # Contexte volontairement non fermé ici : il vit jusqu'à la fin du
            # StreamingResponse (voir le vrai middleware.py pour le détail).
            client = httpx.AsyncClient(timeout=600.0)

            async def close_upstream():
                await upstream.aclose()
                await client.aclose()

            from starlette.background import BackgroundTask

            req = client.build_request(
                "POST",
                f"{LLM_BASE_URL}/v1/chat/completions",
                content=body,
                headers={"Content-Type": "application/json"},
            )
            upstream = await client.send(req, stream=True)
            if upstream.status_code >= 400:
                content = await upstream.aread()
                await close_upstream()
                return JSONResponse(
                    {"detail": f"LLM en erreur ({upstream.status_code}).", "upstream": content.decode("utf-8", "replace")[:500]},
                    status_code=502,
                )
            return CancellableStreamingResponse(
                upstream.aiter_raw(),
                status_code=upstream.status_code,
                media_type=upstream.headers.get("content-type", "application/json"),
                background=BackgroundTask(close_upstream),
            )
        except httpx.HTTPError as exc:
            log.warning("llama-server injoignable : %s", exc)
            return JSONResponse({"detail": f"llama-server injoignable : {exc}"}, status_code=503)
    finally:
        os.close(fd)


@app.get("/admin/config")
async def admin_get_config() -> dict[str, Any]:
    return load_config()


@app.put("/admin/config")
async def admin_put_config(request: Request):
    """Sauvegarde la configuration. Émulation : aucun redémarrage du backend."""
    try:
        payload = await request.json()
        if not isinstance(payload, dict):
            raise ConfigError("Corps JSON invalide (objet attendu).")
        profiles = _normalize_profiles(payload.get("profiles"))
        server = _normalize_server(payload.get("server"))
    except (json.JSONDecodeError, UnicodeDecodeError):
        return JSONResponse({"detail": "Corps JSON invalide."}, status_code=400)
    except ConfigError as exc:
        return JSONResponse({"detail": str(exc)}, status_code=400)

    try:
        save_config({"profiles": profiles, "server": server})
    except OSError as exc:
        log.error("Écriture de la config impossible : %s", exc)
        return JSONResponse({"detail": f"Écriture de la configuration impossible : {exc}"}, status_code=500)

    return {
        "status": "ok",
        "restarted": False,
        "detail": "Configuration enregistrée (émulation : le backend n'est pas redémarré).",
    }


if __name__ == "__main__":
    import uvicorn

    uvicorn.run(app, host=MIDDLEWARE_HOST, port=MIDDLEWARE_PORT)
