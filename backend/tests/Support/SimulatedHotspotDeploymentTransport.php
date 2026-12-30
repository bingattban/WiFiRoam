<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Routers\Contracts\HotspotDeploymentTransportInterface;

/**
 * Labeled in-memory simulated HotSpot deployment transport for automated software tests ONLY.
 *
 * NEVER bound in production and NEVER treated as physical MikroTik RouterOS v6/v7 qualification.
 */
final class SimulatedHotspotDeploymentTransport implements HotspotDeploymentTransportInterface
{
    public const TRANSPORT_MODE = 'LABELED_SIMULATED_TEST_TRANSPORT';

    /** @var array<string, array<string, string>> routerKey => [relative_path => content] */
    public array $liveFiles = [];

    /** @var array<string, array<string, string>> stageRef => [relative_path => content] */
    public array $stagedBuffers = [];

    public bool $failNextStaging = false;

    public ?\Closure $beforeNextStage = null;

    public bool $throwAfterNextActivation = false;

    public int $stageCallCount = 0;

    public bool $failNextActivation = false;

    public bool $corruptNextStagingHash = false;

    public bool $failNextReadBackUnreachable = false;

    public bool $corruptNextReadBackHash = false;

    public int $rollbackCallCount = 0;

    public bool $omitMissingEvidence = false;

    public bool $ackRollbackWithoutWriting = false;

    public bool $changeLiveBeforeActivation = false;

    private bool $postActivationReadBackPending = false;

    public function seedRouterFiles(int $routerId, string $profileName, array $files): void
    {
        $key = $this->routerKey($routerId, $profileName);
        $this->liveFiles[$key] = $files;
    }

    /**
     * @return array<string, string>
     */
    public function getRouterFiles(int $routerId, string $profileName): array
    {
        return $this->liveFiles[$this->routerKey($routerId, $profileName)] ?? [];
    }

    public function stageAssets(object $router, object $profile, array $stagedFiles): array
    {
        $this->stageCallCount++;
        if ($this->beforeNextStage !== null) {
            $callback = $this->beforeNextStage;
            $this->beforeNextStage = null;
            $callback();
        }
        if ($this->failNextStaging) {
            $this->failNextStaging = false;

            return [
                'staged' => false,
                'stage_ref' => null,
                'staged_hashes' => [],
                'error' => 'Simulated interrupted asset transfer during staging.',
                'transport_mode' => self::TRANSPORT_MODE,
            ];
        }

        $stageRef = 'sim-stage-'.bin2hex(random_bytes(6));
        $buffer = [];
        $hashes = [];
        foreach ($stagedFiles as $file) {
            $buffer[$file['relative_path']] = $file['content'];
            $hashes[$file['relative_path']] = hash('sha256', $file['content']);
        }
        $this->stagedBuffers[$stageRef] = $buffer;
        if ($this->corruptNextStagingHash) {
            $this->corruptNextStagingHash = false;
            $hashes[array_key_first($hashes)] = str_repeat('0', 64);
        }

        return [
            'staged' => true,
            'stage_ref' => $stageRef,
            'staged_hashes' => $hashes,
            'error' => null,
            'transport_mode' => self::TRANSPORT_MODE,
        ];
    }

    public function activateStagedAssets(object $router, object $profile, string $stageRef, array $targetFiles, array $removeRelativePaths, array $expectedLiveHashes, array $expectedMissingPaths): array
    {
        if ($this->failNextActivation) {
            $this->failNextActivation = false;

            return [
                'activated' => false,
                'error' => 'Simulated activation failure on router.',
                'transport_mode' => self::TRANSPORT_MODE,
            ];
        }

        $staged = $this->stagedBuffers[$stageRef] ?? null;
        if ($staged === null) {
            return [
                'activated' => false,
                'error' => "Unknown stage reference '{$stageRef}'.",
                'transport_mode' => self::TRANSPORT_MODE,
            ];
        }

        $key = $this->routerKey((int) $router->id, (string) $profile->profile_name);
        if (! isset($this->liveFiles[$key])) {
            $this->liveFiles[$key] = [];
        }
        if ($this->changeLiveBeforeActivation) {
            $this->changeLiveBeforeActivation = false;
            $this->liveFiles[$key]['login.html'] .= '<!-- concurrent external edit -->';
        }
        $preconditionFailed = false;
        foreach ($expectedLiveHashes as $path => $hash) {
            if (! array_key_exists($path, $this->liveFiles[$key]) || ! hash_equals($hash, hash('sha256', $this->liveFiles[$key][$path]))) {
                $preconditionFailed = true;
            }
        }
        foreach ($expectedMissingPaths as $path) {
            if (array_key_exists($path, $this->liveFiles[$key])) {
                $preconditionFailed = true;
            }
        }
        if ($preconditionFailed) {
            unset($this->stagedBuffers[$stageRef]);

            return ['activated' => false, 'precondition_failed' => true, 'error' => 'Simulated live drift.', 'transport_mode' => self::TRANSPORT_MODE];
        }
        foreach ($staged as $relPath => $content) {
            $this->liveFiles[$key][$relPath] = $content;
        }
        foreach ($removeRelativePaths as $path) {
            unset($this->liveFiles[$key][$path]);
        }
        unset($this->stagedBuffers[$stageRef]);
        $this->postActivationReadBackPending = true;
        if ($this->throwAfterNextActivation) {
            $this->throwAfterNextActivation = false;
            throw new \RuntimeException('Simulated loss of activation response.');
        }

        return [
            'activated' => true,
            'error' => null,
            'transport_mode' => self::TRANSPORT_MODE,
        ];
    }

    public function readBackVerify(object $router, object $profile, array $expectedRelativePaths): array
    {
        $postActivation = $this->postActivationReadBackPending;
        $this->postActivationReadBackPending = false;
        if ($postActivation && $this->failNextReadBackUnreachable) {
            $this->failNextReadBackUnreachable = false;

            return [
                'reachable' => false,
                'observed_files' => [],
                'missing_paths' => [],
                'observed_at_utc' => gmdate('c'),
                'error' => 'Simulated timeout during independent read-back verification.',
                'transport_mode' => self::TRANSPORT_MODE,
            ];
        }

        $key = $this->routerKey((int) $router->id, (string) $profile->profile_name);
        $files = $this->liveFiles[$key] ?? [];
        $observed = [];
        $missing = [];

        foreach ($expectedRelativePaths as $relPath) {
            if (! array_key_exists($relPath, $files)) {
                if (! $this->omitMissingEvidence) {
                    $missing[] = $relPath;
                }

                continue;
            }
            $content = $files[$relPath];
            $sha = $postActivation && $this->corruptNextReadBackHash
                ? hash('sha256', $content.'__corrupted_on_wire__')
                : hash('sha256', $content);
            $observed[$relPath] = [
                'content' => $content,
                'sha256' => $sha,
            ];
        }
        if ($postActivation) {
            $this->corruptNextReadBackHash = false;
        }

        return [
            'reachable' => true,
            'observed_files' => $observed,
            'missing_paths' => $missing,
            'observed_at_utc' => gmdate('c'),
            'error' => null,
            'transport_mode' => self::TRANSPORT_MODE,
        ];
    }

    public function rollbackStagedOrRestore(object $router, object $profile, array $restoreFiles, array $removeRelativePaths): array
    {
        $this->rollbackCallCount++;
        $key = $this->routerKey((int) $router->id, (string) $profile->profile_name);
        if (! isset($this->liveFiles[$key])) {
            $this->liveFiles[$key] = [];
        }
        if (! $this->ackRollbackWithoutWriting) {
            foreach ($restoreFiles as $file) {
                $this->liveFiles[$key][$file['relative_path']] = $file['content'];
            }
            foreach ($removeRelativePaths as $path) {
                unset($this->liveFiles[$key][$path]);
            }
        }

        return [
            'restored' => true,
            'error' => null,
            'transport_mode' => self::TRANSPORT_MODE,
        ];
    }

    private function routerKey(int $routerId, string $profileName): string
    {
        return $routerId.':'.$profileName;
    }
}
