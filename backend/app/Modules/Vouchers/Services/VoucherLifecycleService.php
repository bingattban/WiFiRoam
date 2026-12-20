<?php

declare(strict_types=1);

namespace App\Modules\Vouchers\Services;

use App\Modules\Audit\Services\AuditLogger;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class VoucherLifecycleService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Transition voucher operational status (SUSPENDED, CANCELLED, EXPIRED, ACTIVE/SOLD reactivation)
     * without ever resetting immutable first-use activated_at_utc / expires_at_utc (Phase 11.4, A16, A18).
     *
     * @return array{id: int, uuid: string, previous_status: string, status: string, activated_at_utc: ?string, expires_at_utc: ?string}
     */
    public function transitionStatus(
        int $voucherId,
        string $targetStatus,
        int $actorUserId,
        string $reasonCode,
        ?string $actorRole = null,
        ?Request $request = null,
    ): array {
        return DB::transaction(function () use ($voucherId, $targetStatus, $actorUserId, $reasonCode, $actorRole, $request): array {
            $voucher = DB::table('vouchers')->where('id', $voucherId)->lockForUpdate()->first();
            if (! $voucher) {
                throw new DomainException('Voucher not found.');
            }

            $current = (string) $voucher->status;
            if (in_array($current, ['CANCELLED', 'EXHAUSTED'], true)) {
                throw new DomainException("Voucher in terminal state {$current} cannot be transitioned.");
            }

            $allowed = match ($targetStatus) {
                'SUSPENDED' => in_array($current, ['GENERATED', 'SOLD', 'ACTIVE'], true),
                'CANCELLED' => in_array($current, ['GENERATED', 'SOLD', 'SUSPENDED'], true),
                'EXPIRED' => in_array($current, ['SOLD', 'ACTIVE', 'SUSPENDED'], true),
                'REACTIVATE' => $current === 'SUSPENDED',
                default => false,
            };

            if (! $allowed) {
                throw new DomainException("Invalid voucher status transition from {$current} to {$targetStatus}.");
            }

            $resolvedStatus = $targetStatus;
            if ($targetStatus === 'REACTIVATE') {
                // Restore to ACTIVE if previously activated, SOLD if sold, else GENERATED — never activate on reactivation!
                if ($voucher->activated_at_utc !== null) {
                    $resolvedStatus = 'ACTIVE';
                } elseif ($voucher->sold_at_utc !== null) {
                    $resolvedStatus = 'SOLD';
                } else {
                    $resolvedStatus = 'GENERATED';
                }
            }

            DB::table('vouchers')->where('id', $voucherId)->update([
                'status' => $resolvedStatus,
                'updated_at' => now('UTC'),
            ]);

            $this->audit->record(
                action: 'voucher.status_changed',
                actorUserId: $actorUserId,
                actorRole: $actorRole,
                partnerId: null,
                targetType: 'voucher',
                targetId: (string) $voucherId,
                reasonCode: $reasonCode,
                metadata: [
                    'previous_status' => $current,
                    'new_status' => $resolvedStatus,
                ],
                request: $request,
            );

            return [
                'id' => (int) $voucher->id,
                'uuid' => (string) $voucher->uuid,
                'previous_status' => $current,
                'status' => $resolvedStatus,
                'activated_at_utc' => $voucher->activated_at_utc ? (string) $voucher->activated_at_utc : null,
                'expires_at_utc' => $voucher->expires_at_utc ? (string) $voucher->expires_at_utc : null,
            ];
        });
    }
}
