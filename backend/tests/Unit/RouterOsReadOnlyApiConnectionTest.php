<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Routers\Services\RouterOsReadOnlyApiConnection;
use DomainException;
use PHPUnit\Framework\TestCase;

final class RouterOsReadOnlyApiConnectionTest extends TestCase
{
    public function test_read_only_wire_framing_preserves_binary_content_and_denies_arbitrary_commands(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($sockets);
        [$client, $device] = $sockets;
        $session = null;
        try {
            $payload = str_repeat("\x00\xffA", 60);
            $response = $this->sentence(['!done'])
                .$this->sentence(['!re', '=name=flash/hotspot/logo.png', '=contents='.$payload])
                .$this->sentence(['!done']);
            $this->assertSame(strlen($response), fwrite($device, $response));

            $password = bin2hex(random_bytes(16));
            $session = new RouterOsReadOnlyApiConnection($client, 'reader', $password);
            $this->assertSame([['name' => 'flash/hotspot/logo.png', 'contents' => $payload]], $session->readRows('file_contents', 'flash/hotspot/logo.png'));

            $expected = $this->sentence(['/login', '=name=reader', '=password='.$password])
                .$this->sentence(['/file/print', '=.proplist=name,type,size,contents', '?name=flash/hotspot/logo.png']);
            stream_set_timeout($device, 1);
            $this->assertSame($expected, stream_get_contents($device, strlen($expected)));

            $this->expectException(DomainException::class);
            $this->expectExceptionMessage('HOTSPOT_MANAGEMENT_COMMAND_DENIED');
            $session->readRows('/file/remove');
        } finally {
            if ($session !== null) {
                $session->close();
            } elseif (is_resource($client)) {
                fclose($client);
            }
            fclose($device);
        }
    }

    /** @param list<string> $words */
    private function sentence(array $words): string
    {
        $encoded = '';
        foreach ($words as $word) {
            $length = strlen($word);
            $encoded .= ($length < 128 ? chr($length) : pack('n', $length | 0x8000)).$word;
        }

        return $encoded."\0";
    }
}
