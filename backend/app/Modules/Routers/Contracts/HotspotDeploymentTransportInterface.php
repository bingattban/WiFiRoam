<?php

declare(strict_types=1);

namespace App\Modules\Routers\Contracts;

/**
 * Shared authorized HotSpot deployment connector boundary (LP-02 through LP-07).
 *
 * Separates staging, activation, independent read-back verification, and rollback so that
 * observed router state is NEVER promoted from an API request boolean or write acknowledgement alone.
 *
 * Production deployments bind a real authorized RouterOS transport over the management tunnel;
 * automated software tests may bind a labeled simulated transport strictly under tests/Support/.
 */
interface HotspotDeploymentTransportInterface
{
    /**
     * Stage prepared HotSpot files onto the router without activating them yet.
     *
     * @param  list<array{relative_path: string, content: string, sha256: string}>  $stagedFiles
     * @return array{
     *     staged: bool,
     *     stage_ref: string|null,
     *     staged_hashes: array<string, string>,
     *     error: string|null,
     *     transport_mode: string
     * }
     */
    public function stageAssets(object $router, object $profile, array $stagedFiles): array;

    /**
     * Atomically or safely activate previously staged assets in the target HotSpot directory.
     * Under the adapter's exclusive profile/storage lock, compare all expected hashes and
     * confirmed missing paths immediately before the first write/delete. A failed
     * precondition MUST leave live files unchanged. Never delete non-targeted/shared files.
     *
     * @param  list<array{relative_path: string, content: string, sha256: string}>  $targetFiles
     * @param  list<string>  $removeRelativePaths
     * @param  array<string, string>  $expectedLiveHashes
     * @param  list<string>  $expectedMissingPaths
     * @return array{
     *     activated: bool,
     *     precondition_failed?: bool,
     *     error: string|null,
     *     transport_mode: string
     * }
     */
    public function activateStagedAssets(object $router, object $profile, string $stageRef, array $targetFiles, array $removeRelativePaths, array $expectedLiveHashes, array $expectedMissingPaths): array;

    /**
     * Independently read back live HotSpot files from the router and compute observed SHA-256 digests.
     * missing_paths must identify positively confirmed absence; do not treat read errors
     * or an incomplete enumeration as an absent file.
     *
     * @param  list<string>  $expectedRelativePaths
     * @return array{
     *     reachable: bool,
     *     observed_files: array<string, array{content?: string, sha256: string}>,
     *     missing_paths: list<string>,
     *     observed_at_utc: string,
     *     error: string|null,
     *     transport_mode: string
     * }
     */
    public function readBackVerify(object $router, object $profile, array $expectedRelativePaths): array;

    /**
     * Safely restore previous or original files when activation or independent read-back verification fails.
     * Remove only listed paths created by the failed deployment which were positively
     * absent immediately before operation. Refuse unsafe/shared paths and report failure
     * if the adapter cannot guarantee isolation.
     *
     * @param  list<array{relative_path: string, content: string, sha256: string}>  $restoreFiles
     * @param  list<string>  $removeRelativePaths
     * @return array{
     *     restored: bool,
     *     error: string|null,
     *     transport_mode: string
     * }
     */
    public function rollbackStagedOrRestore(object $router, object $profile, array $restoreFiles, array $removeRelativePaths): array;
}
