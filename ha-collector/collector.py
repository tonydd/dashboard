#!/usr/bin/env python3
"""Local Home Assistant collector for the public dashboard.

Polls the Home Assistant REST API on the LAN and pushes the filtered entity
states to the dashboard's authenticated ingestion endpoint
(POST /api/home/states, Bearer HOME_PUSH_TOKEN). No inbound network access is
needed on this host: the collector only initiates outgoing connections.

Configuration comes from the environment (see .env.example):
  HA_URL           Home Assistant base URL, e.g. http://192.168.1.59:8123
  HA_TOKEN         Home Assistant long-lived access token
  DASHBOARD_URL    Dashboard base URL, e.g. https://dendrijver.duckdns.org
  HOME_PUSH_TOKEN  Dashboard ingestion bearer token
  DOMAINS          Comma-separated entity domains to push (default: climate)
  POLL_SECONDS     Home Assistant polling interval (default: 30)
  PUSH_INTERVAL    Maximum seconds between two dashboard pushes (default: 60)
"""

import json
import os
import signal
import sys
import time
import urllib.error
import urllib.request

HA_URL = os.environ.get("HA_URL", "").rstrip("/")
HA_TOKEN = os.environ.get("HA_TOKEN", "")
DASHBOARD_URL = os.environ.get("DASHBOARD_URL", "").rstrip("/")
HOME_PUSH_TOKEN = os.environ.get("HOME_PUSH_TOKEN", "")
DOMAINS = tuple(d.strip() for d in os.environ.get("DOMAINS", "climate").split(",") if d.strip())
POLL_SECONDS = int(os.environ.get("POLL_SECONDS", "30"))
PUSH_INTERVAL = int(os.environ.get("PUSH_INTERVAL", "60"))

running = True


def stop(*_args):
    global running
    running = False


def log(message):
    print(time.strftime("%Y-%m-%d %H:%M:%S"), message, flush=True)


def fetch_states():
    request = urllib.request.Request(
        f"{HA_URL}/api/states",
        headers={"Authorization": f"Bearer {HA_TOKEN}", "Accept": "application/json"},
    )
    with urllib.request.urlopen(request, timeout=10) as response:
        return json.load(response)


def trim(states):
    """Keep only the fields the dashboard needs, filtered by domain."""
    trimmed = []
    for state in states:
        entity_id = state.get("entity_id", "")
        if entity_id.split(".", 1)[0] not in DOMAINS:
            continue
        trimmed.append(
            {
                "entity_id": entity_id,
                "state": state.get("state", "unknown"),
                "attributes": state.get("attributes", {}),
                "last_updated": state.get("last_updated"),
            }
        )
    return trimmed


def push(states):
    body = json.dumps({"states": states}).encode()
    request = urllib.request.Request(
        f"{DASHBOARD_URL}/api/home/states",
        data=body,
        headers={
            "Authorization": f"Bearer {HOME_PUSH_TOKEN}",
            "Content-Type": "application/json",
        },
        method="POST",
    )
    with urllib.request.urlopen(request, timeout=10) as response:
        response.read()
        return response.status


def main():
    global running
    for name, value in [
        ("HA_URL", HA_URL),
        ("HA_TOKEN", HA_TOKEN),
        ("DASHBOARD_URL", DASHBOARD_URL),
        ("HOME_PUSH_TOKEN", HOME_PUSH_TOKEN),
    ]:
        if not value:
            log(f"fatal: {name} is not configured")
            return 1

    signal.signal(signal.SIGTERM, stop)
    signal.signal(signal.SIGINT, stop)

    log(f"starting: domains={','.join(DOMAINS)} poll={POLL_SECONDS}s push<={PUSH_INTERVAL}s")
    last_payload = None
    last_push = 0.0
    while running:
        try:
            payload = trim(fetch_states())
            now = time.monotonic()
            if payload != last_payload or now - last_push >= PUSH_INTERVAL:
                status = push(payload)
                if status == 202:
                    log(f"pushed {len(payload)} states")
                    last_payload = payload
                    last_push = now
                else:
                    log(f"unexpected push status {status}")
            else:
                log(f"no change ({len(payload)} states)")
        except urllib.error.HTTPError as error:
            log(f"HTTP error: {error.code} {error.reason}")
        except (urllib.error.URLError, TimeoutError, json.JSONDecodeError, OSError) as error:
            log(f"error: {error}")

        for _ in range(POLL_SECONDS):
            if not running:
                break
            time.sleep(1)

    log("stopped")
    return 0


if __name__ == "__main__":
    sys.exit(main())
