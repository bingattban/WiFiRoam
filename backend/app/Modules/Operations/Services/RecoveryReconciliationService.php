<?php

declare(strict_types=1);

namespace App\Modules\Operations\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class RecoveryReconciliationService
{
    /**
     * Audit post-restore database integrity without reviving spent quota or duplicating money (Phase 24.8 / A40).
     *
     * When $lockOpenSessions is true, any ACTIVE roaming session present in the restored snapshot
     * is conservatively transitioned to UNCERTAIN (and its reserved quota moved to uncertain_bytes_locked)
     * so no new grant, consumption, or payout occurs until post-snapshot RADIUS events are reconciled.
     *
     * @return array<string, mixed>
     */
    public function verifyAndReconcile(bool $lockOpenSessions = false): array
    {
        $lockedSessionsCount = 0;
        $requiredTables = ['users', 'vouchers', 'voucher_quotas', 'quota_reservations', 'quota_ledger_entries', 'roaming_sessions', 'journal_entries', 'journal_lines', 'statement_archives'];
        $missingTables = array_values(array_filter($requiredTables, static fn (string $table): bool => ! Schema::hasTable($table)));

        if ($lockOpenSessions && $missingTables === []) {
            $lockedSessionsCount = $this->lockPreRestoreActiveSessions();
        }

        // 1. Verify Double-Entry Ledger Balance across every journal entry
        $imbalancedEntries = 0;
        $totalJournalEntries = 0;
        if (Schema::hasTable('journal_entries') && Schema::hasTable('journal_lines')) {
            $totalJournalEntries = (int) DB::table('journal_entries')->count();
            $imbalancedSub = DB::table('journal_lines')
                ->select('journal_entry_id')
                ->groupBy('journal_entry_id')
                ->havingRaw('SUM(debit_amount) <> SUM(credit_amount)');
            $imbalancedEntries = (int) DB::query()->fromSub($imbalancedSub, 'imbalanced_entries')->count();
        }

        // 2. Verify Voucher Quota Integrity (no over-consumption or negative invariants)
        $quotaViolations = 0;
        $totalVoucherQuotas = 0;
        $totalConfirmedBytes = 0;
        if (Schema::hasTable('voucher_quotas')) {
            $totalVoucherQuotas = (int) DB::table('voucher_quotas')->count();
            $totalConfirmedBytes = (int) DB::table('voucher_quotas')->sum('confirmed_bytes_consumed');
            $quotaViolations = (int) DB::table('voucher_quotas')
                ->whereRaw('(confirmed_bytes_consumed + active_bytes_reserved + uncertain_bytes_locked) > total_bytes_granted')
                ->orWhereRaw('(confirmed_seconds_consumed + active_seconds_reserved + uncertain_seconds_locked) > total_seconds_granted')
                ->orWhere('confirmed_bytes_consumed', '<', 0)
                ->orWhere('active_bytes_reserved', '<', 0)
                ->orWhere('uncertain_bytes_locked', '<', 0)
                ->orWhere('confirmed_seconds_consumed', '<', 0)
                ->orWhere('active_seconds_reserved', '<', 0)
                ->orWhere('uncertain_seconds_locked', '<', 0)
                ->count();
        }

        // 3. Verify Immutable Monthly Statement Archives (SHA-256 checksum parity)
        $totalArchives = 0;
        $corruptedArchives = 0;
        if (Schema::hasTable('statement_archives')) {
            $archives = DB::table('statement_archives')
                ->select(['id', 'snapshot_json', 'snapshot_sha256'])
                ->get();
            $totalArchives = $archives->count();
            foreach ($archives as $archive) {
                $computed = hash('sha256', (string) $archive->snapshot_json);
                if (! hash_equals((string) $archive->snapshot_sha256, $computed)) {
                    $corruptedArchives++;
                }
            }
        }

        // 4. Inspect remaining ACTIVE / UNCERTAIN sessions requiring post-snapshot reconciliation
        $activeSessionsRemaining = Schema::hasTable('roaming_sessions')
            ? (int) DB::table('roaming_sessions')->where('state', 'ACTIVE')->count()
            : 0;
        $uncertainSessionsPending = Schema::hasTable('roaming_sessions')
            ? (int) DB::table('roaming_sessions')->where('state', 'UNCERTAIN')->count()
            : 0;

        // 5. Verify Partner Entitlements (non-negative amounts/bytes & valid journal references)
        $totalEntitlements = 0;
        $entitlementViolations = 0;
        if (Schema::hasTable('partner_entitlements')) {
            $totalEntitlements = (int) DB::table('partner_entitlements')->count();
            $entitlementViolations = (int) DB::table('partner_entitlements')
                ->where('gross_amount', '<', 0)
                ->orWhere('billable_bytes', '<', 0)
                ->count();

            if (Schema::hasTable('journal_entries')) {
                $orphanedEntitlements = (int) DB::table('partner_entitlements as pe')
                    ->leftJoin('journal_entries as je', 'je.id', '=', 'pe.journal_entry_id')
                    ->whereNull('je.id')
                    ->count();
                $entitlementViolations += $orphanedEntitlements;
            }
        }

        // 6. Verify Router HotSpot Original Baseline Page Snapshots (metadata, SHA-256 format, immutability)
        $totalBaselineSnapshots = 0;
        $corruptedBaselineSnapshots = 0;
        if (Schema::hasTable('router_page_snapshots')) {
            $baselines = DB::table('router_page_snapshots')
                ->where('snapshot_kind', 'ORIGINAL_BASELINE')
                ->select(['id', 'encrypted_payload', 'payload_sha256', 'key_ref', 'immutable_protected'])
                ->get();
            $totalBaselineSnapshots = $baselines->count();
            foreach ($baselines as $baseline) {
                $payload = (string) ($baseline->encrypted_payload ?? '');
                $sha = (string) ($baseline->payload_sha256 ?? '');
                $keyRef = (string) ($baseline->key_ref ?? '');
                $immutable = (bool) ($baseline->immutable_protected ?? false);
                if (
                    $payload === ''
                    || preg_match('/^[a-f0-9]{64}$/i', $sha) !== 1
                    || trim($keyRef) === ''
                    || ! $immutable
                ) {
                    $corruptedBaselineSnapshots++;
                }
            }
        }

        $passed = $missingTables === []
            && $imbalancedEntries === 0
            && $quotaViolations === 0
            && $corruptedArchives === 0
            && $entitlementViolations === 0
            && $corruptedBaselineSnapshots === 0;

        return [
            'passed' => $passed,
            'missing_tables' => $missingTables,
            'verified_at_utc' => now('UTC')->toIso8601String(),
            'locked_pre_restore_active_sessions' => $lockedSessionsCount,
            'ledger' => [
                'total_journal_entries' => $totalJournalEntries,
                'imbalanced_entries' => $imbalancedEntries,
            ],
            'quotas' => [
                'total_voucher_quotas' => $totalVoucherQuotas,
                'total_confirmed_bytes_consumed' => $totalConfirmedBytes,
                'invariant_violations' => $quotaViolations,
            ],
            'statement_archives' => [
                'total_archives' => $totalArchives,
                'sha256_mismatches' => $corruptedArchives,
            ],
            'sessions' => [
                'active_remaining' => $activeSessionsRemaining,
                'uncertain_pending_reconciliation' => $uncertainSessionsPending,
            ],
            'entitlements' => [
                'total_entitlements' => $totalEntitlements,
                'invariant_violations' => $entitlementViolations,
            ],
            'hotspot_page_snapshots' => [
                'total_original_baselines' => $totalBaselineSnapshots,
                'corrupted_or_unprotected' => $corruptedBaselineSnapshots,
            ],
        ];
    }

    /**
     * Conservatively lock ACTIVE sessions from a restored snapshot into UNCERTAIN state
     * so spent quota cannot be revived before post-snapshot RADIUS evidence is reconciled.
     */
    private function lockPreRestoreActiveSessions(): int
    {
        return (int) DB::transaction(function (): int {
            $activeSessions = DB::table('roaming_sessions')
                ->where('state', 'ACTIVE')
                ->lockForUpdate()
                ->get(['id', 'voucher_id', 'reservation_id']);

            if ($activeSessions->isEmpty()) {
                return 0;
            }

            $now = now('UTC');
            $locked = 0;

            foreach ($activeSessions as $session) {
                DB::table('roaming_sessions')
                    ->where('id', $session->id)
                    ->update([
                        'state' => 'UNCERTAIN',
                        'terminate_cause' => 'POST_RESTORE_RECONCILIATION_LOCK',
                    ]);

                $quota = DB::table('voucher_quotas')
                    ->where('voucher_id', $session->voucher_id)
                    ->lockForUpdate()
                    ->first();

                if (Schema::hasTable('quota_reservations') && isset($session->reservation_id)) {
                    DB::table('quota_reservations')
                        ->where('id', $session->reservation_id)
                        ->where('state', 'ACTIVE')
                        ->update([
                            'state' => 'UNCERTAIN',
                        ]);
                }

                if ($quota !== null && ((int) $quota->active_bytes_reserved > 0 || (int) $quota->active_seconds_reserved > 0)) {
                    $movedBytes = (int) $quota->active_bytes_reserved;
                    $movedSeconds = (int) $quota->active_seconds_reserved;
                    DB::table('voucher_quotas')
                        ->where('voucher_id', $session->voucher_id)
                        ->update([
                            'uncertain_bytes_locked' => (int) $quota->uncertain_bytes_locked + $movedBytes,
                            'active_bytes_reserved' => 0,
                            'uncertain_seconds_locked' => (int) $quota->uncertain_seconds_locked + $movedSeconds,
                            'active_seconds_reserved' => 0,
                            'version' => (int) $quota->version + 1,
                            'updated_at' => $now,
                        ]);

                    if (Schema::hasTable('quota_ledger_entries')) {
                        DB::table('quota_ledger_entries')->insert([
                            'voucher_id' => $session->voucher_id,
                            'reservation_id' => $session->reservation_id ?? null,
                            'entry_type' => 'LOCK_UNCERTAIN',
                            'bytes_delta' => $movedBytes,
                            'seconds_delta' => $movedSeconds,
                            'reason' => 'POST_RESTORE_RECONCILIATION_LOCK',
                            'created_at_utc' => $now,
                        ]);
                    }
                }

                $locked++;
            }

            return $locked;
        });
    }
}
