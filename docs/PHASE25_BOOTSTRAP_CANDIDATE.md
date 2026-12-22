# Step 25.2 — Protected production bootstrap (development candidate)

- Based on scoped recovery/Compose PR #20. No merge authorized before its exact checks/protection gate.
- Prevent concurrent initial admin initialization with MariaDB row lock; refuse existing user state; exclusive private output file; flush/sync before database insert; rollback and cleanup on pre-commit failure. Preserve the private credential for operator reconciliation if the database commit outcome is uncertain. Existing supplied output and missing directory leave no account.
- Reference seeder does not reset configured settings. No static credentials, no password on stdout.
- Source: PHP manual fopen/umask/fflush/fsync and Laravel query builder pessimistic locking. Step 25.2 EN v1.4.
- Pending exact Core/Release, actual clean install and invalid input verification. No production qualification.
