<?php

namespace MpcTests\Unit;

use MpcTests\Stubs\ResolverModx;
use PHPUnit\Framework\TestCase;

/** Удаление пакета сохраняет каждый файл сайта из обоих каталогов, а файлы архива не копирует. */
class UninstallFilesTest extends TestCase
{
    private const RESOLVER = __DIR__ . '/../../../../../../_build/resolvers/0auninstall.php';

    private string $core;
    private string $assets;
    private object $transport;

    protected function setUp(): void
    {
        $modx = new ResolverModx();
        if (!defined('MODX_ASSETS_PATH')) {
            define('MODX_ASSETS_PATH', MODX_CORE_PATH . 'assets_root/');
        }
        $this->clean();
        $this->core   = MODX_CORE_PATH . 'components/migxpageconfigurator/';
        $this->assets = MODX_ASSETS_PATH . 'components/migxpageconfigurator/';
        $this->transport = (object)['path' => MODX_CORE_PATH . 'packages/', 'signature' => 'mpc-1', 'modx' => $modx];

        foreach (['exclude_lexicons.inc.php' => 'a', 'elements/s.tpl' => "x\n y", 'lexicon/ru/default.inc.php' => 'l'] as $name => $text) {
            $this->put($this->transport->path . 'mpc-1/modCategory/h/0/migxpageconfigurator/' . $name, $text);
            $this->put($this->core . $name, $text);
        }
        $this->put($this->transport->path . 'mpc-1/modCategory/h/1/migxpageconfigurator/js/a.js', 'js');
        $this->put($this->assets . 'js/a.js', 'js');
    }

    protected function tearDown(): void
    {
        $this->clean();
    }

    private function clean(): void
    {
        foreach (['components', 'packages', 'backup', 'assets_root'] as $dir) {
            $this->remove(MODX_CORE_PATH . $dir);
        }
    }

    private function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            @chmod($path, 0755);
            foreach (array_diff(scandir($path), ['.', '..']) as $name) {
                $this->remove($path . '/' . $name);
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }

    private function put(string $file, string $text): void
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        file_put_contents($file, $text);
    }

    private function uninstall(): array
    {
        $this->transport->modx->resolve(
            self::RESOLVER,
            2,
            [],
            $this->transport
        );
        $root  = (string)(glob(MODX_CORE_PATH . 'backup/*')[0] ?? '');
        $files = [];
        if ($root !== '') {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $files[substr((string)$file, strlen($root) + 1)] = file_get_contents((string)$file);
            }
        }
        ksort($files);
        return $files;
    }

    public function testEverySiteFileIsSaved(): void
    {
        $this->put($this->core . 'elements/s.tpl', 'x y');       // MODX переписал пробелы — правки сайта нет
        $this->put($this->core . 'exclude_lexicons.inc.php', 'правка');
        $this->put($this->core . 'my_exclude.inc.php', '1');
        $this->put($this->core . 'console/own.sh', '2');
        $this->put($this->core . 'services/presets/p.json', '3');
        $this->put($this->assets . 'images/own.svg', '4');
        $this->assertSame([
            'assets/images/own.svg'         => '4',
            'core/console/own.sh'           => '2',
            'core/exclude_lexicons.inc.php' => 'правка',
            'core/my_exclude.inc.php'       => '1',
            'core/services/presets/p.json'  => '3',
        ], $this->uninstall());
        $this->assertStringContainsString('сохранены: 5 шт.', implode('', $this->transport->modx->log));
    }

    public function testUntouchedPackageHasNothingToSave(): void
    {
        $this->assertSame([], $this->uninstall());
        $this->assertStringContainsString('сохранять нечего', implode('', $this->transport->modx->log));
    }

    public function testFailedCopyStopsWithReason(): void
    {
        $this->put($this->core . 'my.php', '1');
        $this->put(MODX_CORE_PATH . 'backup', 'файл на месте каталога');
        try {
            $this->uninstall();
            $this->fail('удаление не остановлено');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Проверьте права и место на диске', $e->getMessage());
        }
    }

    /** В админке отказ приходит чистым JSON: начатый вывод отброшен, пустого ответа 500 нет. */
    public function testManagerGetsJsonRefusal(): void
    {
        $this->put($this->core . 'my.php', '1');
        $this->put(MODX_CORE_PATH . 'backup', 'файл на месте каталога');
        [$status, $type, $body] = $this->request('/connectors/index.php');
        $answer = json_decode($body, true);
        $this->assertIsArray($answer, $body);
        $this->assertFalse($answer['success']);
        $this->assertStringContainsString('Проверьте права и место на диске', $answer['message']);
        $this->assertStringContainsString(' 200 ', $status);
        $this->assertSame('Content-Type: application/json; charset=UTF-8', $type);
        $this->assertStringContainsString('RuntimeException', $this->request('/index.php')[2]);
    }

    /** @return string[] статус, тип и тело ответа веб-запроса, внутри которого идёт удаление */
    private function request(string $script): array
    {
        $values = [
            'core' => MODX_CORE_PATH, 'assets' => MODX_ASSETS_PATH, 'script' => $script,
            'stub' => dirname(__DIR__) . '/Stubs/ResolverModx.php', 'class' => ResolverModx::class,
            'resolver' => self::RESOLVER,
        ];
        $router = MODX_CORE_PATH . 'packages/router.php';
        $this->put($router, '<?php $v = ' . var_export($values, true) . ';' . <<<'PHP'

            ini_set('display_errors', '1');
            define('MODX_CORE_PATH', $v['core']);
            define('MODX_ASSETS_PATH', $v['assets']);
            define('MODX_CONNECTORS_URL', '/connectors/');
            require $v['stub'];
            $_SERVER['SCRIPT_NAME'] = $v['script'];
            $modx = new $v['class']();
            ob_start();
            echo 'начатый вывод';
            ob_start();
            echo 'вложенный';
            $modx->resolve($v['resolver'], 2, [], (object)['path' => MODX_CORE_PATH . 'packages/', 'signature' => 'mpc-1', 'modx' => $modx]);
            PHP);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $host   = (string)stream_socket_get_name($socket, false);
        fclose($socket);
        $server = proc_open([PHP_BINARY, '-S', $host, $router], [2 => ['pipe', 'w']], $pipes);
        try {
            $this->assertStringContainsString('started', (string)fgets($pipes[2]));
            $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20]]);
            $body    = (string)file_get_contents('http://' . $host . '/', false, $context);
            $headers = $http_response_header;
        } finally {
            proc_terminate($server);
            fclose($pipes[2]);
            proc_close($server);
        }
        $type = preg_grep('/^content-type:/i', $headers);
        return [$headers[0], (string)reset($type), $body];
    }
}
