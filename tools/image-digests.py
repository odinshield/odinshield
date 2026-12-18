#!/usr/bin/env python3

# SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
#
# SPDX-License-Identifier: AGPL-3.0-or-later

"""Base images pinned by digest (#198) — report, or refresh them to what their tags point to now.

The Dockerfile pins its base images as `image:tag@sha256:…` (the form of dunglas/symfony-docker#974),
so a repointed tag cannot change what gets built. Without Dependabot the digests only move when this
runs: `make digests` reports, `make digests-update` writes, and `make release` refreshes them before
the release commit, so every release picks up the Debian security updates of its base images.

Pins are read from the `FROM … @…` lines of the Dockerfile; `${ARG}` references resolve to the ARG
defaults (FRANKENPHP_VERSION / FRANKENPHP_DIGEST). An update replaces the old digest with the new one
wherever it appears in the files below (FRANKENPHP_DIGEST is mirrored in Makefile and compose.override.yaml).
The tag never changes here: version bumps stay a decision (two-week rule), only the digest follows the tag.

Reads the public Docker Hub registry API without a token; needs no docker CLI.
"""
from __future__ import annotations

import json
import re
import sys
import urllib.request
from email.message import Message
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
FILES = ["Dockerfile", "Makefile", "compose.override.yaml"]
INDEX_TYPES = ("application/vnd.oci.image.index.v1+json", "application/vnd.docker.distribution.manifest.list.v2+json")
MANIFEST_TYPES = ("application/vnd.oci.image.manifest.v1+json", "application/vnd.docker.distribution.manifest.v2+json")


def main() -> int:
    update = "--update" in sys.argv[1:]
    pins = _pins((ROOT / "Dockerfile").read_text())
    if not pins:
        print("no FROM … @sha256 lines found in the Dockerfile", file=sys.stderr)
        return 2

    print(f"{'image':<36}{'pinned':<16}{'current':<16}{'created':<12}status")
    stale: dict[str, str] = {}
    failed = False
    for image, tag, pinned in pins:
        try:
            current, created, extra = _resolve(image, tag)
        except Exception as e:  # one failing lookup must not hide the others
            print(f"{image + ':' + tag:<36}{_short(pinned):<16}{'?':<16}{'':<12}lookup failed: {e}")
            failed = True
            continue
        status = "ok" if current == pinned else "digest moved"
        if current != pinned:
            stale[pinned] = current
        print(f"{image + ':' + tag:<36}{_short(pinned):<16}{_short(current):<16}{created:<12}{status}{'; ' + extra if extra else ''}")

    if not update:
        return 0
    if failed:
        print("ERROR: not every digest could be resolved — nothing written", file=sys.stderr)
        return 1
    for name in FILES:
        path = ROOT / name
        text = path.read_text()
        new = text
        for old, current in stale.items():
            new = new.replace(old, current)
        if new != text:
            path.write_text(new)
            print(f"updated {name}")
    if not stale:
        print("all digests current")

    return 0


def _pins(dockerfile: str) -> list[tuple[str, str, str]]:
    args = dict(re.findall(r"^ARG\s+(\w+)=(\S+)\s*$", dockerfile, re.M))
    pins = []
    for ref in re.findall(r"^FROM\s+(\S+@\S+)", dockerfile, re.M):
        ref = re.sub(r"\$\{(\w+)\}", lambda m: args.get(m.group(1), m.group(0)), ref)
        name, digest = ref.split("@", 1)
        image, tag = name.rsplit(":", 1)
        pins.append((image, tag, digest))

    return pins


def _resolve(image: str, tag: str) -> tuple[str, str, str]:
    """Index digest of the tag, plus the creation date and PHP version of its linux/amd64 image."""
    repo = image if "/" in image else f"library/{image}"
    token = _get(f"https://auth.docker.io/token?service=registry.docker.io&scope=repository:{repo}:pull")[1]["token"]
    auth = {"Authorization": f"Bearer {token}"}
    headers, index = _get(f"https://registry-1.docker.io/v2/{repo}/manifests/{tag}", {**auth, "Accept": ",".join(INDEX_TYPES)})
    if index.get("mediaType") not in INDEX_TYPES:
        raise ValueError(f"{image}:{tag} is not a multi-arch index ({index.get('mediaType')})")
    amd64 = next(m["digest"] for m in index["manifests"] if m.get("platform", {}).get("architecture") == "amd64")
    manifest = _get(f"https://registry-1.docker.io/v2/{repo}/manifests/{amd64}", {**auth, "Accept": ",".join(MANIFEST_TYPES)})[1]
    config = _get(f"https://registry-1.docker.io/v2/{repo}/blobs/{manifest['config']['digest']}", auth)[1]
    php = next((e.split("=", 1)[1] for e in config.get("config", {}).get("Env") or [] if e.startswith("PHP_VERSION=")), "")

    return headers["Docker-Content-Digest"], config.get("created", "")[:10], f"PHP {php}" if php else ""


def _get(url: str, headers: dict[str, str] | None = None) -> tuple[Message, dict]:
    req = urllib.request.Request(url, headers={"User-Agent": "odinshield-make-digests", **(headers or {})})
    with urllib.request.urlopen(req, timeout=20) as r:
        return r.headers, json.load(r)


def _short(digest: str) -> str:
    return digest.removeprefix("sha256:")[:12]


if __name__ == "__main__":
    sys.exit(main())
