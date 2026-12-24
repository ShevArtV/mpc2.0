<?php

namespace MpcTests\Unit;

use MpcServices\Handlers\Grabber\LexiconManager;
use MpcServices\Handlers\Lexicon\OrphanRegistry;
use MpcServices\Handlers\LexiconSync;
use MpcServices\Handlers\PendingTranslations;
use MpcServices\Handlers\Support\Texts;
use MpcTests\Stubs\ModxStub;
use PHPUnit\Framework\TestCase;

/** На месте файла стоит каталог, записать нельзя: каждый писатель называет файл, а не молчит. */
class WriteFailureTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mpc_fail_' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->dir);
    }

    private function assertNamesFile(string $path, callable $write): void
    {
        mkdir($this->dir . $path, 0755, true);
        try {
            $write();
            $this->fail('Сбой записи должен быть виден');
        } catch (\RuntimeException $e) {
            $this->assertSame(Texts::get('mpc_err_file_write', ['path' => $this->dir . $path]), $e->getMessage());
        }
    }

    public function testDictionaries(): void
    {
        $this->assertNamesFile('en/5.inc.php', function (): void {
            (new LexiconSync($this->dir, 'ru', ['ru', 'en']))->syncResource('5', ['a' => 'текст']);
        });
        $this->assertNamesFile('ru/7.inc.php', function (): void {
            (new LexiconManager(new ModxStub(), ['basePathToLexiconFile' => $this->dir . 'ru/', 'allowModxTags' => false, 'allowedTags' => '']))->createLexicons(['7' => ['a' => 'текст']]);
        });
    }

    public function testPendingKeys(): void
    {
        $pending = new PendingTranslations($this->dir);
        $pending->save('en', '1', ['заголовок']);
        $files = array_values(array_filter(
            iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS)), false),
            static fn ($file): bool => $file->isFile() && $file->getExtension() === 'json'
        ));
        $this->assertCount(1, $files);
        $this->assertSame("[\n    \"заголовок\"\n]", file_get_contents((string)$files[0]));
        $next = str_replace($this->dir, '', dirname((string)$files[0])) . '/' . str_replace('1', '2', basename((string)$files[0]));
        $this->assertNamesFile($next, static function () use ($pending): void {
            $pending->save('en', '2', ['a']);
        });
    }

    public function testOrphanRegistry(): void
    {
        $registry = new OrphanRegistry($this->dir);
        $registry->save('en', '1', ['a' => []]);
        $name = basename((string)(glob($this->dir . 'en/.orphan/*') ?: [''])[0]);
        $this->assertNamesFile('en/.orphan/' . str_replace('1', '2', $name), static function () use ($registry): void {
            $registry->save('en', '2', ['a' => []]);
        });
    }
}
