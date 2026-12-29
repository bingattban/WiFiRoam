<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Support\SecretRedactor;
use App\Modules\Routers\Contracts\HotspotDeploymentTransportInterface;
use App\Modules\Routers\Contracts\HotspotDiscoveryTransportInterface;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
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

    /**
     * Built-in sample HTML kept strictly as a negative reference for sample-rejection guards.
     * NEVER used as a fallback or accepted as a router ORIGINAL_BASELINE.
     */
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

    private readonly RouterOsHotspotDiscoveryService $discovery;

    public function __construct(
        private readonly SafeHotspotPatchEngine $patchEngine,
        private readonly AuditLogger $audit,
        ?RouterOsHotspotDiscoveryService $discovery = null,
        private readonly ?HotspotDiscoveryTransportInterface $discoveryTransport = null,
        private readonly ?HotspotDeploymentTransportInterface $deploymentTransport = null,
    ) {
        $this->discovery = $discovery ?? new RouterOsHotspotDiscoveryService;
    }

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
            tokens: is_array($payload['design_tokens'] ?? null) ? $payload['design_tokens'] : [],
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
     * Qualify a router HotSpot profile strictly from authorized read-only device discovery and capture
     * its immutable encrypted ORIGINAL_BASELINE snapshot using a separate recovery key (LP-01, LP-03, LP-06).
     *
     * Never defaults compatibility to QUALIFIED, never infers RouterOS version or storage path,
     * never accepts sample HTML or caller compatibility assertions as device proof, and never
     * overwrites an existing ORIGINAL_BASELINE snapshot.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function registerOrQualifyProfile(User $actor, array $payload, ?Request $request = null): array
    {
        $routerId = (int) ($payload['router_id'] ?? 0);
        $router = DB::table('routers')->where('id', $routerId)->first();
        if (! $router) {
            throw new DomainException("UNAUTHORIZED_ROUTER_SCOPE: Router #{$routerId} not found.");
        }

        if (strtoupper((string) ($router->status ?? '')) !== 'ACTIVE') {
            throw new DomainException("UNAUTHORIZED_ROUTER_SCOPE: Router #{$routerId} is not ACTIVE (status={$router->status}); HotSpot qualification blocked.");
        }

        if (isset($payload['partner_id']) && (int) $payload['partner_id'] !== (int) $router->partner_id) {
            throw new DomainException("UNAUTHORIZED_ROUTER_SCOPE: Router #{$routerId} does not belong to partner #{$payload['partner_id']}.");
        }
        if (isset($payload['network_id']) && (int) $payload['network_id'] !== (int) $router->network_id) {
            throw new DomainException("UNAUTHORIZED_ROUTER_SCOPE: Router #{$routerId} does not belong to network #{$payload['network_id']}.");
        }

        $profileName = trim((string) ($payload['profile_name'] ?? ''));
        if ($profileName === '' || preg_match('/^[A-Za-z0-9._-]{1,128}$/', $profileName) !== 1) {
            throw new DomainException('INVALID_PROFILE_NAME: HotSpot profile_name is required and must match ^[A-Za-z0-9._-]{1,128}$.');
        }

        $requestedCompatibility = isset($payload['compatibility_status'])
            ? strtoupper(trim((string) $payload['compatibility_status']))
            : null;
        if ($requestedCompatibility !== null && ! in_array($requestedCompatibility, ['QUALIFIED', 'UNQUALIFIED', 'UNSUPPORTED'], true)) {
            throw new DomainException("Invalid compatibility_status: {$requestedCompatibility}.");
        }

        $consentRecorded = (bool) ($payload['consent_recorded'] ?? $payload['target_consent_recorded'] ?? false);

        // Device identity, original bytes and hashes must come from the
        // server's authorized read-only connector, not an HTTP request body.
        if (array_key_exists('observed_discovery', $payload)) {
            throw new DomainException('UNVERIFIED_DISCOVERY_REJECTED: Caller-supplied discovery is not device evidence.');
        }
        if ($this->discoveryTransport !== null) {
            $requestedPath = isset($payload['persistent_storage_path'])
                ? (string) $payload['persistent_storage_path']
                : (isset($payload['html_directory']) ? (string) $payload['html_directory'] : null);
            $rawDiscovery = $this->discoveryTransport->discoverReadOnly($router, $profileName, $requestedPath);
        } else {
            if ($requestedCompatibility === 'QUALIFIED') {
                throw new DomainException('FORGED_COMPATIBILITY_REJECTED: Cannot qualify profile without verified read-only device discovery.');
            }
            if (array_key_exists('original_login_html', $payload)) {
                $this->discovery->assertNotSampleHtml((string) $payload['original_login_html']);
                throw new DomainException('INCOMPLETE_ORIGINAL_FILE_LISTING: Complete read-only discovery (observed_router_identity, observed_routeros_version, observed_storage_path, enumeration_complete=true, and hashed files manifest) is required.');
            }

            throw new DomainException('OBSERVED_DISCOVERY_REQUIRED: Authorized read-only device discovery is required; fictional defaults and caller assertions are disabled.');
        }

        if (isset($rawDiscovery['observed_router_id']) && (int) $rawDiscovery['observed_router_id'] !== (int) $router->id) {
            throw new DomainException('UNAUTHORIZED_ROUTER_SCOPE: Observed discovery router ID does not match target router.');
        }

        // Validate path, complete file enumeration, per-file SHA-256, non-sample login.html, and RouterOS version compatibility
        $validated = $this->discovery->validateObservedDiscovery($rawDiscovery, $router);
        $derivedCompatibility = $validated['compatibility']['status'];

        // Never allow caller to forge QUALIFIED when observed compatibility is UNQUALIFIED/UNSUPPORTED
        if ($requestedCompatibility === 'QUALIFIED' && $derivedCompatibility !== 'QUALIFIED') {
            throw new DomainException(
                "FORGED_COMPATIBILITY_REJECTED: Caller asserted QUALIFIED but observed device compatibility is {$derivedCompatibility} ({$validated['compatibility']['reason']})."
            );
        }

        // Caller may only narrow downward (e.g. explicitly marking UNSUPPORTED), never upward
        $finalCompatibility = $derivedCompatibility;
        if ($requestedCompatibility === 'UNSUPPORTED' || ($requestedCompatibility === 'UNQUALIFIED' && $derivedCompatibility === 'QUALIFIED')) {
            $finalCompatibility = $requestedCompatibility;
        }

        $routerOsVersion = $validated['observed_routeros_version'];
        $storagePath = $validated['observed_storage_path'];
        $localAuthMode = $validated['local_auth_mode'];

        return DB::transaction(function () use (
            $actor,
            $router,
            $profileName,
            $routerOsVersion,
            $storagePath,
            $localAuthMode,
            $consentRecorded,
            $finalCompatibility,
            $validated,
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
                    'compatibility_status' => $finalCompatibility,
                    'placement_anchor' => 'BEFORE_BODY_CLOSE',
                    'button_visible' => true,
                    'deployment_status' => $finalCompatibility === 'UNSUPPORTED' ? 'UNSUPPORTED' : 'UNMANAGED',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $profile = DB::table('router_hotspot_profiles')->where('id', $profileId)->lockForUpdate()->first();
            $baselineSnapshotId = $profile !== null && $profile->original_baseline_snapshot_id !== null
                ? (int) $profile->original_baseline_snapshot_id
                : null;
            $baselineReused = false;
            $verifiedBaseline = null;

            if ($baselineSnapshotId !== null) {
                // Existing ORIGINAL_BASELINE found: verify integrity and enforce idempotency vs conflict
                try {
                    $existingVerified = $this->verifyBaselineSnapshot($baselineSnapshotId);
                } catch (DomainException $e) {
                    throw new DomainException(
                        'UNTRUSTWORTHY_EXISTING_BASELINE_QUARANTINE_REQUIRED: Existing ORIGINAL_BASELINE failed verification ('.$e->getMessage().'). Quarantine the untrustworthy baseline before requalifying.'
                    );
                }

                $existingManifestSha = (string) ($existingVerified['payload']['manifest_sha256'] ?? '');
                if ($existingManifestSha !== '' && hash_equals($existingManifestSha, $validated['manifest_sha256'])) {
                    $baselineReused = true;
                    $verifiedBaseline = $existingVerified;
                } else {
                    throw new DomainException(
                        'DUPLICATE_ORIGINAL_BASELINE_CONFLICT: Immutable ORIGINAL_BASELINE already exists for this profile with a different manifest hash; original snapshot preserved untouched.'
                    );
                }
            } elseif ($finalCompatibility === 'QUALIFIED') {
                // Capture immutable encrypted ORIGINAL_BASELINE from complete verified original files
                $baselineSnapshotId = $this->captureVerifiedBaselineSnapshot(
                    profileId: $profileId,
                    router: $router,
                    profileName: $profileName,
                    validatedDiscovery: $validated,
                    actorUserId: $actor->id,
                );
                // Immediate read-back + decryption + SHA-256 proof before accepting baseline
                $verifiedBaseline = $this->verifyBaselineSnapshot($baselineSnapshotId);
                DB::table('router_page_snapshots')->where('id', $baselineSnapshotId)->update([
                    'verified_at_utc' => $now,
                    'updated_at' => $now,
                ]);
            }

            DB::table('router_hotspot_profiles')->where('id', $profileId)->update([
                'routeros_version' => $routerOsVersion,
                'persistent_storage_path' => $storagePath,
                'local_auth_mode' => $localAuthMode,
                'consent_recorded' => $consentRecorded,
                'consent_actor_ref' => $consentRecorded ? (string) ($payload['consent_actor_ref'] ?? $actor->email) : ($profile->consent_actor_ref ?? null),
                'consent_recorded_at_utc' => $consentRecorded && ($profile->consent_recorded_at_utc ?? null) === null ? $now : ($profile->consent_recorded_at_utc ?? null),
                'compatibility_status' => $finalCompatibility,
                'server_discovery_verified_at_utc' => $finalCompatibility === 'QUALIFIED' ? $now : null,
                'original_baseline_snapshot_id' => $baselineSnapshotId,
                'deployment_status' => $finalCompatibility === 'UNSUPPORTED'
                    ? 'UNSUPPORTED'
                    : (($profile->deployment_status ?? 'UNMANAGED') === 'QUARANTINED_REQUALIFICATION_REQUIRED' ? 'UNMANAGED' : ($profile->deployment_status ?? 'UNMANAGED')),
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'hotspot_page.profile_qualified',
                actorUserId: $actor->id,
                actorRole: 'admin',
                partnerId: (int) $router->partner_id,
                targetType: 'router_hotspot_profile',
                targetId: (string) $profileId,
                reasonCode: $finalCompatibility === 'QUALIFIED' ? 'LP_03_BASELINE_CAPTURED' : 'LP_03_PROFILE_'.$finalCompatibility,
                metadata: [
                    'router_id' => (int) $router->id,
                    'profile_name' => $profileName,
                    'observed_router_identity' => $validated['observed_router_identity'],
                    'observed_routeros_version' => $routerOsVersion,
                    'observed_storage_path' => $storagePath,
                    'transport_mode' => $validated['transport_mode'],
                    'manifest_sha256' => $validated['manifest_sha256'],
                    'file_count' => count($validated['manifest']),
                    'compatibility_status' => $finalCompatibility,
                    'consent_recorded' => $consentRecorded,
                    'original_baseline_snapshot_id' => $baselineSnapshotId,
                    'baseline_reused' => $baselineReused,
                ],
                request: $request,
            );

            return [
                'profile' => DB::table('router_hotspot_profiles')->where('id', $profileId)->first(),
                'original_baseline_snapshot_id' => $baselineSnapshotId,
                'baseline_reused' => $baselineReused,
                'compatibility' => $validated['compatibility'],
                'manifest_sha256' => $validated['manifest_sha256'],
                'file_count' => count($validated['manifest']),
                'key_ref' => $verifiedBaseline['key_ref'] ?? null,
                'key_isolation_mode' => $verifiedBaseline['isolation_mode'] ?? null,
            ];
        });
    }

    /**
     * Read back, decrypt with the separate recovery key, and cryptographically verify an ORIGINAL_BASELINE snapshot.
     * Also rejects any legacy snapshot whose decrypted login.html matches built-in sample HTML.
     *
     * @return array{
     *     snapshot_id: int,
     *     snapshot_uuid: string,
     *     key_ref: string,
     *     isolation_mode: string,
     *     payload_sha256: string,
     *     payload: array<string, mixed>
     * }
     */
    public function verifyBaselineSnapshot(int $snapshotId): array
    {
        $snap = DB::table('router_page_snapshots')->where('id', $snapshotId)->first();
        if (! $snap) {
            throw new DomainException("MISSING_ORIGINAL_BASELINE_BACKUP: Snapshot #{$snapshotId} not found.");
        }

        $profile = DB::table('router_hotspot_profiles')->where('id', (int) $snap->router_hotspot_profile_id)->first();
        if (! $profile) {
            throw new DomainException("CORRUPT_OR_MISSING_ORIGINAL_BACKUP: Parent profile for snapshot #{$snapshotId} not found.");
        }

        $expectedAad = $this->buildSnapshotAad(
            profileId: (int) $profile->id,
            routerId: (int) $profile->router_id,
            partnerId: (int) $profile->partner_id,
            kind: (string) $snap->snapshot_kind,
        );

        $decoded = $this->discovery->decryptAndVerifyBaselineEnvelope(
            encryptedPayload: (string) $snap->encrypted_payload,
            expectedPayloadSha256: (string) $snap->payload_sha256,
            expectedAadContext: $expectedAad,
        );

        $loginHtml = (string) ($decoded['login_html'] ?? '');
        $this->discovery->assertNotSampleHtml($loginHtml);

        $files = $decoded['files'] ?? null;
        if (! is_array($files) || $files === []) {
            throw new DomainException('INCOMPLETE_ORIGINAL_FILE_LISTING: Decrypted ORIGINAL_BASELINE snapshot lacks complete file listing.');
        }

        $manifest = [];
        foreach ($files as $file) {
            if (! is_array($file) || ! isset($file['path'], $file['content'], $file['sha256'])) {
                throw new DomainException('CORRUPT_BASELINE_PAYLOAD: File entry inside decrypted ORIGINAL_BASELINE is malformed.');
            }
            $computed = hash('sha256', (string) $file['content']);
            if (! hash_equals($computed, (string) $file['sha256'])) {
                throw new DomainException("BASELINE_HASH_MISMATCH: Decrypted file '{$file['path']}' failed SHA-256 verification.");
            }
            $manifest[] = [
                'path' => (string) $file['path'],
                'sha256' => $computed,
                'size_bytes' => strlen((string) $file['content']),
            ];
        }

        $recomputedManifestSha = hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $storedManifestSha = (string) ($decoded['manifest_sha256'] ?? '');
        if ($storedManifestSha === '' || ! hash_equals($recomputedManifestSha, $storedManifestSha)) {
            throw new DomainException('BASELINE_HASH_MISMATCH: Decrypted manifest_sha256 failed integrity verification.');
        }

        $envelope = json_decode((string) $snap->encrypted_payload, true);

        return [
            'snapshot_id' => (int) $snap->id,
            'snapshot_uuid' => (string) $snap->snapshot_uuid,
            'key_ref' => (string) $snap->key_ref,
            'isolation_mode' => (string) ($envelope['isolation_mode'] ?? 'UNKNOWN'),
            'payload_sha256' => (string) $snap->payload_sha256,
            'payload' => $decoded,
        ];
    }

    /**
     * Safely quarantine a previously captured untrustworthy ORIGINAL_BASELINE (e.g. legacy sample HTML or corrupt payload)
     * without deleting the historical snapshot record, resetting the profile to UNQUALIFIED for clean requalification.
     *
     * @return array<string, mixed>
     */
    public function quarantineUntrustworthyBaseline(
        User $actor,
        int $profileId,
        string $reason,
        ?Request $request = null,
    ): array {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new DomainException('Quarantine reason is required.');
        }

        return DB::transaction(function () use ($actor, $profileId, $trimmedReason, $request): array {
            $profile = DB::table('router_hotspot_profiles')->where('id', $profileId)->lockForUpdate()->first();
            if (! $profile) {
                throw new DomainException("HotSpot profile #{$profileId} not found.");
            }

            $quarantinedSnapshotId = $profile->original_baseline_snapshot_id !== null
                ? (int) $profile->original_baseline_snapshot_id
                : null;
            $now = now('UTC');

            if ($quarantinedSnapshotId !== null) {
                DB::table('router_page_snapshots')->where('id', $quarantinedSnapshotId)->update([
                    'snapshot_kind' => 'QUARANTINED_BASELINE',
                    'updated_at' => $now,
                ]);
            }

            DB::table('router_hotspot_profiles')->where('id', $profileId)->update([
                'original_baseline_snapshot_id' => null,
                'compatibility_status' => 'UNQUALIFIED',
                'server_discovery_verified_at_utc' => null,
                'deployment_status' => 'QUARANTINED_REQUALIFICATION_REQUIRED',
                'last_error_summary' => SecretRedactor::redactText('QUARANTINED: '.$trimmedReason),
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'hotspot_page.baseline_quarantined',
                actorUserId: $actor->id,
                actorRole: 'admin',
                partnerId: (int) $profile->partner_id,
                targetType: 'router_hotspot_profile',
                targetId: (string) $profileId,
                reasonCode: 'LP_03_UNTRUSTWORTHY_BASELINE_QUARANTINED',
                metadata: [
                    'quarantined_snapshot_id' => $quarantinedSnapshotId,
                    'reason' => SecretRedactor::redactText($trimmedReason),
                ],
                request: $request,
            );

            return [
                'profile' => DB::table('router_hotspot_profiles')->where('id', $profileId)->first(),
                'quarantined_snapshot_id' => $quarantinedSnapshotId,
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
     * Preview the managed button inside a copy of the target's verified original local HotSpot page + exact diff (LP-01, LP-06).
     * Strictly read-only — never writes to a router and never falls back to sample HTML.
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

        if ($profile->original_baseline_snapshot_id === null) {
            throw new DomainException('MISSING_ORIGINAL_BASELINE_BACKUP: Profile has no verified ORIGINAL_BASELINE snapshot to preview.');
        }

        $originalHtml = $this->readSnapshotHtml((int) $profile->original_baseline_snapshot_id);
        if ($originalHtml === null) {
            throw new DomainException('CORRUPT_OR_MISSING_ORIGINAL_BACKUP: Original baseline snapshot failed integrity verification.');
        }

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
        if (array_key_exists('verified_on_device', $payload) || array_key_exists('simulate_verification_failure', $payload)) {
            throw new DomainException(
                'SPOOFED_VERIFICATION_REJECTED: Caller-supplied verified_on_device and simulate_verification_failure flags are forbidden; observed state is established solely by independent router read-back verification.'
            );
        }

        $op = strtoupper(trim($operationType));
        if (! in_array($op, self::SUPPORTED_OPERATIONS, true)) {
            throw new DomainException("Unsupported login page operation: {$operationType}.");
        }

        $idempotencyKey = trim((string) ($payload['idempotency_key'] ?? 'lp:'.$profileId.':'.$op.':'.Str::uuid()));
        if ($idempotencyKey === '') {
            throw new DomainException('Operation idempotency_key cannot be empty.');
        }

        try {
            return DB::transaction(function () use ($actor, $profileId, $op, $payload, $idempotencyKey, $request): array {
                $existingJob = DB::table('login_page_deployment_jobs')
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();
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

                $router = DB::table('routers')->where('id', (int) $profile->router_id)->first();
                if (! $router || strtoupper((string) ($router->status ?? '')) !== 'ACTIVE') {
                    throw new DomainException('UNAUTHORIZED_ROUTER_SCOPE: Target router is missing or not ACTIVE; HotSpot operation blocked.');
                }

                // Optimistic concurrency / stale-job protection
                if (array_key_exists('expected_observed_content_hash', $payload) && $payload['expected_observed_content_hash'] !== null) {
                    $expectedHash = strtolower(trim((string) $payload['expected_observed_content_hash']));
                    $currentHash = strtolower((string) ($profile->observed_content_hash ?? ''));
                    if ($expectedHash !== '' && ! hash_equals($currentHash, $expectedHash)) {
                        throw new DomainException('STALE_JOB_CONFLICT: Profile observed_content_hash has changed since this operation was prepared.');
                    }
                }
                if (array_key_exists('expected_observed_release_id', $payload) && $payload['expected_observed_release_id'] !== null) {
                    $expectedRel = (int) $payload['expected_observed_release_id'];
                    $currentRel = $profile->observed_release_id !== null ? (int) $profile->observed_release_id : null;
                    if ($currentRel !== $expectedRel) {
                        throw new DomainException('STALE_JOB_CONFLICT: Profile observed_release_id has changed since this operation was prepared.');
                    }
                }

                // Preflight safety gates (LP-03)
                if (! (bool) $profile->consent_recorded) {
                    throw new DomainException('TARGET_CONSENT_REQUIRED: Target router/profile lacks recorded network-owner consent.');
                }
                if ((string) $profile->compatibility_status !== 'QUALIFIED') {
                    throw new DomainException("TARGET_UNQUALIFIED: Profile compatibility_status is {$profile->compatibility_status}; publishing blocked.");
                }
                if ($profile->server_discovery_verified_at_utc === null) {
                    throw new DomainException('SERVER_DISCOVERY_REQUIRED: Requalify the original baseline using the authorized server connector before modifying the router.');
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
                    ? $this->patchEngine->normalizePlacementAnchor((string) $payload['placement_anchor'])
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
                    $preOpSnapshotId = $this->captureEncryptedPreOpSnapshot(
                        profile: $profile,
                        loginHtml: $currentBaseHtml,
                        actorUserId: $actor->id,
                    );
                }

                // Compose exact target files according to LP-05 operation semantics
                $unifiedPageHtml = null;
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
                    $unifiedPageHtml = (string) $release->rendered_unified_page_html;
                }

                $diffPreview = $this->patchEngine->computeUnifiedDiff($currentBaseHtml, $resultingHtml);
                $resultingHash = hash('sha256', $resultingHtml);

                $targetFiles = [
                    [
                        'relative_path' => 'login.html',
                        'content' => $resultingHtml,
                        'sha256' => $resultingHash,
                    ],
                ];
                if ($unifiedPageHtml !== null) {
                    $targetFiles[] = [
                        'relative_path' => 'wifi-roam-login.html',
                        'content' => $unifiedPageHtml,
                        'sha256' => hash('sha256', $unifiedPageHtml),
                    ];
                }

                $restorePreOpFiles = [
                    [
                        'relative_path' => 'login.html',
                        'content' => $currentBaseHtml,
                        'sha256' => hash('sha256', $currentBaseHtml),
                    ],
                ];

                // Execute staged transfer -> activation -> independent read-back verification (LP-04, LP-05)
                $verifiedByReadBack = false;
                $transportMode = 'NO_LIVE_TRANSPORT_BOUND';
                $stageRef = null;
                $readBackObservedHashes = [];
                $rollbackAttempted = false;
                $rollbackSucceeded = null;
                $externalDrift = false;
                $failureReason = null;

                if ($this->deploymentTransport === null) {
                    // Desired state recorded; observed state is NEVER promoted without real read-back verification
                    $jobStatus = 'AWAITING_VERIFICATION';
                    $deploymentStatus = 'AWAITING_VERIFICATION';
                    $observedReleaseId = $previousReleaseId;
                    $observedHash = $profile->observed_content_hash;
                } elseif ($op === 'VERIFY') {
                    $expectedPaths = ['login.html'];
                    if ($previousReleaseId !== null) {
                        $expectedPaths[] = 'wifi-roam-login.html';
                    }
                    $readBack = $this->deploymentTransport->readBackVerify($router, $profile, $expectedPaths);
                    $transportMode = $this->transportText($readBack, 'transport_mode') ?? 'UNKNOWN';
                    if (! $this->transportConfirmed($readBack, 'reachable')) {
                        $jobStatus = 'AWAITING_VERIFICATION';
                        $deploymentStatus = 'AWAITING_VERIFICATION';
                        $observedReleaseId = $previousReleaseId;
                        $observedHash = $profile->observed_content_hash;
                        $failureReason = ($this->transportText($readBack, 'error') ?? 'Independent read-back verification timed out or router unreachable.');
                    } else {
                        $readBackObservedHashes = $this->readBackHashes($readBack);
                        $observedLoginSha = $readBackObservedHashes['login.html'] ?? '';
                        $expectedVerifyHash = (string) ($profile->observed_content_hash ?? $resultingHash);

                        // An installed managed release has two required assets.
                        // Verification of just login.html could mask a missing or modified unified page.
                        $unifiedMatched = $previousReleaseId === null;
                        if ($previousReleaseId !== null) {
                            $observedRelease = DB::table('login_page_releases')->where('id', $previousReleaseId)->first();
                            $observedUnifiedSha = $readBackObservedHashes['wifi-roam-login.html'] ?? '';
                            $unifiedMatched = $observedRelease !== null && $observedUnifiedSha !== ''
                                && hash_equals(hash('sha256', (string) $observedRelease->rendered_unified_page_html), $observedUnifiedSha);
                        }

                        if ($unifiedMatched && $observedLoginSha !== '' && hash_equals(strtolower($expectedVerifyHash), $observedLoginSha)) {
                            $verifiedByReadBack = true;
                            $jobStatus = 'INSTALLED_AND_VERIFIED';
                            $deploymentStatus = $previousReleaseId !== null ? 'INSTALLED_AND_VERIFIED' : 'RESTORED_AND_VERIFIED';
                            $observedReleaseId = $previousReleaseId;
                            $observedHash = $observedLoginSha;
                        } else {
                            $externalDrift = true;
                            $jobStatus = 'FAILED';
                            $deploymentStatus = 'EXTERNAL_DRIFT';
                            $observedReleaseId = $previousReleaseId;
                            $observedHash = $profile->observed_content_hash;
                            $failureReason = 'READBACK_HASH_MISMATCH: Required live HotSpot file hash differs from last verified observation or is missing.';
                        }
                    }
                } else {
                    // Stage -> Activate -> Independent Read-Back Verify
                    $stage = $this->deploymentTransport->stageAssets($router, $profile, $targetFiles);
                    $transportMode = $this->transportText($stage, 'transport_mode') ?? 'UNKNOWN';
                    $stageRef = $this->transportText($stage, 'stage_ref');

                    if (! $this->transportConfirmed($stage, 'staged') || $stageRef === null) {
                        $jobStatus = 'FAILED';
                        $deploymentStatus = 'FAILED';
                        $observedReleaseId = $previousReleaseId;
                        $observedHash = $profile->observed_content_hash;
                        $failureReason = 'STAGING_TRANSFER_INTERRUPTED: '.($this->transportText($stage, 'error') ?? 'Unable to stage HotSpot files.');
                    } else {
                        $activate = $this->deploymentTransport->activateStagedAssets($router, $profile, $stageRef, $targetFiles);
                        if (! $this->transportConfirmed($activate, 'activated')) {
                            $rollbackAttempted = true;
                            $rb = $this->deploymentTransport->rollbackStagedOrRestore($router, $profile, $restorePreOpFiles);
                            $rollbackSucceeded = $this->transportConfirmed($rb, 'restored');
                            $jobStatus = 'FAILED';
                            $deploymentStatus = $rollbackSucceeded ? 'FAILED' : 'ROLLBACK_PENDING';
                            $observedReleaseId = $previousReleaseId;
                            $observedHash = $profile->observed_content_hash;
                            $failureReason = 'ACTIVATION_FAILED: '.($this->transportText($activate, 'error') ?? 'Activation failed; last verified state preserved.');
                        } else {
                            $expectedPaths = array_map(static fn (array $f): string => $f['relative_path'], $targetFiles);
                            $readBack = $this->deploymentTransport->readBackVerify($router, $profile, $expectedPaths);

                            if (! $this->transportConfirmed($readBack, 'reachable')) {
                                // Never promote observed state from activation ack alone!
                                $jobStatus = 'AWAITING_VERIFICATION';
                                $deploymentStatus = 'AWAITING_VERIFICATION';
                                $observedReleaseId = $previousReleaseId;
                                $observedHash = $profile->observed_content_hash;
                                $failureReason = 'READBACK_TIMEOUT_OR_UNREACHABLE: '.($this->transportText($readBack, 'error') ?? 'Independent read-back did not complete.');
                            } else {
                                $observedHashes = $this->readBackHashes($readBack);
                                $allMatched = true;
                                foreach ($targetFiles as $tf) {
                                    $rel = $tf['relative_path'];
                                    $obsSha = $observedHashes[$rel] ?? '';
                                    $readBackObservedHashes[$rel] = $obsSha;
                                    if ($obsSha === '' || ! hash_equals(strtolower($tf['sha256']), $obsSha)) {
                                        $allMatched = false;
                                    }
                                }

                                if (! $allMatched) {
                                    $rollbackAttempted = true;
                                    $rb = $this->deploymentTransport->rollbackStagedOrRestore($router, $profile, $restorePreOpFiles);
                                    $rollbackSucceeded = $this->transportConfirmed($rb, 'restored');
                                    $jobStatus = 'FAILED';
                                    $deploymentStatus = 'ROLLBACK_PENDING';
                                    $observedReleaseId = $previousReleaseId;
                                    $observedHash = $profile->observed_content_hash;
                                    $failureReason = 'READBACK_HASH_MISMATCH: Independent read-back hash did not match staged target; rollback triggered and last verified state preserved.';
                                } else {
                                    $verifiedByReadBack = true;
                                    if ($op === 'RESTORE_ORIGINAL' || $op === 'REMOVE') {
                                        $jobStatus = 'RESTORED_AND_VERIFIED';
                                        $deploymentStatus = 'RESTORED_AND_VERIFIED';
                                        $observedReleaseId = null;
                                        $observedHash = $resultingHash;
                                    } else {
                                        $jobStatus = 'INSTALLED_AND_VERIFIED';
                                        $deploymentStatus = 'INSTALLED_AND_VERIFIED';
                                        $observedReleaseId = $targetReleaseId;
                                        $observedHash = $resultingHash;
                                    }
                                }
                            }
                        }
                    }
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
                        'target_files' => array_map(
                            static fn (array $f): array => ['relative_path' => $f['relative_path'], 'sha256' => $f['sha256']],
                            $targetFiles
                        ),
                        'local_auth_untouched' => true,
                        'radius_accounting_untouched' => true,
                        'app_updater_decoupled' => true,
                    ], JSON_THROW_ON_ERROR),
                    'observed_outcome_json' => json_encode([
                        'verified_by_independent_readback' => $verifiedByReadBack,
                        'transport_mode' => $transportMode,
                        'stage_ref' => $stageRef,
                        'observed_release_id' => $observedReleaseId,
                        'observed_content_hash' => $observedHash,
                        'observed_file_hashes' => $readBackObservedHashes,
                        'rollback_attempted' => $rollbackAttempted,
                        'rollback_succeeded' => $rollbackSucceeded,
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
                    'observed_installed_path' => $verifiedByReadBack
                        ? (($op === 'RESTORE_ORIGINAL' || $op === 'REMOVE') ? null : ((string) $profile->persistent_storage_path.'/wifi-roam-login.html'))
                        : $profile->observed_installed_path,
                    'placement_anchor' => $anchor,
                    'button_visible' => $buttonVisible,
                    'deployment_status' => $deploymentStatus,
                    'external_drift_detected' => $externalDrift,
                    'last_verified_at_utc' => $verifiedByReadBack ? $now : $profile->last_verified_at_utc,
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
                        'verified_by_independent_readback' => $verifiedByReadBack,
                        'transport_mode' => $transportMode,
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
        } catch (UniqueConstraintViolationException|QueryException $e) {
            if ($this->isDuplicateKeyException($e)) {
                $existingJob = DB::table('login_page_deployment_jobs')->where('idempotency_key', $idempotencyKey)->first();
                if ($existingJob) {
                    return [
                        'idempotent_replay' => true,
                        'job' => $existingJob,
                        'profile' => DB::table('router_hotspot_profiles')->where('id', $profileId)->first(),
                    ];
                }
            }
            throw $e;
        }
    }

    /**
     * Scoped canary-first batch publish to one network or all compatible authorized networks (LP-01, LP-04).
     * Halts remaining targets immediately if the canary target fails or is blocked; never trusts caller verification booleans.
     *
     * @param  list<int>  $profileIds
     * @return array<string, mixed>
     */
    public function publishBatch(
        User $actor,
        int $releaseId,
        array $profileIds,
        string $idempotencyKey,
        ?Request $request = null,
    ): array {
        $batchUuid = (string) Str::uuid();
        $results = [];
        $succeeded = 0;
        $awaitingVerification = 0;
        $skippedOrFailed = 0;
        $canaryHalted = false;
        $canaryStatus = null;

        foreach ($profileIds as $idx => $profileId) {
            if ($canaryHalted) {
                $skippedOrFailed++;
                $results[] = [
                    'profile_id' => $profileId,
                    'canary' => false,
                    'status' => 'HALTED_CANARY_FAILED',
                    'job_uuid' => null,
                    'error' => 'Rollout halted because canary target failed or was blocked.',
                ];

                continue;
            }

            try {
                $res = $this->executeOperation(
                    actor: $actor,
                    profileId: $profileId,
                    operationType: 'ADD',
                    payload: [
                        'release_id' => $releaseId,
                        'idempotency_key' => $idempotencyKey.':target:'.$profileId,
                        'batch_uuid' => $batchUuid,
                    ],
                    request: $request,
                );
                $status = (string) ($res['job']->status ?? 'UNKNOWN');
                if ($idx === 0) {
                    $canaryStatus = $status;
                }
                if ($status === 'INSTALLED_AND_VERIFIED') {
                    $succeeded++;
                } elseif ($status === 'AWAITING_VERIFICATION') {
                    $awaitingVerification++;
                } else {
                    $skippedOrFailed++;
                    if ($idx === 0) {
                        $canaryHalted = true;
                    }
                }
                $results[] = [
                    'profile_id' => $profileId,
                    'canary' => $idx === 0,
                    'status' => $status,
                    'job_uuid' => $res['job']->job_uuid ?? null,
                    'error' => $res['job']->failure_reason ?? null,
                ];
            } catch (DomainException $e) {
                $skippedOrFailed++;
                if ($idx === 0) {
                    $canaryStatus = 'SKIPPED_OR_BLOCKED';
                    $canaryHalted = true;
                }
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
            $canaryHalted => 'HALTED_CANARY_FAILED',
            $skippedOrFailed === 0 && $awaitingVerification === 0 && $succeeded > 0 => 'COMPLETE_VERIFIED',
            $skippedOrFailed === 0 && $awaitingVerification > 0 => 'AWAITING_DEVICE_VERIFICATION',
            $succeeded > 0 || $awaitingVerification > 0 => 'PARTIAL',
            default => 'BLOCKED_OR_FAILED',
        };

        return [
            'batch_uuid' => $batchUuid,
            'release_id' => $releaseId,
            'overall_status' => $overallStatus,
            'canary_status' => $canaryStatus,
            'canary_halted' => $canaryHalted,
            'counts' => [
                'total' => count($profileIds),
                'verified' => $succeeded,
                'awaiting_verification' => $awaitingVerification,
                'skipped_or_failed' => $skippedOrFailed,
            ],
            'targets' => $results,
        ];
    }

    private function isDuplicateKeyException(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $e instanceof UniqueConstraintViolationException
            || $sqlState === '23000'
            || $driverCode === 1062;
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

    /**
     * @param  array<string, mixed>  $validatedDiscovery
     */
    private function captureVerifiedBaselineSnapshot(
        int $profileId,
        object $router,
        string $profileName,
        array $validatedDiscovery,
        int $actorUserId,
    ): int {
        $now = now('UTC');
        $canonicalPayload = json_encode([
            'schema_version' => 2,
            'snapshot_kind' => 'ORIGINAL_BASELINE',
            'partner_id' => (int) $router->partner_id,
            'network_id' => (int) $router->network_id,
            'router_id' => (int) $router->id,
            'profile_name' => $profileName,
            'observed_router_identity' => $validatedDiscovery['observed_router_identity'],
            'observed_routeros_version' => $validatedDiscovery['observed_routeros_version'],
            'storage_path' => $validatedDiscovery['observed_storage_path'],
            'local_auth_mode' => $validatedDiscovery['local_auth_mode'],
            'transport_mode' => $validatedDiscovery['transport_mode'],
            'observed_at_utc' => $validatedDiscovery['observed_at_utc'],
            'captured_at_utc' => $now->toIso8601String(),
            'manifest_sha256' => $validatedDiscovery['manifest_sha256'],
            'manifest' => $validatedDiscovery['manifest'],
            'login_html' => $validatedDiscovery['login_html'],
            'files' => $validatedDiscovery['files'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $aad = $this->buildSnapshotAad(
            profileId: $profileId,
            routerId: (int) $router->id,
            partnerId: (int) $router->partner_id,
            kind: 'ORIGINAL_BASELINE',
        );

        $encrypted = $this->discovery->encryptBaselineEnvelope($canonicalPayload, $aad);

        return DB::table('router_page_snapshots')->insertGetId([
            'snapshot_uuid' => (string) Str::uuid(),
            'router_hotspot_profile_id' => $profileId,
            'snapshot_kind' => 'ORIGINAL_BASELINE',
            'encrypted_payload' => $encrypted['encrypted_payload'],
            'payload_sha256' => $encrypted['payload_sha256'],
            'key_ref' => $encrypted['key_ref'],
            'affected_files_json' => json_encode([
                'storage_path' => $validatedDiscovery['observed_storage_path'],
                'manifest_sha256' => $validatedDiscovery['manifest_sha256'],
                'observed_router_identity' => $validatedDiscovery['observed_router_identity'],
                'observed_routeros_version' => $validatedDiscovery['observed_routeros_version'],
                'partner_id' => (int) $router->partner_id,
                'network_id' => (int) $router->network_id,
                'router_id' => (int) $router->id,
                'observed_at_utc' => $validatedDiscovery['observed_at_utc'],
                'transport_mode' => $validatedDiscovery['transport_mode'],
                'key_isolation_mode' => $encrypted['isolation_mode'],
                'files' => $validatedDiscovery['manifest'],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'immutable_protected' => true,
            'captured_by_user_id' => $actorUserId,
            'captured_at_utc' => $now,
            'verified_at_utc' => null, // Set ONLY after read-back & decryption proof succeeds
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function captureEncryptedPreOpSnapshot(
        object $profile,
        string $loginHtml,
        int $actorUserId,
    ): int {
        $now = now('UTC');
        $storagePath = (string) $profile->persistent_storage_path;
        $payload = json_encode([
            'login_html' => $loginHtml,
            'storage_path' => $storagePath,
            'captured_at_utc' => $now->toIso8601String(),
        ], JSON_THROW_ON_ERROR);

        $aad = $this->buildSnapshotAad(
            profileId: (int) $profile->id,
            routerId: (int) $profile->router_id,
            partnerId: (int) $profile->partner_id,
            kind: 'PRE_OPERATION',
        );
        $encrypted = $this->discovery->encryptBaselineEnvelope($payload, $aad);

        return DB::table('router_page_snapshots')->insertGetId([
            'snapshot_uuid' => (string) Str::uuid(),
            'router_hotspot_profile_id' => (int) $profile->id,
            'snapshot_kind' => 'PRE_OPERATION',
            'encrypted_payload' => $encrypted['encrypted_payload'],
            'payload_sha256' => $encrypted['payload_sha256'],
            'key_ref' => $encrypted['key_ref'],
            'affected_files_json' => json_encode([$storagePath.'/login.html'], JSON_THROW_ON_ERROR),
            'immutable_protected' => true,
            'captured_by_user_id' => $actorUserId,
            'captured_at_utc' => $now,
            'verified_at_utc' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Confirm transport outcomes only from a strict boolean, not truthy wire values.
     *
     * @param  array<array-key, mixed>  $response
     */
    private function transportConfirmed(array $response, string $field): bool
    {
        return ($response[$field] ?? null) === true;
    }

    /**
     * Treat missing or non-text values as unknown; never coerce remote payloads.
     *
     * @param  array<array-key, mixed>  $response
     */
    private function transportText(array $response, string $field): ?string
    {
        $value = $response[$field] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * Normalize independent read-back evidence from the connector. Malformed
     * or missing digests never count toward verified target-file coverage.
     *
     * @param  array<array-key, mixed>  $response
     * @return array<string, string>
     */
    private function readBackHashes(array $response): array
    {
        $files = $response['observed_files'] ?? null;
        if (! is_array($files)) {
            return [];
        }

        $hashes = [];
        foreach ($files as $name => $file) {
            if (! is_string($name) || ! is_array($file)) {
                continue;
            }
            $hash = $file['sha256'] ?? null;
            if (is_string($hash) && preg_match('/^[a-f0-9]{64}$/iD', $hash) === 1) {
                $hashes[$name] = strtolower($hash);
            }
        }

        return $hashes;
    }

    private function buildSnapshotAad(int $profileId, int $routerId, int $partnerId, string $kind): string
    {
        return sprintf('profile:%d|router:%d|partner:%d|kind:%s', $profileId, $routerId, $partnerId, $kind);
    }

    private function readSnapshotHtml(int $snapshotId): ?string
    {
        $snap = DB::table('router_page_snapshots')->where('id', $snapshotId)->first();
        if (! $snap) {
            return null;
        }

        // First try authenticated AES-256-GCM baseline envelope verification
        $envelope = json_decode((string) $snap->encrypted_payload, true);
        if (is_array($envelope) && ($envelope['format'] ?? null) === RouterOsHotspotDiscoveryService::ENVELOPE_FORMAT) {
            try {
                if ((string) $snap->snapshot_kind === 'ORIGINAL_BASELINE') {
                    $verified = $this->verifyBaselineSnapshot($snapshotId);

                    return (string) ($verified['payload']['login_html'] ?? '');
                }

                $profile = DB::table('router_hotspot_profiles')->where('id', (int) $snap->router_hotspot_profile_id)->first();
                if (! $profile) {
                    return null;
                }
                $aad = $this->buildSnapshotAad((int) $profile->id, (int) $profile->router_id, (int) $profile->partner_id, (string) $snap->snapshot_kind);
                $decoded = $this->discovery->decryptAndVerifyBaselineEnvelope(
                    encryptedPayload: (string) $snap->encrypted_payload,
                    expectedPayloadSha256: (string) $snap->payload_sha256,
                    expectedAadContext: $aad,
                );

                return isset($decoded['login_html']) ? (string) $decoded['login_html'] : null;
            } catch (\Throwable) {
                return null;
            }
        }

        // Legacy Crypt::decryptString fallback for pre-upgrade snapshots (still rejects sample HTML for ORIGINAL_BASELINE)
        try {
            $raw = Crypt::decryptString((string) $snap->encrypted_payload);
            if (! hash_equals((string) $snap->payload_sha256, hash('sha256', $raw))) {
                return null;
            }
            $decoded = json_decode($raw, true);
            if (! is_array($decoded) || ! isset($decoded['login_html'])) {
                return null;
            }
            $html = (string) $decoded['login_html'];
            if ((string) $snap->snapshot_kind === 'ORIGINAL_BASELINE') {
                $this->discovery->assertNotSampleHtml($html);
            }

            return $html;
        } catch (\Throwable) {
            return null;
        }
    }
}
