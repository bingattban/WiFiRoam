<?php

declare(strict_types=1);

namespace App\Modules\Packages\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Settings\Services\SystemSettingsService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PackageManagerService
{
    public const SUPPORTED_PACKAGE_MODELS = [
        'DATA_ONLY',
        'TIME_ONLY',
        'COMBINED',
        'DATA_UNLIMITED',
    ];

    public const DEFERRED_COMMERCIAL_MODELS = [
        'TIME_ONLY',
        'DATA_UNLIMITED',
    ];

    public const SUPPORTED_VISUAL_TIERS = [
        'economy_daily',
        'economy_weekly',
        'economy_monthly',
        'standard_daily',
        'standard_weekly',
        'standard_monthly',
        'generic',
    ];

    public function __construct(
        private readonly SystemSettingsService $settings,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Create a package and its initial immutable version 1 (Phase 11.2, A17, A20, ADR-012).
     *
     * @param  array{
     *   code: string,
     *   name_ar: string,
     *   name_en: string,
     *   package_model?: string,
     *   data_limit_bytes: ?int,
     *   time_limit_seconds?: ?int,
     *   validity_duration_seconds: int,
     *   rate_limit_up_kbps?: int,
     *   rate_limit_down_kbps?: int,
     *   unlimited_speed?: bool,
     *   credential_mode: string,
     *   list_price: string,
     *   currency_code?: string,
     *   is_open_plan?: bool,
     *   commercial_activation_approved?: bool,
     *   max_financial_exposure?: ?string
     * }  $input
     * @return array{package_id: int, version_id: int, version_number: int, package_model: string}
     */
    public function createPackageWithInitialVersion(
        array $input,
        int $actorUserId,
        ?string $actorRole = null,
        ?Request $request = null,
    ): array {
        $resolvedModel = $this->validateVersionPolicy($input);
        $visualTier = $this->validateVisualTier(isset($input['visual_tier']) ? (string) $input['visual_tier'] : null);
        $unlimitedSpeed = (bool) ($input['unlimited_speed'] ?? false);

        return DB::transaction(function () use ($input, $resolvedModel, $visualTier, $unlimitedSpeed, $actorUserId, $actorRole, $request): array {
            $now = now('UTC');
            $packageId = DB::table('packages')->insertGetId([
                'code' => strtoupper(trim($input['code'])),
                'name_ar' => $input['name_ar'],
                'name_en' => $input['name_en'],
                'visual_tier' => $visualTier,
                'status' => 'ACTIVE',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $versionId = DB::table('package_versions')->insertGetId([
                'package_id' => $packageId,
                'version_number' => 1,
                'package_model' => $resolvedModel,
                'data_limit_bytes' => $input['data_limit_bytes'],
                'time_limit_seconds' => $input['time_limit_seconds'] ?? null,
                'validity_duration_seconds' => $input['validity_duration_seconds'],
                'rate_limit_up_kbps' => $unlimitedSpeed ? 0 : (int) ($input['rate_limit_up_kbps'] ?? 0),
                'rate_limit_down_kbps' => $unlimitedSpeed ? 0 : (int) ($input['rate_limit_down_kbps'] ?? 0),
                'unlimited_speed' => $unlimitedSpeed,
                'credential_mode' => $input['credential_mode'],
                'list_price' => $input['list_price'],
                'currency_code' => strtoupper($input['currency_code'] ?? $this->settings->defaultCurrency()),
                'is_open_plan' => $resolvedModel === 'DATA_UNLIMITED' || (bool) ($input['is_open_plan'] ?? false),
                'commercial_activation_approved' => (bool) ($input['commercial_activation_approved'] ?? ! in_array($resolvedModel, self::DEFERRED_COMMERCIAL_MODELS, true)),
                'max_financial_exposure' => $input['max_financial_exposure'] ?? null,
                'effective_from_utc' => $now,
                'effective_to_utc' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'package.created',
                actorUserId: $actorUserId,
                actorRole: $actorRole,
                partnerId: null,
                targetType: 'package',
                targetId: (string) $packageId,
                reasonCode: null,
                metadata: [
                    'code' => $input['code'],
                    'version_number' => 1,
                    'package_model' => $resolvedModel,
                    'unlimited_speed' => $unlimitedSpeed,
                ],
                request: $request,
            );

            return [
                'package_id' => $packageId,
                'version_id' => $versionId,
                'version_number' => 1,
                'package_model' => $resolvedModel,
                'visual_tier' => $visualTier,
            ];
        });
    }

    /**
     * Publish an immutable new version for an existing package without altering prior versions or vouchers.
     *
     * @param  array{
     *   package_model?: string,
     *   data_limit_bytes: ?int,
     *   time_limit_seconds?: ?int,
     *   validity_duration_seconds: int,
     *   rate_limit_up_kbps?: int,
     *   rate_limit_down_kbps?: int,
     *   unlimited_speed?: bool,
     *   credential_mode: string,
     *   list_price: string,
     *   currency_code?: string,
     *   is_open_plan?: bool,
     *   commercial_activation_approved?: bool,
     *   max_financial_exposure?: ?string
     * }  $input
     * @return array{package_id: int, version_id: int, version_number: int, package_model: string}
     */
    public function publishNewVersion(
        int $packageId,
        array $input,
        int $actorUserId,
        ?string $actorRole = null,
        ?Request $request = null,
    ): array {
        $resolvedModel = $this->validateVersionPolicy($input);
        $visualTier = $this->validateVisualTier(isset($input['visual_tier']) ? (string) $input['visual_tier'] : null);
        $unlimitedSpeed = (bool) ($input['unlimited_speed'] ?? false);

        return DB::transaction(function () use ($packageId, $input, $resolvedModel, $unlimitedSpeed, $actorUserId, $actorRole, $request): array {
            $package = DB::table('packages')->where('id', $packageId)->lockForUpdate()->first();
            if (! $package) {
                throw new DomainException('Package not found.');
            }

            $now = now('UTC');
            $latestVersionNumber = (int) DB::table('package_versions')
                ->where('package_id', $packageId)
                ->max('version_number');

            // Mark prior active version effective_to_utc without altering its commercial/quota terms
            DB::table('package_versions')
                ->where('package_id', $packageId)
                ->whereNull('effective_to_utc')
                ->update([
                    'effective_to_utc' => $now,
                    'updated_at' => $now,
                ]);

            $nextVersion = $latestVersionNumber + 1;
            $versionId = DB::table('package_versions')->insertGetId([
                'package_id' => $packageId,
                'version_number' => $nextVersion,
                'package_model' => $resolvedModel,
                'data_limit_bytes' => $input['data_limit_bytes'],
                'time_limit_seconds' => $input['time_limit_seconds'] ?? null,
                'validity_duration_seconds' => $input['validity_duration_seconds'],
                'rate_limit_up_kbps' => $unlimitedSpeed ? 0 : (int) ($input['rate_limit_up_kbps'] ?? 0),
                'rate_limit_down_kbps' => $unlimitedSpeed ? 0 : (int) ($input['rate_limit_down_kbps'] ?? 0),
                'unlimited_speed' => $unlimitedSpeed,
                'credential_mode' => $input['credential_mode'],
                'list_price' => $input['list_price'],
                'currency_code' => strtoupper($input['currency_code'] ?? $this->settings->defaultCurrency()),
                'is_open_plan' => $resolvedModel === 'DATA_UNLIMITED' || (bool) ($input['is_open_plan'] ?? false),
                'commercial_activation_approved' => (bool) ($input['commercial_activation_approved'] ?? ! in_array($resolvedModel, self::DEFERRED_COMMERCIAL_MODELS, true)),
                'max_financial_exposure' => $input['max_financial_exposure'] ?? null,
                'effective_from_utc' => $now,
                'effective_to_utc' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'package.version_published',
                actorUserId: $actorUserId,
                actorRole: $actorRole,
                partnerId: null,
                targetType: 'package',
                targetId: (string) $packageId,
                reasonCode: null,
                metadata: [
                    'version_id' => $versionId,
                    'version_number' => $nextVersion,
                    'package_model' => $resolvedModel,
                    'unlimited_speed' => $unlimitedSpeed,
                ],
                request: $request,
            );

            return [
                'package_id' => $packageId,
                'version_id' => $versionId,
                'version_number' => $nextVersion,
                'package_model' => $resolvedModel,
            ];
        });
    }

    /**
     * Validate ADR-012 package models and enforce fail-closed default for deferred TIME_ONLY and DATA_UNLIMITED models.
     *
     * @param  array<string, mixed>  $input
     */
    private function validateVersionPolicy(array $input): string
    {
        $isOpenPlan = (bool) ($input['is_open_plan'] ?? false);
        $dataLimitBytes = $input['data_limit_bytes'] ?? null;
        $timeLimitSeconds = $input['time_limit_seconds'] ?? null;
        $unlimitedSpeed = (bool) ($input['unlimited_speed'] ?? false);

        $explicitModel = isset($input['package_model']) ? strtoupper(trim((string) $input['package_model'])) : null;
        if ($explicitModel !== null && ! in_array($explicitModel, self::SUPPORTED_PACKAGE_MODELS, true)) {
            throw new DomainException("Unsupported package_model: {$explicitModel}.");
        }

        if ($explicitModel === null) {
            if ($isOpenPlan) {
                $resolvedModel = 'DATA_UNLIMITED';
            } elseif ($dataLimitBytes === null) {
                $resolvedModel = 'TIME_ONLY';
            } elseif ($timeLimitSeconds !== null && (int) $timeLimitSeconds > 0) {
                $resolvedModel = 'COMBINED';
            } else {
                $resolvedModel = 'DATA_ONLY';
            }
        } else {
            $resolvedModel = $explicitModel;
        }

        // ADR-012: TIME_ONLY and DATA_UNLIMITED commercial activation are explicitly deferred & fail closed by default
        if (in_array($resolvedModel, self::DEFERRED_COMMERCIAL_MODELS, true) || $isOpenPlan || $dataLimitBytes === null) {
            if (! $this->settings->isFeatureEnabled('time_only_and_open_plan_enabled')) {
                throw new DomainException("DEFERRED_PACKAGE_MODEL_DISABLED: {$resolvedModel} plans are disabled by platform policy (ADR-012) until explicit approval, funded exposure limits, and device qualification.");
            }
            if ($resolvedModel === 'TIME_ONLY' && ($timeLimitSeconds === null || (int) $timeLimitSeconds <= 0)) {
                throw new DomainException('TIME_ONLY packages require strictly positive time_limit_seconds.');
            }
        } elseif ((int) $dataLimitBytes <= 0) {
            throw new DomainException('data_limit_bytes must be strictly positive for metered packages (A17, ADR-012).');
        }

        if ($resolvedModel === 'COMBINED' && ($timeLimitSeconds === null || (int) $timeLimitSeconds <= 0)) {
            throw new DomainException('COMBINED packages require both positive data_limit_bytes and positive time_limit_seconds.');
        }

        if ((int) ($input['validity_duration_seconds'] ?? 0) <= 0) {
            throw new DomainException('validity_duration_seconds must be strictly positive.');
        }

        if (! $unlimitedSpeed && ((int) ($input['rate_limit_up_kbps'] ?? 0) <= 0 || (int) ($input['rate_limit_down_kbps'] ?? 0) <= 0)) {
            throw new DomainException('Speed limits must be explicitly positive kbps unless unlimited_speed is explicitly true (ADR-012).');
        }

        if (! in_array((string) ($input['credential_mode'] ?? ''), ['CODE_ONLY', 'EQUAL_CREDENTIALS', 'DISTINCT_CREDENTIALS'], true)) {
            throw new DomainException('Unsupported credential_mode.');
        }

        return $resolvedModel;
    }

    public function validateVisualTier(?string $tier): string
    {
        if ($tier === null || trim($tier) === '') {
            return 'generic';
        }

        $normalized = strtolower(trim($tier));
        if (! in_array($normalized, self::SUPPORTED_VISUAL_TIERS, true)) {
            throw new DomainException("Unsupported visual_tier: {$tier}.");
        }

        return $normalized;
    }
}
