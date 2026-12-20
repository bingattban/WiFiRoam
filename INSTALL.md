# Wi-Fi Roam | تجوال واي فاي — Installation Guide (`INSTALL.md`)

**Phase**: 25 (`25.1`–`25.3`)  
**Supported Host OS**: Ubuntu 22.04 LTS / 24.04 LTS (`x86_64`) with Docker Engine + Compose v2.

---

## 1. Host Prerequisites

- Minimum **2 vCPU**, **2 GB RAM** (4 GB recommended), **20 GB SSD**, synchronized NTP clock (`timedatectl status`).
- Installed packages: `docker`, `docker compose`, `openssl`, `curl`, `chrony`.
- Firewall configured so MariaDB (`3306`), Valkey (`6379`), Uptime Kuma (`3001`), and Prometheus (`9090`) are **never** exposed publicly; FreeRADIUS UDP (`1812`/`1813`) is bound strictly to the private WireGuard VPN interface (`WG_BIND_IP`).

---

## 2. Clean Installation Steps

1. **Clone Release Tag** (never run unverified `main` in production):
   ```bash
   git clone https://github.com/bingattban/WiFiRoam.git /var/www/wifi-roam
   cd /var/www/wifi-roam
   ```
2. **Run Preflight Dry-Run First**:
   ```bash
   bash infra/scripts/install-ubuntu.sh --dry-run
   ```
3. **Run Protected Installation** (generates `chmod 0600` `.env` secrets, validates config, runs non-destructive migrations, seeds roles, and writes one-time `super_admin` password to `/etc/wifi-roam/initial_super_admin.pass`):
   ```bash
   sudo bash infra/scripts/install-ubuntu.sh --admin-email=admin@your-domain.example
   ```
4. **Start Production Stack**:
   ```bash
   docker compose -f docker-compose.prod.yml up -d --build
   ```
5. **Verify Health & Readiness**:
   ```bash
   curl -sS http://127.0.0.1:8080/api/v1/health/ready
   ```
6. **Enable Daily Encrypted Backups** (`docs/BACKUP_AND_RECOVERY.md`):
   - Configure `/etc/wifi-roam/backup.env` and `/etc/wifi-roam/backup.key` (`0600`), then enable `wifi-roam-backup.timer`.

---

## 3. Retry & Safety Guarantees

- Existing `backend/.env` and existing MariaDB volumes (`mariadb_prod_data`) are **never** overwritten or dropped.
- `wifi-roam:bootstrap-admin` refuses to overwrite an existing `super_admin` account.
- No static default passwords exist anywhere in the codebase or installer.
