# Wi-Fi Roam — Installation Guide (25.1–25.3)

**Supported clean-install host:** Ubuntu 22.04/24.04 LTS, x86_64, local Docker Engine and Compose v2, 2 vCPU, 2 GB RAM minimum (4 GB recommended), at least 20 GB SSD and 4 GB available for image preparation, synchronized clock. Install Docker/Compose, OpenSSL, curl and flock through approved host provisioning before running the installer. Never install from unverified main or on a production host without separate authorization.

## Installation

1. Obtain a qualified, owner-approved Linux release and verify its manifest/checksum against the corresponding immutable CI artifact. Extract into an empty dedicated directory. Do not run the installer as an upgrade.
2. Prepare a private local Docker context. Keep MariaDB and Valkey off public interfaces. HTTP is initially loopback-only; RADIUS binds loopback unless an approved private VPN address is configured. DNS, TLS, VPN, external backup and field acceptance are separate steps.
3. Run the non-mutating preflight, then the protected installer:
   ```bash
   sudo bash install.sh --dry-run
   sudo bash install.sh --admin-email=admin@your-domain.example --admin-username=owner.admin
   ```
4. The installer validates protected configuration, generates random application/database/RADIUS credentials when neither environment file exists, builds and starts the actual production containers in order, migrates only a new or explicitly resumed installation, seeds reference records, bootstraps the first administrator and verifies its normalized username, email, password hash and role before starting public-facing services. The username is required for new installations and becomes the sign-in identifier; the email address is retained for account administration. Read the one-time password from the protected file only using a trusted local console. Transfer it securely to the owner, change it promptly and securely remove the file; do not paste it into a chat, CI or logs.
5. Check readiness with `bash healthcheck.sh`. The final install success requires all seven required services running and the SPA and live/ready endpoints responding. This is not commercial or production authorization.

## Protected state and retry

The default Compose project is `wifi-roam`. The default secrets directory is `/etc/wifi-roam` (owned by invoking administrator, mode 0700); `app.env`, `mariadb.env`, `install.state`, and `initial_super_admin.pass` are private 0600 files. The installer never overwrites an existing environment file or password, and refuses an existing project without its own installation record. Existing valid database volumes are never removed. Never use `docker compose down -v` on a real deployment.

A repeat after a completed installation checks health without rebuilding, migrating, reseeding or generating credentials. A stopped/failed existing deployment is not a clean install: use the reviewed recovery procedure. An interrupted installation with the same protected inputs, same username, email, project/source directory and its own initializing marker may be resumed explicitly after diagnosing the failure:

```bash
sudo bash install.sh --admin-email=admin@your-domain.example --admin-username=owner.admin --resume
```

Changing protected configuration or the installer requires reviewed recovery rather than blind resume. Preserve the state directory and all volumes; do not edit the marker or delete the password as a retry shortcut. If a database commit outcome is uncertain or passwords cannot be verified, keep services isolated and inspect with an authorized operator.

Use `WIFI_ROAM_SECRETS_DIR`, `WIFI_ROAM_APP_ENV_FILE`, `WIFI_ROAM_DB_ENV_FILE` and `WIFI_ROAM_COMPOSE_PROJECT` consistently when operating an isolated custom installation. Shell variables for interpolated RADIUS secrets are ignored in favor of the protected application env. For later Compose administration use the same project and app/db file paths, e.g.:

```bash
sudo env WIFI_ROAM_APP_ENV_FILE=/etc/wifi-roam/app.env WIFI_ROAM_DB_ENV_FILE=/etc/wifi-roam/mariadb.env \
  docker compose -p wifi-roam --env-file /etc/wifi-roam/app.env -f compose.yaml ps
```

## Backup and external readiness

Configure the independent encryption key, local verified full snapshots (default every six hours, retain at most 20), verified binlog shipping and an authorized Google Drive provider under Phase 24. Do not treat readiness as proof of external backup, RPO/RTO, commercial launch, TLS/VPN or router qualification. Review `docs/BACKUP_AND_RECOVERY.md` and `docs/OPERATIONS_RUNBOOK.md`.

## Acceptance evidence

The dedicated CI installer test uses a real disposable Linux Compose project with a clean install, refusal of pre-existing volume, unchanged-repeat verification, actual HTTP-port collision and explicit resume with preserved credentials. A successful exact-candidate run is required; presence of the script is not evidence of acceptance. Official Docker references: https://docs.docker.com/reference/cli/docker/compose/up/ and https://docs.docker.com/compose/how-tos/environment-variables/envvars-precedence/.
