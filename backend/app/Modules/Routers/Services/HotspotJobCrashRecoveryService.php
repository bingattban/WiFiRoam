<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

use App\Modules\Audit\Services\AuditLogger;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Lease-fenced crash recovery for orphaned IN_PROGRESS HotSpot deployment jobs (Step 013).
 *
 * Guarantees:
 * - Never takes over a live IN_PROGRESS job whose lease has not expired.
 * - Conservatively adopts legacy IN_PROGRESS rows (null lease_expires_at_utc) only after grace window.
 * - Never treats lease expiry as successful activation: fences stale writers by incrementing
 *   fencing_generation and transitions orphaned IN_PROGRESS -> RECOVERY_REQUIRED so independent
 *   read-back reconciliation (VERIFY) or scoped rollback can resolve it safely.
 */
final class HotspotJobCrashRecoveryService
{
    public const DEFAULT_LEASE_SECONDS = 120;

    public const LEGACY_GRACE_SECONDS = 300;

    public function __construct(
        private readonly ?AuditLogger $audit = null,
    ) {}

    /**
     * Pure evaluator determining whether a deployment job is an expired orphaned IN_PROGRESS job.
     *
     * @return array{
     *   eligible_for_reconciliation: bool,
     *   decision: 'NOT_IN_PROGRESS'|'LEASE_ACTIVE_DO_NOT_TAKEOVER'|'EXPIRED_LEASE_ORPHANED'|'LEGACY_GRACE_ORPHANED'|'LEGACY_GRACE_ACTIVE'
     * }
     */
    public static function evaluateOrphanedInProgress(
        object $job,
        ?DateTimeInterface $nowUtc = null,
        int $legacyGraceSeconds = self::LEGACY_GRACE_SECONDS,
    ): array {
        if (strtoupper((string) ($job->status ?? '')) !== 'IN_PROGRESS') {
            return [
                'eligible_for_reconciliation' => false,
                'decision' => 'NOT_IN_PROGRESS',
            ];
        }

        $utc = new DateTimeZone('UTC');
        $now = $nowUtc !== null
            ? DateTimeImmutable::createFromInterface($nowUtc)->setTimezone($utc)
            : new DateTimeImmutable('now', $utc);

        $leaseRaw = $job->lease_expires_at_utc ?? null;
        if (is_string($leaseRaw) && trim($leaseRaw) !== '') {
            try {
                $leaseExp = (new DateTimeImmutable($leaseRaw, $utc))->setTimezone($utc);
                if ($leaseExp->getTimestamp() > $now->getTimestamp()) {
                    return [
                        'eligible_for_reconciliation' => false,
                        'decision' => 'LEASE_ACTIVE_DO_NOT_TAKEOVER',
                    ];
                }

                return [
                    'eligible_for_reconciliation' => true,
                    'decision' => 'EXPIRED_LEASE_ORPHANED',
                ];
            } catch (\Throwable) {
                // Fall through to conservative legacy check if timestamp is malformed
            }
        }

        // Conservative legacy adoption for pre-migration IN_PROGRESS rows without lease_expires_at_utc
        $anchorRaw = $job->updated_at ?? ($job->created_at ?? null);
        if (is_string($anchorRaw) && trim($anchorRaw) !== '') {
            try {
                $anchor = (new DateTimeImmutable($anchorRaw, $utc))->setTimezone($utc);
                if (($now->getTimestamp() - $anchor->getTimestamp()) >= max(60, $legacyGraceSeconds)) {
                    return [
                        'eligible_for_reconciliation' => true,
                        'decision' => 'LEGACY_GRACE_ORPHANED',
                    ];
                }
            } catch (\Throwable) {
                return [
                    'eligible_for_reconciliation' => false,
                    'decision' => 'LEGACY_GRACE_ACTIVE',
                ];
            }
        }

        return [
            'eligible_for_reconciliation' => false,
            'decision' => 'LEGACY_GRACE_ACTIVE',
        ];
    }

    public static function isOrphanedInProgressExpired(object $job, ?DateTimeInterface $nowUtc = null): bool
    {
        return self::evaluateOrphanedInProgress($job, $nowUtc)['eligible_for_reconciliation'];
    }

    /**
     * Sweep orphaned IN_PROGRESS deployment jobs whose lease (or legacy grace window) expired,
     * fencing stale writers and moving them to RECOVERY_REQUIRED (never to VERIFIED).
     *
     * @return array{scanned: int, fenced_to_recovery_required: int}
     */
    public function reconcileExpiredInProgressJobs(int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $nowUtc = Carbon::now('UTC');
        $candidates = DB::table('login_page_deployment_jobs')
            ->where('status', 'IN_PROGRESS')
            ->where(function ($query) use ($nowUtc): void {
                $query->where('lease_expires_at_utc', '<=', $nowUtc)
                    ->orWhere(function ($legacy) use ($nowUtc): void {
                        $legacy->whereNull('lease_expires_at_utc')
                            ->where('updated_at', '<=', $nowUtc->copy()->subSeconds(self::LEGACY_GRACE_SECONDS));
                    });
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $fenced = 0;
        foreach ($candidates as $candidate) {
            if (! self::isOrphanedInProgressExpired($candidate, $nowUtc)) {
                continue;
            }

            $transitioned = DB::transaction(function () use ($candidate, $nowUtc): bool {
                $profile = DB::table('router_hotspot_profiles')
                    ->where('id', (int) $candidate->router_hotspot_profile_id)
                    ->lockForUpdate()
                    ->first();
                $job = DB::table('login_page_deployment_jobs')
                    ->where('id', (int) $candidate->id)
                    ->lockForUpdate()
                    ->first();

                if (! $job || ! self::isOrphanedInProgressExpired($job, $nowUtc)) {
                    return false;
                }

                $update = [
                    'status' => 'RECOVERY_REQUIRED',
                    'failure_reason' => 'ORPHANED_IN_PROGRESS_LEASE_EXPIRED: Worker lease expired before completion; independent read-back reconciliation required.',
                    'updated_at' => $nowUtc,
                ];
                if (property_exists($job, 'fencing_generation')) {
                    $update['fencing_generation'] = ((int) ($job->fencing_generation ?? 1)) + 1;
                }
                if (property_exists($job, 'phase_checkpoint')) {
                    $update['phase_checkpoint'] = 'ORPHANED_LEASE_EXPIRED';
                }
                if (property_exists($job, 'lease_expires_at_utc')) {
                    $update['lease_expires_at_utc'] = null;
                }

                DB::table('login_page_deployment_jobs')->where('id', (int) $job->id)->update($update);

                if ($profile !== null && (string) ($profile->deployment_status ?? '') === 'IN_PROGRESS') {
                    DB::table('router_hotspot_profiles')->where('id', (int) $profile->id)->update([
                        'deployment_status' => 'RECOVERY_REQUIRED',
                        'updated_at' => $nowUtc,
                    ]);
                }

                $this->audit?->record(
                    action: 'hotspot_page.orphaned_job_fenced',
                    actorUserId: null,
                    actorRole: 'SYSTEM_RECOVERY_SWEEP',
                    partnerId: $profile !== null ? (int) $profile->partner_id : null,
                    targetType: 'login_page_deployment_job',
                    targetId: (string) $job->id,
                    reasonCode: 'ORPHANED_IN_PROGRESS_LEASE_EXPIRED',
                    metadata: [
                        'profile_id' => (int) $job->router_hotspot_profile_id,
                        'prior_status' => 'IN_PROGRESS',
                        'new_status' => 'RECOVERY_REQUIRED',
                    ],
                );

                return true;
            }, 3);

            if ($transitioned) {
                $fenced++;
            }
        }

        return [
            'scanned' => count($candidates),
            'fenced_to_recovery_required' => $fenced,
        ];
    }
}
