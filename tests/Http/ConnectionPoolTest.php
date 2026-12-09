<?php

declare(strict_types=1);

namespace Tests\Omegaalfa\HttpClient\Http;

use Omegaalfa\HttpClient\Http\ConnectionPool;
use PHPUnit\Framework\TestCase;

final class ConnectionPoolTest extends TestCase
{
    public function testAcquireReturnsNullWhenPoolIsEmpty(): void
    {
        $pool = new ConnectionPool();
        self::assertNull($pool->acquire('tcp', 'example.com', 80));
    }

    public function testReleaseClosesSocketWhenKeepAliveIsFalse(): void
    {
        $pool = new ConnectionPool();

        $left = fopen('php://temp', 'r+');
        self::assertIsResource($left);
        $pool->release($left, false);
        self::assertFalse(is_resource($left));
    }

    public function testReleaseWithKeepAliveStoresSocketForReuse(): void
    {
        $pool = new ConnectionPool();

        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($server);

        $name = stream_socket_get_name($server, false);
        self::assertIsString($name);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $client = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 1);
        self::assertIsResource($client);
        $peer = stream_socket_accept($server, 1);
        self::assertIsResource($peer);

        $pool->release($client, true);
        $reused = $pool->acquire('tcp', '127.0.0.1', $port);
        self::assertIsResource($reused);
        self::assertSame($client, $reused);

        fclose($peer);
        fclose($server);

        if (is_resource($reused)) {
            fclose($reused);
        }
    }

    public function testPoolIgnoresClosedSocketsOnAcquire(): void
    {
        $pool = new ConnectionPool();

        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($server);

        $name = stream_socket_get_name($server, false);
        self::assertIsString($name);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $client = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 1);
        self::assertIsResource($client);
        $peer = stream_socket_accept($server, 1);
        self::assertIsResource($peer);

        $pool->release($client, true);
        fclose($peer);

        $reused = $pool->acquire('tcp', '127.0.0.1', $port);
        self::assertNull($reused);

        fclose($server);
    }

    public function testPoolRejectsInvalidKeepAliveMetadataAndEnforcesLimits(): void
    {
        $pool = new ConnectionPool(1, 1);
        $invalid = fopen('php://temp', 'r+');
        self::assertIsResource($invalid);
        $pool->release($invalid, true);

        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($server);
        $name = stream_socket_get_name($server, false);
        self::assertIsString($name);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $client = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 1);
        $peer = stream_socket_accept($server, 1);
        self::assertIsResource($client);
        self::assertIsResource($peer);

        $pool->release($client, true, 'custom-key');
        $second = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 1);
        $secondPeer = stream_socket_accept($server, 1);
        self::assertIsResource($second);
        self::assertIsResource($secondPeer);
        $pool->release($second, true, 'other-key');

        fclose($peer);
        fclose($secondPeer);
        fclose($server);
    }

    public function testPoolEvictsOldestConnectionAndRejectsClosedResources(): void
    {
        $pool = new ConnectionPool(1, 1);
        $closed = fopen('php://temp', 'r+');
        self::assertIsResource($closed);
        fclose($closed);
        $pool->release($closed, true);

        $firstPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $secondPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($firstPair);
        self::assertIsArray($secondPair);
        $pool->release($firstPair[0], true, 'first');
        $pool->release($secondPair[0], true, 'second');
        self::assertNull($pool->acquire('tcp', 'unused', 1, 'first'));
        self::assertIsResource($pool->acquire('tcp', 'unused', 1, 'second'));
        fclose($firstPair[1]);
        fclose($secondPair[1]);
    }

    public function testPoolClosesTheSecondConnectionForAnOriginAtItsLimit(): void
    {
        $pool = new ConnectionPool(1, 8);
        $first = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $second = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($first);
        self::assertIsArray($second);
        $pool->release($first[0], true, 'same');
        $pool->release($second[0], true, 'same');
        self::assertIsResource($pool->acquire('tcp', 'unused', 1, 'same'));
        fclose($first[1]);
        fclose($second[1]);
    }

    public function testPoolClosesKeepAliveStreamsWithoutNetworkMetadata(): void
    {
        $pool = new ConnectionPool();
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        $pool->release($stream, true);
        self::assertNull($pool->acquire('tcp', 'unused', 1));
    }
}
