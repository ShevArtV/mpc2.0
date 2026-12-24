<?php

namespace MpcTests\Unit;

use MpcServices\Plugins\pdoToolsOnFenomInit;
use MpcTests\Stubs\ModxStub;
use PHPUnit\Framework\TestCase;

if (!defined('MODX_BASE_PATH')) {
    define('MODX_BASE_PATH', sys_get_temp_dir() . '/');
}

/** Модификатор include читает только разрешённые каталоги. */
class IncludeModifierTest extends TestCase
{
    private string $core;

    protected function setUp(): void
    {
        $this->core = sys_get_temp_dir() . '/mpc_inc_' . getmypid() . '/';
        foreach (['elements/chunks', 'config', 'extra', 'elements-old'] as $dir) {
            @mkdir($this->core . $dir, 0777, true);
            file_put_contents($this->core . $dir . '/a.tpl', $dir . ' ##$x}');
        }
    }

    protected function tearDown(): void
    {
        @system('rm -rf ' . escapeshellarg(rtrim($this->core, '/')));
    }

    private function read(string $path, string $extra = ''): string
    {
        $modx = new class extends ModxStub {
            public array $opts = [];
            public function getOption(string $key, $default = null, $defaultValue = null): mixed
            {
                return $this->opts[$key] ?? $defaultValue;
            }
        };
        $modx->opts = ['pdotools_elements_path' => $this->core . 'elements/', 'mpc_include_paths' => $extra];
        $class  = new \ReflectionClass(pdoToolsOnFenomInit::class);
        $object = $class->newInstanceWithoutConstructor();
        foreach (['modx' => $modx, 'corePath' => $this->core] as $name => $value) {
            $p = $class->getProperty($name);
            $p->setAccessible(true);
            $p->setValue($object, $value);
        }
        $m = $class->getMethod('include');
        $m->setAccessible(true);
        return (string)$m->invoke($object, [$path]);
    }

    public function testElementsAreRead(): void
    {
        $this->assertSame('elements/chunks {$x}', $this->read('elements/chunks/a.tpl'));
        $this->assertSame('elements/chunks {$x}', $this->read('/elements/chunks/a.tpl'));
    }

    public function testOtherCoreFilesAreNot(): void
    {
        foreach (['config/a.tpl', 'elements/../config/a.tpl', 'elements-old/a.tpl', '../../etc/hostname', 'elements'] as $path) {
            $this->assertSame('', $this->read($path), $path);
        }
    }

    public function testExtraDirectoryFromSetting(): void
    {
        $this->assertSame('', $this->read('extra/a.tpl'));
        $this->assertSame('extra {$x}', $this->read('extra/a.tpl', '{core_path}extra'));
        $this->assertSame('extra {$x}', $this->read('extra/a.tpl', 'extra'));
    }

    public function testWholeCoreCannotBeAllowed(): void
    {
        $this->assertSame('', $this->read('config/a.tpl', '{core_path}'));
        $this->assertSame('', $this->read('config/a.tpl', '/'));
    }
}
