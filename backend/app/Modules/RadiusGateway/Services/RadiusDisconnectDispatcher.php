<?php

declare(strict_types=1);

namespace App\Modules\RadiusGateway\Services;

use App\Modules\Roaming\Services\SafeHandoverService;
use App\Modules\Roaming\Services\SessionStateMachine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class RadiusDisconnectDispatcher
{
    private const MAX_ATTEMPTS = 3;

    // The adapter's maximum process timeout is 35 seconds.
    private const LEASE_SECONDS = 60;

    public function __construct(
        private readonly RadiusDisconnectAdapter $adapter,
        private readonly SafeHandoverService $handover,
    ) {}

    /**
     * @param  null|callable(array<string, mixed>): string  $transport
     */
    public function dispatchPending(int $limit = 20, ?callable $transport = null): int
    {
        $ids = DB::table('coa_requests')
            ->where('status', 'PENDING')
            ->where('request_type', 'DISCONNECT')
            ->where(function ($query): void {
                $query->whereNull('dispatch_lease_until_utc')
                    ->orWhere('dispatch_lease_until_utc', '<=', now('UTC'));
            })
            ->orderBy('id')
            ->limit(max(1, min(100, $limit)))
            ->pluck('id');

        $processed = 0;
        foreach ($ids as $id) {
            $id = (int) $id;
            $claim = $this->claim($id);
            if ($claim === null) {
                continue;
            }

            $processed++;
            $attempt = $claim['attempt'];
            if ($claim['exhausted']) {
                $this->handover->recordDisconnectResult($id, 'TIMEOUT', 'DISPATCH_ATTEMPTS_EXHAUSTED', $attempt);

                continue;
            }

            // No database transaction spans external I/O. Recheck the exact
            // attempt and target session immediately before sending.
            $target = DB::table('coa_requests as c')
                ->join('roaming_sessions as s', 's.id', '=', 'c.roaming_session_id')
                ->where('c.id', $id)
                ->where('c.status', 'PENDING')
                ->where('c.dispatch_attempt_uuid', $attempt)
                ->where('c.dispatch_lease_until_utc', '>', now('UTC'))
                ->select('s.id', 's.router_id', 's.acct_session_id', 's.state', 'c.router_id as target_router_id')
                ->first();
            if ($target === null) {
                continue;
            }
            if ($target->state !== SessionStateMachine::STATE_DISCONNECT_REQUESTED) {
                DB::table('coa_requests')->where('id', $id)
                    ->where('status', 'PENDING')->where('dispatch_attempt_uuid', $attempt)
                    ->update([
                        'status' => 'OBSOLETE',
                        'dispatch_lease_until_utc' => null,
                        'responded_at_utc' => now('UTC'),
                    ]);

                continue;
            }

            $reused = DB::table('roaming_sessions')
                ->where('router_id', $target->router_id)
                ->where('acct_session_id', $target->acct_session_id)
                ->where('id', '<>', $target->id)
                ->where(function ($query) use ($target): void {
                    $query->where('id', '>', $target->id)
                        ->orWhereIn('state', [
                            SessionStateMachine::STATE_PENDING_AUTH,
                            SessionStateMachine::STATE_ACTIVE,
                            SessionStateMachine::STATE_STALE,
                            SessionStateMachine::STATE_DISCONNECT_REQUESTED,
                            SessionStateMachine::STATE_UNCERTAIN,
                        ]);
                })->exists();
            if ($reused || $target->router_id !== $target->target_router_id || $target->acct_session_id === '') {
                $this->handover->recordDisconnectResult($id, 'TIMEOUT', 'DISPATCH_TARGET_UNVERIFIED', $attempt);

                continue;
            }

            try {
                $this->adapter->dispatch($id, $transport, attemptUuid: $attempt);
            } catch (Throwable) {
                // Never emit transport exception details (which may contain secrets).
                $this->handover->recordDisconnectResult($id, 'TIMEOUT', 'DISPATCH_TRANSPORT_FAILED', $attempt);
            }
        }

        return $processed;
    }

    /** @return array{attempt: string, exhausted: bool}|null */
    private function claim(int $id): ?array
    {
        return DB::transaction(function () use ($id): ?array {
            $row = DB::table('coa_requests')
                ->where('id', $id)
                ->where('status', 'PENDING')
                ->where('request_type', 'DISCONNECT')
                ->where(function ($query): void {
                    $query->whereNull('dispatch_lease_until_utc')
                        ->orWhere('dispatch_lease_until_utc', '<=', now('UTC'));
                })
                ->lockForUpdate()->first();

            if (! $row) {
                return null;
            }

            $exhausted = (int) $row->dispatch_attempt_count >= self::MAX_ATTEMPTS;
            $attempt = Str::uuid()->toString();
            DB::table('coa_requests')->where('id', $id)->update([
                'dispatch_attempt_uuid' => $attempt,
                'dispatch_attempt_count' => $exhausted ? self::MAX_ATTEMPTS : (int) $row->dispatch_attempt_count + 1,
                'dispatch_lease_until_utc' => now('UTC')->addSeconds(self::LEASE_SECONDS),
            ]);

            return ['attempt' => $attempt, 'exhausted' => $exhausted];
        }, 3);
    }
}
