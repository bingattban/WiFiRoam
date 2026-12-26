<?php

declare(strict_types=1);

namespace App\Modules\Branding\Services;

use App\Modules\Audit\Services\AuditLogger;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class BrandingManagerService
{
    public const STORAGE_DISK = 'local';

    public const OVERRIDES_DIR = 'branding/overrides';

    public function __construct(
        private readonly BrandingAssetValidator $validator,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Publicly readable active branding manifest with stable URLs, cache revision, and screen policy.
     *
     * @return array<string, mixed>
     */
    public function getPublicManifest(): array
    {
        $activeRev = $this->activePublishedRevision();
        $activeRevNum = $activeRev !== null ? (int) $activeRev->revision_number : 0;
        $cacheEpoch = $this->readManualCacheEpoch();
        $overrides = $activeRev !== null ? $this->overridesForRevision((int) $activeRev->id) : [];

        $slots = BrandingAssetRegistry::slots();
        $resolved = [];
        $hashParts = ["rev:{$activeRevNum}", "epoch:{$cacheEpoch}"];

        foreach ($slots as $assetKey => $slot) {
            $entry = $this->resolveSlot($assetKey, $slot, $overrides, $activeRevNum, $cacheEpoch);
            $resolved[$assetKey] = $entry;
            $hashParts[] = $assetKey.':'.$entry['source'].':'.$entry['version_token'];
        }

        $etag = substr(hash('sha256', implode('|', $hashParts)), 0, 16);

        return [
            'revision_number' => $activeRevNum,
            'cache_epoch' => $cacheEpoch,
            'etag' => $etag,
            'published_at_utc' => $activeRev?->published_at_utc,
            'assets' => $resolved,
            'screen_policy' => BrandingAssetRegistry::screenBackgroundPolicy(),
        ];
    }

    /**
     * General Manager administrative workspace overview (active + draft + defaults + history).
     *
     * @return array<string, mixed>
     */
    public function getAdminOverview(): array
    {
        $publicManifest = $this->getPublicManifest();
        $draft = $this->currentDraftRevision();
        $draftOverrides = $draft !== null ? $this->overridesForRevision((int) $draft->id) : [];

        $draftItems = [];
        foreach ($draftOverrides as $assetKey => $ov) {
            $draftItems[$assetKey] = [
                'asset_key' => $assetKey,
                'canonical_filename' => (string) $ov->canonical_filename,
                'mime_type' => $ov->mime_type,
                'file_size_bytes' => (int) $ov->file_size_bytes,
                'width_px' => $ov->width_px !== null ? (int) $ov->width_px : null,
                'height_px' => $ov->height_px !== null ? (int) $ov->height_px : null,
                'sha256' => $ov->sha256,
                'is_restored_default' => (bool) $ov->is_restored_default,
                'preview_url' => (bool) $ov->is_restored_default
                    ? null
                    : "/api/v1/admin/branding/draft/assets/{$assetKey}/preview?h=".substr((string) ($ov->sha256 ?? ''), 0, 10),
                'updated_at_utc' => $ov->updated_at_utc,
            ];
        }

        $revisions = DB::table('branding_revisions')
            ->orderByDesc('revision_number')
            ->limit(25)
            ->get()
            ->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'revision_number' => (int) $row->revision_number,
                'status' => (string) $row->status,
                'reason_code' => $row->reason_code,
                'notes' => $row->notes,
                'created_by_user_id' => $row->created_by_user_id !== null ? (int) $row->created_by_user_id : null,
                'published_by_user_id' => $row->published_by_user_id !== null ? (int) $row->published_by_user_id : null,
                'published_at_utc' => $row->published_at_utc,
                'created_at_utc' => $row->created_at_utc,
            ])
            ->all();

        $auditHistory = DB::table('audit_logs')
            ->where('target_type', 'branding')
            ->orderByDesc('id')
            ->limit(40)
            ->get(['id', 'correlation_id', 'actor_user_id', 'actor_role', 'action', 'target_id', 'reason_code', 'metadata_redacted_json', 'created_at_utc'])
            ->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'correlation_id' => $row->correlation_id,
                'actor_user_id' => $row->actor_user_id !== null ? (int) $row->actor_user_id : null,
                'actor_role' => $row->actor_role,
                'action' => (string) $row->action,
                'target_id' => $row->target_id,
                'reason_code' => $row->reason_code,
                'metadata' => json_decode((string) $row->metadata_redacted_json, true) ?: [],
                'created_at_utc' => $row->created_at_utc,
            ])
            ->all();

        return [
            'active' => $publicManifest,
            'draft' => $draft !== null ? [
                'id' => (int) $draft->id,
                'revision_number' => (int) $draft->revision_number,
                'status' => (string) $draft->status,
                'updated_at_utc' => $draft->updated_at_utc,
                'changes' => $draftItems,
            ] : null,
            'slots' => array_values(BrandingAssetRegistry::slots()),
            'revisions' => $revisions,
            'history' => $auditHistory,
        ];
    }

    /**
     * Upload a validated replacement image into the isolated DRAFT revision.
     *
     * @return array<string, mixed>
     */
    public function uploadDraftAsset(
        string $assetKey,
        UploadedFile $file,
        int $actorUserId,
        ?string $actorRole,
        ?Request $request = null,
    ): array {
        $slot = BrandingAssetRegistry::getSlot($assetKey);
        if ($slot === null) {
            $this->audit->record(
                action: 'branding.upload_rejected',
                actorUserId: $actorUserId,
                actorRole: $actorRole,
                targetType: 'branding',
                targetId: $assetKey,
                reasonCode: 'INVALID_ASSET_SLOT',
                metadata: ['asset_key' => $assetKey, 'result' => 'rejected'],
                request: $request,
            );
            throw new DomainException("Unknown branding asset slot: {$assetKey}.");
        }

        try {
            $validated = $this->validator->validateAndSanitize($file, $slot);
        } catch (DomainException $e) {
            $this->audit->record(
                action: 'branding.upload_rejected',
                actorUserId: $actorUserId,
                actorRole: $actorRole,
                targetType: 'branding',
                targetId: $assetKey,
                reasonCode: 'VALIDATION_FAILED',
                metadata: [
                    'asset_key' => $assetKey,
                    'error' => $e->getMessage(),
                    'result' => 'rejected',
                ],
                request: $request,
            );
            throw $e;
        }

        return DB::transaction(function () use ($assetKey, $slot, $validated, $actorUserId, $actorRole, $request): array {
            $activeRev = $this->activePublishedRevision();
            $prevRevNum = $activeRev !== null ? (int) $activeRev->revision_number : 0;
            $draft = $this->getOrCreateDraftRevision($actorUserId);
            $now = now('UTC');

            $safeFilename = pathinfo((string) $slot['canonical_filename'], PATHINFO_FILENAME).'.'.$validated['extension'];
            $storagePath = self::OVERRIDES_DIR."/rev_{$draft->id}/{$safeFilename}";
            Storage::disk(self::STORAGE_DISK)->put($storagePath, $validated['binary']);

            DB::table('branding_asset_overrides')->updateOrInsert(
                [
                    'revision_id' => $draft->id,
                    'asset_key' => $assetKey,
                ],
                [
                    'canonical_filename' => $safeFilename,
                    'storage_path' => $storagePath,
                    'mime_type' => $validated['mime_type'],
                    'extension' => $validated['extension'],
                    'file_size_bytes' => $validated['file_size_bytes'],
                    'width_px' => $validated['width_px'],
                    'height_px' => $validated['height_px'],
                    'sha256' => $validated['sha256'],
                    'is_restored_default' => false,
                    'uploaded_by_user_id' => $actorUserId,
                    'created_at_utc' => $now,
                    'updated_at_utc' => $now,
                ],
            );

            DB::table('branding_revisions')->where('id', $draft->id)->update(['updated_at_utc' => $now]);

            $this->audit->record(
                action: 'branding.draft_asset_uploaded',
                actorUserId: $actorUserId,
                actorRole: $actorRole,
                targetType: 'branding',
                targetId: $assetKey,
                reasonCode: null,
                metadata: [
                    'asset_key' => $assetKey,
                    'previous_revision' => $prevRevNum,
                    'draft_revision' => (int) $draft->revision_number,
                    'mime_type' => $validated['mime_type'],
                    'file_size_bytes' => $validated['file_size_bytes'],
                    'sha256' => $validated['sha256'],
                    'result' => 'success',
                ],
                request: $request,
            );

            return [
                'draft_revision_number' => (int) $draft->revision_number,
                'asset_key' => $assetKey,
                'canonical_filename' => $safeFilename,
                'mime_type' => $validated['mime_type'],
                'file_size_bytes' => $validated['file_size_bytes'],
                'width_px' => $validated['width_px'],
                'height_px' => $validated['height_px'],
                'sha256' => $validated['sha256'],
                'preview_url' => "/api/v1/admin/branding/draft/assets/{$assetKey}/preview?h=".substr($validated['sha256'], 0, 10),
            ];
        });
    }

    /**
     * Mark a single asset slot in the current draft to restore to its packaged default.
     *
     * @return array<string, mixed>
     */
    public function restoreDraftAssetToDefault(
        string $assetKey,
        int $actorUserId,
        ?string $actorRole,
        ?Request $request = null,
    ): array {
        $slot = BrandingAssetRegistry::getSlot($assetKey);
        if ($slot === null) {
            throw new DomainException("Unknown branding asset slot: {$assetKey}.");
        }

        return DB::transaction(function () use ($assetKey, $slot, $actorUserId, $actorRole, $request): array {
            $activeRev = $this->activePublishedRevision();
            $prevRevNum = $activeRev !== null ? (int) $activeRev->revision_number : 0;
            $draft = $this->getOrCreateDraftRevision($actorUserId);
            $now = now('UTC');

            DB::table('branding_asset_overrides')->updateOrInsert(
                [
                    'revision_id' => $draft->id,
                    'asset_key' => $assetKey,
                ],
                [
                    'canonical_filename' => (string) $slot['canonical_filename'],
                    'storage_path' => null,
                    'mime_type' => null,
                    'extension' => null,
                    'file_size_bytes' => 0,
                    'width_px' => null,
                    'height_px' => null,
                    'sha256' => null,
                    'is_restored_default' => true,
                    'uploaded_by_user_id' => $actorUserId,
                    'created_at_utc' => $now,
                    'updated_at_utc' => $now,
                ],
            );

            DB::table('branding_revisions')->where('id', $draft->id)->update(['updated_at_utc' => $now]);

            $this->audit->record(
                action: 'branding.draft_asset_restored_default',
                actorUserId: $actorUserId,
                actorRole: $actorRole,
                targetType: 'branding',
                targetId: $assetKey,
                reasonCode: null,
                metadata: [
                    'asset_key' => $assetKey,
                    'previous_revision' => $prevRevNum,
                    'draft_revision' => (int) $draft->revision_number,
                    'result' => 'success',
                ],
                request: $request,
            );

            return [
                'draft_revision_number' => (int) $draft->revision_number,
                'asset_key' => $assetKey,
                'is_restored_default' => true,
            ];
        });
    }

    /**
     * Atomically validate and publish the current DRAFT revision with optimistic concurrency protection.
     *
     * @return array<string, mixed>
     */
    public function publishDraft(
        int $expectedRevisionNumber,
        string $reasonCode,
        ?string $notes,
        int $actorUserId,
        ?string $actorRole,
        ?Request $request = null,
    ): array {
        $result = DB::transaction(function () use ($expectedRevisionNumber, $reasonCode, $notes, $actorUserId, $actorRole, $request): array {
            $activeRev = DB::table('branding_revisions')
                ->where('status', 'PUBLISHED')
                ->orderByDesc('revision_number')
                ->lockForUpdate()
                ->first();

            $currentRevNum = $activeRev !== null ? (int) $activeRev->revision_number : 0;
            if ($currentRevNum !== $expectedRevisionNumber) {
                $this->audit->record(
                    action: 'branding.publish_conflict',
                    actorUserId: $actorUserId,
                    actorRole: $actorRole,
                    targetType: 'branding',
                    targetId: (string) $currentRevNum,
                    reasonCode: $reasonCode,
                    metadata: [
                        'expected_revision' => $expectedRevisionNumber,
                        'actual_revision' => $currentRevNum,
                        'result' => 'conflict',
                    ],
                    request: $request,
                );

                // Commit the conflict audit without changing the active revision.
                return ['conflict' => "BRANDING_CONFLICT: Expected active revision {$expectedRevisionNumber}, but current active revision is {$currentRevNum}."];
            }

            $draft = DB::table('branding_revisions')
                ->where('status', 'DRAFT')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($draft === null) {
                throw new DomainException('No pending branding draft to publish.');
            }

            $draftOverrides = $this->overridesForRevision((int) $draft->id);
            if ($draftOverrides === []) {
                throw new DomainException('Branding draft has no changes to publish.');
            }

            // Validate integrity of every uploaded override file before flipping active status.
            foreach ($draftOverrides as $assetKey => $ov) {
                if ((bool) $ov->is_restored_default) {
                    continue;
                }
                $path = (string) ($ov->storage_path ?? '');
                if ($path === '' || ! Storage::disk(self::STORAGE_DISK)->exists($path)) {
                    throw new DomainException("Draft asset file missing on disk for slot '{$assetKey}'. Publication aborted.");
                }
                $bytes = Storage::disk(self::STORAGE_DISK)->get($path);
                if (! is_string($bytes) || hash('sha256', $bytes) !== (string) $ov->sha256) {
                    throw new DomainException("Draft asset checksum mismatch for slot '{$assetKey}'. Publication aborted.");
                }
            }

            // Carry forward untouched overrides from the previously published revision so published revisions are complete snapshots.
            if ($activeRev !== null) {
                $prevOverrides = $this->overridesForRevision((int) $activeRev->id);
                $nowCarry = now('UTC');
                foreach ($prevOverrides as $prevKey => $prevOv) {
                    if (isset($draftOverrides[$prevKey]) || (bool) $prevOv->is_restored_default) {
                        continue;
                    }
                    DB::table('branding_asset_overrides')->insert([
                        'revision_id' => $draft->id,
                        'asset_key' => $prevKey,
                        'canonical_filename' => $prevOv->canonical_filename,
                        'storage_path' => $prevOv->storage_path,
                        'mime_type' => $prevOv->mime_type,
                        'extension' => $prevOv->extension,
                        'file_size_bytes' => $prevOv->file_size_bytes,
                        'width_px' => $prevOv->width_px,
                        'height_px' => $prevOv->height_px,
                        'sha256' => $prevOv->sha256,
                        'is_restored_default' => false,
                        'uploaded_by_user_id' => $prevOv->uploaded_by_user_id,
                        'created_at_utc' => $nowCarry,
                        'updated_at_utc' => $nowCarry,
                    ]);
                }
            }

            $now = now('UTC');
            if ($activeRev !== null) {
                DB::table('branding_revisions')
                    ->where('id', $activeRev->id)
                    ->update(['status' => 'SUPERSEDED', 'updated_at_utc' => $now]);
            }

            DB::table('branding_revisions')
                ->where('id', $draft->id)
                ->update([
                    'status' => 'PUBLISHED',
                    'reason_code' => $reasonCode,
                    'notes' => $notes,
                    'published_by_user_id' => $actorUserId,
                    'published_at_utc' => $now,
                    'updated_at_utc' => $now,
                ]);

            $newRevNum = (int) $draft->revision_number;
            $this->persistActiveRevisionSetting($newRevNum, $actorUserId);

            $this->audit->record(
                action: 'branding.revision_published',
                actorUserId: $actorUserId,
                actorRole: $actorRole,
                targetType: 'branding',
                targetId: (string) $newRevNum,
                reasonCode: $reasonCode,
                metadata: [
                    'previous_revision' => $currentRevNum,
                    'new_revision' => $newRevNum,
                    'changed_slots' => array_keys($draftOverrides),
                    'result' => 'success',
                ],
                request: $request,
            );

            return [
                'previous_revision_number' => $currentRevNum,
                'active_revision_number' => $newRevNum,
                'published_at_utc' => $now->toIso8601String(),
                'changed_slots' => array_keys($draftOverrides),
            ];
        }, 3);

        if (isset($result['conflict'])) {
            throw new DomainException($result['conflict']);
        }

        return $result;
    }

    /**
     * Roll back branding atomically to a prior published/superseded revision.
     *
     * @return array<string, mixed>
     */
    public function rollbackToRevision(
        int $targetRevisionNumber,
        int $expectedRevisionNumber,
        string $reasonCode,
        int $actorUserId,
        ?string $actorRole,
        ?Request $request = null,
    ): array {
        return DB::transaction(function () use ($targetRevisionNumber, $expectedRevisionNumber, $reasonCode, $actorUserId, $actorRole, $request): array {
            $activeRev = DB::table('branding_revisions')
                ->where('status', 'PUBLISHED')
                ->orderByDesc('revision_number')
                ->lockForUpdate()
                ->first();

            $currentRevNum = $activeRev !== null ? (int) $activeRev->revision_number : 0;
            if ($currentRevNum !== $expectedRevisionNumber) {
                throw new DomainException("BRANDING_CONFLICT: Expected active revision {$expectedRevisionNumber}, actual is {$currentRevNum}.");
            }

            $targetRev = DB::table('branding_revisions')
                ->where('revision_number', $targetRevisionNumber)
                ->whereIn('status', ['PUBLISHED', 'SUPERSEDED', 'ROLLED_BACK'])
                ->first();

            if ($targetRev === null) {
                throw new DomainException("Target branding revision {$targetRevisionNumber} not found.");
            }

            $targetOverrides = $this->overridesForRevision((int) $targetRev->id);
            $now = now('UTC');
            $nextRevNum = $this->nextRevisionNumber();

            if ($activeRev !== null) {
                DB::table('branding_revisions')
                    ->where('id', $activeRev->id)
                    ->update(['status' => 'ROLLED_BACK', 'updated_at_utc' => $now]);
            }

            $newId = DB::table('branding_revisions')->insertGetId([
                'revision_number' => $nextRevNum,
                'status' => 'PUBLISHED',
                'reason_code' => $reasonCode,
                'notes' => "Rollback to revision #{$targetRevisionNumber}",
                'created_by_user_id' => $actorUserId,
                'published_by_user_id' => $actorUserId,
                'published_at_utc' => $now,
                'created_at_utc' => $now,
                'updated_at_utc' => $now,
            ]);

            foreach ($targetOverrides as $assetKey => $ov) {
                if ((bool) $ov->is_restored_default) {
                    continue;
                }
                DB::table('branding_asset_overrides')->insert([
                    'revision_id' => $newId,
                    'asset_key' => $assetKey,
                    'canonical_filename' => $ov->canonical_filename,
                    'storage_path' => $ov->storage_path,
                    'mime_type' => $ov->mime_type,
                    'extension' => $ov->extension,
                    'file_size_bytes' => $ov->file_size_bytes,
                    'width_px' => $ov->width_px,
                    'height_px' => $ov->height_px,
                    'sha256' => $ov->sha256,
                    'is_restored_default' => false,
                    'uploaded_by_user_id' => $ov->uploaded_by_user_id,
                    'created_at_utc' => $now,
                    'updated_at_utc' => $now,
                ]);
            }

            $this->persistActiveRevisionSetting($nextRevNum, $actorUserId);

            $this->audit->record(
                action: 'branding.revision_rolled_back',
                actorUserId: $actorUserId,
                actorRole: $actorRole,
                targetType: 'branding',
                targetId: (string) $nextRevNum,
                reasonCode: $reasonCode,
                metadata: [
                    'previous_revision' => $currentRevNum,
                    'target_revision' => $targetRevisionNumber,
                    'new_revision' => $nextRevNum,
                    'result' => 'success',
                ],
                request: $request,
            );

            return [
                'previous_revision_number' => $currentRevNum,
                'rolled_back_to_revision_number' => $targetRevisionNumber,
                'active_revision_number' => $nextRevNum,
            ];
        }, 3);
    }

    /**
     * Restore the complete default visual identity atomically (clears all active overrides).
     *
     * @return array<string, mixed>
     */
    public function restoreAllDefaults(
        int $expectedRevisionNumber,
        string $reasonCode,
        int $actorUserId,
        ?string $actorRole,
        ?Request $request = null,
    ): array {
        return DB::transaction(function () use ($expectedRevisionNumber, $reasonCode, $actorUserId, $actorRole, $request): array {
            $activeRev = DB::table('branding_revisions')
                ->where('status', 'PUBLISHED')
                ->orderByDesc('revision_number')
                ->lockForUpdate()
                ->first();

            $currentRevNum = $activeRev !== null ? (int) $activeRev->revision_number : 0;
            if ($currentRevNum !== $expectedRevisionNumber) {
                throw new DomainException("BRANDING_CONFLICT: Expected active revision {$expectedRevisionNumber}, actual is {$currentRevNum}.");
            }

            $now = now('UTC');
            $nextRevNum = $this->nextRevisionNumber();

            if ($activeRev !== null) {
                DB::table('branding_revisions')
                    ->where('id', $activeRev->id)
                    ->update(['status' => 'SUPERSEDED', 'updated_at_utc' => $now]);
            }

            // Discard pending draft overrides when performing a full default restore.
            DB::table('branding_revisions')
                ->where('status', 'DRAFT')
                ->delete();

            DB::table('branding_revisions')->insert([
                'revision_number' => $nextRevNum,
                'status' => 'PUBLISHED',
                'reason_code' => $reasonCode,
                'notes' => 'Restored complete default Wi-Fi Roam visual identity',
                'created_by_user_id' => $actorUserId,
                'published_by_user_id' => $actorUserId,
                'published_at_utc' => $now,
                'created_at_utc' => $now,
                'updated_at_utc' => $now,
            ]);

            $this->persistActiveRevisionSetting($nextRevNum, $actorUserId);

            $this->audit->record(
                action: 'branding.defaults_restored',
                actorUserId: $actorUserId,
                actorRole: $actorRole,
                targetType: 'branding',
                targetId: (string) $nextRevNum,
                reasonCode: $reasonCode,
                metadata: [
                    'previous_revision' => $currentRevNum,
                    'new_revision' => $nextRevNum,
                    'result' => 'success',
                ],
                request: $request,
            );

            return [
                'previous_revision_number' => $currentRevNum,
                'active_revision_number' => $nextRevNum,
            ];
        }, 3);
    }

    /**
     * Bump manual same-filename asset cache epoch without changing any source code.
     *
     * @return array{cache_epoch: int}
     */
    public function revalidateManualAssetCache(
        string $reasonCode,
        int $actorUserId,
        ?string $actorRole,
        ?Request $request = null,
    ): array {
        return DB::transaction(function () use ($reasonCode, $actorUserId, $actorRole, $request): array {
            $now = now('UTC');
            DB::table('system_settings')->insertOrIgnore([
                'key' => 'branding_cache_epoch',
                'value_json' => json_encode(1, JSON_THROW_ON_ERROR),
                'updated_by_user_id' => $actorUserId,
                'updated_at_utc' => $now,
            ]);
            $row = DB::table('system_settings')->where('key', 'branding_cache_epoch')->lockForUpdate()->firstOrFail();
            $decoded = json_decode((string) $row->value_json, true);
            $currentEpoch = is_numeric($decoded) ? max(1, (int) $decoded) : 1;
            $nextEpoch = $currentEpoch + 1;

            DB::table('system_settings')->where('key', 'branding_cache_epoch')->update([
                'value_json' => json_encode($nextEpoch, JSON_THROW_ON_ERROR),
                'updated_by_user_id' => $actorUserId,
                'updated_at_utc' => $now,
            ]);

            $this->audit->record(
                action: 'branding.cache_revalidated',
                actorUserId: $actorUserId,
                actorRole: $actorRole,
                targetType: 'branding',
                targetId: 'cache_epoch',
                reasonCode: $reasonCode,
                metadata: ['cache_epoch' => $nextEpoch, 'result' => 'success'],
                request: $request,
            );

            return ['cache_epoch' => $nextEpoch];
        }, 3);
    }

    /**
     * Resolve an override file binary for public delivery (published) or GM-only draft preview.
     *
     * @return array{binary: string, mime_type: string, sha256: string, extension: string, is_draft: bool}|null
     */
    public function resolveOverrideBinary(string $assetKey, bool $draft): ?array
    {
        $rev = $draft ? $this->currentDraftRevision() : $this->activePublishedRevision();
        if ($rev === null) {
            return null;
        }

        $ov = DB::table('branding_asset_overrides')
            ->where('revision_id', $rev->id)
            ->where('asset_key', $assetKey)
            ->first();

        if ($ov === null || (bool) $ov->is_restored_default || empty($ov->storage_path)) {
            return null;
        }

        $path = (string) $ov->storage_path;
        if (! Storage::disk(self::STORAGE_DISK)->exists($path)) {
            return null;
        }

        $bytes = Storage::disk(self::STORAGE_DISK)->get($path);
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        if (! empty($ov->sha256) && hash('sha256', $bytes) !== (string) $ov->sha256) {
            return null;
        }

        return [
            'binary' => $bytes,
            'mime_type' => (string) ($ov->mime_type ?? 'application/octet-stream'),
            'sha256' => (string) ($ov->sha256 ?? hash('sha256', $bytes)),
            'extension' => (string) ($ov->extension ?? 'bin'),
            'is_draft' => $draft,
        ];
    }

    /**
     * Resolve a slot following strict precedence:
     * 1. Valid active published override
     * 2. Valid packaged default asset
     * 3. Safe generic fallback
     *
     * @param  array<string, mixed>  $slot
     * @param  array<string, object>  $overrides
     * @return array<string, mixed>
     */
    private function resolveSlot(
        string $assetKey,
        array $slot,
        array $overrides,
        int $activeRevNum,
        int $cacheEpoch,
    ): array {
        $ov = $overrides[$assetKey] ?? null;
        if ($ov !== null && ! (bool) $ov->is_restored_default && ! empty($ov->storage_path)) {
            $path = (string) $ov->storage_path;
            if (Storage::disk(self::STORAGE_DISK)->exists($path)) {
                $token = "r{$activeRevNum}-".substr((string) ($ov->sha256 ?? '0'), 0, 10);

                return [
                    'asset_key' => $assetKey,
                    'source' => 'override',
                    'url' => "/api/v1/public/branding/assets/{$assetKey}?v={$token}",
                    'default_url' => BrandingAssetRegistry::DEFAULTS_PUBLIC_PREFIX.'/'.$slot['canonical_filename']."?v=e{$cacheEpoch}",
                    'canonical_filename' => (string) $slot['canonical_filename'],
                    'mime_type' => (string) ($ov->mime_type ?? ''),
                    'file_size_bytes' => (int) $ov->file_size_bytes,
                    'version_token' => $token,
                    'focal_point' => (string) $slot['focal_point'],
                    'alt_ar' => (string) $slot['alt_ar'],
                    'alt_en' => (string) $slot['alt_en'],
                ];
            }
        }

        // Packaged default asset (immutable during admin operations; supports manual same-filename replacement)
        $token = "e{$cacheEpoch}-r{$activeRevNum}";
        $defaultUrl = BrandingAssetRegistry::DEFAULTS_PUBLIC_PREFIX.'/'.$slot['canonical_filename']."?v={$token}";

        return [
            'asset_key' => $assetKey,
            'source' => 'default',
            'url' => $defaultUrl,
            'default_url' => $defaultUrl,
            'canonical_filename' => (string) $slot['canonical_filename'],
            'mime_type' => (string) ($slot['approved_mimes'][0] ?? 'image/webp'),
            'file_size_bytes' => null,
            'version_token' => $token,
            'focal_point' => (string) $slot['focal_point'],
            'alt_ar' => (string) $slot['alt_ar'],
            'alt_en' => (string) $slot['alt_en'],
        ];
    }

    private function activePublishedRevision(): ?object
    {
        return DB::table('branding_revisions')
            ->where('status', 'PUBLISHED')
            ->orderByDesc('revision_number')
            ->first();
    }

    private function currentDraftRevision(): ?object
    {
        return DB::table('branding_revisions')
            ->where('status', 'DRAFT')
            ->orderByDesc('id')
            ->first();
    }

    private function getOrCreateDraftRevision(int $actorUserId): object
    {
        $existing = DB::table('branding_revisions')
            ->where('status', 'DRAFT')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $now = now('UTC');
        $nextRevNum = $this->nextRevisionNumber();
        $id = DB::table('branding_revisions')->insertGetId([
            'revision_number' => $nextRevNum,
            'status' => 'DRAFT',
            'created_by_user_id' => $actorUserId,
            'created_at_utc' => $now,
            'updated_at_utc' => $now,
        ]);

        return (object) [
            'id' => $id,
            'revision_number' => $nextRevNum,
            'status' => 'DRAFT',
        ];
    }

    private function nextRevisionNumber(): int
    {
        $max = DB::table('branding_revisions')->max('revision_number');

        return ((int) ($max ?? 0)) + 1;
    }

    /**
     * @return array<string, object>
     */
    private function overridesForRevision(int $revisionId): array
    {
        $rows = DB::table('branding_asset_overrides')
            ->where('revision_id', $revisionId)
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row->asset_key] = $row;
        }

        return $map;
    }

    private function readManualCacheEpoch(): int
    {
        $row = DB::table('system_settings')->where('key', 'branding_cache_epoch')->first();
        if ($row === null) {
            return 1;
        }

        $decoded = json_decode((string) $row->value_json, true);

        return is_numeric($decoded) ? max(1, (int) $decoded) : 1;
    }

    private function persistActiveRevisionSetting(int $revisionNumber, int $actorUserId): void
    {
        DB::table('system_settings')->updateOrInsert(
            ['key' => 'branding_active_revision'],
            [
                'value_json' => json_encode($revisionNumber, JSON_THROW_ON_ERROR),
                'updated_by_user_id' => $actorUserId,
                'updated_at_utc' => now('UTC'),
            ],
        );
    }
}
