<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Http\Controllers;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Http\ApiResponse;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PartnerChangeRequestController
{
    private const PARTNER_FIELDS = ['display_name_ar', 'display_name_en'];

    private const NETWORK_FIELDS = ['name', 'location_label'];

    public function partnerIndex(Request $request): JsonResponse
    {
        $actor = $this->partner($request);
        $ids = $actor->authorizedPartnerIds();
        $records = DB::table('partner_change_requests')->whereIn('partner_id', $ids)
            ->orderByDesc('id')->paginate(30, ['id', 'partner_id', 'network_id', 'field', 'old_value', 'proposed_value', 'reason', 'status', 'created_at', 'reviewed_at']);
        $partners = DB::table('partners')->whereIn('id', $ids)->orderBy('id')->get(['id', 'display_name_ar', 'display_name_en']);
        $networks = DB::table('networks')->whereIn('partner_id', $ids)->orderBy('id')->get(['id', 'partner_id', 'name']);

        return ApiResponse::ok([
            'requests' => $records->items(), 'page' => $records->currentPage(), 'last_page' => $records->lastPage(),
            'partners' => $partners, 'networks' => $networks,
        ], request: $request)->header('Cache-Control', 'no-store');
    }

    public function submit(Request $request, AuditLogger $audit): JsonResponse
    {
        $actor = $this->partner($request);
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'partner_id' => ['required', 'integer', 'min:1'],
            'network_id' => ['nullable', 'integer', 'min:1'],
            'field' => ['required', 'string', 'in:display_name_ar,display_name_en,name,location_label'],
            'proposed_value' => ['required', 'string', 'max:160'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $partnerId = (int) $data['partner_id'];
        if (! in_array($partnerId, $actor->authorizedPartnerIds(), true)) {
            return ApiResponse::error('CHANGE_TARGET_NOT_FOUND', 'Change request target not found.', 404, request: $request);
        }
        $networkId = isset($data['network_id']) ? (int) $data['network_id'] : null;
        $field = $data['field'];
        if (! in_array($field, $networkId === null ? self::PARTNER_FIELDS : self::NETWORK_FIELDS, true)) {
            return ApiResponse::error('CHANGE_FIELD_NOT_ALLOWED', 'Field is not eligible for the selected target.', 422, request: $request);
        }

        try {
            return DB::transaction(function () use ($request, $data, $networkId, $field, $partnerId, $actor, $audit): JsonResponse {
                $query = $networkId === null
                    ? DB::table('partners')->where('id', $partnerId)
                    : DB::table('networks')->where('id', $networkId)->where('partner_id', $partnerId);
                $target = $query->lockForUpdate()->first([$field]);
                if ($target === null) {
                    return ApiResponse::error('CHANGE_TARGET_NOT_FOUND', 'Change request target not found.', 404, request: $request);
                }
                $oldValue = $target->{$field};
                if ($oldValue === $data['proposed_value']) {
                    return ApiResponse::error('CHANGE_NO_DIFFERENCE', 'Proposed value matches the current value.', 422, request: $request);
                }
                $duplicate = DB::table('partner_change_requests')->where('partner_id', $partnerId)->where('network_id', $networkId)
                    ->where('field', $field)->where('status', 'PENDING_REVIEW')->exists();
                if ($duplicate) {
                    return ApiResponse::error('CHANGE_REQUEST_PENDING', 'A request is already pending for this field.', 409, request: $request);
                }
                $id = DB::table('partner_change_requests')->insertGetId([
                    'partner_id' => $partnerId, 'network_id' => $networkId, 'field' => $field,
                    'old_value' => $oldValue, 'proposed_value' => $data['proposed_value'], 'reason' => $data['reason'],
                    'requested_by' => $actor->id, 'request_id' => $data['request_id'], 'status' => 'PENDING_REVIEW',
                    'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
                $audit->record('PARTNER_CHANGE_REQUEST_SUBMITTED', $actor->id, partnerId: $partnerId, targetType: 'partner_change_request', targetId: (string) $id, request: $request);

                return ApiResponse::ok(['id' => $id, 'status' => 'PENDING_REVIEW'], 201, $request);
            });
        } catch (QueryException $exception) {
            if (DB::table('partner_change_requests')->where('request_id', $data['request_id'])->exists()) {
                return ApiResponse::error('CHANGE_REQUEST_DUPLICATE', 'Request identifier already used.', 409, request: $request);
            }
            throw $exception;
        }
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $this->admin($request);
        $records = DB::table('partner_change_requests')->orderByDesc('id')->paginate(30);

        return ApiResponse::ok(['requests' => $records->items(), 'page' => $records->currentPage(), 'last_page' => $records->lastPage()], request: $request)
            ->header('Cache-Control', 'no-store');
    }

    public function review(Request $request, int $changeId, AuditLogger $audit): JsonResponse
    {
        $actor = $this->admin($request);
        $data = $request->validate([
            'status' => ['required', 'in:APPROVED,REJECTED,NEEDS_CLARIFICATION'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        return DB::transaction(function () use ($actor, $data, $changeId, $request, $audit): JsonResponse {
            $record = DB::table('partner_change_requests')->where('id', $changeId)->lockForUpdate()->first();
            if ($record === null) {
                return ApiResponse::error('CHANGE_REQUEST_NOT_FOUND', 'Change request not found.', 404, request: $request);
            }
            if ($record->status !== 'PENDING_REVIEW') {
                return ApiResponse::error('CHANGE_STATE_CONFLICT', 'Request already reviewed.', 409, request: $request);
            }
            DB::table('partner_change_requests')->where('id', $changeId)->update([
                'status' => $data['status'], 'review_reason' => $data['reason'], 'reviewed_by' => $actor->id,
                'reviewed_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $audit->record('PARTNER_CHANGE_REQUEST_REVIEWED', $actor->id, partnerId: (int) $record->partner_id, targetType: 'partner_change_request',
                targetId: (string) $changeId, reasonCode: $data['status'], request: $request);

            // Approval is review-only; authorized admins must use the existing partner/network update route.
            return ApiResponse::ok(['id' => $changeId, 'status' => $data['status']], request: $request);
        });
    }

    private function partner(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->portalLayer() === 'PARTNER_READ_ONLY', 403);

        return $actor;
    }

    private function admin(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->canManagePartnersAndRouters(), 403);

        return $actor;
    }
}
