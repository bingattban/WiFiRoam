# Wi-Fi Roam — Development FreeRADIUS Configuration Mount

This directory is mounted read-only into the development `freeradius` container (`/etc/raddb/wifi-roam:ro`) in `docker-compose.yml`.

- For the verified standalone executable FreeRADIUS 3.2.x + `rlm_rest` + MariaDB proof-of-concept configuration, see `infra/poc-radius-07-9/freeradius_conf/radiusd.conf` and `docs/POC_RADIUS_07_9_REPORT.md`.
- Never commit real production NAS shared secrets or partner VPN keys in this directory.
