<?php

namespace MpcTests\Unit\Support;

use MpcServices\Handlers\Lexicon\LexiconStore;
use MpcServices\Handlers\Support\PreparedSection;
use MpcServices\Handlers\Support\SectionLexiconCopy;
use MpcServices\Handlers\Support\WriteRefused;
use MpcTests\Stubs\ModxObjectStub;
use PHPUnit\Framework\TestCase;

/** Словарь копии секции отдельно от страниц: какие ключи берутся и когда копировать нельзя. */
class SectionLexiconCopyTest extends TestCase
{
    private LexiconStore $store;
    private string $dir;
    private int $saved = 0;

    protected function setUp(): void
    {
        $this->dir = $dir = (getenv('TMPDIR') ?: '/tmp') . '/lexcopy_' . bin2hex(random_bytes(4));
        mkdir($dir . '/ru', 0755, true);
        $this->store = new LexiconStore($dir);
    }

    private function copy(array $section, ?callable $identifier = null): void
    {
        $prepared = new PreparedSection(new ModxObjectStub('modResource', ['id' => 50]), $section, '');
        $prepared->lexicons = [2 => ''];
        (new SectionLexiconCopy($this->store, 'ru', $identifier ?? 'strval'))->save($prepared, 50, function (): bool {
            $this->saved++;
            return true;
        });
    }

    /** Ключ виден и в списке, записанном строкой; число строкой остаётся ключом */
    public function testMentionedKeys(): void
    {
        $this->store->write('ru', '2', ['loose' => 'a', 'in_list' => 'b', '12' => 'c', 'other' => 'd']);
        $this->copy(['title' => 'loose', 'list' => '["in_list"]', 'number' => '12', 'count' => 5, 'empty' => '']);
        $copied = $this->store->read('ru', '50');
        ksort($copied);
        $this->assertEquals(['12' => 'c', 'in_list' => 'b', 'loose' => 'a'], $copied);
    }

    /** Файл словаря не пишется — отказ, страница не сохраняется */
    public function testUnwritableFile(): void
    {
        $this->store->write('ru', '2', ['loose' => 'a']);
        $file = glob($this->dir . '/ru/2*')[0];
        mkdir(dirname($file) . '/' . str_replace('2', '50', basename($file)));
        try {
            $this->copy(['title' => 'loose']);
            $this->fail('нет отказа');
        } catch (WriteRefused $e) {
            $this->assertSame('mpc_write_err_storage', $e->getMessage());
            $this->assertSame(0, $this->saved);
        }
    }

    /** @dataProvider files */
    public function testFileMustBeKnownAndOwn(string $source, string $target): void
    {
        $this->store->write('ru', 'same', ['loose' => 'a']);
        try {
            $this->copy(['title' => 'loose'], static fn(int $id): string => $id === 2 ? $source : $target);
            $this->fail('нет отказа');
        } catch (WriteRefused $e) {
            $this->assertSame('mpc_write_err_lexicon_file', $e->getMessage());
            $this->assertSame(['id' => 50, 'source' => 2], $e->params());
        }
    }

    public function files(): array
    {
        return [['', 'page'], ['type', ''], ['same', 'same']];
    }
}
