<?php

namespace MpcTests\Unit\Support;

use MpcServices\Handlers\LexiconSync;
use MpcServices\Handlers\Support\AtomicFile;
use PHPUnit\Framework\TestCase;

class AtomicFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mpc_atomic_' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->dir . 'lexicon/ru', 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            is_dir((string)$file) && !is_link((string)$file) ? rmdir((string)$file) : unlink((string)$file);
        }
        rmdir($this->dir);
    }

    public function testReplacesFileKeepingRightsAndLink(): void
    {
        file_put_contents($this->dir . 'a', 'старое');
        chmod($this->dir . 'a', 0641);
        symlink($this->dir . 'a', $this->dir . 'link');
        $this->assertTrue(AtomicFile::write($this->dir . 'link', 'новое'));
        $this->assertTrue(is_link($this->dir . 'link'));
        $this->assertSame('новое', file_get_contents($this->dir . 'a'));
        $this->assertSame(0641, fileperms($this->dir . 'a') & 0777);
        $this->assertCount(3, glob($this->dir . '*'));
    }

    public function testFailureLeavesNothingBehind(): void
    {
        mkdir($this->dir . 'busy/x', 0755, true);
        $this->assertFalse(AtomicFile::write($this->dir . 'busy', 'текст'));
        $this->assertFalse(AtomicFile::write($this->dir . 'нет/a', 'текст'));
        $this->assertSame([$this->dir . 'busy', $this->dir . 'lexicon'], glob($this->dir . '*'));
    }

    /** Временный файл лежит рядом с целью, иначе замена не атомарна; имя у каждой записи своё. */
    public function testTempFileIsUniqueAndNextToTarget(): void
    {
        mkdir($this->dir . 'a..tmp');
        mkdir($this->dir . 'gone');
        $cwd = getcwd();
        chdir($this->dir . 'gone');
        rmdir($this->dir . 'gone');
        try {
            $this->assertTrue(AtomicFile::write($this->dir . 'a', 'текст'));
        } finally {
            chdir($cwd);
        }
        $this->assertSame('текст', file_get_contents($this->dir . 'a'));
    }

    /** Жёсткая ссылка на прежний файл сохраняет его целым: словарь заменён, а не переписан на месте. */
    public function testDictionaryIsReplacedNotRewritten(): void
    {
        $file = $this->dir . 'lexicon/ru/a.inc.php';
        file_put_contents($file, "<?php\n\$_lang['a'] = '1';\n");
        link($file, $this->dir . 'before');
        (new LexiconSync($this->dir . 'lexicon/', 'ru', ['ru']))->seedDefaultOriginal('a', 'b', '2');
        $this->assertStringContainsString("'1'", file_get_contents($this->dir . 'before'));
        $this->assertStringNotContainsString("'2'", file_get_contents($this->dir . 'before'));
        $this->assertStringContainsString("'2'", file_get_contents($file));
    }
}
