<?php

namespace MpcTests\Unit;

use MpcServices\Handlers\Grabber\LexiconManager;
use MpcServices\Mpc;
use MpcTests\Stubs\ModxStub;
use PHPUnit\Framework\TestCase;

/** Свойства пакета, которые легко потерять незаметно. */
class PackageFilesTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    public function testConsoleScriptsRefuseWeb(): void
    {
        $files = glob($this->root() . '/console/*.php');
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $this->assertMatchesRegularExpression('/PHP_SAPI|php_sapi_name/', (string)file_get_contents($file), basename($file));
        }
    }

    public function testCoreDirectoryIsClosed(): void
    {
        $this->assertStringContainsString('denied', (string)file_get_contents($this->root() . '/.htaccess'));
    }

    public function testControllerDataIsEscaped(): void
    {
        $src = (string)file_get_contents($this->root() . '/controllers/res/mpctype/update.class.php');
        foreach (['JSON_HEX_TAG', 'JSON_HEX_AMP', 'JSON_HEX_APOS', 'JSON_HEX_QUOT'] as $flag) {
            $this->assertStringContainsString($flag, $src);
        }
    }

    public function testCutWithoutLexicons(): void
    {
        (new LexiconManager(new ModxStub(), ['useLexicons' => false]))->createLexicons(['p' => ['a' => 'b']]);
        $this->addToAssertionCount(1);
    }

    public function testHttpsDetection(): void
    {
        $class  = new \ReflectionClass(Mpc::class);
        $mpc    = $class->newInstanceWithoutConstructor();
        $method = $class->getMethod('isHttps');
        $method->setAccessible(true);
        $saved = $_SERVER;
        foreach ([[[], false], [['HTTPS' => 'on'], true], [['HTTPS' => 'off'], false],
                  [['SERVER_PORT' => '443'], true], [['HTTP_X_FORWARDED_PROTO' => 'https'], true]] as [$server, $expected]) {
            $_SERVER = $server;
            $actual  = $method->invoke($mpc);
            $_SERVER = $saved;
            $this->assertSame($expected, $actual);
        }
    }

    public function testDebugIsOffAfterInstall(): void
    {
        $settings = include dirname(__DIR__, 6) . '/_build/elements/settings.php';
        $this->assertEmpty($settings['mpc_debug']['value']);
    }
}
