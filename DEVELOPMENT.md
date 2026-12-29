# Wi-Fi Roam (تجوال واي فاي) — Development & Reproducible Build Guide

**Phase:** 06 — Development Environment (Steps 06.5–06.8)  
**Pinned Stack Reference:** [`docs/TECHNICAL_STACK.md`](docs/TECHNICAL_STACK.md)

---

## 1. Clean Checkout & Reproducible Bootstrap (Step 06.7)

All commands below use the verified lockfiles (`backend/composer.lock`, `frontend/package-lock.json`) and zero real customer data.

### 1.1 Clone & Initialize Configuration
```bash
git clone https://github.com/bingattban/WiFiRoam.git
cd WiFiRoam
cp .env.example backend/.env
```
Populate local-only non-production values in `backend/.env` (`DB_PASSWORD`, `RADIUS_REST_INTERNAL_TOKEN`) and generate an application key:
```bash
cd backend
composer install --no-interaction --prefer-dist
php artisan key:generate
```

### 1.2 Start Isolated Development Services (Docker Compose)
```bash
cd ..
docker compose up -d
docker compose ps
```
All ports bind strictly to `127.0.0.1` (`8080` Nginx, `3306` MariaDB, `6379` Redis, `1812/1813` FreeRADIUS UDP) on the isolated bridge network `wifi_roam_dev` with persistent volume `mariadb_data`.

### 1.3 Run Migrations, Reference Seeders & Backend Verification
```bash
cd backend
php artisan migrate:fresh --seed
./vendor/bin/pint --test
./vendor/bin/phpstan analyse --no-progress
php artisan test
```
Health check (returns zero secrets):
```bash
curl -s http://127.0.0.1:8080/api/v1/health
```

### 1.4 Build & Test Frontend (Vue 3 + TypeScript + Tailwind + Vite)
```bash
cd ../frontend
npm ci
npm run typecheck
npm test
npm run build
```

### 1.5 Stop Services Safely
```bash
cd ..
docker compose down          # Preserves mariadb_data volume
# docker compose down -v     # Destructive: wipes local dev DB volume
```

---

## 2. Mobile-Managed Development Workflow & Limits (Step 06.6)

| Environment | Capabilities | Explicit Limitations |
| :--- | :--- | :--- |
| **GitHub.dev (`github.dev/bingattban/WiFiRoam`)** | Browser-based code/docs editing, diff review, and commits from mobile or tablet | **Editing only** — cannot run PHP, MariaDB, FreeRADIUS, or Docker services |
| **GitHub Codespaces / Dev Container (`.devcontainer/devcontainer.json`)** | Full Linux terminal, PHP 8.2, Node 22, Docker-in-Docker, Pint/Larastan/PHPUnit/Vitest | Consumes Codespaces quota if run on paid minutes; monitor free-tier quota |
| **GitHub Actions (`.github/workflows/ci.yml`)** | Automated verification on every push/PR against live MariaDB `10.11.19` | No access to physical MikroTik RouterOS hardware |

---

## 3. Disposable Early RADIUS Laboratory (Step 06.8)

The isolated RADIUS laboratory lives in `infra/poc-radius-07-9/` and runs strictly on loopback ports with synthetic vouchers and synthetic NAS clients (`127.0.0.1`):
- **FreeRADIUS Auth/Acct Ports:** `127.0.0.1:18120/udp` and `127.0.0.1:18130/udp`
- **REST Bridge Port:** `127.0.0.1:18089/tcp`
- **Isolated MariaDB Schema:** `wifi_roam_poc` (zero connection to production data)
- **Execution Command:** `bash infra/poc-radius-07-9/run_poc.sh` (see verified results in [`docs/POC_RADIUS_07_9_REPORT.md`](docs/POC_RADIUS_07_9_REPORT.md))
- **Optional MikroTik CHR Lab:** Not assumed available in CI or sandbox environments; real RouterOS v6/v7 hardware verification is explicitly gated for Phase 15 and Phases 27–28.
