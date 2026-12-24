<?php

namespace MpcTests\Unit;

use MpcServices\Handlers\Base;
use MpcServices\Handlers\FieldWriter;
use MpcTests\Stubs\ModxStub;
use PHPUnit\Framework\TestCase;

/** Пропавший файл исключений виден в журнале MODX с меткой пакета. */
class ExcludedLexiconsLogTest extends TestCase
{
    private function modx(string $file): ModxStub
    {
        return new class (null, [
            'core_path' => sys_get_temp_dir() . '/',
            'mpc_exclude_lexicons_filename' => $file,
        ]) extends ModxStub {
            public array $lines = [];

            public function log(int $level, string $msg): void
            {
                $this->lines[] = [$level, $msg];
            }
        };
    }

    private function assertLogged(ModxStub $modx, string $file): void
    {
        $this->assertNotEmpty($modx->lines);
        $this->assertSame(\modX::LOG_LEVEL_ERROR, $modx->lines[0][0]);
        $this->assertStringStartsWith('[MPC] ', $modx->lines[0][1]);
        $this->assertStringContainsString($file, $modx->lines[0][1]);
    }

    public function testFieldWriter(): void
    {
        $modx   = $this->modx('mpc_missing_writer.php');
        $writer = new FieldWriter($modx);
        $this->assertLogged($modx, 'mpc_missing_writer.php');

        $props = new \ReflectionProperty(FieldWriter::class, 'lmProps');
        $props->setAccessible(true);
        $value = $props->getValue($writer);
        $this->assertSame([], $value['excludeLexiconFields']);
        $this->assertArrayHasKey('useLexicons', $value);
        $this->assertArrayHasKey('lexiconPath', $value);
    }

    public function testHandlers(): void
    {
        $modx = $this->modx('mpc_missing_base.php');
        new class ($modx) extends Base {
        };
        $this->assertLogged($modx, 'mpc_missing_base.php');
    }
}
