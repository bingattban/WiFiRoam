<?php

declare(strict_types=1);

namespace App\Modules\Finance\Services;

use DateTimeZone;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

final class AccountingPeriodService
{
    /**
     * Validate and return the configured accounting timezone (default Asia/Aden).
     */
    public function configuredTimezone(?string $override = null): string
    {
        $tz = $override ?? (string) config('wifi_roam.accounting_timezone', 'Asia/Aden');

        try {
            new DateTimeZone($tz);
        } catch (Throwable) {
            throw new DomainException("Invalid accounting timezone: {$tz}");
        }

        return $tz;
    }

    /**
     * Classify a timestamp in the configured business timezone without opening a period.
     */
    public function periodCodeForUtc(Carbon $utc, ?string $timezone = null): string
    {
        return $utc->copy()->setTimezone($this->configuredTimezone($timezone))->format('Y-m');
    }

    /**
     * Resolve or atomically create the monthly accounting period containing $utc using the configured accounting timezone (A26, A31).
     *
     * Concurrency-safe via insertOrIgnore on UNIQUE(period_code).
     * Follows time-versioning policy: existing periods preserve their original timezone and UTC bounds;
     * timezone configuration changes only apply to newly created periods.
     * Earlier periods are never closed automatically.
     */
    public function resolveOrCreateForUtc(Carbon $utc, ?string $timezone = null): object
    {
        $tz = $this->configuredTimezone($timezone);
        $local = $utc->copy()->setTimezone($tz);
        $periodCode = $local->format('Y-m');

        $existing = DB::table('accounting_periods')->where('period_code', $periodCode)->first();
        if ($existing) {
            return $existing;
        }

        $startLocal = $local->copy()->startOfMonth()->startOfDay();
        $endLocal = $startLocal->copy()->addMonth();

        $startUtc = $startLocal->copy()->setTimezone('UTC')->format('Y-m-d H:i:s.u');
        $endUtc = $endLocal->copy()->setTimezone('UTC')->format('Y-m-d H:i:s.u');
        $now = now('UTC');

        DB::table('accounting_periods')->insertOrIgnore([
            'period_code' => $periodCode,
            'timezone' => $tz,
            'period_start_utc' => $startUtc,
            'period_end_utc' => $endUtc,
            'status' => 'OPEN',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return DB::table('accounting_periods')->where('period_code', $periodCode)->sharedLock()->firstOrFail();
    }

    /**
     * Resolve by explicit YYYY-MM period code in configured accounting timezone.
     */
    public function resolveOrCreateByCode(string $periodCode, ?string $timezone = null): object
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodCode)) {
            throw new DomainException("Invalid accounting period code: {$periodCode}. Expected YYYY-MM.");
        }

        $existing = DB::table('accounting_periods')->where('period_code', $periodCode)->first();
        if ($existing) {
            return $existing;
        }

        $tz = $this->configuredTimezone($timezone);
        $startLocal = Carbon::createFromFormat('Y-m-d H:i:s', $periodCode.'-01 00:00:00', $tz);

        return $this->resolveOrCreateForUtc($startLocal->copy()->setTimezone('UTC'), $tz);
    }

    /**
     * Automatic month-boundary period opening job (Step 19.1).
     * Creates the current period idempotently without ever closing older periods.
     *
     * @return array{current_period: object, open_periods_count: int}
     */
    public function openCurrentPeriod(?Carbon $nowUtc = null, ?string $timezone = null): array
    {
        $referenceUtc = $nowUtc ?? Carbon::now('UTC');
        $current = $this->resolveOrCreateForUtc($referenceUtc, $timezone);
        $openCount = DB::table('accounting_periods')->where('status', 'OPEN')->count();

        return [
            'current_period' => $current,
            'open_periods_count' => $openCount,
        ];
    }

    /**
     * Explicit administrative closure of an accounting period (never automatic).
     */
    public function closePeriod(int $periodId, int $actorUserId): object
    {
        return DB::transaction(function () use ($periodId): object {
            $period = DB::table('accounting_periods')->where('id', $periodId)->lockForUpdate()->first();
            if (! $period) {
                throw new DomainException('Accounting period not found.');
            }
            if ($period->status === 'CLOSED') {
                return $period;
            }

            $unarchivedCount = DB::table('monthly_statements')
                ->where('accounting_period_id', $periodId)
                ->where('lifecycle_status', '!=', 'ARCHIVED')
                ->count();

            if ($unarchivedCount > 0) {
                throw new DomainException("Cannot close accounting period {$period->period_code}: {$unarchivedCount} statement(s) are not yet ARCHIVED.");
            }

            DB::table('accounting_periods')->where('id', $periodId)->update([
                'status' => 'CLOSED',
                'updated_at' => now('UTC'),
            ]);

            return DB::table('accounting_periods')->where('id', $periodId)->firstOrFail();
        });
    }

    /**
     * @return array<int, object>
     */
    public function listPeriods(?string $status = null): array
    {
        $query = DB::table('accounting_periods')->orderByDesc('period_code');
        if ($status !== null) {
            $query->where('status', $status);
        }

        return $query->get()->all();
    }
}
