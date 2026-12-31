<?php

declare(strict_types=1);

namespace App\Modules\Routers\Contracts;

/**
 * Narrow low-level transport seam for qualified RouterOS HotSpot file operations
 * over the private management VPN (API-SSL or separately qualified SFTP over VPN).
 * Implementations MUST never use plaintext FTP/Telnet or arbitrary CLI execution.
 */
interface HotspotDeploymentBackendInterface
{
    /**
     * Read live file bytes for a normalized router-local full path (e.g. "flash/hotspot/login.html").
     * Returns ['status' => 'FOUND', 'content' => string] for an exact byte read,
     * ['status' => 'ABSENT'] ONLY when absence is positively confirmed by complete directory listing,
     * or ['status' => 'ERROR', 'error' => string] on timeout/unreachable/truncation.
     *
     * @param  array{vpn_ip:string,certificate_sha256:string,username:string,password:string,identity:string}  $enrollment
     * @return array{status:'FOUND'|'ABSENT'|'ERROR',content?:string,error?:string}
     */
    public function readFile(array $enrollment, string $fullRouterPath): array;

    /**
     * Write exact bytes to a normalized router-local full path and confirm written byte length.
     *
     * @param  array{vpn_ip:string,certificate_sha256:string,username:string,password:string,identity:string}  $enrollment
     * @return array{ok:bool,error:?string}
     */
    public function writeFile(array $enrollment, string $fullRouterPath, string $bytes): array;

    /**
     * Delete a single normalized router-local file path (never a directory or shared root).
     *
     * @param  array{vpn_ip:string,certificate_sha256:string,username:string,password:string,identity:string}  $enrollment
     * @return array{ok:bool,error:?string}
     */
    public function deleteFile(array $enrollment, string $fullRouterPath): array;
}
