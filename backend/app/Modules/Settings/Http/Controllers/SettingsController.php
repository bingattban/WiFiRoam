<?php

declare(strict_types=1);

namespace App\Modules\Settings\Http\Controllers;

use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Settings\Services\SystemSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SettingsController
{
    public function __construct(private readonly SystemSettingsService $settings) {}

    public function show(Request $request): JsonResponse
    {
        if (! $request->user()->hasAnyRole(['super_admin'])) {
            return ApiResponse::error('FORBIDDEN', 'Super administrator required.', 403, [], $request);
        }

        return ApiResponse::ok($this->systemContract(), 200, $request);
    }

    public function update(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->hasAnyRole(['super_admin'])) {
            return ApiResponse::error('FORBIDDEN', 'Super administrator required.', 403, [], $request);
        }

        $this->rejectUnknownFields($request, ['default_locale', 'reason_code']);
        $validated = $request->validate([
            'default_locale' => ['required', 'in:ar,en'],
            'reason_code' => ['required', 'string', 'max:64', 'regex:/^[A-Z][A-Z0-9_]*$/'],
        ]);

        // Serialize edits of this setting, including the first update of a fresh installation.
        DB::transaction(function () use ($validated, $actor): void {
            DB::table('system_settings')->insertOrIgnore([
                'key' => 'default_locale',
                'value_json' => json_encode('ar', JSON_THROW_ON_ERROR),
                'updated_by_user_id' => null,
                'updated_at_utc' => now('UTC'),
            ]);
            DB::table('system_settings')->where('key', 'default_locale')->lockForUpdate()->first();
            if ($this->settings->defaultLocale() === $validated['default_locale']) {
                return;
            }
            $this->settings->updateSetting(
                'default_locale',
                $validated['default_locale'],
                (int) $actor->id,
                'super_admin',
                $validated['reason_code'],
            );
        }, 3);

        return ApiResponse::ok($this->systemContract(), 200, $request);
    }

    public function displayPreferences(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if ($actor->portalLayer() !== 'ADMINISTRATION') {
            return ApiResponse::error('FORBIDDEN', 'Administrative role required.', 403, [], $request);
        }

        return ApiResponse::ok($this->preferencesContract($actor), 200, $request);
    }

    public function saveDisplayPreferences(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if ($actor->portalLayer() !== 'ADMINISTRATION') {
            return ApiResponse::error('FORBIDDEN', 'Administrative role required.', 403, [], $request);
        }

        $this->rejectUnknownFields($request, ['locale_override', 'audit_rows_per_page', 'audit_show_partner', 'audit_show_target']);
        $validated = $request->validate([
            'locale_override' => ['present', 'nullable', 'in:ar,en'],
            'audit_rows_per_page' => ['required', 'integer', 'in:10,25,50,100'],
            'audit_show_partner' => ['sometimes', 'boolean'],
            'audit_show_target' => ['sometimes', 'boolean'],
        ]);
        $optional = array_intersect_key($validated, array_flip(['audit_show_partner', 'audit_show_target']));
        DB::table('user_display_preferences')->upsert([
            [
                'user_id' => $actor->id,
                'locale' => $validated['locale_override'],
                'audit_rows_per_page' => $validated['audit_rows_per_page'],
                'updated_at_utc' => now('UTC'),
                ...$optional,
            ],
        ], ['user_id'], ['locale', 'audit_rows_per_page', 'updated_at_utc', ...array_keys($optional)]);

        return ApiResponse::ok($this->preferencesContract($actor), 200, $request);
    }

    /** @return array<string, mixed> */
    private function systemContract(): array
    {
        return [
            'default_locale' => $this->settings->defaultLocale(),
            'commercial_policy' => $this->settings->commercialPolicyDefaults(),
        ];
    }

    /** @return array{locale: string, locale_override: ?string, audit_rows_per_page: int, audit_show_partner: bool, audit_show_target: bool} */
    private function preferencesContract(User $actor): array
    {
        $row = DB::table('user_display_preferences')->where('user_id', $actor->id)->first();
        $override = $row !== null && in_array($row->locale, ['ar', 'en'], true) ? $row->locale : null;
        $rows = $row !== null ? (int) $row->audit_rows_per_page : 25;

        return [
            'locale' => $override ?? $this->settings->defaultLocale(),
            'locale_override' => $override,
            'audit_rows_per_page' => in_array($rows, [10, 25, 50, 100], true) ? $rows : 25,
            'audit_show_partner' => $row === null || (bool) $row->audit_show_partner,
            'audit_show_target' => $row === null || (bool) $row->audit_show_target,
        ];
    }

    /** @param list<string> $allowed */
    private function rejectUnknownFields(Request $request, array $allowed): void
    {
        if (array_diff(array_keys($request->all()), $allowed) !== []) {
            throw ValidationException::withMessages(['fields' => 'Unexpected or non-editable fields.']);
        }
    }
}
