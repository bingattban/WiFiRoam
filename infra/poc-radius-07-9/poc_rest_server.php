<?php

declare(strict_types=1);

// Disposable Phase 07.9 FreeRADIUS rlm_rest PoC Backend — retired after Phase 07.9 proof.
header('Content-Type: application/json');

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$rawBody = file_get_contents('php://input') ?: '{}';
$payload = json_decode($rawBody, true) ?? [];

$dbHost = getenv('POC_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('POC_DB_PORT') ?: '3307';
$dbName = getenv('POC_DB_NAME') ?: 'wifi_roam_poc';
$dbUser = getenv('POC_DB_USER') ?: 'root';
$dbPass = getenv('POC_DB_PASS') ?: '';

try {
    $pdo = new PDO(
        "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4",
        $dbUser,
        $dbPass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (Throwable $e) {
    http_response_code(503);
    echo json_encode(['Reply-Message' => 'DB unavailable (fail-closed)']);
    exit;
}

if ($uri === '/authorize') {
    $username = trim((string) ($payload['username'] ?? ''));
    $password = (string) ($payload['password'] ?? '');
    $nasId = trim((string) ($payload['nas_id'] ?? 'NAS-UNKNOWN'));
    $sessionId = trim((string) ($payload['acct_session_id'] ?? ('auth-'.bin2hex(random_bytes(4)))));

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT * FROM poc_vouchers WHERE username = ? FOR UPDATE');
        $stmt->execute([$username]);
        $voucher = $stmt->fetch(PDO::FETCH_ASSOC);

        if (! $voucher) {
            $pdo->rollBack();
            http_response_code(401);
            echo json_encode(['Reply-Message' => 'Voucher not found']);
            exit;
        }

        // Strict credential mode validation (A13 — no empty-password bypass)
        $mode = $voucher['credential_mode'];
        $valid = match ($mode) {
            'CODE_ONLY' => ($password === '' || $password === $voucher['username']),
            'EQUAL_CREDENTIALS' => ($password !== '' && hash_equals($voucher['username'], $password)),
            'DISTINCT_CREDENTIALS' => ($password !== '' && hash_equals($voucher['secret'], $password)),
            default => false,
        };

        if (! $valid) {
            $pdo->rollBack();
            http_response_code(401);
            echo json_encode(['Reply-Message' => 'Invalid credentials']);
            exit;
        }

        $remaining = (int) $voucher['total_bytes_granted'] - (int) $voucher['confirmed_bytes_consumed'];
        if ($remaining <= 0 || $voucher['status'] === 'EXHAUSTED') {
            $pdo->rollBack();
            http_response_code(401);
            echo json_encode(['Reply-Message' => 'Voucher exhausted']);
            exit;
        }

        // Enforce global single-session lock via UNIQUE(active_guard_voucher_id) (A21)
        try {
            $ins = $pdo->prepare(
                "INSERT INTO poc_reservations (voucher_id, nas_id, acct_session_id, state) VALUES (?, ?, ?, 'ACTIVE')"
            );
            $ins->execute([$voucher['id'], $nasId, $sessionId]);
            $resId = $pdo->lastInsertId();
        } catch (PDOException $e) {
            $pdo->rollBack();
            http_response_code(401);
            echo json_encode(['Reply-Message' => 'Global single-session conflict (A21)']);
            exit;
        }

        // Immutable first-use activation (A18)
        $upd = $pdo->prepare(
            "UPDATE poc_vouchers SET activated_at_utc = COALESCE(activated_at_utc, UTC_TIMESTAMP(6)), status = 'ACTIVE' WHERE id = ?"
        );
        $upd->execute([$voucher['id']]);
        $pdo->commit();

        // 64-bit split for Mikrotik-Total-Limit + Mikrotik-Total-Limit-Gigawords (A19)
        $gigawords = intdiv($remaining, 4294967296);
        $lowOctets = $remaining % 4294967296;

        http_response_code(200);
        echo json_encode([
            'control:Auth-Type' => 'Accept',
            'reply:Session-Timeout' => 3600,
            'reply:Acct-Interim-Interval' => 300,
            'reply:Mikrotik-Total-Limit' => $lowOctets,
            'reply:Mikrotik-Total-Limit-Gigawords' => $gigawords,
            'reply:Class' => 'wfr:'.$resId,
            'reply:Reply-Message' => 'Wi-Fi Roam PoC Accepted',
        ]);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        echo json_encode(['Reply-Message' => 'Internal error']);
        exit;
    }
}

if ($uri === '/accounting') {
    $username = trim((string) ($payload['username'] ?? ''));
    $nasId = trim((string) ($payload['nas_id'] ?? 'NAS-UNKNOWN'));
    $sessionId = trim((string) ($payload['acct_session_id'] ?? ''));
    $statusType = trim((string) ($payload['status_type'] ?? ''));
    $inOctets = (int) ($payload['in_octets'] ?? 0);
    $inGw = (int) ($payload['in_gigawords'] ?? 0);
    $outOctets = (int) ($payload['out_octets'] ?? 0);
    $outGw = (int) ($payload['out_gigawords'] ?? 0);

    $reportedTotal = ($inGw * 4294967296 + $inOctets) + ($outGw * 4294967296 + $outOctets);
    $dedupHash = hash('sha256', implode('|', [$username, $nasId, $sessionId, $statusType, $reportedTotal]));

    $pdo->beginTransaction();
    try {
        $vStmt = $pdo->prepare('SELECT * FROM poc_vouchers WHERE username = ? FOR UPDATE');
        $vStmt->execute([$username]);
        $voucher = $vStmt->fetch(PDO::FETCH_ASSOC);

        if (! $voucher) {
            $pdo->rollBack();
            http_response_code(204);
            exit;
        }

        // Idempotent duplicate check (A23)
        $dupCheck = $pdo->prepare('SELECT id FROM poc_accounting_observations WHERE dedup_hash = ?');
        $dupCheck->execute([$dedupHash]);
        if ($dupCheck->fetch()) {
            $pdo->commit();
            http_response_code(204);
            exit;
        }

        $rStmt = $pdo->prepare(
            "SELECT * FROM poc_reservations WHERE voucher_id = ? AND state = 'ACTIVE' ORDER BY id DESC LIMIT 1 FOR UPDATE"
        );
        $rStmt->execute([$voucher['id']]);
        $reservation = $rStmt->fetch(PDO::FETCH_ASSOC);

        $lastAccepted = $reservation ? (int) $reservation['last_accepted_octets'] : 0;
        $delta = max(0, $reportedTotal - $lastAccepted);

        $obsIns = $pdo->prepare(
            'INSERT INTO poc_accounting_observations (dedup_hash, voucher_id, nas_id, acct_session_id, status_type, reported_octets, accepted_delta_bytes) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $obsIns->execute([$dedupHash, $voucher['id'], $nasId, $sessionId, $statusType, $reportedTotal, $delta]);

        if ($delta > 0) {
            $newConsumed = (int) $voucher['confirmed_bytes_consumed'] + $delta;
            $newStatus = $newConsumed >= (int) $voucher['total_bytes_granted'] ? 'EXHAUSTED' : $voucher['status'];
            $pdo->prepare('UPDATE poc_vouchers SET confirmed_bytes_consumed = ?, status = ? WHERE id = ?')
                ->execute([$newConsumed, $newStatus, $voucher['id']]);
        }

        if ($reservation) {
            if ($statusType === 'Stop') {
                $pdo->prepare("UPDATE poc_reservations SET last_accepted_octets = GREATEST(last_accepted_octets, ?), state = 'RELEASED_VERIFIED' WHERE id = ?")
                    ->execute([$reportedTotal, $reservation['id']]);
            } else {
                $pdo->prepare('UPDATE poc_reservations SET last_accepted_octets = GREATEST(last_accepted_octets, ?) WHERE id = ?')
                    ->execute([$reportedTotal, $reservation['id']]);
            }
        }

        $pdo->commit();
        http_response_code(204);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        exit;
    }
}

http_response_code(404);
echo json_encode(['error' => 'Not found']);
