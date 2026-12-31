<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

use App\Modules\Routers\Contracts\RouterOsReadOnlyApiSession;
use DomainException;
use SensitiveParameter;

/**
 * Framed RouterOS API read-only connection. Each command is allowlisted;
 * there is no public arbitrary command or script execution method.
 */
final class RouterOsReadOnlyApiConnection implements RouterOsReadOnlyApiSession
{
    private const MAX_WORD_BYTES = 2_097_280;

    private const MAX_SESSION_BYTES = 16_777_216;

    private const MAX_SENTENCES = 5000;

    private int $receivedBytes = 0;

    private float $deadline;

    /** @param resource $socket */
    public function __construct(private $socket, string $username, #[SensitiveParameter] string $password)
    {
        $this->deadline = hrtime(true) / 1_000_000_000 + 45.0;
        $login = $this->exchange(['/login', '=name='.$username, '=password='.$password]);
        // The pre-6.43 challenge mechanism is not supported; an unexpected
        // challenge or reply must fail before issuing inventory commands.
        if ($login['rows'] !== [] || $login['done'] !== []) {
            throw new DomainException('HOTSPOT_MANAGEMENT_AUTH_FAILED: Unsupported or unconfirmed API login.');
        }
    }

    public function readRows(string $resource, ?string $exactName = null): array
    {
        $words = match ($resource) {
            'identity' => ['/system/identity/print', '=.proplist=name'],
            'version' => ['/system/resource/print', '=.proplist=version'],
            'profiles' => ['/ip/hotspot/profile/print', '=.proplist=name,html-directory,html-directory-override,use-radius'],
            'files' => ['/file/print', '=.proplist=name,type,size'],
            'file_contents' => ['/file/print', '=.proplist=name,type,size,contents'],
            default => throw new DomainException('HOTSPOT_MANAGEMENT_COMMAND_DENIED: Unsupported read-only operation.'),
        };

        if ($resource === 'file_contents') {
            if ($exactName === null || strlen($exactName) > 512 || preg_match('~^[A-Za-z0-9._/-]+$~D', $exactName) !== 1) {
                throw new DomainException('HOTSPOT_MANAGEMENT_COMMAND_DENIED: Exact file selection is required.');
            }
            foreach (explode('/', $exactName) as $segment) {
                if ($segment === '' || $segment === '.' || $segment === '..') {
                    throw new DomainException('HOTSPOT_MANAGEMENT_COMMAND_DENIED: Unsafe file selection.');
                }
            }
            $words[] = '?name='.$exactName;
        } elseif ($exactName !== null) {
            throw new DomainException('HOTSPOT_MANAGEMENT_COMMAND_DENIED: Unexpected selector.');
        }

        $result = $this->exchange($words);
        if ($result['done'] !== []) {
            throw new DomainException('HOTSPOT_MANAGEMENT_PROTOCOL_ERROR: Unconfirmed read completion.');
        }

        return $result['rows'];
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
    }

    /**
     * @param  list<string>  $words
     * @return array{rows:list<array<string, string>>,done:array<string, string>}
     */
    private function exchange(#[SensitiveParameter] array $words): array
    {
        $sentence = '';
        foreach ($words as $word) {
            $length = strlen($word);
            if ($length < 0x80) {
                $sentence .= chr($length);
            } elseif ($length < 0x4000) {
                $sentence .= pack('n', $length | 0x8000);
            } else {
                throw new DomainException('HOTSPOT_MANAGEMENT_PROTOCOL_ERROR: Outgoing word exceeds the read-only request limit.');
            }
            $sentence .= $word;
        }
        $sentence .= "\0";
        $offset = 0;
        while ($offset < strlen($sentence)) {
            $this->setBoundedTimeout();
            $written = @fwrite($this->socket, substr($sentence, $offset));
            if ($written === false || $written === 0) {
                throw new DomainException('HOTSPOT_MANAGEMENT_UNREACHABLE: Incomplete API request.');
            }
            $offset += $written;
        }

        $rows = [];
        $empty = false;
        for ($i = 0; $i < self::MAX_SENTENCES; $i++) {
            $reply = $this->readSentence();
            $kind = array_shift($reply);
            if (! in_array($kind, ['!re', '!done', '!empty'], true)) {
                throw new DomainException('HOTSPOT_MANAGEMENT_READ_FAILED: Device rejected the request or sent an unsupported response.');
            }

            $attributes = [];
            foreach ($reply as $word) {
                $separator = strpos($word, '=', 1);
                if (! str_starts_with($word, '=') || $separator === false) {
                    throw new DomainException('HOTSPOT_MANAGEMENT_PROTOCOL_ERROR: Invalid API attribute.');
                }
                $key = substr($word, 1, $separator - 1);
                if ($key === '' || array_key_exists($key, $attributes)) {
                    throw new DomainException('HOTSPOT_MANAGEMENT_PROTOCOL_ERROR: Duplicate or empty API attribute.');
                }
                $attributes[$key] = substr($word, $separator + 1);
            }

            if ($kind === '!done') {
                return ['rows' => $rows, 'done' => $attributes];
            }
            if ($empty || ($kind === '!empty' && ($attributes !== [] || $rows !== []))) {
                throw new DomainException('HOTSPOT_MANAGEMENT_PROTOCOL_ERROR: Conflicting empty response.');
            }
            if ($kind === '!re') {
                $rows[] = $attributes;
            } else {
                $empty = true;
            }
        }

        throw new DomainException('HOTSPOT_MANAGEMENT_LIMIT_EXCEEDED: API response inventory is too large.');
    }

    /** @return list<string> */
    private function readSentence(): array
    {
        $words = [];
        for ($i = 0; $i < 64; $i++) {
            $first = ord($this->readExact(1));
            if ($first < 0x80) {
                $length = $first;
            } elseif ($first < 0xC0) {
                $length = (($first & 0x3F) << 8) | ord($this->readExact(1));
            } elseif ($first < 0xE0) {
                $length = (($first & 0x1F) << 16) | (ord($this->readExact(1)) << 8) | ord($this->readExact(1));
            } elseif ($first < 0xF0) {
                $length = (($first & 0x0F) << 24) | (ord($this->readExact(1)) << 16) | (ord($this->readExact(1)) << 8) | ord($this->readExact(1));
            } else {
                // All 5-byte word lengths exceed our legitimate inventory bound;
                // higher prefixes are control bytes, not normal API words.
                throw new DomainException('HOTSPOT_MANAGEMENT_PROTOCOL_ERROR: Unsupported API word length.');
            }

            if ($length === 0) {
                if ($words === []) {
                    throw new DomainException('HOTSPOT_MANAGEMENT_PROTOCOL_ERROR: Empty API reply.');
                }

                return $words;
            }
            if ($length > self::MAX_WORD_BYTES) {
                throw new DomainException('HOTSPOT_MANAGEMENT_LIMIT_EXCEEDED: API word exceeds safe byte limit.');
            }
            $words[] = $this->readExact($length);
        }

        throw new DomainException('HOTSPOT_MANAGEMENT_LIMIT_EXCEEDED: Too many words in API response.');
    }

    private function readExact(int $length): string
    {
        if ($this->receivedBytes + $length > self::MAX_SESSION_BYTES) {
            throw new DomainException('HOTSPOT_MANAGEMENT_LIMIT_EXCEEDED: API session exceeds safe byte limit.');
        }
        $buffer = '';
        while (strlen($buffer) < $length) {
            $this->setBoundedTimeout();
            $chunk = @fread($this->socket, min(8192, $length - strlen($buffer)));
            if ($chunk === false || $chunk === '') {
                throw new DomainException('HOTSPOT_MANAGEMENT_UNREACHABLE: API response was interrupted or timed out.');
            }
            $buffer .= $chunk;
        }
        $this->receivedBytes += $length;

        return $buffer;
    }

    private function setBoundedTimeout(): void
    {
        $remaining = min(5.0, $this->deadline - hrtime(true) / 1_000_000_000);
        if ($remaining <= 0.0) {
            throw new DomainException('HOTSPOT_MANAGEMENT_UNREACHABLE: API discovery deadline expired.');
        }
        $seconds = (int) floor($remaining);
        $microseconds = max(1, (int) (($remaining - $seconds) * 1_000_000));
        if (! stream_set_timeout($this->socket, $seconds, $microseconds)) {
            throw new DomainException('HOTSPOT_MANAGEMENT_UNREACHABLE: Unable to apply API timeout.');
        }
    }
}
