<?php

declare(strict_types=1);

namespace App\Modules\Partners\Http\Controllers;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Routers\Services\DeviceAvailabilityService;
use App\Modules\Routers\Services\DeviceCredentialLifecycleService;
use App\Modules\Routers\Services\NasVpnAddressPolicy;
use App\Modules\Routers\Services\RouterOsConnectorService;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class PartnerNetworkController
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly RouterOsConnectorService $connector,
        private readonly DeviceCredentialLifecycleService $credentials,
        private readonly DeviceAvailabilityService $availability,
    ) {}

    public function indexPartners(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->hasGlobalTenantAccess()) {
            return ApiResponse::error('FORBIDDEN', 'Global read role required.', 403, [], $request);
        }

        $partners = DB::table('partners')
            ->select('id', 'uuid', 'legal_name', 'display_name_ar', 'display_name_en', 'default_currency', 'status', 'created_at', 'updated_at')
            ->orderBy('id')
            ->get()
            ->all();

        return ApiResponse::ok(['partners' => $partners], 200, $request);
    }

    public function storePartner(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManagePartnersAndRouters()) {
            return ApiResponse::error('FORBIDDEN', 'Platform or network operations administrator role required.', 403, [], $request);
        }

        $validated = $request->validate([
            'legal_name' => ['required', 'string', 'max:160'],
            'display_name_ar' => ['required', 'string', 'max:160'],
            'display_name_en' => ['required', 'string', 'max:160'],
            'default_currency' => ['sometimes', 'string', 'size:3'],
        ]);

        $uuid = Str::uuid()->toString();
        $id = DB::table('partners')->insertGetId([
            'uuid' => $uuid,
            'legal_name' => $validated['legal_name'],
            'display_name_ar' => $validated['display_name_ar'],
            'display_name_en' => $validated['display_name_en'],
            'default_currency' => strtoupper($validated['default_currency'] ?? 'YER'),
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $this->audit->record('partner.created', $user->id, $user->roleSlugs()[0] ?? null, $id, 'partner', (string) $id, null, ['legal_name' => $validated['legal_name']], $request);

        return ApiResponse::ok(['id' => $id, 'uuid' => $uuid], 201, $request);
    }

    public function updatePartner(Request $request, int $partnerId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManagePartnersAndRouters()) {
            return ApiResponse::error('FORBIDDEN', 'Platform or network operations administrator role required.', 403, [], $request);
        }

        $partner = DB::table('partners')->where('id', $partnerId)->first();
        if (! $partner) {
            return ApiResponse::error('NOT_FOUND', 'Partner not found.', 404, [], $request);
        }

        $validated = $request->validate([
            'legal_name' => ['sometimes', 'string', 'max:160'],
            'display_name_ar' => ['sometimes', 'string', 'max:160'],
            'display_name_en' => ['sometimes', 'string', 'max:160'],
            'status' => ['sometimes', 'in:ACTIVE,SUSPENDED'],
        ]);

        if ($validated === []) {
            return ApiResponse::error('VALIDATION_ERROR', 'Provide at least one updatable partner field.', 422, [], $request);
        }

        DB::table('partners')->where('id', $partnerId)->update(array_merge($validated, [
            'updated_at' => now('UTC'),
        ]));

        $this->audit->record('partner.updated', $user->id, $user->roleSlugs()[0] ?? null, $partnerId, 'partner', (string) $partnerId, null, $validated, $request);

        $updated = DB::table('partners')
            ->select('id', 'uuid', 'legal_name', 'display_name_ar', 'display_name_en', 'default_currency', 'status', 'updated_at')
            ->where('id', $partnerId)
            ->first();

        return ApiResponse::ok(['partner' => $updated], 200, $request);
    }

    public function storeNetwork(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManagePartnersAndRouters()) {
            return ApiResponse::error('FORBIDDEN', 'Platform or network operations administrator role required.', 403, [], $request);
        }

        $validated = $request->validate([
            'partner_id' => ['required', 'integer', 'exists:partners,id'],
            'code' => ['required', 'string', 'max:64', 'unique:networks,code'],
            'name' => ['required', 'string', 'max:160'],
            'location_label' => ['nullable', 'string', 'max:160'],
            'coexistence_mode' => ['sometimes', 'in:LOCAL_HOTSPOT_USERS,LOCAL_USER_MANAGER,LOCAL_FREERADIUS,HYBRID'],
            'radius_realm_prefix' => ['nullable', 'string', 'max:32', 'not_regex:/[\x00-\x1F\x7F\s]/u'],
        ]);

        $id = DB::table('networks')->insertGetId([
            'partner_id' => $validated['partner_id'],
            'code' => $validated['code'],
            'name' => $validated['name'],
            'location_label' => $validated['location_label'] ?? null,
            'coexistence_mode' => $validated['coexistence_mode'] ?? 'LOCAL_HOTSPOT_USERS',
            'radius_realm_prefix' => $validated['radius_realm_prefix'] ?? null,
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $this->audit->record('network.created', $user->id, $user->roleSlugs()[0] ?? null, (int) $validated['partner_id'], 'network', (string) $id, null, ['code' => $validated['code']], $request);

        return ApiResponse::ok(['id' => $id, 'code' => $validated['code']], 201, $request);
    }

    public function updateNetwork(Request $request, int $networkId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManagePartnersAndRouters()) {
            return ApiResponse::error('FORBIDDEN', 'Platform or network operations administrator role required.', 403, [], $request);
        }

        $network = DB::table('networks')->where('id', $networkId)->first();
        if (! $network) {
            return ApiResponse::error('NOT_FOUND', 'Network not found.', 404, [], $request);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'location_label' => ['nullable', 'string', 'max:160'],
            'coexistence_mode' => ['sometimes', 'in:LOCAL_HOTSPOT_USERS,LOCAL_USER_MANAGER,LOCAL_FREERADIUS,HYBRID'],
            'radius_realm_prefix' => ['nullable', 'string', 'max:32', 'not_regex:/[\x00-\x1F\x7F\s]/u'],
            'status' => ['sometimes', 'in:ACTIVE,SUSPENDED'],
        ]);

        if ($validated === []) {
            return ApiResponse::error('VALIDATION_ERROR', 'Provide at least one updatable network field.', 422, [], $request);
        }

        DB::table('networks')->where('id', $networkId)->update(array_merge($validated, [
            'updated_at' => now('UTC'),
        ]));

        $this->audit->record('network.updated', $user->id, $user->roleSlugs()[0] ?? null, (int) $network->partner_id, 'network', (string) $networkId, null, $validated, $request);

        $updated = DB::table('networks')
            ->select('id', 'partner_id', 'code', 'name', 'location_label', 'coexistence_mode', 'radius_realm_prefix', 'status')
            ->where('id', $networkId)
            ->first();

        return ApiResponse::ok(['network' => $updated], 200, $request);
    }

    public function indexRouters(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->hasGlobalTenantAccess()) {
            return ApiResponse::error('FORBIDDEN', 'Global read role required.', 403, [], $request);
        }

        // Never expose radius_secret_encrypted in inventory listings
        $routers = DB::table('routers')
            ->select('id', 'partner_id', 'network_id', 'nas_identifier', 'nas_vpn_ip', 'routeros_generation', 'vpn_transport_type', 'coa_port', 'status', 'created_at', 'updated_at')
            ->orderBy('id')
            ->get()
            ->map(function (object $router): array {
                $diag = $this->availability->diagnostics((int) $router->id);

                return array_merge((array) $router, [
                    'vpn_status' => $diag['vpn_status'],
                    'admission_state' => $diag['admission_state'],
                    'availability_state' => $diag['availability_state'],
                    'last_verified_contact_utc' => $diag['last_verified_contact_utc'],
                    'hardware_qualification_required' => $diag['hardware_qualification_required'],
                ]);
            })->all();

        return ApiResponse::ok(['routers' => $routers], 200, $request);
    }

    public function storeRouter(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManagePartnersAndRouters()) {
            return ApiResponse::error('FORBIDDEN', 'Platform or network operations administrator role required.', 403, [], $request);
        }

        $validated = $request->validate([
            'network_id' => ['required', 'integer', 'exists:networks,id'],
            'nas_identifier' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._:-]+$/', 'unique:routers,nas_identifier'],
            'nas_vpn_ip' => ['required', 'ipv4', 'unique:routers,nas_vpn_ip'],
            'routeros_generation' => ['required', 'in:V6,V7'],
            'vpn_transport_type' => ['required', 'in:WIREGUARD,IPSEC_IKEV2,L2TP_IPSEC'],
            'coa_port' => ['sometimes', 'integer', 'min:1024', 'max:65535'],
        ]);

        if ($validated['nas_vpn_ip'] === RouterOsConnectorService::CENTRAL_VPN_RADIUS_IP) {
            return ApiResponse::error(
                'RESERVED_VPN_IP',
                'nas_vpn_ip cannot collide with central VPN RADIUS IP '.RouterOsConnectorService::CENTRAL_VPN_RADIUS_IP.'.',
                422,
                [],
                $request,
            );
        }

        if (! NasVpnAddressPolicy::isAssignable($validated['nas_vpn_ip'])) {
            return ApiResponse::error('INVALID_NAS_VPN_ADDRESS', 'Use an assignable NAS IPv4 address in 10.250.0.0/16.', 422, [], $request);
        }

        if (! $this->connector->supportsTransport($validated['routeros_generation'], $validated['vpn_transport_type'])) {
            return ApiResponse::error(
                'INCOMPATIBLE_VPN_TRANSPORT',
                'No supported connector exists for this pairing. Use V6 with IPSEC_IKEV2 or V7 with WIREGUARD; hardware qualification is required.',
                422,
                [],
                $request,
            );
        }

        try {
            $routerId = DB::transaction(function () use ($validated, $user, $request): int {
                $network = DB::table('networks')->where('id', $validated['network_id'])->lockForUpdate()->first();
                if ($network === null) {
                    throw new DomainException('NETWORK_NOT_FOUND:Network not found.');
                }
                $partner = DB::table('partners')->where('id', $network->partner_id)->sharedLock()->first();
                if ($partner === null || (string) $network->status !== 'ACTIVE' || (string) $partner->status !== 'ACTIVE') {
                    throw new DomainException('NETWORK_OR_PARTNER_SUSPENDED:Cannot provision router under an inactive network or partner.');
                }
                $now = now('UTC');
                $routerId = DB::table('routers')->insertGetId([
                    'partner_id' => $network->partner_id,
                    'network_id' => $validated['network_id'],
                    'nas_identifier' => $validated['nas_identifier'],
                    'nas_vpn_ip' => $validated['nas_vpn_ip'],
                    'routeros_generation' => $validated['routeros_generation'],
                    'vpn_transport_type' => $validated['vpn_transport_type'],
                    'radius_secret_encrypted' => Crypt::encryptString(bin2hex(random_bytes(24))),
                    'coa_port' => $validated['coa_port'] ?? 3799,
                    'status' => 'ACTIVE',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('vpn_tunnels')->insert([
                    'router_id' => $routerId,
                    'tunnel_subnet_ip' => $validated['nas_vpn_ip'],
                    'status' => 'PROVISIONED',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->audit->record('router.provisioned', $user->id, $user->roleSlugs()[0] ?? null, (int) $network->partner_id, 'router', (string) $routerId, null, [
                    'nas_identifier' => $validated['nas_identifier'],
                    'radius_secret' => '[REDACTED]',
                    'runtime_verified' => false,
                ], $request);

                return (int) $routerId;
            });
        } catch (UniqueConstraintViolationException) {
            // A competing provisioning request or conflicting VPN record must
            // never leave an orphaned router row or expose database internals.
            return ApiResponse::error('ROUTER_ADDRESS_CONFLICT', 'NAS identifier or VPN address is already allocated.', 422, [], $request);
        } catch (DomainException $e) {
            if (str_starts_with($e->getMessage(), 'NETWORK_OR_PARTNER_SUSPENDED:')) {
                return ApiResponse::error('NETWORK_OR_PARTNER_SUSPENDED', substr($e->getMessage(), strlen('NETWORK_OR_PARTNER_SUSPENDED:')), 422, [], $request);
            }

            return ApiResponse::error('NETWORK_NOT_FOUND', str_replace('NETWORK_NOT_FOUND:', '', $e->getMessage()), 404, [], $request);
        }

        return ApiResponse::ok([
            'id' => $routerId,
            'nas_identifier' => $validated['nas_identifier'],
            'routeros_generation' => $validated['routeros_generation'],
            'runtime_verified' => false,
            'hardware_qualification_required' => true,
        ], 201, $request);
    }

    public function updateRouter(Request $request, int $routerId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManagePartnersAndRouters()) {
            return ApiResponse::error('FORBIDDEN', 'Platform or network operations administrator role required.', 403, [], $request);
        }

        $router = DB::table('routers')->where('id', $routerId)->first();
        if (! $router) {
            return ApiResponse::error('NOT_FOUND', 'Router not found.', 404, [], $request);
        }

        if ((string) $router->status === 'REVOKED') {
            return ApiResponse::error('ROUTER_REVOKED', 'Cannot update a revoked router.', 409, [], $request);
        }

        $validated = $request->validate([
            'network_id' => ['sometimes', 'integer', 'exists:networks,id'],
            'coa_port' => ['sometimes', 'integer', 'min:1024', 'max:65535'],
            'status' => ['sometimes', 'in:ACTIVE,SUSPENDED,MAINTENANCE'],
        ]);

        if ($validated === []) {
            return ApiResponse::error('VALIDATION_ERROR', 'Provide at least one updatable router field.', 422, [], $request);
        }

        $updateOutcome = DB::transaction(function () use ($routerId, $validated): string {
            $lockedRouter = DB::table('routers')->where('id', $routerId)->lockForUpdate()->first();
            if (! $lockedRouter) {
                return 'NOT_FOUND';
            }
            if ((string) $lockedRouter->status === 'REVOKED') {
                return 'ROUTER_REVOKED';
            }

            // Deny conflicting cross-partner or suspended network reassignment under lock (preserves historical partner attribution, 10.3)
            if (isset($validated['network_id'])) {
                $targetNetwork = DB::table('networks')->where('id', $validated['network_id'])->sharedLock()->first();
                if (! $targetNetwork || (int) $targetNetwork->partner_id !== (int) $lockedRouter->partner_id) {
                    return 'CONFLICTING_NETWORK_OWNERSHIP';
                }
                if ((string) $targetNetwork->status !== 'ACTIVE') {
                    return 'NETWORK_OR_PARTNER_SUSPENDED';
                }
            }

            $update = array_merge($validated, ['updated_at' => now('UTC')]);
            if (isset($validated['status']) || isset($validated['network_id'])) {
                $update['last_radius_contact_utc'] = null;
                $update['last_radius_contact_source'] = null;
            }

            DB::table('routers')->where('id', $routerId)->where('status', '!=', 'REVOKED')->update($update);

            return 'OK';
        });

        if ($updateOutcome === 'NOT_FOUND') {
            return ApiResponse::error('NOT_FOUND', 'Router not found.', 404, [], $request);
        }
        if ($updateOutcome === 'ROUTER_REVOKED') {
            return ApiResponse::error('ROUTER_REVOKED', 'Cannot update a revoked router.', 409, [], $request);
        }
        if ($updateOutcome === 'CONFLICTING_NETWORK_OWNERSHIP') {
            return ApiResponse::error(
                'CONFLICTING_NETWORK_OWNERSHIP',
                'Cannot reassign router to a network owned by a different partner.',
                422,
                [],
                $request,
            );
        }
        if ($updateOutcome === 'NETWORK_OR_PARTNER_SUSPENDED') {
            return ApiResponse::error(
                'NETWORK_OR_PARTNER_SUSPENDED',
                'Cannot reassign router to a suspended network.',
                422,
                [],
                $request,
            );
        }

        $this->audit->record('router.updated', $user->id, $user->roleSlugs()[0] ?? null, (int) $router->partner_id, 'router', (string) $routerId, null, $validated, $request);

        $updated = DB::table('routers')
            ->select('id', 'partner_id', 'network_id', 'nas_identifier', 'nas_vpn_ip', 'routeros_generation', 'vpn_transport_type', 'coa_port', 'status')
            ->where('id', $routerId)
            ->first();

        return ApiResponse::ok(['router' => $updated], 200, $request);
    }

    public function connectorScript(Request $request, int $routerId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManagePartnersAndRouters()) {
            return ApiResponse::error('FORBIDDEN', 'Platform or network operations administrator role required.', 403, [], $request);
        }

        // The IPsec input is used as PSK material by the existing renderer;
        // never accept it via the URL, and never issue secrets from a GET.
        if ($request->query->has('ipsec_identity_ref')
            || ($request->isMethod('GET') && ($request->boolean('include_secret') || $request->has('ipsec_identity_ref')))) {
            return ApiResponse::error('USE_PROTECTED_POST', 'Use POST JSON for sensitive connector inputs and protected script delivery.', 422, [], $request);
        }

        $validated = $request->validate([
            'include_secret' => ['sometimes', 'boolean'],
            'hotspot_profile_name' => ['nullable', 'string', 'max:128'],
            'vpn_endpoint_host' => ['nullable', 'string', 'max:191'],
            'vpn_server_public_key' => ['nullable', 'string', 'max:128'],
            'ipsec_identity_ref' => ['nullable', 'string', 'max:128'],
            'prior_radius_incoming' => ['nullable', 'array'],
            'prior_radius_incoming.accept' => ['required_with:prior_radius_incoming', 'boolean'],
            'prior_radius_incoming.port' => ['required_with:prior_radius_incoming', 'integer', 'min:1024', 'max:65535'],
            'prior_hotspot_profile' => ['nullable', 'array'],
            'prior_hotspot_profile.use_radius' => ['required_with:prior_hotspot_profile', 'boolean'],
            'prior_hotspot_profile.radius_accounting' => ['required_with:prior_hotspot_profile', 'boolean'],
            'prior_hotspot_profile.radius_interim_update' => ['required_with:prior_hotspot_profile', 'string', 'max:32'],
        ]);

        $router = DB::table('routers')
            ->join('networks', 'routers.network_id', '=', 'networks.id')
            ->where('routers.id', $routerId)
            ->select('routers.*', 'networks.coexistence_mode', 'networks.radius_realm_prefix')
            ->first();

        if (! $router) {
            return ApiResponse::error('NOT_FOUND', 'Router not found.', 404, [], $request);
        }

        if ((string) $router->status === 'REVOKED') {
            return ApiResponse::error('ROUTER_REVOKED', 'Cannot deliver connector script for a revoked router.', 409, [], $request);
        }

        $includeSecret = $request->boolean('include_secret', false);
        $hotspotProfileName = $validated['hotspot_profile_name'] ?? null;

        if ($hotspotProfileName === null && Schema::hasTable('router_hotspot_profiles')) {
            $profileRow = DB::table('router_hotspot_profiles')
                ->where('router_id', $routerId)
                ->orderByDesc('id')
                ->value('profile_name');
            if (is_string($profileRow) && trim($profileRow) !== '') {
                $hotspotProfileName = $profileRow;
            }
        }

        try {
            $scripts = $this->connector->generateScripts([
                'nas_identifier' => (string) $router->nas_identifier,
                'nas_vpn_ip' => (string) $router->nas_vpn_ip,
                'routeros_generation' => (string) $router->routeros_generation,
                'vpn_transport_type' => (string) $router->vpn_transport_type,
                'radius_secret' => Crypt::decryptString((string) $router->radius_secret_encrypted),
                'coa_port' => (int) $router->coa_port,
                'coexistence_mode' => (string) $router->coexistence_mode,
                'radius_realm_prefix' => $router->radius_realm_prefix ? (string) $router->radius_realm_prefix : null,
                'hotspot_profile_name' => $hotspotProfileName,
                'vpn_endpoint_host' => $validated['vpn_endpoint_host'] ?? null,
                'vpn_server_public_key' => $validated['vpn_server_public_key'] ?? null,
                'ipsec_identity_ref' => $validated['ipsec_identity_ref'] ?? null,
                'include_secret' => $includeSecret,
                'prior_radius_incoming' => $validated['prior_radius_incoming'] ?? null,
                'prior_hotspot_profile' => $validated['prior_hotspot_profile'] ?? null,
            ]);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error('INVALID_CONNECTOR_INPUT', $e->getMessage(), 422, [], $request);
        }

        $this->audit->record(
            action: 'router.connector_script_delivered',
            actorUserId: $user->id,
            actorRole: $user->roleSlugs()[0] ?? null,
            partnerId: (int) $router->partner_id,
            targetType: 'router',
            targetId: (string) $routerId,
            reasonCode: $includeSecret ? 'PROTECTED_SECRET_DELIVERY' : 'PREVIEW_REDACTED',
            metadata: [
                'nas_identifier' => (string) $router->nas_identifier,
                'secret_included' => $includeSecret,
                'configuration_ready' => $scripts['configuration_ready'],
                'missing_inputs' => $scripts['missing_inputs'],
                'exact_inverse_ready' => $scripts['exact_inverse_ready'],
                'desired_manifest_sha256' => $scripts['desired_manifest_sha256'],
                'runtime_applied' => false,
            ],
            request: $request,
        );

        return ApiResponse::ok($scripts, 200, $request)->header('Cache-Control', 'no-store, private');
    }

    public function partnerNetworks(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $partnerIds = $user->authorizedPartnerIds();

        $query = DB::table('networks')
            ->select('id', 'partner_id', 'code', 'name', 'location_label', 'coexistence_mode', 'status');

        if (! $user->hasGlobalTenantAccess()) {
            $query->whereIn('partner_id', $partnerIds);
        }

        return ApiResponse::ok(['networks' => $query->get()->all()], 200, $request);
    }

    public function rotateRouterCredentials(Request $request, int $routerId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManagePartnersAndRouters()) {
            return ApiResponse::error('FORBIDDEN', 'Platform or network operations administrator role required.', 403, [], $request);
        }

        $validated = $request->validate([
            'vpn_public_key' => ['nullable', 'string', 'max:128'],
            'reason_code' => ['sometimes', 'string', 'max:64'],
        ]);

        try {
            $result = $this->credentials->rotate(
                routerId: $routerId,
                actorUserId: (int) $user->id,
                actorRole: $user->roleSlugs()[0] ?? null,
                vpnPublicKey: $validated['vpn_public_key'] ?? null,
                reasonCode: $validated['reason_code'] ?? 'SCHEDULED_ROTATION',
                request: $request,
            );
        } catch (DomainException $e) {
            $status = str_contains($e->getMessage(), 'not found') ? 404 : 422;

            return ApiResponse::error('CREDENTIAL_ROTATION_FAILED', $e->getMessage(), $status, [], $request);
        }

        return ApiResponse::ok($result, 200, $request);
    }

    public function revokeRouterCredentials(Request $request, int $routerId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManagePartnersAndRouters()) {
            return ApiResponse::error('FORBIDDEN', 'Platform or network operations administrator role required.', 403, [], $request);
        }

        $validated = $request->validate([
            'reason_code' => ['required', 'string', 'max:64'],
        ]);

        try {
            $result = $this->credentials->revoke(
                routerId: $routerId,
                actorUserId: (int) $user->id,
                actorRole: $user->roleSlugs()[0] ?? null,
                reasonCode: $validated['reason_code'],
                request: $request,
            );
        } catch (DomainException $e) {
            return ApiResponse::error('NOT_FOUND', $e->getMessage(), 404, [], $request);
        }

        return ApiResponse::ok($result, 200, $request);
    }

    public function recordRouterHeartbeat(Request $request, int $routerId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManagePartnersAndRouters()) {
            return ApiResponse::error('FORBIDDEN', 'Platform or network operations administrator role required.', 403, [], $request);
        }

        $validated = $request->validate([
            'source' => ['required', 'in:VPN_HANDSHAKE,RADIUS_AUTH,RADIUS_ACCT,AUTH_FAILURE'],
            'observed_at_utc' => ['nullable', 'date'],
        ]);

        try {
            $observedAt = isset($validated['observed_at_utc'])
                ? Carbon::parse($validated['observed_at_utc'], 'UTC')
                : null;
            $result = $this->availability->diagnostics($routerId);
            $this->audit->record(
                action: 'router.operator_contact_reported',
                actorUserId: $user->id,
                actorRole: $user->roleSlugs()[0] ?? null,
                targetType: 'router',
                targetId: (string) $routerId,
                metadata: [
                    'reported_source' => $validated['source'],
                    'reported_at_utc' => $observedAt?->toIso8601String(),
                    'verification_performed' => false,
                ],
                request: $request,
            );
            $result['verification_performed'] = false;
        } catch (DomainException $e) {
            return ApiResponse::error('NOT_FOUND', $e->getMessage(), 404, [], $request);
        }

        return ApiResponse::ok($result, 200, $request);
    }

    public function routerDiagnostics(Request $request, int $routerId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->hasGlobalTenantAccess()) {
            return ApiResponse::error('FORBIDDEN', 'Global read role required.', 403, [], $request);
        }

        try {
            $result = $this->availability->diagnostics($routerId);
        } catch (DomainException $e) {
            return ApiResponse::error('NOT_FOUND', $e->getMessage(), 404, [], $request);
        }

        return ApiResponse::ok($result, 200, $request);
    }

    public function partnerNetworkShow(Request $request, int $networkId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $network = DB::table('networks')
            ->select('id', 'partner_id', 'code', 'name', 'location_label', 'coexistence_mode', 'status')
            ->where('id', $networkId)
            ->first();

        if (! $network) {
            return ApiResponse::error('NOT_FOUND', 'Network not found.', 404, [], $request);
        }

        if (! $user->canAccessPartner((int) $network->partner_id)) {
            $this->audit->record(
                action: 'access.cross_tenant_denied',
                actorUserId: $user->id,
                actorRole: $user->roleSlugs()[0] ?? null,
                partnerId: (int) $network->partner_id,
                targetType: 'network',
                targetId: (string) $networkId,
                reasonCode: 'TENANT_ISOLATION_VIOLATION',
                request: $request,
            );

            return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'You are not authorized to access this network.', 403, [], $request);
        }

        return ApiResponse::ok(['network' => $network], 200, $request);
    }

    public function partnerRouters(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $query = DB::table('routers')
            ->select('id', 'partner_id', 'network_id', 'nas_identifier', 'routeros_generation', 'vpn_transport_type', 'status')
            ->orderBy('id');

        if (! $user->hasGlobalTenantAccess()) {
            $partnerIds = $user->authorizedPartnerIds();
            if ($partnerIds === []) {
                return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'No partner scope assigned.', 403, [], $request);
            }
            $query->whereIn('partner_id', $partnerIds);
        }

        // Attach non-sensitive availability diagnostics (never expose radius_secret_encrypted or VPN keys)
        $routers = $query->get()->map(function (object $router): array {
            $diag = $this->availability->diagnostics((int) $router->id);

            return [
                'id' => (int) $router->id,
                'partner_id' => (int) $router->partner_id,
                'network_id' => (int) $router->network_id,
                'nas_identifier' => (string) $router->nas_identifier,
                'routeros_generation' => (string) $router->routeros_generation,
                'vpn_transport_type' => (string) $router->vpn_transport_type,
                'status' => (string) $router->status,
                'vpn_status' => $diag['vpn_status'],
                'admission_state' => $diag['admission_state'],
                'availability_state' => $diag['availability_state'],
                'last_verified_contact_utc' => $diag['last_verified_contact_utc'],
                'hardware_qualification_required' => $diag['hardware_qualification_required'],
            ];
        })->all();

        return ApiResponse::ok(['routers' => $routers], 200, $request);
    }
}
