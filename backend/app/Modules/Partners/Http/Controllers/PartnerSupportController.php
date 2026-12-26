<?php

declare(strict_types=1);

namespace App\Modules\Partners\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Support\SecretRedactor;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PartnerSupportController extends Controller
{
    private const FIELDS = ['id', 'partner_id', 'network_id', 'subject', 'description', 'status', 'response',
        'revision', 'created_at', 'reviewed_at_utc'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($user->portalLayer() !== 'PARTNER_READ_ONLY') {
            return ApiResponse::error('FORBIDDEN', 'Partner portal required.', 403, [], $request);
        }

        // A support conversation may contain private account details, so only its
        // requester may retrieve it, and only while that tenant membership is active.
        $query = DB::table('partner_support_tickets')->whereIn('partner_id', $user->authorizedPartnerIds())
            ->where('user_id', $user->id);

        return $this->list($request, $query);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->canReview($user)) {
            return ApiResponse::error('FORBIDDEN', 'Support administrator role required.', 403, [], $request);
        }

        return $this->list($request, DB::table('partner_support_tickets'));
    }

    private function list(Request $request, Builder $query): JsonResponse
    {
        $input = $request->validate([
            'partner_id' => ['sometimes', 'integer', 'min:1'],
            'network_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'in:OPEN,IN_PROGRESS,RESOLVED'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        foreach (['partner_id', 'network_id', 'status'] as $field) {
            if (isset($input[$field])) {
                $query->where($field, $input[$field]);
            }
        }
        $page = $query->orderByDesc('id')->paginate((int) ($input['per_page'] ?? 25), self::FIELDS, 'page', (int) ($input['page'] ?? 1));

        return ApiResponse::ok(['tickets' => $page->items(), 'total' => $page->total()], 200, $request);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($user->portalLayer() !== 'PARTNER_READ_ONLY') {
            return ApiResponse::error('FORBIDDEN', 'Partner portal required.', 403, [], $request);
        }
        $input = $request->validate([
            'partner_id' => ['required', 'integer', 'min:1'],
            'network_id' => ['nullable', 'integer', 'min:1'],
            'request_key' => ['required', 'uuid'],
            'subject' => ['required', 'string', 'max:160'],
            'description' => ['required', 'string', 'max:4000'],
        ]);
        $partnerId = (int) $input['partner_id'];
        $networkId = isset($input['network_id']) ? (int) $input['network_id'] : null;
        $key = strtolower((string) $input['request_key']);
        $subject = mb_substr((string) SecretRedactor::redactText(trim((string) $input['subject'])), 0, 160);
        $description = (string) SecretRedactor::redactText(trim((string) $input['description']));

        return DB::transaction(function () use ($request, $user, $partnerId, $networkId, $key, $subject, $description): JsonResponse {
            // Serialize duplicate requests by requester, then check current membership inside the transaction.
            DB::table('users')->where('id', $user->id)->lockForUpdate()->first();
            $membership = DB::table('tenant_memberships')->join('roles', 'roles.id', '=', 'tenant_memberships.role_id')
                ->where('tenant_memberships.user_id', $user->id)
                ->where('tenant_memberships.partner_id', $partnerId)
                ->where('tenant_memberships.status', 'ACTIVE')
                ->whereIn('roles.slug', User::PARTNER_ROLES)
                ->lockForUpdate()->first(['tenant_memberships.id']);
            if ($membership === null || ! DB::table('partners')->where('id', $partnerId)->exists()
                || ($networkId !== null && ! DB::table('networks')->where('id', $networkId)->where('partner_id', $partnerId)->lockForUpdate()->first(['id']))) {
                return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'Partner or network is outside the authorized scope.', 403, [], $request);
            }
            $prior = DB::table('partner_support_tickets')->where('user_id', $user->id)->where('request_key', $key)->first(self::FIELDS);
            if ($prior !== null) {
                if ((int) $prior->partner_id !== $partnerId
                    || ($prior->network_id === null ? null : (int) $prior->network_id) !== $networkId
                    || $prior->subject !== $subject || $prior->description !== $description) {
                    return ApiResponse::error('IDEMPOTENCY_CONFLICT', 'Request key is already used for different content.', 409, [], $request);
                }

                return ApiResponse::ok(['ticket' => $prior], 200, $request);
            }

            $id = DB::table('partner_support_tickets')->insertGetId([
                'partner_id' => $partnerId, 'network_id' => $networkId, 'user_id' => $user->id,
                'request_key' => $key, 'subject' => $subject, 'description' => $description,
                'status' => 'OPEN', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->audit->record('partner_support.created', (int) $user->id, partnerId: $partnerId, targetType: 'partner_support_ticket', targetId: (string) $id);
            $ticket = DB::table('partner_support_tickets')->where('id', $id)->first(self::FIELDS);

            return ApiResponse::ok(['ticket' => $ticket], 201, $request);
        }, 3);
    }

    public function review(Request $request, int $ticketId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->canReview($user)) {
            return ApiResponse::error('FORBIDDEN', 'Support administrator role required.', 403, [], $request);
        }
        $input = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'status' => ['required', 'in:IN_PROGRESS,RESOLVED'],
            'response' => ['required', 'string', 'max:4000'],
        ]);
        $status = (string) $input['status'];
        $response = (string) SecretRedactor::redactText(trim((string) $input['response']));

        return DB::transaction(function () use ($request, $user, $ticketId, $input, $status, $response): JsonResponse {
            $ticket = DB::table('partner_support_tickets')->where('id', $ticketId)->lockForUpdate()->first(self::FIELDS);
            if ($ticket === null) {
                return ApiResponse::error('NOT_FOUND', 'Support ticket not found.', 404, [], $request);
            }
            if ((int) $ticket->revision === (int) $input['revision'] + 1
                && $ticket->status === $status && $ticket->response === $response) {
                return ApiResponse::ok(['ticket' => $ticket], 200, $request);
            }
            if ((int) $ticket->revision !== (int) $input['revision'] || $ticket->status === 'RESOLVED') {
                return ApiResponse::error('REVISION_CONFLICT', 'Ticket has changed or is resolved; refresh before review.', 409, [], $request);
            }
            DB::table('partner_support_tickets')->where('id', $ticketId)->update([
                'status' => $status, 'response' => $response, 'revision' => (int) $ticket->revision + 1,
                'reviewed_by_user_id' => $user->id, 'reviewed_at_utc' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->audit->record('partner_support.reviewed', (int) $user->id, partnerId: (int) $ticket->partner_id,
                targetType: 'partner_support_ticket', targetId: (string) $ticketId, reasonCode: $status,
                metadata: ['prior_status' => $ticket->status, 'revision' => (int) $ticket->revision + 1]);

            return ApiResponse::ok(['ticket' => DB::table('partner_support_tickets')->where('id', $ticketId)->first(self::FIELDS)], 200, $request);
        }, 3);
    }

    private function canReview(User $user): bool
    {
        return $user->hasAnyRole(['super_admin', 'support_agent', 'network_ops']);
    }
}
