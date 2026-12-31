<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Http\Controllers;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AdminOnboardingController
{
    public function legalIndex(Request $request): JsonResponse
    {
        $this->legalAdmin($request);
        $records = DB::table('public_legal_versions')->orderByDesc('id')
            ->paginate(30, ['id', 'version', 'terms_ar', 'terms_en', 'privacy_ar', 'privacy_en', 'created_at', 'published_at', 'approval_reference']);

        return ApiResponse::ok(['versions' => $records->items(), 'page' => $records->currentPage(), 'last_page' => $records->lastPage()], request: $request);
    }

    public function legalCreate(Request $request, AuditLogger $audit): JsonResponse
    {
        $actor = $this->legalAdmin($request);
        $data = $request->validate([
            'version' => ['required', 'string', 'max:64', 'unique:public_legal_versions,version'],
            'terms_ar' => ['required', 'string', 'max:15000'],
            'terms_en' => ['required', 'string', 'max:15000'],
            'privacy_ar' => ['required', 'string', 'max:15000'],
            'privacy_en' => ['required', 'string', 'max:15000'],
        ]);

        return DB::transaction(function () use ($data, $actor, $audit, $request): JsonResponse {
            $id = DB::table('public_legal_versions')->insertGetId($data + [
                'created_by' => $actor->id, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $audit->record('PUBLIC_LEGAL_DRAFT_CREATED', $actor->id, 'super_admin', targetType: 'public_legal_version', targetId: (string) $id, request: $request);

            return ApiResponse::ok(['id' => $id], 201, $request);
        });
    }

    public function legalPublish(Request $request, int $versionId, AuditLogger $audit): JsonResponse
    {
        $actor = $this->legalAdmin($request);
        $data = $request->validate([
            'confirm_publication' => ['required', 'accepted'],
            'approval_reference' => ['required', 'string', 'max:160'],
        ]);

        return DB::transaction(function () use ($actor, $versionId, $audit, $request, $data): JsonResponse {
            $record = DB::table('public_legal_versions')->where('id', $versionId)->lockForUpdate()->first();
            if ($record === null) {
                return ApiResponse::error('LEGAL_VERSION_NOT_FOUND', 'Legal version not found.', 404, request: $request);
            }
            if ($record->published_at !== null) {
                return ApiResponse::error('LEGAL_VERSION_ALREADY_PUBLISHED', 'Published content is immutable.', 409, request: $request);
            }
            DB::table('public_legal_versions')->where('id', $versionId)->update([
                'published_by' => $actor->id,
                'approval_reference' => $data['approval_reference'],
                'published_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $audit->record('PUBLIC_LEGAL_PUBLISHED', $actor->id, 'super_admin', targetType: 'public_legal_version', targetId: (string) $versionId, metadata: ['approval_reference_recorded' => true, 'approval_reference_sha256' => hash('sha256', $data['approval_reference'])], request: $request);

            return ApiResponse::ok(['id' => $versionId], request: $request);
        });
    }

    public function applications(Request $request): JsonResponse
    {
        $actor = $this->manage($request);
        $data = $request->validate(['status' => ['nullable', 'in:PENDING_RECEIPT,PENDING_REVIEW,NEEDS_CLARIFICATION,APPROVED,REJECTED']]);
        $query = DB::table('partner_applications as application')
            ->leftJoin('partner_application_owner_provisionings as provisioning', 'provisioning.application_id', '=', 'application.id');
        if (! empty($data['status'])) {
            $query->where('application.status', $data['status']);
        }
        $records = $query->orderByDesc('application.id')->paginate(30, [
            'application.id', 'application.reference', 'application.legal_name', 'application.network_name',
            'application.coverage', 'application.contact_name', 'application.contact_email', 'application.contact_phone',
            'application.terms_version_id', 'application.consented_at', 'application.receipt_confirmed_at',
            'application.status', 'application.review_reason', 'application.reviewed_at', 'application.created_at',
            'provisioning.owner_user_id', 'provisioning.partner_id as owner_partner_id', 'provisioning.provisioned_at as owner_provisioned_at',
        ]);
        $canProvisionOwner = $actor->hasRole('super_admin')
            && (config('wifi_roam.enforce_privileged_mfa', false) || config('wifi_roam.require_username_transition', false));

        return ApiResponse::ok([
            'applications' => $records->items(), 'page' => $records->currentPage(), 'last_page' => $records->lastPage(),
            'can_provision_owner' => $canProvisionOwner,
        ], request: $request)->header('Cache-Control', 'no-store');
    }

    public function applicationReview(Request $request, int $applicationId, AuditLogger $audit): JsonResponse
    {
        $actor = $this->manage($request);
        $data = $request->validate([
            'status' => ['required', 'in:NEEDS_CLARIFICATION,APPROVED,REJECTED'],
            'reason' => ['required', 'string', 'max:1000'],
            'external_review_confirmed' => ['accepted_if:status,APPROVED'],
        ]);

        return DB::transaction(function () use ($actor, $data, $applicationId, $request, $audit): JsonResponse {
            $record = DB::table('partner_applications')->where('id', $applicationId)->lockForUpdate()->first();
            if ($record === null) {
                return ApiResponse::error('APPLICATION_NOT_FOUND', 'Application not found.', 404, request: $request);
            }
            if ($record->receipt_confirmed_at === null || ! in_array($record->status, ['PENDING_REVIEW', 'NEEDS_CLARIFICATION'], true)) {
                return ApiResponse::error('APPLICATION_STATE_CONFLICT', 'Application is not eligible for review.', 409, request: $request);
            }
            DB::table('partner_applications')->where('id', $applicationId)->update([
                'status' => $data['status'], 'review_reason' => $data['reason'], 'reviewed_by' => $actor->id,
                'reviewed_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $audit->record('ONBOARDING_APPLICATION_REVIEWED', $actor->id, targetType: 'partner_application', targetId: (string) $applicationId,
                reasonCode: $data['status'], metadata: ['external_review_confirmed' => $data['status'] === 'APPROVED'], request: $request);

            // Decision only. No tenant, account, network or credentials are provisioned here.
            return ApiResponse::ok(['id' => $applicationId, 'status' => $data['status']], request: $request);
        });
    }

    public function locations(Request $request): JsonResponse
    {
        $this->manage($request);
        $locations = DB::table('public_sales_locations')->orderByDesc('id')->paginate(30);
        $networks = DB::table('networks')->orderBy('name')->paginate(50, ['id', 'name', 'code', 'status'], 'network_page');

        return ApiResponse::ok([
            'locations' => $locations->items(), 'page' => $locations->currentPage(), 'last_page' => $locations->lastPage(),
            'networks' => $networks->items(), 'network_page' => $networks->currentPage(), 'network_last_page' => $networks->lastPage(),
        ], request: $request);
    }

    public function locationCreate(Request $request, AuditLogger $audit): JsonResponse
    {
        $actor = $this->manage($request);
        $data = $request->validate([
            'network_id' => ['required', 'integer', 'exists:networks,id'],
            'label_ar' => ['required', 'string', 'max:160'], 'label_en' => ['required', 'string', 'max:160'],
            'address_ar' => ['required', 'string', 'max:255'], 'address_en' => ['required', 'string', 'max:255'],
        ]);

        return DB::transaction(function () use ($data, $actor, $audit, $request): JsonResponse {
            $id = DB::table('public_sales_locations')->insertGetId($data + ['active' => false, 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
            $audit->record('PUBLIC_SALES_LOCATION_CREATED', $actor->id, targetType: 'public_sales_location', targetId: (string) $id, request: $request);

            return ApiResponse::ok(['id' => $id], 201, $request);
        });
    }

    public function locationUpdate(Request $request, int $locationId, AuditLogger $audit): JsonResponse
    {
        $actor = $this->manage($request);
        $data = $request->validate([
            'label_ar' => ['sometimes', 'required', 'string', 'max:160'], 'label_en' => ['sometimes', 'required', 'string', 'max:160'],
            'address_ar' => ['sometimes', 'required', 'string', 'max:255'], 'address_en' => ['sometimes', 'required', 'string', 'max:255'],
            'active' => ['sometimes', 'required', 'boolean'],
        ]);
        if ($data === []) {
            return ApiResponse::error('LOCATION_UPDATE_EMPTY', 'No eligible fields supplied.', 422, request: $request);
        }

        return DB::transaction(function () use ($actor, $data, $locationId, $audit, $request): JsonResponse {
            $record = DB::table('public_sales_locations')->where('id', $locationId)->lockForUpdate()->first();
            if ($record === null) {
                return ApiResponse::error('LOCATION_NOT_FOUND', 'Location not found.', 404, request: $request);
            }
            DB::table('public_sales_locations')->where('id', $locationId)->update($data + ['updated_at' => now('UTC')]);
            $audit->record('PUBLIC_SALES_LOCATION_UPDATED', $actor->id, targetType: 'public_sales_location', targetId: (string) $locationId,
                metadata: ['changed_fields' => array_keys($data)], request: $request);

            return ApiResponse::ok(['id' => $locationId], request: $request);
        });
    }

    private function manage(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->canManagePartnersAndRouters(), 403);

        return $actor;
    }

    private function legalAdmin(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->hasRole('super_admin'), 403);

        return $actor;
    }
}
