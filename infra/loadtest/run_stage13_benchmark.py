#!/usr/bin/env python3
"""
Wi-Fi Roam (تجوال واي فاي) — Stage 13 Compatible Concurrent HTTP Load Harness
Executes all 7 concurrent workloads against a live Laravel HTTP server pool + MariaDB 10.11
when `k6` is unavailable in an isolated sandbox, and reports latency percentiles,
throughput, error rates, MariaDB lock/connection telemetry, and process resource usage.
"""

import concurrent.futures
import json
import math
import os
import resource
import subprocess
import sys
import time
import urllib.error
import urllib.request
from dataclasses import dataclass, field
from typing import Dict, List, Optional, Tuple


@dataclass
class WorkloadResult:
    name: str
    concurrency: int
    total_requests: int
    success_count: int = 0
    error_count: int = 0
    status_counts: Dict[int, int] = field(default_factory=dict)
    latencies_ms: List[float] = field(default_factory=list)
    duration_s: float = 0.0
    sample_error: Optional[str] = None

    def percentile(self, p: float) -> float:
        if not self.latencies_ms:
            return 0.0
        s = sorted(self.latencies_ms)
        idx = min(len(s) - 1, max(0, int(math.ceil((p / 100.0) * len(s))) - 1))
        return round(s[idx], 2)

    def to_dict(self) -> Dict:
        rps = round(self.total_requests / self.duration_s, 2) if self.duration_s > 0 else 0.0
        err_pct = round((self.error_count / self.total_requests) * 100.0, 2) if self.total_requests > 0 else 0.0
        return {
            "workload": self.name,
            "concurrency": self.concurrency,
            "requests": self.total_requests,
            "success": self.success_count,
            "errors": self.error_count,
            "error_rate_pct": err_pct,
            "status_counts": self.status_counts,
            "duration_s": round(self.duration_s, 3),
            "throughput_rps": rps,
            "p50_ms": self.percentile(50),
            "p95_ms": self.percentile(95),
            "p99_ms": self.percentile(99),
            "max_ms": round(max(self.latencies_ms), 2) if self.latencies_ms else 0.0,
            "sample_error": self.sample_error,
        }


def http_call(
    url: str,
    method: str = "GET",
    headers: Optional[Dict[str, str]] = None,
    payload: Optional[Dict] = None,
    timeout: float = 15.0,
) -> Tuple[int, float, str]:
    body = json.dumps(payload).encode("utf-8") if payload is not None else None
    req_headers = {
        "Accept": "application/json",
        "User-Agent": "WiFiRoam-Stage13-LoadHarness/1.0",
    }
    if payload is not None:
        req_headers["Content-Type"] = "application/json"
    if headers:
        req_headers.update(headers)

    req = urllib.request.Request(url, data=body, headers=req_headers, method=method)
    t0 = time.perf_counter()
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            resp.read()
            elapsed_ms = (time.perf_counter() - t0) * 1000.0
            return resp.status, elapsed_ms, ""
    except urllib.error.HTTPError as exc:
        elapsed_ms = (time.perf_counter() - t0) * 1000.0
        snippet = ""
        try:
            snippet = exc.read(300).decode("utf-8", errors="replace")
        except Exception:
            pass
        return exc.code, elapsed_ms, snippet
    except Exception as exc:
        elapsed_ms = (time.perf_counter() - t0) * 1000.0
        return 0, elapsed_ms, str(exc)[:300]


def mariadb_status(host: str, port: str, user: str, db: str) -> Dict[str, str]:
    sql = (
        "SHOW GLOBAL STATUS WHERE Variable_name IN ("
        "'Threads_connected','Max_used_connections','Innodb_row_lock_waits',"
        "'Innodb_row_lock_time','Innodb_row_lock_time_max','Questions','Slow_queries'"
        ");"
    )
    out = subprocess.check_output(
        ["mariadb", "-h", host, "-P", port, "-u", user, "-N", "-B", "-e", sql],
        text=True,
    )
    res: Dict[str, str] = {}
    for line in out.strip().splitlines():
        parts = line.split("\t")
        if len(parts) == 2:
            res[parts[0]] = parts[1]

    counts_sql = (
        f"SELECT "
        f"(SELECT COUNT(*) FROM {db}.outbox_events WHERE status='PENDING') AS outbox_pending, "
        f"(SELECT COUNT(*) FROM {db}.jobs) AS queue_jobs_pending, "
        f"(SELECT COUNT(*) FROM {db}.failed_jobs) AS queue_jobs_failed;"
    )
    c_out = subprocess.check_output(
        ["mariadb", "-h", host, "-P", port, "-u", user, "-N", "-B", "-e", counts_sql],
        text=True,
    ).strip()
    if c_out:
        o_p, q_p, q_f = c_out.split("\t")
        res["outbox_pending"] = o_p
        res["queue_jobs_pending"] = q_p
        res["queue_jobs_failed"] = q_f
    return res


def run_workload(
    name: str,
    concurrency: int,
    total_requests: int,
    expected_statuses: Tuple[int, ...],
    fn_builder,
) -> WorkloadResult:
    wr = WorkloadResult(name=name, concurrency=concurrency, total_requests=total_requests)
    t_start = time.perf_counter()
    with concurrent.futures.ThreadPoolExecutor(max_workers=concurrency) as pool:
        futures = [pool.submit(fn_builder, idx) for idx in range(total_requests)]
        for fut in concurrent.futures.as_completed(futures):
            status, elapsed_ms, err_text = fut.result()
            wr.latencies_ms.append(elapsed_ms)
            wr.status_counts[status] = wr.status_counts.get(status, 0) + 1
            if status in expected_statuses:
                wr.success_count += 1
            else:
                wr.error_count += 1
                if wr.sample_error is None:
                    wr.sample_error = f"HTTP {status}: {err_text}"
    wr.duration_s = time.perf_counter() - t_start
    return wr


def main() -> int:
    cfg = json.loads(os.environ["STAGE13_BENCH_CONFIG"])
    base_urls: List[str] = cfg["base_urls"]
    customer_token: str = cfg["customer_token"]
    customer_tokens: List[str] = cfg.get("customer_tokens", [customer_token])
    partner_token: str = cfg["partner_token"]
    admin_token: str = cfg["admin_token"]
    radius_token: str = cfg["radius_internal_token"]
    package_id: int = int(cfg["package_id"])
    nas_identifier: str = cfg["nas_identifier"]
    voucher_username: str = cfg["voucher_username"]
    nas_src_ip: str = cfg["nas_src_ip"]
    acct_session_id: str = cfg["acct_session_id"]
    db_host = cfg.get("db_host", "127.0.0.1")
    db_port = str(cfg.get("db_port", "3307"))
    db_user = cfg.get("db_user", "root")
    db_name = cfg.get("db_name", "wifi_roam_test")

    def pick_url(idx: int, path: str) -> str:
        return base_urls[idx % len(base_urls)] + path

    db_before = mariadb_status(db_host, db_port, db_user, db_name)
    t_all = time.perf_counter()

    results: List[WorkloadResult] = []

    # 1. Customer Registration (concurrent writes + bcrypt hashing)
    results.append(
        run_workload(
            name="1_customer_registration",
            concurrency=4,
            total_requests=8,
            expected_statuses=(201,),
            fn_builder=lambda i: http_call(
                pick_url(i, "/api/v1/auth/customer/register"),
                method="POST",
                payload={
                    "name": f"Stage13 Load Customer {i}",
                    "username": f"stage13_load_{int(time.time())}_{i}",
                    "email": f"stage13_load_{int(time.time())}_{i}@example.test",
                    "phone": f"+9677{(int(time.time()) % 1000000) * 100 + i:08d}",
                    "password": "Stage13!StrongPassword",
                    "password_confirmation": "Stage13!StrongPassword",
                },
            ),
        )
    )

    # 2. Catalog Browsing (concurrent reads)
    results.append(
        run_workload(
            name="2_catalog_browsing",
            concurrency=8,
            total_requests=40,
            expected_statuses=(200,),
            fn_builder=lambda i: http_call(
                pick_url(i, "/api/v1/customer/cards?sort=price_asc"),
                method="GET",
                headers={"Authorization": f"Bearer {customer_token}"},
            ),
        )
    )

    # 3. Concurrent Card Purchasing (FIFO voucher locking + wallet debit + double-entry journal)
    results.append(
        run_workload(
            name="3_card_purchasing_fifo",
            concurrency=6,
            total_requests=18,
            expected_statuses=(200, 201),
            fn_builder=lambda i: http_call(
                pick_url(i, "/api/v1/customer/purchases"),
                method="POST",
                headers={
                    "Authorization": f"Bearer {customer_tokens[i % len(customer_tokens)]}",
                    "Idempotency-Key": f"stage13-buy-{int(time.time())}-{i}",
                },
                payload={
                    "package_id": package_id,
                    "quantity": 1,
                    "idempotency_key": f"stage13-buy-{int(time.time())}-{i}",
                },
            ),
        )
    )

    # 4. Concurrent Wallet Recharge Requests
    results.append(
        run_workload(
            name="4_recharge_requests",
            concurrency=4,
            total_requests=12,
            expected_statuses=(201,),
            fn_builder=lambda i: http_call(
                pick_url(i, "/api/v1/customer/wallet/recharge-requests"),
                method="POST",
                headers={"Authorization": f"Bearer {customer_tokens[i % len(customer_tokens)]}"},
                payload={
                    "requested_amount": "5000.0000",
                    "payment_method": "BANK_TRANSFER",
                    "payment_reference": f"S13-RECH-{int(time.time())}-{i}",
                    "notes": "Stage 13 load test recharge request",
                },
            ),
        )
    )

    # 5. Concurrent & Delayed/Repeated RADIUS Accounting (Interim-Update packets)
    results.append(
        run_workload(
            name="5_radius_accounting",
            concurrency=4,
            total_requests=24,
            expected_statuses=(200,),
            fn_builder=lambda i: http_call(
                pick_url(i, "/api/internal/radius/accounting"),
                method="POST",
                headers={"X-Radius-Internal-Token": radius_token},
                payload={
                    "username": voucher_username,
                    "nas_id": nas_identifier,
                    "nas_src_ip": nas_src_ip,
                    "acct_session_id": acct_session_id,
                    "status_type": "Interim-Update",
                    # Intentionally monotonic + repeated values to test idempotency under concurrency
                    "in_octets": ((i // 2) + 1) * 524288,
                    "in_gigawords": 0,
                    "out_octets": ((i // 2) + 1) * 1048576,
                    "out_gigawords": 0,
                    "session_time": ((i // 2) + 1) * 30,
                },
            ),
        )
    )

    # 6. Partner Financial Reporting
    results.append(
        run_workload(
            name="6_partner_financial_reporting",
            concurrency=4,
            total_requests=20,
            expected_statuses=(200,),
            fn_builder=lambda i: http_call(
                pick_url(i, "/api/v1/partner/financial-dashboard"),
                method="GET",
                headers={"Authorization": f"Bearer {partner_token}"},
            ),
        )
    )

    # 7. Admin Settlement & Independent Reconciliation Reads
    results.append(
        run_workload(
            name="7_settlement_and_reconciliation",
            concurrency=4,
            total_requests=16,
            expected_statuses=(200,),
            fn_builder=lambda i: http_call(
                pick_url(
                    i,
                    "/api/v1/admin/ledger/independent-reconciliation"
                    if i % 2 == 0
                    else "/api/v1/admin/accounting-periods",
                ),
                method="GET",
                headers={"Authorization": f"Bearer {admin_token}"},
            ),
        )
    )

    total_wall_s = round(time.perf_counter() - t_all, 3)
    db_after = mariadb_status(db_host, db_port, db_user, db_name)
    usage = resource.getrusage(resource.RUSAGE_SELF)

    summary = {
        "total_wall_s": total_wall_s,
        "server_pool_size": len(base_urls),
        "harness_max_rss_kb": usage.ru_maxrss,
        "mariadb_before": db_before,
        "mariadb_after": db_after,
        "mariadb_deltas": {
            "questions": int(db_after.get("Questions", 0)) - int(db_before.get("Questions", 0)),
            "slow_queries": int(db_after.get("Slow_queries", 0)) - int(db_before.get("Slow_queries", 0)),
            "innodb_row_lock_waits": int(db_after.get("Innodb_row_lock_waits", 0))
            - int(db_before.get("Innodb_row_lock_waits", 0)),
            "innodb_row_lock_time_ms": int(db_after.get("Innodb_row_lock_time", 0))
            - int(db_before.get("Innodb_row_lock_time", 0)),
        },
        "workloads": [r.to_dict() for r in results],
    }
    print(json.dumps(summary, indent=2))
    return 0 if all(r.error_count == 0 for r in results) else 1


if __name__ == "__main__":
    sys.exit(main())
