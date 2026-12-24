<?php

namespace MpcTests\Unit\Support;

use MpcServices\Handlers\Support\ExcludedLexicons;
use PHPUnit\Framework\TestCase;

class ExcludedLexiconsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mpc_excl_' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->root . 'core', 0755, true);
        mkdir($this->root . 'core2');
        foreach (['core/a.php', 'core2/b.php'] as $name) {
            file_put_contents($this->root . $name, '<?php $excludeLexiconFields = ["id"];');
        }
    }

    protected function tearDown(): void
    {
        foreach (['core/a.php', 'core2/b.php'] as $name) {
            unlink($this->root . $name);
        }
        array_map('rmdir', [$this->root . 'core', $this->root . 'core2', $this->root]);
    }

    public function testFileInsideCoreIsRead(): void
    {
        $reports = [];
        $report  = static function (string $text) use (&$reports): void {
            $reports[] = $text;
        };
        $this->assertSame(['id'], ExcludedLexicons::load($this->root . 'core/', ' a.php ', $report));
        $this->assertSame([], ExcludedLexicons::load($this->root . 'core/', '', $report));
        $this->assertSame([], ExcludedLexicons::load($this->root . 'core/', ' ', $report));
        $this->assertSame([], $reports);
    }

    public function testMissingAndOutsideFilesAreReportedOnce(): void
    {
        $reports = [];
        $report  = static function (string $text) use (&$reports): void {
            $reports[] = $text;
        };
        foreach (['../core2/b.php', 'нет-' . basename($this->root) . '.php'] as $setting) {
            $this->assertSame([], ExcludedLexicons::load($this->root . 'core/', $setting, $report));
            $this->assertSame([], ExcludedLexicons::load($this->root . 'core/', $setting, $report));
        }
        $this->assertCount(2, $reports);
        $this->assertSame(
            'Файл исключений «../core2/b.php» из настройки mpc_exclude_lexicons_filename не найден в каталоге core, '
            . 'исключения не действуют. Укажите путь относительно core',
            $reports[0]
        );
    }
}
