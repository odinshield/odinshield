<!--
SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net

SPDX-License-Identifier: AGPL-3.0-or-later
-->

# OdinShield

Pragmatic vulnerability management — track software vulnerabilities across your asset
groups and prioritise remediation by an **effective risk score** derived from severity,
asset criticality, network exposure and data sensitivity. OdinShield pulls
CSAF advisories automatically, enriches findings with exploitation data, and notifies the
responsible owners by mail.

The user interface is in German.

This guide is for administrators who host OdinShield themselves with Docker. OdinShield
runs as one container image (FrankenPHP) used twice — web application and background
worker — plus a PostgreSQL database, fronted by [Traefik](https://traefik.io/) for TLS.
How to use the application is described in the user manual inside the app, at `/manual`.

## Advisory sources

| Source | What it is | Scope |
|---|---|---|
| **CSAF** | Trusted Providers (BSI WID, CISA, Red Hat, Siemens, …), discovered via the BSI aggregator; the 42 OT vendors of the CERT@VDE aggregator (Phoenix Contact, WAGO, Beckhoff, Festo, …) are registered **disabled** — enable the ones you run with `odinshield:csaf:provider-toggle enable <key>` | Creates and updates vulnerabilities. Matches vendor/product **keys** (plus aliases) and the inventory **version** — no CPE |
| **FIRST EPSS + CISA KEV** | Daily enrichment — adds an EPSS score and the actively-exploited flag | Every open vulnerability with a CVE, whatever its source. Never creates a vulnerability |

The CSAF importer only ever touches software whose maintenance source is **Import**, and
it never auto-resolves a finding — a human always confirms remediation.

## Requirements

- A Docker host with Docker Compose v2 and `git`
- A running **Traefik** instance on an external Docker network, with entrypoints
  `web` (80) and `websecure` (443) and a TLS certificate resolver
- An SMTP server for notification mails (optional, but without it nobody hears about
  new findings, paused imports or new releases)
- Outbound HTTPS from the host — see the next section

## Network access

OdinShield needs outbound HTTPS (443) to these destinations; it accepts no inbound
connection except through Traefik.

| Destination | Purpose |
|---|---|
| `wid.cert-bund.de` | BSI CSAF aggregator — lists the CSAF providers |
| `aggregator.certvde.com` | CERT@VDE CSAF aggregator — lists 42 OT vendors, registered disabled |
| **every enabled provider the aggregators list** | CSAF documents and their signatures (CERT@VDE: `*.csaf-tp.certvde.com`). The lists change when a provider is added or removed, so a fixed allow-list of hosts will go stale; prefer allowing HTTPS out, or an HTTP proxy |
| `api.first.org` | EPSS scores |
| `www.cisa.gov` | Known Exploited Vulnerabilities (KEV) catalogue |
| `raw.githubusercontent.com` | Release check (`version.json`); also the KEV mirror if you set `EXPLOITATION_KEV_URL` |
| your SMTP server | Notification mails |

Without internet access set `UPDATE_CHECK_ENABLED=0`; the CSAF and exploitation imports
then fail and pause themselves after repeated errors. Outbound requests to private
address ranges are blocked on purpose — `OUTBOUND_ALLOWED_SUBNETS` lists exceptions,
e.g. an HTTP proxy on a private address. Building the image additionally needs Docker
Hub, the Debian mirrors, Packagist and GitHub (PHP packages, Pagefind) and jsDelivr
(JavaScript packages).

## Build the image

OdinShield is distributed as source. Build the image from a release tag — releases and
their notes are listed at <https://github.com/odinshield/odinshield/releases>.

```bash
git clone https://github.com/odinshield/odinshield.git
cd odinshield
git checkout v2.3.6     # the release to run

docker build --target=frankenphp_prod --build-arg APP_VERSION=2.3.6 \
  -t localhost/odinshield:2.3.6 .
```

- `APP_VERSION` must be the release number. The application shows it and compares it
  with the published releases; without it, every release looks new.
- The tag has **no leading `v`**: the git tag is `v2.3.6`, the image tag `2.3.6`.
- `localhost/odinshield` is the name `compose.deploy.yaml` expects by default. The
  `localhost/` prefix keeps `docker compose pull` from ever fetching an unrelated image of
  the same name from Docker Hub. If you push the image to your own registry, set
  `ODINSHIELD_IMAGE` (the name without tag) in `.env`.

## Deploy

```bash
# 1. Create the shared Traefik network once (skip if it already exists)
docker network create traefik

# 2. Configure
cp .env.deploy.example .env
$EDITOR .env

# 3. Start
docker compose -f compose.deploy.yaml up -d
```

On first start the `php` container runs the database migrations and sets up the message
queue; it can take 60–90 s before the app becomes healthy. Traefik then requests a
certificate and routes `https://<TRAEFIK_HOST>` to OdinShield.

### Minimum configuration

Generate the secrets and put them in `.env`:

```bash
openssl rand -hex 32                                 # → APP_SECRET
openssl rand -base64 32 | tr -d '=+/' | cut -c1-32   # → POSTGRES_PASSWORD
```

These five are **required** — Compose refuses to start without them, on purpose:

| Variable | Purpose |
|---|---|
| `ODINSHIELD_IMAGE_TAG` | The release you built, e.g. `2.3.6`. Pin a version, never `latest` |
| `TRAEFIK_HOST` | The hostname **Traefik itself receives** (see the proxy note below) |
| `APP_SECRET` | 64-char hex — CSRF tokens, cookies, encryption. Never share or change casually |
| `POSTGRES_PASSWORD` | Database password |
| `MONOLOG_ERROR_TO` | Recipient of error mails. Required so an unset value cannot silently deliver them to a placeholder address |

Commonly set as well:

| Variable | Purpose |
|---|---|
| `MAILER_DSN` | SMTP server for notifications, e.g. `smtp://user:pass@mail.example.com:587?encryption=tls`. Default `null://null` sends nothing |
| `MAILER_SENDER` | Sender address of all mails |
| `TZ` | Timezone, e.g. `Europe/Berlin` |

`.env.deploy.example` documents every remaining option, including the CSAF and
exploitation schedules, FrankenPHP worker tuning, CrowdSec-ready access logs, and several
instances behind one Traefik (`INSTANCE_NAME`).

### If another proxy sits in front of Traefik

With a first-line reverse proxy or WAF ahead of Traefik, four settings that look
interchangeable must hold **different** values:

- `TRAEFIK_HOST` — the host **Traefik actually receives**. If the front proxy rewrites
  `Host` to an internal name, this is that internal name.
- `TRUSTED_HOSTS_REGEX` — must list the **public** name. Symfony trusts the immediate
  proxy and therefore prefers `X-Forwarded-Host`, where the front proxy puts the public
  name even when it rewrote `Host`. The value derived from `TRAEFIK_HOST` can only ever
  express one hostname, so set this explicitly:
  `^(public\.example\.com|internal\.example\.net|localhost)$`
- `APP_PUBLIC_URL` — the public base URL, or mail links point at a host outsiders
  cannot resolve.
- `TRUSTED_PROXIES` — the Traefik network's subnet **and** the front proxy's address,
  e.g. `172.22.0.0/16,10.20.0.2`. The default trusts only Traefik, so Symfony takes
  the front proxy for the client: every user shares one IP, and five wrong passwords
  for one account lock it out for everybody.

If the front proxy also terminates TLS, add `compose.frontproxy.yaml` to **every**
Compose call (`-f compose.deploy.yaml -f compose.frontproxy.yaml`); its header explains
how to read the two addresses above.

## Create the first administrator

```bash
docker compose -f compose.deploy.yaml exec php \
  bin/console odinshield:user:add <username> <first> <last> <email> --admin
```

The command asks for the password without echoing it. In a script, pipe it in with
`--password-stdin` (and `exec -T`); one trailing newline is removed. A password given as
the last argument works too, but ends up in the shell history.

Users log in with their **username**, not their email. `--must-change-password` forces a
new password on first login; `--role=…` (repeatable) grants `ROLE_ISB`,
`ROLE_SOFTWARE_OWNER`, `ROLE_HARDWARE_OWNER` or `ROLE_ADMIN`. All further users are
managed in the application.

## Upgrade

Active administrators get a mail when a new release is published; release notes mark
security updates. To upgrade:

```bash
# 1. Back up the database (see "Backup and restore")

# 2. Build the new release
git fetch --tags && git checkout v2.4.0
docker build --target=frankenphp_prod --build-arg APP_VERSION=2.4.0 \
  -t localhost/odinshield:2.4.0 .

# 3. Set ODINSHIELD_IMAGE_TAG=2.4.0 in .env, then
docker compose -f compose.deploy.yaml up -d
```

Migrations run automatically when the new `php` container starts. Use `up -d`, not
`restart` — Compose re-reads `.env` only when it recreates a container. Read the release
notes first: they say when a migration rewrites large tables and therefore takes longer.

## Operate

### Import status

`/import-status` (admin only) lists every CSAF provider: when it last ran, how many
documents it read and evaluated, how many its feed listed, and its last error. A provider
marked **Reads nothing** lists documents but none of them is read — check the worker log
for that provider. This page is the one place that reveals a provider that stopped
feeding your inventory; a source can fail for weeks without any other visible signal.
The exploitation enrichment is not shown there — use `odinshield:exploitation:status`.

### Commands

Prefix each with `docker compose -f compose.deploy.yaml exec php bin/console`:

```bash
# CSAF import
odinshield:csaf:run [--sync]                       # run now instead of waiting for the schedule
odinshield:csaf:provider-list                      # the same figures as /import-status
odinshield:csaf:provider-toggle enable|disable <key>
odinshield:csaf:provider-add <key> <name> <url>    # a provider the aggregator does not list
odinshield:csaf:resume <key>                       # un-pause a provider after repeated failures
odinshield:csaf:rewind <key> [--days=90]           # read that provider's last N days again
odinshield:csaf:probe <key>|--aggregator-url=<url> # measure sources read-only, imports nothing

# Exploitation enrichment (EPSS + KEV)
odinshield:exploitation:run [--sync]
odinshield:exploitation:status
odinshield:exploitation:pause
odinshield:exploitation:resume

# Releases
odinshield:update:check [--status]                 # look for a new release now

# Check existing imported vulnerabilities against the current matching (read-only)
odinshield:vulnerability:recheck
```

**When to rewind:** the importer reads each advisory once. If you assign software to an
asset group — or add software — *after* an advisory for it was imported, OdinShield does
not go back on its own. `odinshield:csaf:rewind <key> --days=N` makes the last N days of
that provider pending again; the next run reads them anew.

Both scheduled jobs pause themselves after repeated failures and mail an administrator.
`resume` clears the paused flag, the failure counter and the last error.

### The worker

The `worker` container delivers notification mails and drives the scheduled imports and
the release check — keep it running. Its `messenger:consume` list must include
`scheduler_csaf` and `scheduler_exploitation`; drop one and that job silently never
fires. Take the list from the current `compose.deploy.yaml` after each upgrade.

### Logs

```bash
docker compose -f compose.deploy.yaml logs -f php worker
```

## Backup and restore

The database lives in the named volume `database_data`; `docker compose down -v`
deletes it. Back up regularly and before every upgrade:

```bash
docker compose -f compose.deploy.yaml exec database \
  pg_dump -U app app | gzip > odinshield-$(date +%F).sql.gz
```

To restore, stop the application, replace the database and start again:

```bash
docker compose -f compose.deploy.yaml stop php worker
docker compose -f compose.deploy.yaml exec database dropdb -U app app
docker compose -f compose.deploy.yaml exec database createdb -U app app
gunzip -c odinshield-2026-05-21.sql.gz | \
  docker compose -f compose.deploy.yaml exec -T database psql -U app -v ON_ERROR_STOP=1 app
docker compose -f compose.deploy.yaml up -d
```

Restore into the release the backup was taken with, or a newer one — the migrations
bring an older database up to date on start, but never down. The commands use the
default user and database name `app`; adjust them if you set `POSTGRES_USER` or
`POSTGRES_DB`.

## Troubleshooting

| Symptom | Cause and fix |
|---|---|
| **HTTP 400**, response carries a `Content-Security-Policy` header | Symfony rejected the host. Add the public name to `TRUSTED_HOSTS_REGEX` (see the proxy note) |
| **HTTP 404**, bare `text/plain` body without app headers | No Traefik router matched. `TRAEFIK_HOST` must be the host Traefik receives |
| Mail links point at an internal host | Set `APP_PUBLIC_URL` |
| All users locked out after a few wrong passwords | Behind a front proxy: set `TRUSTED_PROXIES` |
| Every page fails after the `database` container restarted | The database driver does not reconnect: `docker compose -f compose.deploy.yaml restart php worker` |
| A provider shows **Reads nothing**, or imports hang on large responses while small ones pass | Check the worker log for that provider. A hang points at the network MTU — see the comment on the `traefik` network in `compose.deploy.yaml` |
| No new vulnerabilities for software you just assigned | Advisories are read once — `odinshield:csaf:rewind` (see Commands) |

## License

OdinShield is free software under the GNU Affero General Public License,
version 3 or later (AGPL-3.0-or-later) — copyright and license notice in
[LICENSE.md](LICENSE.md), full text in [LICENSE](LICENSE). Security findings:
[SECURITY.md](SECURITY.md). Project page: <https://www.odinshield.net>.

---

To contribute, see [CONTRIBUTING.md](CONTRIBUTING.md).
