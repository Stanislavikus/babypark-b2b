# Instructions for every AI agent in this repository

A B2B product data platform (SaaS). Products come from sources (Odoo, Magento, a file, by hand), are prepared here and go to
channels (Magento, the B2B cabinet, later others). Shops of any trade, country and language use it. BabyPark is the first
client and a test example, never a reason for special code.

Laravel 13, Filament 5, Livewire 4, Tailwind 4, MySQL 8. `/admin` is for staff, `/cabinet` is for wholesale buyers.
Working branch: `develop`. Labels of the interface are Ukrainian.

## Before any concept, mock-up, task or code

1. Open `docs/CAPABILITIES.md`: everything the platform already has, one row per capability,
   and "Current work": what is unfinished, what comes next and what is not allowed yet.
2. Open the decision linked in each row you touch (`docs/DECISIONS.md` lists them all), and the code named there. The code shows
   what runs, the decision shows what was approved. When they differ, say so with the file and line; do not pick one silently.
3. The first line of any research, concept or task names the IDs it is about, for example `CH-001, ADR-026`, or says
   "no existing ID" and which rows were checked. Then comes this table. A proposal without it is not ready to be shown to the owner:

   | Need | Already there (row, screen, class) | Reuse / extend / replace / new | Why |
   |---|---|---|---|

4. "Replace" and "new" need a reason, what happens to saved data, and what is removed. A better solution than the approved one is
   welcome: propose it openly as a replacement of the old one, never as a second one beside it.

A small fix (a text, a defect inside one existing capability, no new screen, data or rule) needs no table: name the row you
checked in one line and go on.

## Rules that are never broken

- One owner of every piece of data, one screen for every job. No second product table, readiness check, mapping or parser.
- No code for one client, brand, supplier or category. Differences are settings and data.
- Automation first: a person sets things up once and then sees rare, clear exceptions. Look for a way to automate before adding
  a manual step.
- Data of one company is never visible to another.
- Values corrected by a person are not overwritten by a machine.
- Reports to the owner are short: the result, what is needed from them, a link (ADR-098). Details stay in documents.
- Paid AI requests go only through `App\Services\Ai\AiGateway` and need the owner's permission.

## In the same pull request

- A new screen, model or service folder: add or extend its row in `docs/CAPABILITIES.md`. The test suite fails without it.
- An unfinished thing that got finished, approved or started: update "Current work" in `docs/CAPABILITIES.md`.
- A new or changed decision of the owner: write it in `docs/DECISIONS.md` and in the document linked there, with the date, and mark
  the one it replaces as superseded. A decision found only in a chat or a project file is still in force: write it down, do not
  design it again. An opinion of a model or a developer is `proposed`, never `approved`. This repository is public, so write the rule and not the conversation, prices or names of suppliers.
- Work that somebody else can continue: what is done, what is left and why is in the pull request, not only in the chat.
- Tests that were really run, with their output. Never merge into `develop` without the owner's OK.

## Where to look further

`docs/05-AI_WORKING_AGREEMENT.md` has the full working rules, `docs/Project_Documentation_Map.md` lists all documents,
`docs/06-UI_DESIGN_SYSTEM.md` covers screens, `docs/IMPLEMENTATION_GAPS.md` known gaps. `docs/03-DOMAIN_MODEL.md` is very long: open the section linked in the registry.

## Cursor Cloud specific instructions

The VM ships **PHP 8.3**, **Redis**, **Node 22**, and **Composer**. MySQL client/server binaries may be installed, but the supported Cloud development database is **SQLite**. The container runs on an **overlayfs** root filesystem.

### Environment setup

**The canonical setup script is `scripts/cloud-setup.sh`.**  
Paste its contents into the **Startup script** field at [cursor.com/onboard](https://cursor.com/onboard) → Cloud Agents → Environment Settings.

The script:

- patches `policy-rc.d` so future apt post-install scripts can stop services;
- installs `php8.3-sqlite3` if needed;
- starts Redis;
- configures `.env` with `DB_CONNECTION=sqlite` and `database/database.sqlite`;
- runs migrations and seeders.

`bash scripts/cloud-setup.sh` configures **SQLite** for Cloud development. It does **not** start MySQL and must not be presented as MySQL verification.

### Why native MySQL is not the Cloud dev default

Two issues block reliable native MySQL on typical Cursor Cloud agents:

1. **`policy-rc.d`** — the container denies service auto-start/stop unless patched (the setup script handles this for apt installs).
2. **overlayfs** — `/var/lib/mysql` lives on overlayfs; MySQL 8 InnoDB redo-log operations (`O_DIRECT` / `fallocate`) fail with errno 22 (EINVAL). `sudo service mysql start` is inappropriate on overlayfs-based Cloud agents.

An older workaround ran `mysqld` from `/dev/shm` (tmpfs). That recipe is **not** a guaranteed working contract: current VMs often expose only **64 MB** on `/dev/shm`, which is insufficient for an InnoDB datadir (typically ≥100 MB). Always measure before attempting native MySQL.

### Native MySQL on Cloud (non-canonical — probe first)

Before attempting native MySQL in a Cloud agent VM:

1. Measure `/dev/shm` capacity: `df -h /dev/shm` and `df -B1 --output=size,avail /dev/shm`.
2. Confirm `mysqld` is installed: `mysqld --version`.
3. Confirm passwordless `sudo` if initialization is required: `sudo -n true`.
4. Check for an existing server: `pgrep -a mysqld`, `mysqladmin ping`.
5. Use a **new isolated disposable datadir** only (for example `/dev/shm/babypark-mysql-test` when capacity allows). Never delete or overwrite `/var/lib/mysql` or an unknown existing datadir.
6. **Never** use `sudo service mysql start` on overlayfs-based Cloud agents.

If any prerequisite fails, skip native MySQL and rely on Docker Compose locally or the GitHub Actions MySQL workflow (see below).

### Production-driver verification

MySQL 8 migration correctness is verified by:

- **Docker Compose** locally (`docker compose up -d db` — see `docker-compose.yml`);
- **GitHub Actions** workflow `.github/workflows/mysql-tests.yml` on pull requests to `develop`.

### Services

| Service | How to start | Status after `cloud-setup.sh` |
|---------|--------------|-------------------------------|
| SQLite (Cloud dev) | automatic via `scripts/cloud-setup.sh` | ✅ `database/database.sqlite` |
| Redis | `redis-server --daemonize yes` | ✅ Running on `127.0.0.1:6379` |
| Laravel | `php artisan serve --host=0.0.0.0 --port=8000` (use tmux) | Manual |
| MySQL 8 (production driver) | Docker Compose or CI workflow | Not started by `cloud-setup.sh` |

### Commands (from repo root)

```bash
bash scripts/cloud-setup.sh   # Full one-shot setup (first time on a new VM)

composer install               # PHP dependencies
php artisan migrate            # Run migrations
php artisan db:seed            # Seed test data
php artisan serve              # Dev server (use tmux)
vendor/bin/pint                # Code style
php artisan test               # Tests (SQLite in Cloud; MySQL via CI)
```

Admin panel: `http://localhost:8000/admin`. The local test account is created by the seeders in `database/seeders`.
