<?php

declare(strict_types=1);

namespace Shipink\Tests;

use PHPUnit\Framework\TestCase;
use Shipink\Exception\ConnectionException;
use Shipink\Exception\TimeoutException;
use Shipink\Http\CurlSender;

/** Real HTTP, against PHP's built-in server on localhost. */
final class CurlSenderTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;
    private static string $base = '';

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        $process = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__ . '/server.php'],
            [['pipe', 'r'], ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        self::$server = $process;
        self::$base = 'http://' . $address;

        for ($i = 0; $i < 100; $i++) {
            $probe = @fsockopen('127.0.0.1', (int) substr($address, strrpos($address, ':') + 1), $errno, $error, 0.1);
            if (is_resource($probe)) {
                fclose($probe);
                return;
            }
            usleep(50_000);
        }
        self::fail('the local test server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
    }

    public function testSendsMethodHeadersAndBody(): void
    {
        $sender = new CurlSender();

        $response = $sender->send(
            'PUT',
            self::$base . '/orders/a%20b?x=1',
            ['Authorization' => 'Bearer t', 'Content-Type' => 'application/json'],
            '{"note":"çay"}',
            5.0,
        );
        $second = $sender->send('GET', self::$base . '/cards?status=503', [], null, 5.0);

        self::assertSame(200, $response->status);
        self::assertSame(
            ['method' => 'PUT', 'path' => '/orders/a%20b?x=1', 'authorization' => 'Bearer t', 'content_type' => 'application/json', 'body' => '{"note":"çay"}'],
            json_decode($response->body, true),
        );
        self::assertSame(503, $second->status);
        self::assertSame('GET', json_decode($second->body, true)['method']);
    }

    public function testASlowAnswerIsATimeout(): void
    {
        $this->expectException(TimeoutException::class);
        (new CurlSender())->send('GET', self::$base . '/orders?sleep=2', [], null, 0.3);
    }

    public function testASlowAnswerOnAReusedConnectionIsStillATimeout(): void
    {
        $sender = new CurlSender();
        $sender->send('GET', self::$base . '/orders', [], null, 5.0); // opens the connection

        $this->expectException(TimeoutException::class);
        $sender->send('GET', self::$base . '/orders?sleep=2', [], null, 0.3);
    }

    public function testCurlOptionsCannotReplaceWhatTheRequestNeeds(): void
    {
        $sender = new CurlSender(curlOptions: [CURLOPT_HTTPHEADER => ['X-Other: 1'], CURLOPT_URL => 'http://127.0.0.1:1/']);

        $response = $sender->send('GET', self::$base . '/orders', ['Authorization' => 'Bearer t'], null, 5.0);

        self::assertSame('Bearer t', json_decode($response->body, true)['authorization']);
    }

    public function testAnUnreachableServerIsAConnectionError(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket); // nothing listens here any more

        $this->expectException(ConnectionException::class);
        (new CurlSender())->send('GET', 'http://' . $address . '/orders', [], null, 2.0);
    }
}
