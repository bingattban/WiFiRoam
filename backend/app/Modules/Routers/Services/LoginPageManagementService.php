<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Support\SecretRedactor;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Unified HotSpot Login Page Management Service (OD-20261220-HOTSPOT; LP-01 through LP-07).
 *
 * Single authoritative service extending the existing Network Connector boundary, shared by both:
 * - Admin > Networks / Routers > Login Page Management (Design / Publish / Versions & Recovery)
 * - Router Detail > Login Page (Add / Update / Move / Hide / Show / Remove / Restore Previous / Restore Original / Preview / Verify)
 */
final class LoginPageManagementService
{
    public const SUPPORTED_OPERATIONS = [
        'ADD',
        'UPDATE',
        'MOVE',
        'HIDE',
        'SHOW',
        'REMOVE',
        'RESTORE_PREVIOUS',
        'RESTORE_ORIGINAL',
        'VERIFY',
    ];

    public const DEFAULT_SAMPLE_ORIGINAL_HTML = <<<'HTML'
<!doctype html>
<html lang="ar" dir="rtl">
  <head><meta charset="utf-8" /><title>Local Network Hotspot</title></head>
  <body>
    <div class="local-brand"><h1>الشبكة المحلية الأصلية</h1></div>
    <form name="local-login" action="$(link-login-only)" method="post">
      <input name="username" type="text" value="$(username)" />
      <input name="password" type="password" />
      <button type="submit">دخول بالكرت المحلي</button>
    </form>
  </body>
</html>
HTML;

    public function __construct(
        private readonly SafeHotspotPatchEngine $patchEngine,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * List all designs and approved immutable releases.
     *
     * @return array{designs: list<object>, releases: list<object>}
     */
    public function listDesignsAndReleases(): array
    {
        return [
            'designs' => DB::table('login_page_designs')->orderByDesc('id')->get()->all(),
            'releases' => DB::table('login_page_releases')->orderByDesc('id')->get()->all(),
        ];
    }

    /**
     * Create or update a safe design draft (LP-06). Draft saving NEVER writes to any router.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function saveDesignDraft(User $actor, array $payload, ?Request $request = null): array
    {
        $validated = $this->patchEngine->validateDesignPayload(
            tokens: is_array($payload['design_tokens'] ?? null) ? $payload['design_tokens'] : (is_array($payload['tokens'] ?? null) ? $payload['tokens'] : []),
            strings: is_array($payload['strings'] ?? null) ? $payload['strings'] : [],
        );

        $slug = strtolower(trim((string) ($payload['slug'] ?? 'default-wifi-roam')));
        if (! preg_match('/^[a-z0-9\-_]{3,64}$/', $slug)) {
            throw new DomainException('Design slug must match ^[a-z0-9-_]{3,64}$.');
        }

        $layoutVariant = strtoupper(trim((string) ($payload['layout_variant'] ?? 'CARD_CENTERED')));
        if (! in_array($layoutVariant, ['CARD_CENTERED', 'COMPACT_MOBILE', 'BILINGUAL_SPLIT'], true)) {
            throw new DomainException("Unsupported layout_variant: {$layoutVariant}.");
        }

        $now = now('UTC');
        $existing = DB::table('login_page_designs')->where('slug', $slug)->first();

        if ($existing) {
            DB::table('login_page_designs')->where('id', (int) $existing->id)->update([
                'name_ar' => trim((string) ($payload['name_ar'] ?? $existing->name_ar)),
                'name_en' => trim((string) ($payload['name_en'] ?? $existing->name_en)),
                'button_label_ar' => (string) $validated['strings']['button_ar'],
                'button_label_en' => (string) $validated['strings']['button_en'],
                'layout_variant' => $layoutVariant,
                'design_tokens_json' => json_encode($validated['tokens'], JSON_THROW_ON_ERROR),
                'strings_json' => json_encode($validated['strings'], JSON_THROW_ON_ERROR),
                'updated_by_user_id' => $actor->id,
                'updated_at' => $now,
            ]);
            $designId = (int) $existing->id;
        } else {
            $designId = DB::table('login_page_designs')->insertGetId([
                'slug' => $slug,
                'name_ar' => trim((string) ($payload['name_ar'] ?? 'تصميم تجوال واي فاي القياسي')),
                'name_en' => trim((string) ($payload['name_en'] ?? 'Standard Wi-Fi Roam Design')),
                'button_label_ar' => (string) $validated['strings']['button_ar'],
                'button_label_en' => (string) $validated['strings']['button_en'],
                'layout_variant' => $layoutVariant,
                'design_tokens_json' => json_encode($validated['tokens'], JSON_THROW_ON_ERROR),
                'strings_json' => json_encode($validated['strings'], JSON_THROW_ON_ERROR),
                'status' => 'DRAFT',
                'created_by_user_id' => $actor->id,
                'updated_by_user_id' => $actor->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->audit->record(
            action: 'hotspot_page.design_draft_saved',
            actorUserId: $actor->id,
            actorRole: 'admin',
            targetType: 'login_page_design',
            targetId: (string) $designId,
            reasonCode: 'LP_06_DRAFT_ONLY',
            metadata: ['slug' => $slug, 'router_mutated' => false],
            request: $request,
        );

        return [
            'design_id' => $designId,
            'design' => DB::table('login_page_designs')->where('id', $designId)->first(),
            'preview_unified_html' => $this->patchEngine->renderStandaloneUnifiedPage($validated['tokens'], $validated['strings'], 'draft-preview'),
            'preview_button_html' => $this->patchEngine->renderManagedButtonSnippet($validated['tokens'], $validated['strings'], 'draft-preview', true),
        ];
    }

    /**
     * Approve a design draft into an immutable versioned release with SHA-256 hash (LP-06).
     *
     * @return array<string, mixed>
     */
    public function approveRelease(User $actor, int $designId, ?Request $request = null): array
    {
        return DB::transaction(function () use ($actor, $designId, $request): array {
            $design = DB::table('login_page_designs')->where('id', $designId)->lockForUpdate()->first();
            if (! $design) {
                throw new DomainException("Login page design #{$designId} not found.");
            }

            /** @var array<string, int|string> $tokens */
            $tokens = json_decode((string) $design->design_tokens_json, true) ?: SafeHotspotPatchEngine::DEFAULT_TOKENS;
            /** @var array<string, string> $strings */
            $strings = json_decode((string) $design->strings_json, true) ?: SafeHotspotPatchEngine::DEFAULT_STRINGS;

            $latestVersion = (int) DB::table('login_page_releases')->where('design_id', $designId)->max('version_number');
            $nextVersion = $latestVersion + 1;
            $releaseTag = sprintf('%s-v%d', $design->slug, $nextVersion);

            $unifiedHtml = $this->patchEngine->renderStandaloneUnifiedPage($tokens, $strings, $releaseTag);
            $buttonHtml = $this->patchEngine->renderManagedButtonSnippet($tokens, $strings, $releaseTag, true);
            $contentSha = hash('sha256', $unifiedHtml."\n".$buttonHtml);
            $now = now('UTC');

            $releaseId = DB::table('login_page_releases')->insertGetId([
                'design_id' => $designId,
                'version_number' => $nextVersion,
                'release_tag' => $releaseTag,
                'rendered_unified_page_html' => $unifiedHtml,
                'rendered_button_snippet_html' => $buttonHtml,
                'design_tokens_json' => json_encode($tokens, JSON_THROW_ON_ERROR),
                'content_sha256' => $contentSha,
                'status' => 'APPROVED',
                'approved_by_user_id' => $actor->id,
                'approved_at_utc' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'hotspot_page.release_approved',
                actorUserId: $actor->id,
                actorRole: 'admin',
                targetType: 'login_page_release',
                targetId: (string) $releaseId,
                reasonCode: 'LP_06_IMMUTABLE_RELEASE',
                metadata: [
                    'design_id' => $designId,
                    'release_tag' => $releaseTag,
                    'content_sha256' => $contentSha,
                ],
                request: $request,
            );

            return [
                'release_id' => $releaseId,
                'release' => DB::table('login_page_releases')->where('id', $releaseId)->first(),
            ];
        });
    }

    /**
     * Register or qualify a router HotSpot profile and capture its immutable encrypted ORIGINAL_BASELINE snapshot (LP-03).
     * Independent of Phase 24 full DB backup and protected from 20-snapshot DB pruning.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function registerOrQualifyProfile(User $actor, array $payload, ?Request $request = null): array
    {
        $routerId = (int) ($payload['router_id'] ?? 0);
        $router = DB::table('routers')->where('id', $routerId)->first();
        if (! $router) {
            throw new DomainException("Router #{$routerId} not found.");
        }

        $profileName = trim((string) ($payload['profile_name'] ?? 'default'));
        if ($profileName === '') {
            throw new DomainException('HotSpot profile_name is required.');
        }

        $routerOsVersion = trim((string) ($payload['routeros_version'] ?? ($router->routeros_generation === 'V6' ? '6.49.17' : '7.16.2')));
        $storagePath = trim((string) ($payload['persistent_storage_path'] ?? 'flash/hotspot'));
        $localAuthMode = strtoupper(trim((string) ($payload['local_auth_mode'] ?? 'HOTSPOT_USERS')));
        if (! in_array($localAuthMode, ['HOTSPOT_USERS', 'USER_MANAGER', 'LOCAL_RADIUS'], true)) {
            throw new DomainException("Unsupported local_auth_mode: {$localAuthMode}.");
        }

        $consentRecorded = (bool) ($payload['consent_recorded'] ?? false);
        $compatibilityStatus = strtoupper(trim((string) ($payload['compatibility_status'] ?? 'QUALIFIED')));
        if (! in_array($compatibilityStatus, ['QUALIFIED', 'UNQUALIFIED', 'UNSUPPORTED'], true)) {
            throw new DomainException("Invalid compatibility_status: {$compatibilityStatus}.");
        }

        $originalHtml = (string) ($payload['original_login_html'] ?? self::DEFAULT_SAMPLE_ORIGINAL_HTML);

        return DB::transaction(function () use (
            $actor,
            $router,
            $profileName,
            $routerOsVersion,
            $storagePath,
            $localAuthMode,
            $consentRecorded,
            $compatibilityStatus,
            $originalHtml,
            $payload,
            $request,
        ): array {
            $now = now('UTC');
            $existing = DB::table('router_hotspot_profiles')
                ->where('router_id', (int) $router->id)
                ->where('profile_name', $profileName)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                $profileId = (int) $existing->id;
                DB::table('router_hotspot_profiles')->where('id', $profileId)->update([
                    'routeros_version' => $routerOsVersion,
                    'persistent_storage_path' => $storagePath,
                    'local_auth_mode' => $localAuthMode,
                    'consent_recorded' => $consentRecorded,
                    'consent_actor_ref' => $consentRecorded ? (string) ($payload['consent_actor_ref'] ?? $actor->email) : $existing->consent_actor_ref,
                    'consent_recorded_at_utc' => $consentRecorded && $existing->consent_recorded_at_utc === null ? $now : $existing->consent_recorded_at_utc,
                    'compatibility_status' => $compatibilityStatus,
                    'updated_at' => $now,
                ]);
            } else {
                $profileId = DB::table('router_hotspot_profiles')->insertGetId([
                    'partner_id' => (int) $router->partner_id,
                    'network_id' => (int) $router->network_id,
                    'router_id' => (int) $router->id,
                    'profile_name' => $profileName,
                    'routeros_version' => $routerOsVersion,
                    'persistent_storage_path' => $storagePath,
                    'local_auth_mode' => $localAuthMode,
                    'consent_recorded' => $consentRecorded,
                    'consent_actor_ref' => $consentRecorded ? (string) ($payload['consent_actor_ref'] ?? $actor->email) : null,
                    'consent_recorded_at_utc' => $consentRecorded ? $now : null,
                    'compatibility_status' => $compatibilityStatus,
                    'placement_anchor' => 'BEFORE_BODY_CLOSE',
                    'button_visible' => true,
                    'deployment_status' => $compatibilityStatus === 'UNSUPPORTED' ? 'UNSUPPORTED' : 'UNMANAGED',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            // Capture immutable ORIGINAL_BASELINE snapshot once (never silently overwritten!)
            $profile = DB::table('router_hotspot_profiles')->where('id', $profileId)->first();
            $baselineSnapshotId = $profile !== null ? $profile->original_baseline_snapshot_id : null;
            if ($baselineSnapshotId === null) {
                $baselineSnapshotId = $this->captureEncryptedSnapshot(
                    profileId: $profileId,
                    kind: 'ORIGINAL_BASELINE',
                    loginHtml: $originalHtml,
                    storagePath: $storagePath,
                    actorUserId: $actor->id,
                );
                DB::table('router_hotspot_profiles')->where('id', $profileId)->update([
                    'original_baseline_snapshot_id' => $baselineSnapshotId,
                    'updated_at' => $now,
                ]);
            }

            $this->audit->record(
                action: 'hotspot_page.profile_qualified',
                actorUserId: $actor->id,
                actorRole: 'admin',
                partnerId: (int) $router->partner_id,
                targetType: 'router_hotspot_profile',
                targetId: (string) $profileId,
                reasonCode: 'LP_03_BASELINE_CAPTURED',
                metadata: [
                    'router_id' => (int) $router->id,
                    'profile_name' => $profileName,
                    'compatibility_status' => $compatibilityStatus,
                    'consent_recorded' => $consentRecorded,
                    'original_baseline_snapshot_id' => $baselineSnapshotId,
                ],
                request: $request,
            );

            return [
                'profile' => DB::table('router_hotspot_profiles')->where('id', $profileId)->first(),
                'original_baseline_snapshot_id' => $baselineSnapshotId,
            ];
        });
    }

    /**
     * List router HotSpot profiles with strict tenant isolation (LP-01, LP-04).
     *
     * @param  list<int>|null  $partnerIds
     * @return list<object>
     */
    public function listProfiles(?int $partnerId = null, ?int $routerId = null, ?array $partnerIds = null): array
    {
        $query = DB::table('router_hotspot_profiles as p')
            ->join('routers as r', 'p.router_id', '=', 'r.id')
            ->join('networks as n', 'p.network_id', '=', 'n.id')
            ->leftJoin('login_page_releases as dr', 'p.desired_release_id', '=', 'dr.id')
            ->leftJoin('login_page_releases as orl', 'p.observed_release_id', '=', 'orl.id')
            ->select(
                'p.*',
                'r.nas_identifier as router_name',
                'r.routeros_generation',
                'n.name as network_name',
                'dr.release_tag as desired_release_tag',
                'orl.release_tag as observed_release_tag',
            )
            ->orderBy('p.id');

        if ($partnerIds !== null && $partnerIds !== []) {
            $query->whereIn('p.partner_id', $partnerIds);
        } elseif ($partnerId !== null) {
            $query->where('p.partner_id', $partnerId);
        }
        if ($routerId !== null) {
            $query->where('p.router_id', $routerId);
        }

        return $query->get()->all();
    }

    /**
     * Preview the managed button inside a copy of the target's original local HotSpot page + exact diff (LP-01, LP-06).
     * Strictly read-only — never writes to a router.
     *
     * @return array<string, mixed>
     */
    public function previewForProfile(
        int $profileId,
        ?int $releaseId = null,
        ?string $placementAnchor = null,
        bool $visible = true,
    ): array {
        $profile = DB::table('router_hotspot_profiles')->where('id', $profileId)->first();
        if (! $profile) {
            throw new DomainException("HotSpot profile #{$profileId} not found.");
        }

        $originalHtml = $this->readSnapshotHtml((int) $profile->original_baseline_snapshot_id) ?? self::DEFAULT_SAMPLE_ORIGINAL_HTML;
        $release = $releaseId !== null
            ? DB::table('login_page_releases')->where('id', $releaseId)->first()
            : DB::table('login_page_releases')->orderByDesc('id')->first();

        if (! $release) {
            throw new DomainException('No approved login page release found. Approve a design release first.');
        }

        /** @var array<string, int|string> $tokens */
        $tokens = json_decode((string) $release->design_tokens_json, true) ?: SafeHotspotPatchEngine::DEFAULT_TOKENS;
        $design = DB::table('login_page_designs')->where('id', (int) $release->design_id)->first();
        /** @var array<string, string> $strings */
        $strings = $design ? (json_decode((string) $design->strings_json, true) ?: SafeHotspotPatchEngine::DEFAULT_STRINGS) : SafeHotspotPatchEngine::DEFAULT_STRINGS;

        $anchor = $placementAnchor ?? (string) $profile->placement_anchor;
        $snippet = $this->patchEngine->renderManagedButtonSnippet($tokens, $strings, (string) $release->release_tag, $visible);
        $patchedHtml = $this->patchEngine->applyManagedButtonPatch($originalHtml, $snippet, $anchor);
        $diff = $this->patchEngine->computeUnifiedDiff($originalHtml, $patchedHtml);

        return [
            'profile_id' => $profileId,
            'release_id' => (int) $release->id,
            'release_tag' => (string) $release->release_tag,
            'placement_anchor' => $anchor,
            'visible' => $visible,
            'original_html' => $originalHtml,
            'patched_original_html' => $patchedHtml,
            'unified_page_html' => (string) $release->rendered_unified_page_html,
            'diff_preview' => $diff,
            'router_mutated' => false,
        ];
    }

    /**
     * Execute a single scoped HotSpot Login Page operation with preflight, encrypted pre-operation backup,
     * drift detection, independent observed verification, and audit trail (LP-03, LP-04, LP-05).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function executeOperation(
        User $actor,
        int $profileId,
        string $operationType,
        array $payload = [],
        ?Request $request = null,
    ): array {
        $op = strtoupper(trim($operationType));
        if (! in_array($op, self::SUPPORTED_OPERATIONS, true)) {
            throw new DomainException("Unsupported login page operation: {$operationType}.");
        }

        $idempotencyKey = trim((string) ($payload['idempotency_key'] ?? 'lp:'.$profileId.':'.$op.':'.Str::uuid()));

        return DB::transaction(function () use ($actor, $profileId, $op, $payload, $idempotencyKey, $request): array {
            $existingJob = DB::table('login_page_deployment_jobs')->where('idempotency_key', $idempotencyKey)->first();
            if ($existingJob) {
                return [
                    'idempotent_replay' => true,
                    'job' => $existingJob,
                    'profile' => DB::table('router_hotspot_profiles')->where('id', $profileId)->first(),
                ];
            }

            $profile = DB::table('router_hotspot_profiles')->where('id', $profileId)->lockForUpdate()->first();
            if (! $profile) {
                throw new DomainException("HotSpot profile #{$profileId} not found.");
            }

            // Preflight safety gates (LP-03)
            if (! (bool) $profile->consent_recorded) {
                throw new DomainException('TARGET_CONSENT_REQUIRED: Target router/profile lacks recorded network-owner consent.');
            }
            if ((string) $profile->compatibility_status !== 'QUALIFIED') {
                throw new DomainException("TARGET_UNQUALIFIED: Profile compatibility_status is {$profile->compatibility_status}; publishing blocked.");
            }
            if ($profile->original_baseline_snapshot_id === null) {
                throw new DomainException('MISSING_ORIGINAL_BASELINE_BACKUP: Cannot mutate router page without verified encrypted original baseline snapshot.');
            }

            $originalHtml = $this->readSnapshotHtml((int) $profile->original_baseline_snapshot_id);
            if ($originalHtml === null) {
                throw new DomainException('CORRUPT_OR_MISSING_ORIGINAL_BACKUP: Original baseline snapshot failed integrity check.');
            }

            // External drift detection (LP-03, LP-05)
            $observedLiveHtml = isset($payload['observed_live_html']) ? (string) $payload['observed_live_html'] : null;
            $allowDriftOverride = (bool) ($payload['approve_drift_override'] ?? false);
            if ($observedLiveHtml !== null && $this->patchEngine->detectExternalDrift($observedLiveHtml, $profile->observed_content_hash)) {
                DB::table('router_hotspot_profiles')->where('id', $profileId)->update([
                    'external_drift_detected' => true,
                    'deployment_status' => 'EXTERNAL_DRIFT',
                    'updated_at' => now('UTC'),
                ]);

                if (! $allowDriftOverride && $op !== 'VERIFY') {
                    throw new DomainException('EXTERNAL_DRIFT_DETECTED: Router HotSpot file hash differs from last verified observation. Review diff and provide explicit drift approval before modifying.');
                }
            }

            $now = now('UTC');
            $previousReleaseId = $profile->observed_release_id !== null ? (int) $profile->observed_release_id : null;
            $targetReleaseId = isset($payload['release_id'])
                ? (int) $payload['release_id']
                : ($profile->desired_release_id !== null ? (int) $profile->desired_release_id : null);

            if (in_array($op, ['ADD', 'UPDATE'], true) && $targetReleaseId === null) {
                $latest = DB::table('login_page_releases')->orderByDesc('id')->first();
                if (! $latest) {
                    throw new DomainException('NO_APPROVED_RELEASE: Approve a login page release before publishing.');
                }
                $targetReleaseId = (int) $latest->id;
            }

            if ($op === 'RESTORE_PREVIOUS') {
                $priorJob = DB::table('login_page_deployment_jobs')
                    ->where('router_hotspot_profile_id', $profileId)
                    ->whereNotNull('previous_release_id')
                    ->where('status', 'INSTALLED_AND_VERIFIED')
                    ->orderByDesc('id')
                    ->first();
                if (! $priorJob || $priorJob->previous_release_id === null) {
                    throw new DomainException('NO_PREVIOUS_RELEASE_AVAILABLE: No verified prior managed release found to restore.');
                }
                $targetReleaseId = (int) $priorJob->previous_release_id;
            }

            $release = $targetReleaseId !== null
                ? DB::table('login_page_releases')->where('id', $targetReleaseId)->first()
                : null;

            $anchor = isset($payload['placement_anchor'])
                ? strtoupper(trim((string) $payload['placement_anchor']))
                : (string) $profile->placement_anchor;

            $buttonVisible = match ($op) {
                'HIDE' => false,
                'SHOW' => true,
                'REMOVE', 'RESTORE_ORIGINAL' => false,
                default => (bool) $profile->button_visible,
            };

            // Capture distinct PRE_OPERATION encrypted snapshot before any mutating operation (LP-03)
            $currentBaseHtml = $observedLiveHtml ?? $originalHtml;
            $preOpSnapshotId = $profile->pre_operation_snapshot_id;
            if ($op !== 'VERIFY') {
                $preOpSnapshotId = $this->captureEncryptedSnapshot(
                    profileId: $profileId,
                    kind: 'PRE_OPERATION',
                    loginHtml: $currentBaseHtml,
                    storagePath: (string) $profile->persistent_storage_path,
                    actorUserId: $actor->id,
                );
            }

            // Compose exact target HTML according to LP-05 operation semantics
            if ($op === 'RESTORE_ORIGINAL') {
                $resultingHtml = $originalHtml;
                $targetReleaseId = null;
            } elseif ($op === 'REMOVE') {
                $resultingHtml = $this->patchEngine->removeManagedButton($currentBaseHtml);
                $targetReleaseId = null;
            } elseif ($op === 'VERIFY') {
                $resultingHtml = $currentBaseHtml;
            } else {
                if (! $release) {
                    throw new DomainException('Approved target release not found.');
                }
                /** @var array<string, int|string> $tokens */
                $tokens = json_decode((string) $release->design_tokens_json, true) ?: SafeHotspotPatchEngine::DEFAULT_TOKENS;
                $design = DB::table('login_page_designs')->where('id', (int) $release->design_id)->first();
                /** @var array<string, string> $strings */
                $strings = $design ? (json_decode((string) $design->strings_json, true) ?: SafeHotspotPatchEngine::DEFAULT_STRINGS) : SafeHotspotPatchEngine::DEFAULT_STRINGS;
                $snippet = $this->patchEngine->renderManagedButtonSnippet($tokens, $strings, (string) $release->release_tag, $buttonVisible);
                $resultingHtml = $this->patchEngine->applyManagedButtonPatch($originalHtml, $snippet, $anchor);
            }

            $diffPreview = $this->patchEngine->computeUnifiedDiff($currentBaseHtml, $resultingHtml);
            $resultingHash = hash('sha256', $resultingHtml);

            // Distinguish desired state vs independently verified observed state (LP-04)
            $verifyTransportPassed = (bool) ($payload['verified_on_device'] ?? false);
            $failureSimulated = (bool) ($payload['simulate_verification_failure'] ?? false);

            if ($failureSimulated) {
                $jobStatus = 'FAILED';
                $deploymentStatus = 'ROLLBACK_PENDING';
                $observedReleaseId = $previousReleaseId;
                $observedHash = $profile->observed_content_hash;
                $failureReason = 'Post-activation verification failed; safe rollback required.';
            } elseif ($op === 'RESTORE_ORIGINAL' || $op === 'REMOVE') {
                $jobStatus = $verifyTransportPassed ? 'RESTORED_AND_VERIFIED' : 'AWAITING_VERIFICATION';
                $deploymentStatus = $verifyTransportPassed ? 'RESTORED_AND_VERIFIED' : 'AWAITING_VERIFICATION';
                $observedReleaseId = $verifyTransportPassed ? null : $previousReleaseId;
                $observedHash = $verifyTransportPassed ? $resultingHash : $profile->observed_content_hash;
                $failureReason = null;
            } elseif ($verifyTransportPassed) {
                $jobStatus = 'INSTALLED_AND_VERIFIED';
                $deploymentStatus = 'INSTALLED_AND_VERIFIED';
                $observedReleaseId = $targetReleaseId;
                $observedHash = $resultingHash;
                $failureReason = null;
            } else {
                // Desired version updated, observed version NOT falsely promoted until real device verification!
                $jobStatus = 'AWAITING_VERIFICATION';
                $deploymentStatus = 'AWAITING_VERIFICATION';
                $observedReleaseId = $previousReleaseId;
                $observedHash = $profile->observed_content_hash;
                $failureReason = null;
            }

            $jobUuid = (string) Str::uuid();
            $jobId = DB::table('login_page_deployment_jobs')->insertGetId([
                'job_uuid' => $jobUuid,
                'idempotency_key' => $idempotencyKey,
                'batch_uuid' => isset($payload['batch_uuid']) ? (string) $payload['batch_uuid'] : null,
                'router_hotspot_profile_id' => $profileId,
                'operation_type' => $op,
                'target_release_id' => $targetReleaseId,
                'previous_release_id' => $previousReleaseId,
                'placement_anchor' => $anchor,
                'status' => $jobStatus,
                'diff_preview' => $diffPreview,
                'target_manifest_json' => json_encode([
                    'router_id' => (int) $profile->router_id,
                    'profile_name' => (string) $profile->profile_name,
                    'persistent_storage_path' => (string) $profile->persistent_storage_path,
                    'local_auth_mode' => (string) $profile->local_auth_mode,
                    'resulting_sha256' => $resultingHash,
                    'button_visible' => $buttonVisible,
                    'local_auth_untouched' => true,
                    'radius_accounting_untouched' => true,
                ], JSON_THROW_ON_ERROR),
                'observed_outcome_json' => json_encode([
                    'verified_on_device' => $verifyTransportPassed,
                    'observed_release_id' => $observedReleaseId,
                    'observed_content_hash' => $observedHash,
                ], JSON_THROW_ON_ERROR),
                'failure_reason' => SecretRedactor::redactText($failureReason),
                'actor_user_id' => $actor->id,
                'approved_by_user_id' => $actor->id,
                'started_at_utc' => $now,
                'completed_at_utc' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('router_hotspot_profiles')->where('id', $profileId)->update([
                'pre_operation_snapshot_id' => $preOpSnapshotId,
                'desired_release_id' => $targetReleaseId,
                'observed_release_id' => $observedReleaseId,
                'observed_content_hash' => $observedHash,
                'observed_installed_path' => $verifyTransportPassed ? ((string) $profile->persistent_storage_path.'/wifi-roam-login.html') : $profile->observed_installed_path,
                'placement_anchor' => $anchor,
                'button_visible' => $buttonVisible,
                'deployment_status' => $deploymentStatus,
                'external_drift_detected' => false,
                'last_verified_at_utc' => $verifyTransportPassed ? $now : $profile->last_verified_at_utc,
                'last_error_summary' => SecretRedactor::redactText($failureReason),
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'hotspot_page.operation_'.strtolower($op),
                actorUserId: $actor->id,
                actorRole: 'admin',
                partnerId: (int) $profile->partner_id,
                targetType: 'login_page_deployment_job',
                targetId: $jobUuid,
                reasonCode: $jobStatus,
                metadata: [
                    'profile_id' => $profileId,
                    'router_id' => (int) $profile->router_id,
                    'operation_type' => $op,
                    'desired_release_id' => $targetReleaseId,
                    'observed_release_id' => $observedReleaseId,
                    'verified_on_device' => $verifyTransportPassed,
                ],
                request: $request,
            );

            return [
                'idempotent_replay' => false,
                'job' => DB::table('login_page_deployment_jobs')->where('id', $jobId)->first(),
                'profile' => DB::table('router_hotspot_profiles')->where('id', $profileId)->first(),
                'resulting_sha256' => $resultingHash,
            ];
        });
    }

    /**
     * Scoped batch publish to one network or all compatible authorized networks (LP-01, LP-04).
     * Reports individual per-target outcomes; partial deployment is never reported as complete success.
     *
     * @param  list<int>  $profileIds
     * @return array<string, mixed>
     */
    public function publishBatch(
        User $actor,
        int $releaseId,
        array $profileIds,
        string $idempotencyKey,
        bool $verifiedOnDevice = false,
        ?Request $request = null,
    ): array {
        $batchUuid = (string) Str::uuid();
        $results = [];
        $succeeded = 0;
        $awaitingVerification = 0;
        $skippedOrFailed = 0;

        foreach ($profileIds as $idx => $profileId) {
            try {
                $res = $this->executeOperation(
                    actor: $actor,
                    profileId: $profileId,
                    operationType: 'ADD',
                    payload: [
                        'release_id' => $releaseId,
                        'idempotency_key' => $idempotencyKey.':target:'.$profileId,
                        'batch_uuid' => $batchUuid,
                        'verified_on_device' => $verifiedOnDevice,
                    ],
                    request: $request,
                );
                $status = (string) ($res['job']->status ?? 'UNKNOWN');
                if ($status === 'INSTALLED_AND_VERIFIED') {
                    $succeeded++;
                } elseif ($status === 'AWAITING_VERIFICATION') {
                    $awaitingVerification++;
                } else {
                    $skippedOrFailed++;
                }
                $results[] = [
                    'profile_id' => $profileId,
                    'canary' => $idx === 0,
                    'status' => $status,
                    'job_uuid' => $res['job']->job_uuid ?? null,
                    'error' => null,
                ];
            } catch (DomainException $e) {
                $skippedOrFailed++;
                $results[] = [
                    'profile_id' => $profileId,
                    'canary' => $idx === 0,
                    'status' => 'SKIPPED_OR_BLOCKED',
                    'job_uuid' => null,
                    'error' => $e->getMessage(),
                ];
            }
        }

        $overallStatus = match (true) {
            $skippedOrFailed === 0 && $awaitingVerification === 0 && $succeeded > 0 => 'COMPLETE_VERIFIED',
            $skippedOrFailed === 0 && $awaitingVerification > 0 => 'AWAITING_DEVICE_VERIFICATION',
            $succeeded > 0 || $awaitingVerification > 0 => 'PARTIAL',
            default => 'BLOCKED_OR_FAILED',
        };

        return [
            'batch_uuid' => $batchUuid,
            'release_id' => $releaseId,
            'overall_status' => $overallStatus,
            'counts' => [
                'total' => count($profileIds),
                'verified' => $succeeded,
                'awaiting_verification' => $awaitingVerification,
                'skipped_or_failed' => $skippedOrFailed,
            ],
            'targets' => $results,
        ];
    }

    /**
     * List deployment history for a profile or globally.
     *
     * @return list<object>
     */
    public function listOperationHistory(?int $profileId = null, int $limit = 50): array
    {
        $query = DB::table('login_page_deployment_jobs as j')
            ->join('router_hotspot_profiles as p', 'j.router_hotspot_profile_id', '=', 'p.id')
            ->join('routers as r', 'p.router_id', '=', 'r.id')
            ->select('j.*', 'p.profile_name', 'r.nas_identifier as router_name')
            ->orderByDesc('j.id')
            ->limit(min(200, max(1, $limit)));

        if ($profileId !== null) {
            $query->where('j.router_hotspot_profile_id', $profileId);
        }

        return $query->get()->all();
    }

    private function captureEncryptedSnapshot(
        int $profileId,
        string $kind,
        string $loginHtml,
        string $storagePath,
        int $actorUserId,
    ): int {
        $payload = json_encode([
            'login_html' => $loginHtml,
            'storage_path' => $storagePath,
            'captured_at_utc' => now('UTC')->toIso8601String(),
        ], JSON_THROW_ON_ERROR);

        $sha256 = hash('sha256', $payload);
        $encrypted = Crypt::encryptString($payload);
        $now = now('UTC');

        return DB::table('router_page_snapshots')->insertGetId([
            'snapshot_uuid' => (string) Str::uuid(),
            'router_hotspot_profile_id' => $profileId,
            'snapshot_kind' => $kind,
            'encrypted_payload' => $encrypted,
            'payload_sha256' => $sha256,
            'key_ref' => (string) config('wifi_roam.backup_policy.encryption_key_ref', 'external-owner-vault:key-v1'),
            'affected_files_json' => json_encode([$storagePath.'/login.html'], JSON_THROW_ON_ERROR),
            'immutable_protected' => true,
            'captured_by_user_id' => $actorUserId,
            'captured_at_utc' => $now,
            'verified_at_utc' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function readSnapshotHtml(int $snapshotId): ?string
    {
        $snap = DB::table('router_page_snapshots')->where('id', $snapshotId)->first();
        if (! $snap) {
            return null;
        }

        try {
            $raw = Crypt::decryptString((string) $snap->encrypted_payload);
            if (! hash_equals((string) $snap->payload_sha256, hash('sha256', $raw))) {
                return null;
            }
            $decoded = json_decode($raw, true);

            return is_array($decoded) && isset($decoded['login_html']) ? (string) $decoded['login_html'] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Audit managed hotspot login page profiles for external drift (manual WinBox edits or hash mismatch).
     *
     * @return array<string, mixed>
     */
    public function auditFleetDrift(?int $routerId = null): array
    {
        $query = DB::table('hotspot_login_page_profiles');
        if ($routerId !== null) {
            $query->where('router_id', $routerId);
        }
        $rows = $query->orderBy('id')->get();
        $drifted = [];
        foreach ($rows as $row) {
            $expected = isset($row->last_deployed_sha256) ? (string) $row->last_deployed_sha256 : null;
            $observed = isset($row->observed_sha256) ? (string) $row->observed_sha256 : null;
            $flag = (string) ($row->drift_status ?? '');
            $isDrifted = $flag === 'DRIFT_DETECTED'
                || ($expected !== null && $expected !== '' && $observed !== null && $observed !== '' && ! hash_equals($expected, $observed));
            if ($isDrifted) {
                $drifted[] = [
                    'profile_id' => (int) $row->id,
                    'router_id' => (int) $row->router_id,
                    'hotspot_profile_name' => (string) ($row->hotspot_profile_name ?? ''),
                    'drift_status' => $flag !== '' ? $flag : 'HASH_MISMATCH',
                    'expected_sha256' => $expected,
                    'observed_sha256' => $observed,
                ];
            }
        }

        return [
            'checked_profiles_count' => $rows->count(),
            'drifted_count' => count($drifted),
            'drift_detected' => $drifted !== [],
            'drifted_profiles' => $drifted,
        ];
    }
}
