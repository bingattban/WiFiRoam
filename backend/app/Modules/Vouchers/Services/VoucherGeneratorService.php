<?php

declare(strict_types=1);

namespace App\Modules\Vouchers\Services;

use App\Modules\Core\ValueObjects\MoneyAmount;
use App\Modules\Packages\Services\PackageManagerService;
use App\Modules\Settings\Services\SystemSettingsService;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class VoucherGeneratorService
{
    public function __construct(
        private readonly SystemSettingsService $settings,
    ) {}

    public static function lookupHash(string $username): string
    {
        $pepper = (string) config('app.key', 'wifi-roam-pepper');

        return hash_hmac('sha256', strtoupper(trim($username)), $pepper);
    }

    /**
     * Generate a batch of cryptographically random unified vouchers with funding verification (A13, A18, A24).
     *
     * @return array{batch_id: int, batch_code: string, vouchers: list<array{id: int, username: string, password: ?string, credential_mode: string, status: string}>}
     */
    public function generateBatch(
        int $packageVersionId,
        int $quantity,
        string $fundingType,
        ?int $promotionalBudgetId = null,
        ?int $actorUserId = null,
        bool $markAsSold = false,
        ?string $fundingReference = null,
    ): array {
        if ($quantity < 1 || $quantity > 1000) {
            throw new DomainException('Batch quantity must be between 1 and 1000.');
        }

        return DB::transaction(function () use (
            $packageVersionId,
            $quantity,
            $fundingType,
            $promotionalBudgetId,
            $actorUserId,
            $markAsSold,
            $fundingReference,
        ): array {
            $version = DB::table('package_versions')->where('id', $packageVersionId)->first();
            if (! $version) {
                throw new DomainException('Package version not found.');
            }

            // ADR-012: Fail closed at voucher issuance for deferred TIME_ONLY / DATA_UNLIMITED models
            $packageModel = strtoupper((string) ($version->package_model ?? 'DATA_ONLY'));
            $isDeferredModel = in_array($packageModel, PackageManagerService::DEFERRED_COMMERCIAL_MODELS, true)
                || (bool) ($version->is_open_plan ?? false)
                || $version->data_limit_bytes === null;

            if ($isDeferredModel) {
                $flagEnabled = $this->settings->isFeatureEnabled('time_only_and_open_plan_enabled');
                $approved = (bool) ($version->commercial_activation_approved ?? false);
                $hasExposureCap = $version->max_financial_exposure !== null
                    && bccomp((string) $version->max_financial_exposure, '0.0000', MoneyAmount::SCALE) > 0;

                if (! $flagEnabled || ! $approved || ! $hasExposureCap) {
                    throw new DomainException(
                        "DEFERRED_PACKAGE_MODEL_ISSUANCE_BLOCKED: {$packageModel} voucher issuance is disabled fail-closed by policy (ADR-012) until feature activation, explicit commercial approval, and funded max_financial_exposure are configured."
                    );
                }
            }

            // Reject unfunded promotional grants atomically (A24)
            if (in_array($fundingType, ['PROMO_PLATFORM', 'PROMO_PARTNER'], true)) {
                if (! $promotionalBudgetId) {
                    throw new DomainException('Promotional voucher batch requires an active funded promotional budget (A24).');
                }

                $budget = DB::table('promotional_budgets')
                    ->where('id', $promotionalBudgetId)
                    ->where('status', 'ACTIVE')
                    ->lockForUpdate()
                    ->first();

                if (! $budget) {
                    throw new DomainException('Promotional budget not found or inactive (A24).');
                }

                $unitCost = new MoneyAmount((string) $version->list_price, (string) $version->currency_code);
                $requiredExposure = $unitCost->multiply((string) $quantity);

                $total = new MoneyAmount((string) $budget->total_budget_amount, (string) $budget->currency_code);
                $used = (new MoneyAmount((string) $budget->reserved_amount, (string) $budget->currency_code))
                    ->add(new MoneyAmount((string) $budget->consumed_amount, (string) $budget->currency_code));
                $available = $total->subtract($used);

                if (bccomp($available->amount, $requiredExposure->amount, MoneyAmount::SCALE) < 0) {
                    throw new DomainException('Insufficient promotional budget exposure for batch (A24).');
                }

                $newReserved = (new MoneyAmount((string) $budget->reserved_amount, (string) $budget->currency_code))
                    ->add($requiredExposure);

                DB::table('promotional_budgets')
                    ->where('id', $budget->id)
                    ->update([
                        'reserved_amount' => $newReserved->amount,
                        'updated_at' => now('UTC'),
                    ]);
            }

            $batchCode = 'WFR-'.strtoupper(bin2hex(random_bytes(4)));
            $batchId = DB::table('voucher_batches')->insertGetId([
                'batch_code' => $batchCode,
                'package_version_id' => $packageVersionId,
                'funding_type' => $fundingType,
                'promotional_budget_id' => $promotionalBudgetId,
                'quantity' => $quantity,
                'created_by_user_id' => $actorUserId,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);

            $mode = (string) $version->credential_mode;
            $status = $markAsSold ? 'SOLD' : 'GENERATED';
            $soldAt = $markAsSold ? now('UTC') : null;
            $hasQuotaTable = Schema::hasTable('voucher_quotas');

            $created = [];
            for ($i = 0; $i < $quantity; $i++) {
                $code = 'WR'.strtoupper(bin2hex(random_bytes(4)));
                $password = match ($mode) {
                    'CODE_ONLY' => null,
                    'EQUAL_CREDENTIALS' => $code,
                    'DISTINCT_CREDENTIALS' => strtoupper(bin2hex(random_bytes(4))),
                    default => throw new DomainException("Unsupported credential mode: {$mode}"),
                };

                $secretPlain = $password ?? $code;
                $voucherId = DB::table('vouchers')->insertGetId([
                    'uuid' => Str::uuid()->toString(),
                    'batch_id' => $batchId,
                    'package_version_id' => $packageVersionId,
                    'code_lookup_hash' => self::lookupHash($code),
                    'username_display' => $code,
                    'secret_verifier' => Crypt::encryptString($secretPlain),
                    'credential_mode' => $mode,
                    'funding_type' => $fundingType,
                    'funding_reference' => $fundingReference,
                    'status' => $status,
                    'sold_at_utc' => $soldAt,
                    'activated_at_utc' => null, // Never activated on generation or sale (A18)
                    'expires_at_utc' => null,
                    'created_at' => now('UTC'),
                    'updated_at' => now('UTC'),
                ]);

                if ($hasQuotaTable) {
                    DB::table('voucher_quotas')->insert([
                        'voucher_id' => $voucherId,
                        'total_bytes_granted' => (int) ($version->data_limit_bytes ?? 0),
                        'confirmed_bytes_consumed' => 0,
                        'active_bytes_reserved' => 0,
                        'uncertain_bytes_locked' => 0,
                        'total_seconds_granted' => (int) ($version->time_limit_seconds ?? $version->validity_duration_seconds),
                        'confirmed_seconds_consumed' => 0,
                        'active_seconds_reserved' => 0,
                        'uncertain_seconds_locked' => 0,
                        'version' => 1,
                        'created_at' => now('UTC'),
                        'updated_at' => now('UTC'),
                    ]);
                }

                $created[] = [
                    'id' => $voucherId,
                    'username' => $code,
                    'password' => $password,
                    'credential_mode' => $mode,
                    'status' => $status,
                ];
            }

            return [
                'batch_id' => $batchId,
                'batch_code' => $batchCode,
                'vouchers' => $created,
            ];
        });
    }
}
