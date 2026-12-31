<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Support\SecretRedactor;
use App\Modules\Routers\Contracts\HotspotDeploymentTransportInterface;
use App\Modules\Routers\Contracts\HotspotDiscoveryTransportInterface;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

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
            // Reject an in-flight discovery if the router was revoked or was
            // reassigned while network I/O took place outside the transaction.
            $currentRouter = DB::table('routers')->where('id', (int) $router->id)->lockForUpdate()->first();
            if ($currentRouter === null || $currentRouter->status !== 'ACTIVE'
                || (int) $currentRouter->partner_id !== (int) $router->partner_id
                || (int) $currentRouter->network_id !== (int) $router->network_id
                || $currentRouter->nas_identifier !== $router->nas_identifier
                || $currentRouter->nas_vpn_ip !== $router->nas_vpn_ip
                || $currentRouter->routeros_generation !== $router->routeros_generation
                || $currentRouter->updated_at !== $router->updated_at) {
                throw new DomainException('HOTSPOT_MANAGEMENT_SCOPE_DENIED: Router enrollment changed during discovery.');
            }
            if ($validated['transport_mode'] === RouterOsApiHotspotDiscoveryTransport::TRANSPORT_MODE) {
                $tunnel = DB::table('vpn_tunnels')->where('router_id', (int) $router->id)->sharedLock()->first();
                if ($tunnel === null || $tunnel->tunnel_subnet_ip !== $router->nas_vpn_ip
                    || ! in_array($tunnel->status, DeviceAvailabilityService::ADMITTED_TUNNEL_STATES, true)) {
                    throw new DomainException('HOTSPOT_MANAGEMENT_SCOPE_DENIED: Management tunnel enrollment changed during discovery.');
                }
            }
            $network = DB::table('networks')->where('id', (int) $router->network_id)->sharedLock()->first();
            $partner = DB::table('partners')->where('id', (int) $router->partner_id)->sharedLock()->first();
            if ($network === null || $partner === null || (int) $network->partner_id !== (int) $router->partner_id
                || $network->status !== 'ACTIVE' || $partner->status !== 'ACTIVE') {
                throw new DomainException('HOTSPOT_MANAGEMENT_SCOPE_DENIED: Network or partner enrollment changed during discovery.');
            }
            $now = now('UTC');
            $existing = DB::table('router_hotspot_profiles')
                ->where('router_id', (int) $router->id)
                ->where('profile_name', $profileName)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                $profileId = (int) $existing->id;
                $this->assertNoUnresolvedDeployment($profileId);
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
        $manifestLogin = null;
        foreach ($files as $file) {
            if (! is_array($file) || ! isset($file['path'], $file['content'], $file['sha256'])) {
                throw new DomainException('CORRUPT_BASELINE_PAYLOAD: File entry inside decrypted ORIGINAL_BASELINE is malformed.');
            }
            $computed = hash('sha256', (string) $file['content']);
            if (! hash_equals($computed, (string) $file['sha256'])) {
                throw new DomainException("BASELINE_HASH_MISMATCH: Decrypted file '{$file['path']}' failed SHA-256 verification.");
            }
            if (strtolower((string) $file['path']) === 'login.html') {
                if ($manifestLogin !== null) {
                    throw new DomainException('CORRUPT_BASELINE_PAYLOAD: Duplicate login.html entry.');
                }
                $manifestLogin = (string) $file['content'];
            }
            $manifest[] = [
                'path' => (string) $file['path'],
                'sha256' => $computed,
                'size_bytes' => strlen((string) $file['content']),
            ];
        }

        if ($manifestLogin === null || $manifestLogin !== $loginHtml) {
            throw new DomainException('BASELINE_HASH_MISMATCH: Baseline login_html is inconsistent with its file entry.');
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

            $this->assertNoUnresolvedDeployment($profileId);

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
            ->selectSub(
                $this->unresolvedDeployments()->select('status')
                    ->whereColumn('router_hotspot_profile_id', 'p.id')->orderByDesc('id')->limit(1),
                'unresolved_deployment_status',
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
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 128) {
            throw new DomainException('Operation idempotency_key must contain 1–128 bytes.');
        }

        if ($this->deploymentTransport !== null && ! app()->runningUnitTests() && DB::connection()->transactionLevel() > 0) {
            throw new DomainException('HOTSPOT_TRANSACTION_CONFLICT: Live device operations require an independent committed journal.');
        }

        // Read the current device outside a database transaction. The preparation
        // transaction rechecks scope, baseline and profile version; activation
        // independently compares the live hashes immediately before writing.
        $existing = DB::table('login_page_deployment_jobs')->useWritePdo()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing !== null) {
            $this->assertReplayScope($existing, $profileId, $op, $payload);

            return ['idempotent_replay' => true, 'job' => $existing, 'profile' => DB::table('router_hotspot_profiles')->where('id', $profileId)->first()];
        }
        if (array_key_exists('observed_live_html', $payload) && $payload['observed_live_html'] !== null) {
            throw new DomainException('UNTRUSTED_LIVE_HTML: Caller-supplied live HTML cannot authorize a router modification.');
        }

        if ($op === 'VERIFY') {
            $pending = $this->unresolvedDeployments($profileId)->orderByDesc('id')->first();
            if ($pending !== null && (
                in_array((string) $pending->status, ['RECOVERY_REQUIRED', 'AWAITING_VERIFICATION', 'FAILED'], true)
                || HotspotJobCrashRecoveryService::isOrphanedInProgressExpired($pending)
            )) {
                return $this->verifyPendingDeployment($actor, $profileId, $pending, $request);
            }
        }

        $preflight = null;
        $preflightProfile = null;
        $preflightRouter = null;
        if ($this->deploymentTransport !== null && $op !== 'VERIFY') {
            $preflightProfile = DB::table('router_hotspot_profiles')->useWritePdo()->where('id', $profileId)->first();
            if ($preflightProfile !== null && (bool) $preflightProfile->consent_recorded
                && $preflightProfile->compatibility_status === 'QUALIFIED'
                && $preflightProfile->server_discovery_verified_at_utc !== null
                && $preflightProfile->original_baseline_snapshot_id !== null
                && ! $this->hasUnresolvedDeployment($profileId)) {
                $preflightRouter = DB::table('routers')->useWritePdo()->where('id', $preflightProfile->router_id)->first();
                if ($preflightRouter !== null && strtoupper((string) $preflightRouter->status) === 'ACTIVE') {
                    try {
                        $preflight = $this->deploymentTransport->readBackVerify($preflightRouter, $preflightProfile, ['login.html', 'wifi-roam-login.html']);
                    } catch (Throwable) {
                        throw new DomainException('PREFLIGHT_READBACK_UNAVAILABLE: Independent pre-operation read-back failed.');
                    }
                }
            }
        }

        try {
            $prepared = DB::transaction(function () use ($actor, $profileId, $op, $payload, $idempotencyKey, $preflight, $preflightProfile, $preflightRouter): array {
                $existingJob = DB::table('login_page_deployment_jobs')
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existingJob) {
                    $this->assertReplayScope($existingJob, $profileId, $op, $payload);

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

                $existingJob = DB::table('login_page_deployment_jobs')->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
                if ($existingJob !== null) {
                    $this->assertReplayScope($existingJob, $profileId, $op, $payload);

                    return ['idempotent_replay' => true, 'job' => $existingJob, 'profile' => $profile];
                }

                $this->assertNoUnresolvedDeployment($profileId);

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

                $baseline = $this->verifyBaselineSnapshot((int) $profile->original_baseline_snapshot_id)['payload'];
                if (($baseline['snapshot_kind'] ?? null) !== 'ORIGINAL_BASELINE'
                    || (int) ($baseline['router_id'] ?? 0) !== (int) $profile->router_id
                    || (int) ($baseline['partner_id'] ?? 0) !== (int) $profile->partner_id
                    || (int) ($baseline['network_id'] ?? 0) !== (int) $profile->network_id
                    || ($baseline['profile_name'] ?? null) !== (string) $profile->profile_name
                    || ($baseline['storage_path'] ?? null) !== (string) $profile->persistent_storage_path) {
                    throw new DomainException('CORRUPT_OR_MISSING_ORIGINAL_BACKUP: Snapshot identity or storage scope does not match this profile.');
                }
                $originalHtml = (string) $baseline['login_html'];
                $originalUnifiedPage = null;
                foreach ($baseline['files'] as $file) {
                    if (strtolower((string) $file['path']) === 'wifi-roam-login.html') {
                        $originalUnifiedPage = (string) $file['content'];
                    }
                }

                // Live mutation must use independently retrieved file bytes, never caller-supplied HTML.
                if (isset($payload['observed_live_html'])) {
                    throw new DomainException('UNTRUSTED_LIVE_HTML: Caller-supplied live HTML cannot authorize a router modification.');
                }
                $observedLiveHtml = null;
                $preOpFiles = [];
                $preOpMissingPaths = [];
                $preOpHashes = [];
                if ($this->deploymentTransport !== null && $op !== 'VERIFY') {
                    if (DB::table('router_hotspot_profiles')->where('router_id', $profile->router_id)
                        ->where('id', '!=', $profileId)->where('persistent_storage_path', $profile->persistent_storage_path)->exists()) {
                        throw new DomainException('SHARED_HOTSPOT_STORAGE: Another known profile uses the same storage path; a scoped mutation is unsafe.');
                    }
                    if ($preflightProfile === null || $preflightRouter === null
                        || $this->profileReadVersion($preflightProfile) !== $this->profileReadVersion($profile)
                        || (int) $preflightRouter->id !== (int) $router->id
                        || (string) $preflightRouter->nas_identifier !== (string) $router->nas_identifier
                        || (string) $preflightRouter->routeros_generation !== (string) $router->routeros_generation) {
                        throw new DomainException('STALE_JOB_CONFLICT: Profile or router changed while pre-operation read-back was being prepared.');
                    }
                    if ($preflight === null || ! $this->transportConfirmed($preflight, 'reachable')) {
                        throw new DomainException('PREFLIGHT_READBACK_UNAVAILABLE: Independent pre-operation read-back is required before staging.');
                    }
                    $loginFile = $this->preflightFileEvidence($preflight, 'login.html');
                    if ($loginFile === null) {
                        throw new DomainException('PREFLIGHT_INTEGRITY_FAILURE: login.html content is required.');
                    }
                    $observedLiveHtml = $loginFile['content'];
                    $preOpFiles[] = $loginFile;
                    $preOpHashes['login.html'] = $loginFile['sha256'];

                    $unifiedFile = $this->preflightFileEvidence($preflight, 'wifi-roam-login.html');
                    if ($unifiedFile === null) {
                        if (! $this->readBackConfirmsMissing($preflight, 'wifi-roam-login.html')) {
                            throw new DomainException('PREFLIGHT_INTEGRITY_FAILURE: Missing file state was not independently established.');
                        }
                        if ($profile->observed_release_id !== null && $op !== 'RESTORE_ORIGINAL') {
                            throw new DomainException('EXTERNAL_DRIFT_DETECTED: Previously managed unified page is missing; repair or requalify before staging.');
                        }

                        $preOpMissingPaths[] = 'wifi-roam-login.html';
                    } else {
                        $preOpFiles[] = $unifiedFile;
                        $preOpHashes['wifi-roam-login.html'] = $unifiedFile['sha256'];
                    }
                    if ($this->patchEngine->detectExternalDrift($observedLiveHtml, $profile->observed_content_hash ?? hash('sha256', $originalHtml))
                        && ! (bool) ($payload['approve_drift_override'] ?? false)) {
                        throw new DomainException('EXTERNAL_DRIFT_DETECTED: Router HotSpot file hash differs from last verified observation. Review diff and provide explicit drift approval before modifying.');
                    }
                    if ($profile->observed_release_id !== null && isset($preOpHashes['wifi-roam-login.html'])) {
                        $observedRelease = DB::table('login_page_releases')->where('id', $profile->observed_release_id)->first();
                        if (! $observedRelease || (! hash_equals(hash('sha256', (string) $observedRelease->rendered_unified_page_html), $preOpHashes['wifi-roam-login.html'])
                            && ! (bool) ($payload['approve_drift_override'] ?? false))) {
                            throw new DomainException('EXTERNAL_DRIFT_DETECTED: Managed unified page differs from the verified release.');
                        }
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
                if ($op !== 'VERIFY' && $this->deploymentTransport !== null) {
                    $preOpSnapshotId = $this->captureEncryptedPreOpSnapshot(
                        profile: $profile,
                        loginHtml: $currentBaseHtml,
                        files: $preOpFiles,
                        missingPaths: $preOpMissingPaths,
                        actorUserId: $actor->id,
                    );
                }

                // Compose exact target files according to LP-05 operation semantics
                $unifiedPageHtml = null;
                $removeTargetPaths = [];
                if ($op === 'RESTORE_ORIGINAL') {
                    $resultingHtml = $originalHtml;
                    $targetReleaseId = null;
                    if ($this->deploymentTransport !== null) {
                        $currentUnifiedHash = $preOpHashes['wifi-roam-login.html'] ?? null;
                        $baselineUnifiedHash = $originalUnifiedPage === null ? null : hash('sha256', $originalUnifiedPage);
                        if ($currentUnifiedHash !== $baselineUnifiedHash) {
                            // Only restore/remove an asset demonstrably managed by this profile.
                            if ($currentUnifiedHash !== null && ! $this->hasVerifiedManagedPageHash($profileId, $currentUnifiedHash)) {
                                throw new DomainException('UNSAFE_ORIGINAL_RESTORE: Cannot establish ownership of changed unified-page asset.');
                            }
                            if ($originalUnifiedPage === null) {
                                $removeTargetPaths[] = 'wifi-roam-login.html';
                            } else {
                                $unifiedPageHtml = $originalUnifiedPage;
                            }
                        }
                    }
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
                    $resultingHtml = $this->patchEngine->applyManagedButtonPatch($currentBaseHtml, $snippet, $anchor);
                    $unifiedPageHtml = (string) $release->rendered_unified_page_html;
                    if ($this->deploymentTransport !== null && $profile->observed_release_id === null
                        && isset($preOpHashes['wifi-roam-login.html'])
                        && ! $this->hasVerifiedManagedPageHash($profileId, $preOpHashes['wifi-roam-login.html'])) {
                        throw new DomainException('MANAGED_PATH_COLLISION: The unified-page filename is already in use by an unowned asset.');
                    }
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

                $affectedPaths = array_merge(array_column($targetFiles, 'relative_path'), $removeTargetPaths);
                $restorePreOpFiles = [];
                foreach ($preOpFiles as $file) {
                    if (in_array($file['relative_path'], $affectedPaths, true)) {
                        $restorePreOpFiles[] = $file;
                    }
                }
                $rollbackRemovePaths = array_values(array_intersect($preOpMissingPaths, $affectedPaths));

                $jobUuid = (string) Str::uuid();
                $leaseOwner = sprintf(
                    'worker:%s:%d:%s',
                    substr((string) (gethostname() ?: 'app'), 0, 64),
                    (int) (getmypid() ?: 0),
                    substr($jobUuid, 0, 8),
                );
                $fencingGeneration = 1;
                $leaseExpiresAt = $now->copy()->addSeconds(HotspotJobCrashRecoveryService::DEFAULT_LEASE_SECONDS);
                $jobId = DB::table('login_page_deployment_jobs')->insertGetId([
                    'job_uuid' => $jobUuid,
                    'idempotency_key' => $idempotencyKey,
                    'batch_uuid' => isset($payload['batch_uuid']) ? (string) $payload['batch_uuid'] : null,
                    'router_hotspot_profile_id' => $profileId,
                    'operation_type' => $op,
                    'target_release_id' => $targetReleaseId,
                    'previous_release_id' => $previousReleaseId,
                    'placement_anchor' => $anchor,
                    'status' => 'IN_PROGRESS',
                    'lease_owner' => $leaseOwner,
                    'lease_expires_at_utc' => $leaseExpiresAt,
                    'fencing_generation' => $fencingGeneration,
                    'phase_checkpoint' => 'PREPARED',
                    'attempt_count' => 1,
                    'diff_preview' => $diffPreview,
                    'target_manifest_json' => json_encode([
                        'request_sha256' => $this->operationRequestHash($op, $payload),
                        'batch_intent_sha256' => $payload['batch_intent_sha256'] ?? null,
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
                        'remove_target_paths' => $removeTargetPaths,
                        'original_baseline_snapshot_id' => (int) $profile->original_baseline_snapshot_id,
                        'pre_operation_snapshot_id' => $preOpSnapshotId,
                        'pre_operation_hashes' => $preOpHashes,
                        'pre_operation_missing_paths' => $preOpMissingPaths,
                        'local_auth_untouched' => true,
                        'radius_accounting_untouched' => true,
                        'app_updater_decoupled' => true,
                    ], JSON_THROW_ON_ERROR),
                    'observed_outcome_json' => json_encode(['verified_by_independent_readback' => false, 'phase' => 'PREPARED'], JSON_THROW_ON_ERROR),
                    'failure_reason' => null,
                    'actor_user_id' => $actor->id,
                    'approved_by_user_id' => $actor->id,
                    'started_at_utc' => $now,
                    'completed_at_utc' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                // The encrypted rollback snapshot and target manifest must commit before a
                // router is allowed to change. A crash leaves an explicit recovery fence.
                DB::table('router_hotspot_profiles')->where('id', $profileId)->update([
                    'pre_operation_snapshot_id' => $preOpSnapshotId,
                    'deployment_status' => 'IN_PROGRESS',
                    'updated_at' => $now,
                ]);

                return ['idempotent_replay' => false, 'execution' => compact('jobId', 'jobUuid', 'leaseOwner', 'fencingGeneration', 'router', 'profile', 'preOpSnapshotId', 'targetReleaseId', 'previousReleaseId', 'anchor', 'buttonVisible', 'resultingHash', 'targetFiles', 'removeTargetPaths', 'affectedPaths', 'restorePreOpFiles', 'rollbackRemovePaths', 'preOpHashes', 'preOpMissingPaths')];
            });

            if ($prepared['idempotent_replay']) {
                return $prepared;
            }

            [
                'jobId' => $jobId,
                'jobUuid' => $jobUuid,
                'leaseOwner' => $leaseOwner,
                'fencingGeneration' => $fencingGeneration,
                'router' => $router,
                'profile' => $profile,
                'preOpSnapshotId' => $preOpSnapshotId,
                'targetReleaseId' => $targetReleaseId,
                'previousReleaseId' => $previousReleaseId,
                'anchor' => $anchor,
                'buttonVisible' => $buttonVisible,
                'resultingHash' => $resultingHash,
                'targetFiles' => $targetFiles,
                'removeTargetPaths' => $removeTargetPaths,
                'affectedPaths' => $affectedPaths,
                'restorePreOpFiles' => $restorePreOpFiles,
                'rollbackRemovePaths' => $rollbackRemovePaths,
                'preOpHashes' => $preOpHashes,
                'preOpMissingPaths' => $preOpMissingPaths,
            ] = $prepared['execution'];

            // Execute staged transfer -> activation -> independent read-back verification (LP-04, LP-05)
            $verifiedByReadBack = false;
            $transportMode = 'NO_LIVE_TRANSPORT_BOUND';
            $stageRef = null;
            $readBackObservedHashes = [];
            $rollbackAttempted = false;
            $rollbackSucceeded = null;
            $externalDrift = false;
            $failureReason = null;

            try {
                if ($this->deploymentTransport === null) {
                    // Desired state recorded; observed state is NEVER promoted without real read-back verification
                    $jobStatus = 'AWAITING_VERIFICATION';
                    $deploymentStatus = 'AWAITING_VERIFICATION';
                    $observedReleaseId = $previousReleaseId;
                    $observedHash = $profile->observed_content_hash;
                } elseif ($op === 'VERIFY') {
                    $this->advanceJobCheckpoint($jobId, $fencingGeneration, $leaseOwner, 'VERIFYING');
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
                    $this->advanceJobCheckpoint($jobId, $fencingGeneration, $leaseOwner, 'STAGING');
                    $stage = $this->deploymentTransport->stageAssets($router, $profile, $targetFiles);
                    $transportMode = $this->transportText($stage, 'transport_mode') ?? 'UNKNOWN';
                    $stageRef = $this->transportText($stage, 'stage_ref');

                    $stageIntegrity = $this->stageMatchesTargetFiles($stage, $targetFiles);

                    if (! $this->transportConfirmed($stage, 'staged') || $stageRef === null || ! $stageIntegrity) {
                        $jobStatus = 'FAILED';
                        $deploymentStatus = 'FAILED';
                        $observedReleaseId = $previousReleaseId;
                        $observedHash = $profile->observed_content_hash;
                        $failureReason = $this->transportConfirmed($stage, 'staged') && $stageRef !== null && ! $stageIntegrity
                            ? 'STAGING_INTEGRITY_FAILURE: Staged file hashes are missing or mismatch.'
                            : 'STAGING_TRANSFER_INTERRUPTED: '.($this->transportText($stage, 'error') ?? 'Unable to stage HotSpot files.');
                    } else {
                        $this->advanceJobCheckpoint($jobId, $fencingGeneration, $leaseOwner, 'ACTIVATING');
                        $activate = $this->deploymentTransport->activateStagedAssets($router, $profile, $stageRef, $targetFiles, $removeTargetPaths, $preOpHashes, $preOpMissingPaths);
                        if (! $this->transportConfirmed($activate, 'activated')) {
                            if ($this->transportConfirmed($activate, 'precondition_failed')) {
                                // No live write was authorized. Never overwrite a concurrent external edit with rollback.
                                $externalDrift = true;
                                $deploymentStatus = 'EXTERNAL_DRIFT';
                            } else {
                                $this->advanceJobCheckpoint($jobId, $fencingGeneration, $leaseOwner, 'ROLLING_BACK');
                                $rollbackAttempted = true;
                                $rollbackSucceeded = $this->restoreAndVerify($router, $profile, $restorePreOpFiles, $rollbackRemovePaths);
                                $deploymentStatus = $rollbackSucceeded ? 'FAILED' : 'ROLLBACK_PENDING';
                            }
                            $jobStatus = 'FAILED';
                            $observedReleaseId = $previousReleaseId;
                            $observedHash = $profile->observed_content_hash;
                            $failureReason = $externalDrift
                                ? 'ACTIVATION_PRECONDITION_FAILED: Device changed; no mutation or rollback authorized.'
                                : 'ACTIVATION_FAILED: '.($this->transportText($activate, 'error') ?? 'Activation failed; inspect independently verified rollback result.');
                        } else {
                            $this->advanceJobCheckpoint($jobId, $fencingGeneration, $leaseOwner, 'VERIFYING');
                            $expectedPaths = $affectedPaths;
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

                                foreach ($removeTargetPaths as $path) {
                                    $allMatched = $allMatched && $this->readBackConfirmsMissing($readBack, $path);
                                }
                                if (! $allMatched) {
                                    $this->advanceJobCheckpoint($jobId, $fencingGeneration, $leaseOwner, 'ROLLING_BACK');
                                    $rollbackAttempted = true;
                                    $rollbackSucceeded = $this->restoreAndVerify($router, $profile, $restorePreOpFiles, $rollbackRemovePaths);
                                    $jobStatus = 'FAILED';
                                    $deploymentStatus = $rollbackSucceeded ? 'FAILED' : 'ROLLBACK_PENDING';
                                    $observedReleaseId = $previousReleaseId;
                                    $observedHash = $profile->observed_content_hash;
                                    $failureReason = 'READBACK_HASH_MISMATCH: Independent read-back did not match target; inspect independently verified rollback result.';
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
            } catch (Throwable $e) {
                if ($e instanceof DomainException && str_starts_with($e->getMessage(), 'STALE_JOB_CONFLICT:')) {
                    throw $e;
                }
                // A transport exception cannot establish whether an activation happened.
                // Do not replay writes or promote observed state from an ambiguous outcome.
                Log::warning('HotSpot operation ended without independent outcome evidence.', [
                    'job_uuid' => $jobUuid,
                    'exception_type' => $e::class,
                ]);
                $verifiedByReadBack = false;
                $jobStatus = $op === 'VERIFY' ? 'AWAITING_VERIFICATION' : 'RECOVERY_REQUIRED';
                $deploymentStatus = $op === 'VERIFY' ? 'AWAITING_VERIFICATION' : 'ROLLBACK_PENDING';
                $observedReleaseId = $previousReleaseId;
                $observedHash = $profile->observed_content_hash;
                $failureReason = 'TRANSPORT_OUTCOME_UNKNOWN: Inspect the durable journal and independently reconcile device files; automatic mutation is blocked.';
            }

            return DB::transaction(function () use (
                $actor, $profileId, $op, $request, $jobUuid, $jobId, $leaseOwner, $fencingGeneration, $profile, $preOpSnapshotId,
                $targetReleaseId, $observedReleaseId, $observedHash, $verifiedByReadBack, $anchor,
                $buttonVisible, $deploymentStatus, $externalDrift, $failureReason, $jobStatus,
                $transportMode, $stageRef, $readBackObservedHashes, $rollbackAttempted, $rollbackSucceeded,
                $resultingHash,
            ): array {
                $locked = DB::table('router_hotspot_profiles')->where('id', $profileId)->lockForUpdate()->first();
                $job = DB::table('login_page_deployment_jobs')->where('id', $jobId)->lockForUpdate()->first();
                $fencedOut = $job !== null && (
                    (property_exists($job, 'fencing_generation') && (int) ($job->fencing_generation ?? 1) !== $fencingGeneration)
                    || (property_exists($job, 'lease_owner') && $job->lease_owner !== null && (string) $job->lease_owner !== $leaseOwner)
                );
                if ($locked === null || $job === null || (string) $job->status !== 'IN_PROGRESS' || $fencedOut) {
                    throw new DomainException('STALE_JOB_CONFLICT: The prepared deployment lease was fenced or is no longer the active journal.');
                }
                $now = now('UTC');
                DB::table('login_page_deployment_jobs')->where('id', $jobId)->update([
                    'status' => $jobStatus,
                    'lease_expires_at_utc' => null,
                    'phase_checkpoint' => $jobStatus,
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
                    'completed_at_utc' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('router_hotspot_profiles')->where('id', $profileId)->update([
                    'pre_operation_snapshot_id' => $preOpSnapshotId,
                    'desired_release_id' => $targetReleaseId,
                    'observed_release_id' => $observedReleaseId,
                    'observed_content_hash' => $observedHash,
                    'observed_installed_path' => $verifiedByReadBack
                        ? (($observedReleaseId === null) ? null : ((string) $profile->persistent_storage_path.'/wifi-roam-login.html'))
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
                    $this->assertReplayScope($existingJob, $profileId, $op, $payload);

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
     * Halts remaining targets until the canary is independently verified; never trusts caller verification booleans.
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
        $maxBatch = max(1, min(100, (int) config('wifi_roam.hotspot_management.max_batch_profiles', HotspotRolloutPolicy::DEFAULT_MAX_BATCH_PROFILES)));
        $profileIds = HotspotRolloutPolicy::validateAndNormalizeTargets($profileIds, $maxBatch);

        $batchUuid = (string) Str::uuid();
        // The first target uses a batch-wide key independent of its profile ID.
        // All retries must carry the same release and ordered target list.
        // SHA-256 keeps derived keys inside the 128-byte database boundary.
        $keyPrefix = 'lp:batch:'.hash('sha256', $idempotencyKey);
        $intentHash = hash('sha256', json_encode([$releaseId, $profileIds], JSON_THROW_ON_ERROR));
        $legacyPrefix = strtr($idempotencyKey, ['!' => '!!', '%' => '!%', '_' => '!_']).':target:%';
        $results = [];
        $succeeded = 0;
        $awaitingVerification = 0;
        $skippedOrFailed = 0;
        $canaryHalted = false;
        $canaryStatus = null;
        $rolloutHalted = false;
        $haltTriggerStatus = null;
        $haltTriggerProfileId = null;

        foreach ($profileIds as $idx => $profileId) {
            if ($canaryHalted || $rolloutHalted) {
                $skippedOrFailed++;
                $haltedStatus = HotspotRolloutPolicy::haltedTargetStatus($canaryHalted, $canaryHalted ? $canaryStatus : $haltTriggerStatus);
                $results[] = [
                    'profile_id' => $profileId,
                    'canary' => false,
                    'status' => $haltedStatus,
                    'job_uuid' => null,
                    'error' => $canaryHalted
                        ? 'Rollout halted until the canary is independently verified.'
                        : "Rollout halted after target profile #{$haltTriggerProfileId} ended in {$haltTriggerStatus}; no further devices were mutated.",
                ];

                continue;
            }

            try {
                if ($idx === 0 && DB::table('login_page_deployment_jobs')->useWritePdo()
                    ->whereRaw("idempotency_key LIKE ? ESCAPE '!'", [$legacyPrefix])->exists()) {
                    // Older batches did not persist the complete ordered intent.
                    // Never replay them as new physical operations implicitly.
                    throw new DomainException('LEGACY_BATCH_REVIEW_REQUIRED: Review existing deployment history before starting a new rollout.');
                }
                $res = $this->executeOperation(
                    actor: $actor,
                    profileId: $profileId,
                    operationType: 'ADD',
                    payload: [
                        'release_id' => $releaseId,
                        'idempotency_key' => $keyPrefix.($idx === 0 ? ':canary' : ':target:'.$profileId),
                        'batch_uuid' => $batchUuid,
                        'batch_intent_sha256' => $intentHash,
                    ],
                    request: $request,
                );
                $status = (string) ($res['job']->status ?? 'UNKNOWN');
                $targetError = $res['job']->failure_reason ?? null;
                if ($idx === 0) {
                    // A retry resumes the original rollout rather than reporting
                    // a fresh UUID unrelated to the already committed canary.
                    $persistedBatchUuid = $res['job']->batch_uuid ?? null;
                    if (is_string($persistedBatchUuid) && $persistedBatchUuid !== '') {
                        $batchUuid = $persistedBatchUuid;
                    }
                }
                // Historical job success must never be returned as current
                // COMPLETE_VERIFIED without fresh evidence for every replay.
                if (($res['idempotent_replay'] ?? false) === true && $status === 'INSTALLED_AND_VERIFIED'
                    && (($res['job']->batch_uuid ?? null) !== $batchUuid
                        || ! $this->batchTargetReplayStillVerified($profileId, $releaseId, $res['job']))) {
                    $status = 'AWAITING_VERIFICATION';
                    $targetError = 'BATCH_TARGET_REVERIFICATION_REQUIRED: Current files or scope do not match the previously verified rollout.';
                }
                if ($idx === 0) {
                    $canaryStatus = $status;
                }
                if ($status === 'INSTALLED_AND_VERIFIED') {
                    $succeeded++;
                } elseif ($status === 'AWAITING_VERIFICATION') {
                    $awaitingVerification++;
                    if (count($profileIds) > ($idx + 1)) {
                        $rolloutHalted = true;
                        $haltTriggerStatus = $status;
                        $haltTriggerProfileId = $profileId;
                        if ($idx === 0) {
                            $canaryHalted = true;
                        }
                    }
                } else {
                    $skippedOrFailed++;
                    $rolloutHalted = true;
                    $haltTriggerStatus = $status;
                    $haltTriggerProfileId = $profileId;
                    if ($idx === 0) {
                        $canaryHalted = true;
                    }
                }
                $results[] = [
                    'profile_id' => $profileId,
                    'canary' => $idx === 0,
                    'status' => $status,
                    'job_uuid' => $res['job']->job_uuid ?? null,
                    'error' => $targetError,
                ];
            } catch (DomainException $e) {
                $skippedOrFailed++;
                $rolloutHalted = true;
                $haltTriggerStatus = 'SKIPPED_OR_BLOCKED';
                $haltTriggerProfileId = $profileId;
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
            $canaryHalted && $canaryStatus === 'AWAITING_VERIFICATION' => 'AWAITING_DEVICE_VERIFICATION',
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
            'rollout_halted' => $rolloutHalted,
            'halt_trigger_profile_id' => $haltTriggerProfileId,
            'max_batch_profiles' => $maxBatch,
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
     * A historical installed job cannot authorize a resumed rollout. Read both
     * files again without staging or rewriting anything, and ensure that the
     * authoritative profile has not changed while the remote read was running.
     */
    private function batchTargetReplayStillVerified(int $profileId, int $releaseId, object $job): bool
    {
        $profile = DB::table('router_hotspot_profiles')->useWritePdo()->where('id', $profileId)->first();
        $router = $profile === null ? null : DB::table('routers')->useWritePdo()->where('id', $profile->router_id)->first();
        $manifest = json_decode((string) $job->target_manifest_json, true);
        $outcome = json_decode((string) $job->observed_outcome_json, true);

        if ($profile === null || $router === null || $this->deploymentTransport === null
            || (string) $router->status !== 'ACTIVE'
            || (int) $router->network_id !== (int) $profile->network_id
            || (int) $router->partner_id !== (int) $profile->partner_id
            || ! (bool) $profile->consent_recorded || $profile->compatibility_status !== 'QUALIFIED'
            || $profile->server_discovery_verified_at_utc === null
            || (int) $profile->desired_release_id !== $releaseId || (int) $profile->observed_release_id !== $releaseId
            || (string) $profile->deployment_status !== 'INSTALLED_AND_VERIFIED'
            || (bool) $profile->external_drift_detected
            || ! is_array($manifest) || ! is_array($outcome)
            || ($outcome['verified_by_independent_readback'] ?? null) !== true
            || ($manifest['router_id'] ?? null) !== (int) $router->id
            || ($manifest['profile_name'] ?? null) !== (string) $profile->profile_name
            || ($manifest['persistent_storage_path'] ?? null) !== (string) $profile->persistent_storage_path
            || ($manifest['original_baseline_snapshot_id'] ?? null) !== (int) $profile->original_baseline_snapshot_id
            || ($manifest['resulting_sha256'] ?? null) !== (string) $profile->observed_content_hash
            || $this->hasUnresolvedDeployment($profileId)) {
            return false;
        }

        $targets = $manifest['target_files'] ?? null;
        if (! is_array($targets) || count($targets) !== 2) {
            return false;
        }
        $expected = [];
        foreach ($targets as $file) {
            if (! is_array($file) || ! in_array($file['relative_path'] ?? null, ['login.html', 'wifi-roam-login.html'], true)
                || ! is_string($file['sha256'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $file['sha256']) !== 1) {
                return false;
            }
            $expected[$file['relative_path']] = $file['sha256'];
        }
        if (! isset($expected['login.html'], $expected['wifi-roam-login.html'])
            || ! hash_equals((string) $profile->observed_content_hash, $expected['login.html'])) {
            return false;
        }

        try {
            $readBack = $this->deploymentTransport->readBackVerify($router, $profile, array_keys($expected));
            if (! $this->transportConfirmed($readBack, 'reachable')) {
                return false;
            }
            $observed = $this->readBackHashes($readBack);
            foreach ($expected as $path => $hash) {
                if (! isset($observed[$path]) || ! hash_equals($hash, $observed[$path])) {
                    return false;
                }
            }
        } catch (Throwable) {
            return false;
        }

        // Check current rows after the remote read. No device lock or continuous
        // availability is implied; this is point-in-time rollout evidence.
        $current = DB::table('router_hotspot_profiles')->useWritePdo()->where('id', $profileId)->first();
        $currentRouter = DB::table('routers')->useWritePdo()->where('id', $router->id)->first();

        return $current !== null && $currentRouter !== null
            && $this->profileReadVersion($current) === $this->profileReadVersion($profile)
            && ! (bool) $current->external_drift_detected
            && (string) $currentRouter->status === 'ACTIVE'
            && (int) $currentRouter->network_id === (int) $router->network_id
            && (int) $currentRouter->partner_id === (int) $router->partner_id
            && (string) $currentRouter->nas_identifier === (string) $router->nas_identifier
            && (string) $currentRouter->nas_vpn_ip === (string) $router->nas_vpn_ip
            && ! $this->hasUnresolvedDeployment($profileId);
    }

    /**
     * Always query the database again; deployment state can change during a remote read.
     *
     * @phpstan-impure
     */
    private function hasUnresolvedDeployment(int $profileId): bool
    {
        return $this->unresolvedDeployments($profileId)->exists();
    }

    private function unresolvedDeployments(?int $profileId = null): Builder
    {
        return DB::table('login_page_deployment_jobs')
            ->when($profileId !== null, fn ($query) => $query->where('router_hotspot_profile_id', $profileId))
            ->where(function ($query): void {
                $query->whereIn('status', ['IN_PROGRESS', 'RECOVERY_REQUIRED'])
                    ->orWhere(function ($pending): void {
                        $pending->where('status', 'AWAITING_VERIFICATION')
                            ->where('failure_reason', 'like', 'READBACK_TIMEOUT_OR_UNREACHABLE:%');
                    })
                    ->orWhere(function ($failed): void {
                        $failed->where('status', 'FAILED')
                            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(observed_outcome_json, '$.rollback_succeeded')) = 'false'");
                    });
            });
    }

    private function assertNoUnresolvedDeployment(int $profileId): void
    {
        // Locking read is required under MariaDB REPEATABLE READ after waiting for the profile lock.
        if ($this->unresolvedDeployments($profileId)->lockForUpdate()->first(['id']) !== null) {
            throw new DomainException('HOTSPOT_RECOVERY_REQUIRED: An earlier deployment is unresolved; do not modify or requalify until device state is independently reconciled.');
        }
    }

    /** @return array<string, mixed> */
    private function profileReadVersion(object $profile): array
    {
        return array_intersect_key((array) $profile, array_flip([
            'id', 'router_id', 'partner_id', 'network_id', 'profile_name', 'persistent_storage_path',
            'routeros_version', 'local_auth_mode', 'consent_recorded', 'compatibility_status',
            'server_discovery_verified_at_utc', 'original_baseline_snapshot_id', 'pre_operation_snapshot_id',
            'desired_release_id', 'observed_release_id', 'observed_content_hash', 'placement_anchor',
            'button_visible', 'deployment_status', 'updated_at',
        ]));
    }

    /**
     * Read-only reconciliation for a returned operation whose outcome was
     * uncertain. Only the complete prepared target may promote observed
     * state; a partial or unchanged result stays fenced. An IN_PROGRESS
     * journal (possibly still executing) is never taken over automatically.
     *
     * @return array<string, mixed>
     */
    private function verifyPendingDeployment(User $actor, int $profileId, object $pending, ?Request $request): array
    {
        $profile = DB::table('router_hotspot_profiles')->useWritePdo()->where('id', $profileId)->first();
        $router = $profile === null ? null : DB::table('routers')->useWritePdo()->where('id', $profile->router_id)->first();
        $manifest = json_decode((string) $pending->target_manifest_json, true);
        if ($profile === null || $router === null || $this->deploymentTransport === null
            || strtoupper((string) $router->status) !== 'ACTIVE'
            || ! (bool) $profile->consent_recorded || $profile->compatibility_status !== 'QUALIFIED'
            || $profile->server_discovery_verified_at_utc === null
            || ! is_array($manifest) || ($manifest['router_id'] ?? null) !== (int) $router->id
            || ($manifest['profile_name'] ?? null) !== (string) $profile->profile_name
            || ($manifest['persistent_storage_path'] ?? null) !== (string) $profile->persistent_storage_path
            || ($manifest['original_baseline_snapshot_id'] ?? null) !== (int) $profile->original_baseline_snapshot_id
            || ! isset($manifest['pre_operation_snapshot_id'])
            || (int) $manifest['pre_operation_snapshot_id'] !== (int) $profile->pre_operation_snapshot_id) {
            throw new DomainException('HOTSPOT_RECOVERY_REQUIRED: Qualified live transport and the original prepared scope are required.');
        }

        if (! DB::table('router_page_snapshots')->where('id', (int) $manifest['pre_operation_snapshot_id'])
            ->where('router_hotspot_profile_id', $profileId)->where('snapshot_kind', 'PRE_OPERATION')->whereNotNull('verified_at_utc')->exists()) {
            throw new DomainException('HOTSPOT_RECOVERY_REQUIRED: The verified pre-operation backup is missing.');
        }

        $hashes = $manifest['pre_operation_hashes'] ?? null;
        $missing = $manifest['pre_operation_missing_paths'] ?? null;
        $targets = $manifest['target_files'] ?? null;
        $remove = $manifest['remove_target_paths'] ?? null;
        if (! is_array($hashes) || ! is_array($missing) || ! is_array($targets) || ! is_array($remove)) {
            throw new DomainException('HOTSPOT_RECOVERY_REQUIRED: Prepared file manifest is incomplete.');
        }
        foreach ($targets as $target) {
            if (! is_array($target) || ! in_array($target['relative_path'] ?? null, ['login.html', 'wifi-roam-login.html'], true)
                || ! is_string($target['sha256'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $target['sha256']) !== 1) {
                throw new DomainException('HOTSPOT_RECOVERY_REQUIRED: Prepared target file manifest is invalid.');
            }
            $hashes[$target['relative_path']] = $target['sha256'];
            $missing = array_values(array_diff($missing, [$target['relative_path']]));
        }
        foreach ($remove as $path) {
            if ($path !== 'wifi-roam-login.html') {
                throw new DomainException('HOTSPOT_RECOVERY_REQUIRED: Invalid removal manifest.');
            }
            unset($hashes[$path]);
            $missing[] = $path;
        }
        if (array_diff(array_keys($hashes), ['login.html', 'wifi-roam-login.html']) !== []
            || array_diff($missing, ['wifi-roam-login.html']) !== []
            || ! isset($hashes['login.html']) || ($manifest['resulting_sha256'] ?? null) !== $hashes['login.html']
            || (! isset($hashes['wifi-roam-login.html']) && ! in_array('wifi-roam-login.html', $missing, true))
            || array_intersect(array_keys($hashes), $missing) !== []) {
            throw new DomainException('HOTSPOT_RECOVERY_REQUIRED: Complete expected state was not established.');
        }

        try {
            $readBack = $this->deploymentTransport->readBackVerify($router, $profile, ['login.html', 'wifi-roam-login.html']);
        } catch (Throwable) {
            throw new DomainException('HOTSPOT_RECOVERY_REQUIRED: Independent pending deployment read-back failed.');
        }
        $observed = $this->readBackHashes($readBack);
        if (! $this->transportConfirmed($readBack, 'reachable')) {
            throw new DomainException('HOTSPOT_RECOVERY_REQUIRED: Device remains unreachable; no write was attempted.');
        }
        foreach ($hashes as $path => $hash) {
            if (! is_string($hash) || ! isset($observed[$path]) || ! hash_equals($hash, $observed[$path])) {
                throw new DomainException('HOTSPOT_RECOVERY_REQUIRED: Live files do not completely match the prepared target; no write was attempted.');
            }
        }
        foreach ($missing as $path) {
            if (! $this->readBackConfirmsMissing($readBack, $path)) {
                throw new DomainException('HOTSPOT_RECOVERY_REQUIRED: Expected absence could not be verified; no write was attempted.');
            }
        }

        return DB::transaction(function () use ($actor, $profileId, $profile, $pending, $manifest, $hashes, $observed, $readBack, $request): array {
            $locked = DB::table('router_hotspot_profiles')->where('id', $profileId)->lockForUpdate()->first();
            $job = $this->unresolvedDeployments($profileId)->where('id', $pending->id)->lockForUpdate()->first();
            $fencingChanged = $job !== null
                && property_exists($job, 'fencing_generation')
                && property_exists($pending, 'fencing_generation')
                && (int) ($job->fencing_generation ?? 1) !== (int) ($pending->fencing_generation ?? 1);
            if ($locked === null || $job === null || (string) $job->status !== (string) $pending->status
                || $fencingChanged
                || $this->profileReadVersion($locked) !== $this->profileReadVersion($profile)) {
                throw new DomainException('STALE_JOB_CONFLICT: Pending deployment changed during verification.');
            }

            $releaseId = $job->target_release_id !== null ? (int) $job->target_release_id : null;
            $status = $releaseId === null ? 'RESTORED_AND_VERIFIED' : 'INSTALLED_AND_VERIFIED';
            $now = now('UTC');
            DB::table('login_page_deployment_jobs')->where('id', $job->id)->update([
                'status' => $status,
                'fencing_generation' => ((int) ($job->fencing_generation ?? 1)) + 1,
                'lease_owner' => null,
                'lease_expires_at_utc' => null,
                'phase_checkpoint' => 'RECONCILED_VERIFIED',
                'observed_outcome_json' => json_encode([
                    'verified_by_independent_readback' => true,
                    'reconciled_after_pending_outcome' => true,
                    'transport_mode' => $this->transportText($readBack, 'transport_mode'),
                    'observed_release_id' => $releaseId,
                    'observed_content_hash' => $hashes['login.html'],
                    'observed_file_hashes' => $observed,
                ], JSON_THROW_ON_ERROR),
                'failure_reason' => null,
                'completed_at_utc' => $now,
                'updated_at' => $now,
            ]);
            DB::table('router_hotspot_profiles')->where('id', $profileId)->update([
                'desired_release_id' => $releaseId,
                'observed_release_id' => $releaseId,
                'observed_content_hash' => $hashes['login.html'],
                'observed_installed_path' => $releaseId === null ? null : (string) $locked->persistent_storage_path.'/wifi-roam-login.html',
                'placement_anchor' => (string) $job->placement_anchor,
                'button_visible' => (bool) ($manifest['button_visible'] ?? false),
                'deployment_status' => $status,
                'external_drift_detected' => false,
                'last_verified_at_utc' => $now,
                'last_error_summary' => null,
                'updated_at' => $now,
            ]);
            $this->audit->record(
                action: 'hotspot_page.pending_deployment_verified',
                actorUserId: $actor->id,
                actorRole: 'admin',
                partnerId: (int) $locked->partner_id,
                targetType: 'login_page_deployment_job',
                targetId: (string) $job->job_uuid,
                reasonCode: $status,
                metadata: ['profile_id' => $profileId, 'verified_by_independent_readback' => true],
                request: $request,
            );

            return [
                'idempotent_replay' => false,
                'job' => DB::table('login_page_deployment_jobs')->where('id', $job->id)->first(),
                'profile' => DB::table('router_hotspot_profiles')->where('id', $profileId)->first(),
                'resulting_sha256' => $hashes['login.html'],
            ];
        });
    }

    /**
     * Advance phase checkpoint and renew lease strictly for the active fencing generation & owner.
     * Throws STALE_JOB_CONFLICT if the job was fenced out by crash recovery while running.
     */
    private function advanceJobCheckpoint(int $jobId, int $fencingGeneration, string $leaseOwner, string $phase): void
    {
        $now = now('UTC');
        $updated = DB::table('login_page_deployment_jobs')
            ->where('id', $jobId)
            ->where('status', 'IN_PROGRESS')
            ->where('fencing_generation', $fencingGeneration)
            ->where('lease_owner', $leaseOwner)
            ->update([
                'phase_checkpoint' => $phase,
                'lease_expires_at_utc' => $now->copy()->addSeconds(HotspotJobCrashRecoveryService::DEFAULT_LEASE_SECONDS),
                'updated_at' => $now,
            ]);

        if ($updated !== 1) {
            throw new DomainException('STALE_JOB_CONFLICT: Active deployment lease was fenced before phase '.$phase.'.');
        }
    }

    /** @param array<string, mixed> $payload */
    private function operationRequestHash(string $op, array $payload): string
    {
        // Batch UUID is newly generated on every batch retry; it is not mutation intent.
        unset($payload['idempotency_key'], $payload['batch_uuid'], $payload['operation_type']);
        ksort($payload);

        return hash('sha256', json_encode([$op, $payload], JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $payload */
    private function assertReplayScope(object $job, int $profileId, string $op, array $payload): void
    {
        $manifest = json_decode((string) $job->target_manifest_json, true);
        $requestHash = is_array($manifest) ? ($manifest['request_sha256'] ?? null) : null;
        if (is_string($requestHash) && ! hash_equals($requestHash, $this->operationRequestHash($op, $payload))) {
            throw new DomainException('STALE_JOB_CONFLICT: Idempotency key already belongs to different operation parameters.');
        }

        if ((int) $job->router_hotspot_profile_id !== $profileId || (string) $job->operation_type !== $op
            || (isset($payload['release_id']) && in_array($op, ['ADD', 'UPDATE'], true) && (int) $job->target_release_id !== (int) $payload['release_id'])) {
            throw new DomainException('STALE_JOB_CONFLICT: Idempotency key already belongs to a different operation.');
        }
    }

    private function isDuplicateKeyException(QueryException $e): bool
    {
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $e instanceof UniqueConstraintViolationException || $driverCode === 1062;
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
            'schema_version' => RouterOsHotspotDiscoveryService::BINARY_SNAPSHOT_SCHEMA,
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
            'login_html_b64' => base64_encode($validatedDiscovery['login_html']),
            'files' => $this->discovery->encodeSnapshotFiles($validatedDiscovery['files']),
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

    /**
     * @param  list<array{relative_path: string, content: string, sha256: string}>  $files
     * @param  list<string>  $missingPaths
     */
    private function captureEncryptedPreOpSnapshot(
        object $profile,
        string $loginHtml,
        array $files,
        array $missingPaths,
        int $actorUserId,
    ): int {
        $now = now('UTC');
        $storagePath = (string) $profile->persistent_storage_path;
        $payload = json_encode([
            'schema_version' => RouterOsHotspotDiscoveryService::BINARY_SNAPSHOT_SCHEMA,
            'login_html_b64' => base64_encode($loginHtml),
            'files' => $this->discovery->encodeSnapshotFiles($files),
            'missing_paths' => $missingPaths,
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

        $snapshotId = DB::table('router_page_snapshots')->insertGetId([
            'snapshot_uuid' => (string) Str::uuid(),
            'router_hotspot_profile_id' => (int) $profile->id,
            'snapshot_kind' => 'PRE_OPERATION',
            'encrypted_payload' => $encrypted['encrypted_payload'],
            'payload_sha256' => $encrypted['payload_sha256'],
            'key_ref' => $encrypted['key_ref'],
            'affected_files_json' => json_encode(array_map(static fn (array $file): string => $storagePath.'/'.$file['relative_path'], $files), JSON_THROW_ON_ERROR),
            'immutable_protected' => true,
            'captured_by_user_id' => $actorUserId,
            'captured_at_utc' => $now,
            'verified_at_utc' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $saved = DB::table('router_page_snapshots')->where('id', $snapshotId)->first();
        if (! $saved) {
            throw new DomainException('PRE_OPERATION_BACKUP_FAILED: Snapshot could not be read back.');
        }
        $decoded = $this->discovery->decryptAndVerifyBaselineEnvelope((string) $saved->encrypted_payload, (string) $saved->payload_sha256, $aad);
        if (($decoded['files'] ?? null) !== $files || ($decoded['missing_paths'] ?? null) !== $missingPaths
            || ($decoded['login_html'] ?? null) !== $loginHtml || ($decoded['storage_path'] ?? null) !== $storagePath) {
            throw new DomainException('PRE_OPERATION_BACKUP_FAILED: Snapshot read-back failed integrity verification.');
        }
        DB::table('router_page_snapshots')->where('id', $snapshotId)->update(['verified_at_utc' => $now]);

        return $snapshotId;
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
     * Validate connector evidence at runtime before capturing a pre-operation backup.
     *
     * @param  array<array-key, mixed>  $response
     * @return array{relative_path: string, content: string, sha256: string}|null
     */
    private function preflightFileEvidence(array $response, string $path): ?array
    {
        $files = $response['observed_files'] ?? null;
        $missing = $response['missing_paths'] ?? null;
        if (! is_array($files) || ! is_array($missing)) {
            throw new DomainException('PREFLIGHT_INTEGRITY_FAILURE: File evidence is missing or malformed.');
        }
        if (! array_key_exists($path, $files)) {
            return null;
        }

        $file = $files[$path];
        $content = is_array($file) ? ($file['content'] ?? null) : null;
        $hash = is_array($file) ? ($file['sha256'] ?? null) : null;
        if (! is_string($content) || ! is_string($hash) || ! hash_equals(hash('sha256', $content), strtolower($hash))) {
            throw new DomainException('PREFLIGHT_INTEGRITY_FAILURE: Missing or inconsistent pre-operation file content.');
        }
        if (in_array($path, $missing, true)) {
            throw new DomainException('PREFLIGHT_INTEGRITY_FAILURE: Contradictory file evidence.');
        }

        return ['relative_path' => $path, 'content' => $content, 'sha256' => strtolower($hash)];
    }

    /**
     * Require matching hashes for all targets before authorizing activation.
     *
     * @param  array<array-key, mixed>  $stage
     * @param  list<array{relative_path: string, content: string, sha256: string}>  $targetFiles
     */
    private function stageMatchesTargetFiles(array $stage, array $targetFiles): bool
    {
        $stagedHashes = $stage['staged_hashes'] ?? null;
        if (! is_array($stagedHashes)) {
            return false;
        }
        foreach ($targetFiles as $targetFile) {
            $stageHash = $stagedHashes[$targetFile['relative_path']] ?? null;
            if (! is_string($stageHash) || ! hash_equals($targetFile['sha256'], strtolower($stageHash))) {
                return false;
            }
        }

        return true;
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
        $missing = is_array($response['missing_paths'] ?? null) ? $response['missing_paths'] : [];
        foreach ($files as $name => $file) {
            if (! is_string($name) || ! is_array($file) || in_array($name, $missing, true)) {
                continue;
            }
            $hash = $file['sha256'] ?? null;
            if (is_string($hash) && preg_match('/^[a-f0-9]{64}$/iD', $hash) === 1
                && (! array_key_exists('content', $file) || (is_string($file['content']) && hash_equals(hash('sha256', $file['content']), strtolower($hash))))) {
                $hashes[$name] = strtolower($hash);
            }
        }

        return $hashes;
    }

    /** @param array<string, mixed> $readBack */
    private function readBackConfirmsMissing(array $readBack, string $path): bool
    {
        $missing = $readBack['missing_paths'] ?? null;
        $files = $readBack['observed_files'] ?? null;

        return $this->transportConfirmed($readBack, 'reachable') && is_array($missing) && is_array($files)
            && in_array($path, $missing, true) && ! array_key_exists($path, $files);
    }

    private function hasVerifiedManagedPageHash(int $profileId, string $hash): bool
    {
        $last = DB::table('login_page_deployment_jobs')->where('router_hotspot_profile_id', $profileId)
            ->where('status', 'INSTALLED_AND_VERIFIED')
            ->whereIn('operation_type', ['ADD', 'UPDATE', 'MOVE', 'HIDE', 'SHOW', 'RESTORE_PREVIOUS'])->orderByDesc('id')->first();
        $outcome = $last ? json_decode((string) $last->observed_outcome_json, true) : null;
        $verifiedHash = $outcome['observed_file_hashes']['wifi-roam-login.html'] ?? null;

        return ($outcome['verified_by_independent_readback'] ?? null) === true && is_string($verifiedHash)
            && hash_equals($verifiedHash, $hash);
    }

    /**
     * A restore acknowledgment is not recovery evidence; retrieve all affected files and
     * require positively confirmed absence for those introduced during the failed operation.
     *
     * @param  list<array{relative_path: string, content: string, sha256: string}>  $files
     * @param  list<string>  $removePaths
     */
    private function restoreAndVerify(object $router, object $profile, array $files, array $removePaths): bool
    {
        if ($this->deploymentTransport === null) {
            return false;
        }
        try {
            $restore = $this->deploymentTransport->rollbackStagedOrRestore($router, $profile, $files, $removePaths);
            if (! $this->transportConfirmed($restore, 'restored')) {
                return false;
            }
            $readBack = $this->deploymentTransport->readBackVerify($router, $profile, array_merge(array_column($files, 'relative_path'), $removePaths));
            if (! $this->transportConfirmed($readBack, 'reachable')) {
                return false;
            }
            $hashes = $this->readBackHashes($readBack);
            foreach ($files as $file) {
                if (! isset($hashes[$file['relative_path']]) || ! hash_equals($file['sha256'], $hashes[$file['relative_path']])) {
                    return false;
                }
            }
            foreach ($removePaths as $path) {
                if (! $this->readBackConfirmsMissing($readBack, $path)) {
                    return false;
                }
            }

            return true;
        } catch (Throwable) {
            // A transport failure can leave state ambiguous; never claim verified recovery.
            return false;
        }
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
            } catch (Throwable) {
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
        } catch (Throwable) {
            return null;
        }
    }
}
