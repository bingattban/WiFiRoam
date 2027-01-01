<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Core\Http\ApiResponse;
use App\Modules\Vouchers\Services\VoucherBatchFundingService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class GuestVoucherContractController
{
    /**
     * Direct guest voucher status check (A13): requires zero customer account or user_id.
     * Supports all 3 credential modes (CODE_ONLY, EQUAL_CREDENTIALS, DISTINCT_CREDENTIALS)
     * with anti-enumeration proof verification.
     */
    public function status(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'voucher_code' => ['required', 'string', 'min:4', 'max:64'],
            'voucher_password' => ['nullable', 'string', 'max:64'],
        ]);

        $code = trim($validated['voucher_code']);
        $providedPassword = isset($validated['voucher_password']) ? trim($validated['voucher_password']) : null;

        if (Schema::hasTable('vouchers')) {
            $hash = VoucherGeneratorService::lookupHash($code);
            $voucher = DB::table('vouchers')
                ->join('package_versions', 'vouchers.package_version_id', '=', 'package_versions.id')
                ->where('vouchers.code_lookup_hash', $hash)
                ->select(
                    'vouchers.id',
                    'vouchers.batch_id',
                    'vouchers.funding_type',
                    'vouchers.status',
                    'vouchers.credential_mode',
                    'vouchers.secret_verifier',
                    'vouchers.activated_at_utc',
                    'vouchers.expires_at_utc',
                    'package_versions.data_limit_bytes',
                    'package_versions.time_limit_seconds',
                    'package_versions.validity_duration_seconds',
                )
                ->first();

            if ($voucher && $this->passesCredentialProof($voucher, $code, $providedPassword)) {
                $remainingBytes = (int) ($voucher->data_limit_bytes ?? 0);
                $remainingSeconds = (int) ($voucher->time_limit_seconds ?? $voucher->validity_duration_seconds ?? 0);
                if (Schema::hasTable('voucher_quotas')) {
                    $quota = DB::table('voucher_quotas')->where('voucher_id', $voucher->id)->first();
                    if ($quota) {
                        $remainingBytes = max(
                            0,
                            (int) $quota->total_bytes_granted
                            - (int) $quota->confirmed_bytes_consumed
                            - (int) $quota->active_bytes_reserved
                            - (int) $quota->uncertain_bytes_locked
                        );
                        $remainingSeconds = max(
                            0,
                            (int) $quota->total_seconds_granted
                            - (int) $quota->confirmed_seconds_consumed
                            - (int) $quota->active_seconds_reserved
                            - (int) $quota->uncertain_seconds_locked
                        );
                    }
                }

                return ApiResponse::ok([
                    'found' => true,
                    'guest_access_mode' => 'DIRECT_WITHOUT_ACCOUNT',
                    'account_required' => false,
                    'status' => $voucher->status,
                    'stock_funding_approved' => $voucher->funding_type === 'COMMERCIAL_PREPAID'
                        && VoucherBatchFundingService::hasValidApproval((int) $voucher->batch_id),
                    'credential_mode' => $voucher->credential_mode,
                    'activated_at_utc' => $voucher->activated_at_utc,
                    'expires_at_utc' => $voucher->expires_at_utc,
                    'remaining_bytes' => $remainingBytes,
                    'safely_available_bytes' => $remainingBytes,
                    'remaining_seconds' => $remainingSeconds,
                ], 200, $request);
            }
        }

        // Anti-enumeration generic response for unknown code or invalid proof
        return ApiResponse::ok([
            'found' => false,
            'guest_access_mode' => 'DIRECT_WITHOUT_ACCOUNT',
            'account_required' => false,
            'voucher_code_masked' => substr($code, 0, 2).'****',
            'status' => 'NOT_FOUND',
        ], 200, $request);
    }

    private function passesCredentialProof(object $voucher, string $code, ?string $providedPassword): bool
    {
        $mode = (string) $voucher->credential_mode;

        if ($mode === 'DISTINCT_CREDENTIALS') {
            if ($providedPassword === null || $providedPassword === '') {
                return false;
            }

            $expected = Crypt::decryptString((string) $voucher->secret_verifier);

            return hash_equals($expected, $providedPassword);
        }

        if ($mode === 'EQUAL_CREDENTIALS') {
            if ($providedPassword === null || $providedPassword === '') {
                return false;
            }

            return hash_equals(strtoupper($code), strtoupper($providedPassword));
        }

        return $mode === 'CODE_ONLY';
    }
}
