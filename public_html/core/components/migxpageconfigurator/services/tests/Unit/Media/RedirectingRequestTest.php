<?php

namespace MpcTests\Unit\Media;

use MpcServices\Handlers\Media\RedirectingRequest;
use PHPUnit\Framework\TestCase;

/** Запросы идут только к локальному серверу, поднятому самим тестом. */
class RedirectingRequestTest extends TestCase
{
    /** @var resource|null */
    private static $server;
    private static string $dir;
    private static string $base;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/mpc_redirect_' . bin2hex(random_bytes(4));
        mkdir(self::$dir);
        file_put_contents(self::$dir . '/r.php', <<<'PHP'
<?php
$path = $_SERVER['REQUEST_URI'];
if ($path === '/file') { header('Content-Type: image/png'); echo 'DATA'; return true; }
if ($path === '/loop') { header('Location: /loop', true, 302); return true; }
if ($path === '/step') { header('Location: /file', true, 302); return true; }
if ($path === '/away') { header('Location: /denied', true, 302); return true; }
http_response_code(404);
PHP
        );
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port   = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::$base   = 'http://127.0.0.1:' . $port;
        self::$server = proc_open(
            ['exec' => PHP_BINARY, '-S', '127.0.0.1:' . $port, self::$dir . '/r.php'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes
        );
        for ($i = 0; $i < 50; $i++) {
            if ($probe = @fsockopen('127.0.0.1', $port)) {
                fclose($probe);
                return;
            }
            usleep(50000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
        proc_close(self::$server);
        unlink(self::$dir . '/r.php');
        rmdir(self::$dir);
    }

    private function request(string $path, array &$seen = []): array
    {
        $request = new RedirectingRequest(static function (string $url) use (&$seen): ?array {
            $seen[] = parse_url($url, PHP_URL_PATH);
            return strpos($url, '/denied') === false ? [] : null;
        });
        return $request->run(self::$base . $path, [CURLOPT_TIMEOUT => 5]);
    }

    public function testEveryStepIsChecked(): void
    {
        $seen   = [];
        $result = $this->request('/step', $seen);
        $this->assertSame(['/step', '/file'], $seen);
        $this->assertSame('DATA', $result['content']);
        $this->assertSame('image/png', $result['type']);
    }

    public function testDeniedAddressIsNotRequested(): void
    {
        $result = $this->request('/away');
        $this->assertTrue($result['blocked']);
        $this->assertFalse($result['content']);
    }

    public function testNumberOfRedirectsIsLimited(): void
    {
        $seen   = [];
        $result = $this->request('/loop', $seen);
        $this->assertFalse($result['content']);
        $this->assertCount(RedirectingRequest::MAX_REDIRECTS + 1, $seen);
    }
}
