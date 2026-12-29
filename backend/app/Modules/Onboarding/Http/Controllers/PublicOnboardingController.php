<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Identity\Services\IdentityReadiness;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PublicOnboardingController
{
    public function legal(Request $request): JsonResponse
    {
        $version = DB::table('public_legal_versions')->whereNotNull('published_at')
            ->orderByDesc('published_at')->orderByDesc('id')
            ->first(['id', 'version', 'terms_ar', 'terms_en', 'privacy_ar', 'privacy_en', 'published_at']);

        return ApiResponse::ok(['version' => $version, 'identity_gate_enabled' => IdentityReadiness::enforced()], request: $request)->header('Cache-Control', 'no-store');
    }

    public function apply(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'legal_name' => ['required', 'string', 'max:160'],
            'network_name' => ['required', 'string', 'max:160'],
            'coverage' => ['required', 'string', 'max:160'],
            'contact_name' => ['required', 'string', 'max:160'],
            'contact_email' => ['required', 'email:rfc', 'max:254'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'terms_version_id' => ['required', 'integer'],
            'accepted_terms' => ['required', 'accepted'],
        ]);

        try {
            return DB::transaction(function () use ($data, $audit, $request): JsonResponse {
                $current = DB::table('public_legal_versions')->whereNotNull('published_at')
                    ->orderByDesc('published_at')->orderByDesc('id')->first(['id']);
                if ($current === null || (int) $current->id !== (int) $data['terms_version_id']) {
                    return ApiResponse::error('LEGAL_VERSION_UNAVAILABLE', 'Current published terms and privacy policy must be accepted.', 409, request: $request);
                }

                $reference = (string) Str::uuid();
                $token = bin2hex(random_bytes(32));
                $now = now('UTC');
                $expires = $now->copy()->addDay();
                $id = DB::table('partner_applications')->insertGetId([
                    'reference' => $reference,
                    'request_id' => $data['request_id'],
                    'receipt_hash' => hash('sha256', $token),
                    'legal_name' => $data['legal_name'],
                    'network_name' => $data['network_name'],
                    'coverage' => $data['coverage'],
                    'contact_name' => $data['contact_name'],
                    'contact_email' => $data['contact_email'],
                    'contact_phone' => $data['contact_phone'] ?? null,
                    'terms_version_id' => $current->id,
                    'consented_at' => $now,
                    'receipt_expires_at' => $expires,
                    'status' => 'PENDING_RECEIPT',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $audit->record('ONBOARDING_APPLICATION_SUBMITTED', targetType: 'partner_application', targetId: (string) $id, request: $request);

                return ApiResponse::ok([
                    'reference' => $reference,
                    'receipt_token' => $token,
                    'receipt_expires_at' => $expires->toIso8601String(),
                    'status' => 'PENDING_RECEIPT',
                ], 201, $request)->header('Cache-Control', 'no-store');
            });
        } catch (QueryException $exception) {
            // The idempotency key is unique; do not return a previous capability to an unauthenticated caller.
            if (DB::table('partner_applications')->where('request_id', $data['request_id'])->exists()) {
                return ApiResponse::error('APPLICATION_REQUEST_DUPLICATE', 'Request already submitted; use its original receipt.', 409, request: $request);
            }
            throw $exception;
        }
    }

    public function verify(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $this->validateReceipt($request);

        return DB::transaction(function () use ($data, $request, $audit): JsonResponse {
            $record = DB::table('partner_applications')->where('reference', $data['reference'])->lockForUpdate()->first();
            if ($record === null || ! hash_equals((string) $record->receipt_hash, hash('sha256', $data['receipt_token']))) {
                return $this->invalidReceipt($request);
            }
            if ($record->status === 'PENDING_RECEIPT') {
                if (now('UTC')->greaterThanOrEqualTo(Carbon::parse($record->receipt_expires_at, 'UTC'))) {
                    return ApiResponse::error('RECEIPT_EXPIRED', 'Receipt confirmation window expired.', 409, request: $request);
                }
                DB::table('partner_applications')->where('id', $record->id)->update([
                    'status' => 'PENDING_REVIEW',
                    'receipt_confirmed_at' => now('UTC'),
                    'updated_at' => now('UTC'),
                ]);
                $record->status = 'PENDING_REVIEW';
                $audit->record('ONBOARDING_RECEIPT_CONFIRMED', targetType: 'partner_application', targetId: (string) $record->id, request: $request);
            }

            return ApiResponse::ok(['reference' => $record->reference, 'status' => $record->status], request: $request)->header('Cache-Control', 'no-store');
        });
    }

    public function status(Request $request): JsonResponse
    {
        $data = $this->validateReceipt($request);
        $record = DB::table('partner_applications')->where('reference', $data['reference'])->first();
        if ($record === null || ! hash_equals((string) $record->receipt_hash, hash('sha256', $data['receipt_token']))) {
            return $this->invalidReceipt($request);
        }

        // Never disclose contact data, internal review notes or database identifiers.
        return ApiResponse::ok(['reference' => $record->reference, 'status' => $record->status], request: $request)->header('Cache-Control', 'no-store');
    }

    public function locations(Request $request): JsonResponse
    {
        $data = $request->validate(['network_code' => ['nullable', 'string', 'max:64']]);
        $query = DB::table('public_sales_locations as sl')
            ->join('networks as n', 'n.id', '=', 'sl.network_id')
            ->join('partners as p', 'p.id', '=', 'n.partner_id')
            ->where('sl.active', true)->where('n.status', 'ACTIVE')->where('p.status', 'ACTIVE');
        if (! empty($data['network_code'])) {
            $query->where('n.code', $data['network_code']);
        }

        $records = $query->orderBy('sl.id')->paginate(50, [
            'sl.id', 'sl.label_ar', 'sl.label_en', 'sl.address_ar', 'sl.address_en', 'n.code as network_code', 'n.name as network_name',
        ]);

        return ApiResponse::ok(['locations' => $records->items(), 'page' => $records->currentPage(), 'last_page' => $records->lastPage()], request: $request);
    }

    /** @return array{reference: string, receipt_token: string} */
    private function validateReceipt(Request $request): array
    {
        return $request->validate([
            'reference' => ['required', 'uuid'],
            'receipt_token' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
    }

    private function invalidReceipt(Request $request): JsonResponse
    {
        return ApiResponse::error('RECEIPT_NOT_FOUND', 'Receipt not found.', 404, request: $request)->header('Cache-Control', 'no-store');
    }
}
