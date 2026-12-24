<?php

namespace MpcTests\Unit;

use MpcServices\Handlers\FenomDataGuard;
use MpcServices\Handlers\FenomFormatter;
use MpcServices\Handlers\Support\Dir;
use PHPUnit\Framework\TestCase;

/** Пути, права каталогов и кодирование имён: свойства, которые легко потерять незаметно. */
class SiteFilesTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    public function testPluginLoadsFromCorePath(): void
    {
        $core = sys_get_temp_dir() . '/mpc-core-' . uniqid() . '/';
        $dir  = $core . 'components/migxpageconfigurator/services/vendor/';
        mkdir($dir, 0755, true);
        file_put_contents($dir . 'autoload.php', '<?php $GLOBALS["mpcAutoload"] = __FILE__;');
        $modx = new class ($core) {
            public object $event;
            private string $core;

            public function __construct(string $core)
            {
                $this->core  = $core;
                $this->event = (object)['name' => 'NoSuchEventHandler'];
            }

            public function getOption(string $key, $options = null, $default = null)
            {
                return $key === 'core_path' ? $this->core : ($key === 'base_path' ? '/nowhere/' : $default);
            }
        };
        defined('MODX_CORE_PATH') || define('MODX_CORE_PATH', '/nowhere/core/');
        $scriptProperties = [];
        unset($GLOBALS['mpcAutoload']);
        include $this->root() . '/elements/plugins/plugin.migxpageconfigurator.php';

        $this->assertSame($dir . 'autoload.php', $GLOBALS['mpcAutoload'] ?? null);
        unlink($dir . 'autoload.php');
    }

    public function testNoWorldWritableDirectories(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root() . '/services/custom', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (substr((string)$file, -4) === '.php') {
                $this->assertDoesNotMatchRegularExpression('/mkdir\([^;]*0777/', (string)file_get_contents((string)$file), (string)$file);
            }
        }
    }

    public function testDirectoryFailureIsReported(): void
    {
        $file = (string)tempnam(sys_get_temp_dir(), 'mpc');
        try {
            Dir::make($file . '/sub');
            $this->fail('Каталог внутри файла создать нельзя');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($file, $e->getMessage());
        } finally {
            unlink($file);
        }
    }

    public function testBraceInSectionNameIsEncodedOnce(): void
    {
        $name = (new FenomDataGuard())->protect(['n' => 'Цена {от}'])['n'];
        $html = '<section data-mpc-name="' . $name . '" data-mpc-title="Цена {от}">';
        for ($pass = 1; $pass <= 2; $pass++) {
            $html = FenomDataGuard::finalize(FenomFormatter::convertStaticHashToBrace($html));
            $this->assertSame('<section data-mpc-name="Цена &#123;от}" data-mpc-title="Цена &#123;от}">', $html, 'проход ' . $pass);
        }
    }
}
