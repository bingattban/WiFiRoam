<?php

declare(strict_types=1);

namespace App\Modules\Routers\Http\Controllers;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Routers\Services\DeviceAvailabilityService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class RouterReviewController
{
    public function __construct(private readonly AuditLogger $audit, private readonly DeviceAvailabilityService $availability) {}

    private function authorize(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->canManagePartnersAndRouters(), 403);

        return $user;
    }

    private function router(int $routerId, bool $lock = false): object
    {
        $query = DB::table('routers')->where('id', $routerId)->select(
            'id', 'partner_id', 'network_id', 'nas_identifier', 'routeros_generation',
            'vpn_transport_type', 'coa_port', 'status'
        );
        if ($lock) {
            $query->lockForUpdate();
        }
        $router = $query->first();
        abort_if($router === null, 404);

        return $router;
    }

    /** @return array<string, mixed> */
    private function desired(object $router): array
    {
        return [
            'network_id' => (int) $router->network_id,
            'nas_identifier' => (string) $router->nas_identifier,
            'routeros_generation' => (string) $router->routeros_generation,
            'vpn_transport_type' => (string) $router->vpn_transport_type,
            'coa_port' => (int) $router->coa_port,
            'status' => (string) $router->status,
        ];
    }

    /** @return array<string,mixed> */
    private function evidence(int $routerId): array
    {
        $profiles = DB::table('router_hotspot_profiles')->where('router_id', $routerId)
            ->select('id', 'profile_name', 'compatibility_status', 'desired_release_id', 'observed_release_id',
                'external_drift_detected', 'last_verified_at_utc', 'original_baseline_snapshot_id', 'deployment_status')
            ->orderBy('id')->get();

        return [
            'contact' => $this->availability->diagnostics($routerId),
            'hotspot_profiles' => $profiles->all(),
            'configuration_observation' => 'FULL_ROUTER_CONFIGURATION_UNVERIFIED',
            'transport_action_performed' => false,
        ];
    }

    public function show(Request $request, int $routerId): JsonResponse
    {
        $this->authorize($request);
        $router = $this->router($routerId);
        $desired = $this->desired($router);
        $revisions = DB::table('router_configuration_revisions')->where('router_id', $routerId)->orderByDesc('version')->limit(50)->get();
        $jobs = DB::table('router_recovery_reviews')->where('router_id', $routerId)->orderByDesc('id')->limit(50)->get();
        $digest = hash('sha256', json_encode($desired, JSON_THROW_ON_ERROR));

        return ApiResponse::ok([
            'desired' => $desired,
            'desired_sha256' => $digest,
            'revision_state' => $revisions->isEmpty() ? 'NOT_CAPTURED' : ($revisions->first()->sha256 === $digest ? 'UNCHANGED_DESIRED' : 'CHANGED_DESIRED'),
            'revisions' => $revisions->all(),
            'reviews' => $jobs->all(),
            'evidence' => $this->evidence($routerId),
        ], 200, $request);
    }

    public function capture(Request $request, int $routerId): JsonResponse
    {
        $user = $this->authorize($request);
        $result = DB::transaction(function () use ($request, $user, $routerId): array {
            $router = $this->router($routerId, true);
            $json = json_encode($this->desired($router), JSON_THROW_ON_ERROR);
            $hash = hash('sha256', $json);
            $last = DB::table('router_configuration_revisions')->where('router_id', $routerId)->orderByDesc('version')->first();
            if ($last && $last->sha256 === $hash) {
                return ['id' => (int) $last->id, 'version' => (int) $last->version, 'created' => false];
            }
            $version = $last ? (int) $last->version + 1 : 1;
            $id = DB::table('router_configuration_revisions')->insertGetId([
                'router_id' => $routerId, 'version' => $version, 'desired_json' => $json,
                'sha256' => $hash, 'created_by' => $user->id, 'created_at' => now('UTC'),
            ]);
            $this->audit->record('router.desired_revision.captured', $user->id, $user->roleSlugs()[0] ?? null, (int) $router->partner_id, 'router', (string) $routerId, null, ['version' => $version, 'sha256' => $hash], $request);

            return ['id' => $id, 'version' => $version, 'created' => true];
        });

        return ApiResponse::ok($result, $result['created'] ? 201 : 200, $request);
    }

    public function requestReview(Request $request, int $routerId): JsonResponse
    {
        $user = $this->authorize($request);
        $input = $request->validate(['request_id' => 'required|uuid', 'goal' => 'required|in:RECONNECT,RESTORE_REVIEW']);
        try {
            $result = DB::transaction(function () use ($request, $user, $routerId, $input): array {
                $router = $this->router($routerId, true);
                $existing = DB::table('router_recovery_reviews')->where('request_id', $input['request_id'])->first();
                if ($existing) {
                    abort_unless((int) $existing->router_id === $routerId && $existing->goal === $input['goal'] && (int) $existing->created_by === $user->id, 409);

                    return ['id' => (int) $existing->id, 'created' => false];
                }
                $id = DB::table('router_recovery_reviews')->insertGetId([
                    'router_id' => $routerId, 'request_id' => $input['request_id'], 'goal' => $input['goal'],
                    'status' => 'AWAITING_EVIDENCE', 'created_by' => $user->id, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
                $this->audit->record('router.recovery_review.requested', $user->id, $user->roleSlugs()[0] ?? null, (int) $router->partner_id, 'router_recovery_review', (string) $id, $input['goal'], [], $request);

                return ['id' => $id, 'created' => true];
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = DB::table('router_recovery_reviews')->where('request_id', $input['request_id'])->first();
            if ($existing === null) {
                throw $exception;
            }
            abort_unless((int) $existing->router_id === $routerId && $existing->goal === $input['goal'] && (int) $existing->created_by === $user->id, 409);
            $result = ['id' => (int) $existing->id, 'created' => false];
        }

        return ApiResponse::ok($result, $result['created'] ? 201 : 200, $request);
    }

    public function review(Request $request, int $routerId, int $reviewId): JsonResponse
    {
        $user = $this->authorize($request);
        $data = $request->validate(['action' => 'required|in:REFRESH_EVIDENCE,CANCEL']);
        $result = DB::transaction(function () use ($request, $user, $routerId, $reviewId, $data): array {
            $router = $this->router($routerId, true);
            $job = DB::table('router_recovery_reviews')->where('router_id', $routerId)->where('id', $reviewId)->lockForUpdate()->first();
            abort_if($job === null, 404);
            abort_if($job->status === 'CANCELLED', 409);
            $evidence = $this->evidence($routerId);
            // Contact reports are not evidence of a successful restore or subscriber connectivity.
            $status = $data['action'] === 'CANCEL' ? 'CANCELLED' : 'REVIEW_REQUIRED';
            DB::table('router_recovery_reviews')->where('id', $reviewId)->update([
                'status' => $status, 'evidence_json' => json_encode($evidence, JSON_THROW_ON_ERROR),
                'reviewed_by' => $user->id, 'updated_at' => now('UTC'),
            ]);
            $this->audit->record('router.recovery_review.updated', $user->id, $user->roleSlugs()[0] ?? null, (int) $router->partner_id, 'router_recovery_review', (string) $reviewId, $status, [], $request);

            return ['id' => $reviewId, 'status' => $status, 'evidence' => $evidence];
        });

        return ApiResponse::ok($result, 200, $request);
    }
}
