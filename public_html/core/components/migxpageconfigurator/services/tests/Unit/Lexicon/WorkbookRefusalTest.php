<?php

namespace MpcTests\Unit\Lexicon;

use MpcServices\Handlers\Lexicon\WorkbookGuard;
use MpcServices\Handlers\Lexicon\WorkbookLimits;
use MpcServices\Handlers\Lexicon\WorkbookReader;
use MpcServices\Handlers\Lexicon\WorkbookRejected;
use MpcServices\Handlers\Support\Texts;
use PHPUnit\Framework\TestCase;

/** Каждый отказ называет свою причину: по ней редактор понимает, что исправить в книге. */
class WorkbookRefusalTest extends TestCase
{
    use BookFixture;

    private function assertRefused(string $reason, callable $read, array $params = []): void
    {
        try {
            $read();
            $this->fail('Ожидался отказ ' . $reason);
        } catch (WorkbookRejected $e) {
            $this->assertStringContainsString(Texts::get('mpc_book_' . $reason, $params), $e->getMessage());
        }
    }

    public function testBrokenArchives(): void
    {
        file_put_contents($this->dir . 'bad.zip', 'не архив');
        $this->assertRefused('zip_unreadable', fn () => WorkbookReader::read($this->dir . 'bad.zip', $this->dir));
        $empty = $this->zip('empty.zip', ['readme.txt' => 'нет книг']);
        $this->assertRefused('zip_empty', fn () => WorkbookReader::read($empty, $this->dir));
        $many = $this->zip('many.zip', array_fill_keys(array_map(static fn ($i) => "f$i", range(1, 5001)), ''));
        $this->assertRefused('many_files', fn () => WorkbookReader::read($many, $this->dir));
    }

    public function testTooManyBooks(): void
    {
        file_put_contents($this->dir . 'a', 'не архив');
        $guard = new WorkbookGuard(1);
        for ($i = 0; $i < 200; $i++) {
            $guard->checkBook($this->dir . 'a');
        }
        $this->assertRefused('many_books', fn () => $guard->checkBook($this->dir . 'a'));
    }

    public function testBrokenBooks(): void
    {
        $check = fn (array $parts) => fn () => (new WorkbookGuard(1))->checkBook($this->parts($parts));
        $this->assertRefused('unknown_book', $check(['relations' => '<Other/>']));
        unlink($this->dir . 'parts.xlsx');
        $this->assertRefused('part_empty', $check(['sheet' => '']));
        unlink($this->dir . 'parts.xlsx');
        $this->assertRefused('bad_encoding', $check(['sheet' => self::sheet("<row>\0</row>")]));
        unlink($this->dir . 'parts.xlsx');
        $path = $this->parts([
            'rows'   => '<row r="1"><c r="A1" s="1"><v>99999999</v></c></row>',
            'styles' => '<cellXfs count="2"><xf numFmtId="0"/><xf numFmtId="14" applyNumberFormat="1"/></cellXfs>',
        ]);
        $this->assertRefused('bad_value', fn () => WorkbookReader::read($path, $this->dir));
    }

    public function testTimeAndMemory(): void
    {
        $limits   = new WorkbookLimits(1);
        $deadline = new \ReflectionProperty(WorkbookLimits::class, 'deadline');
        $deadline->setAccessible(true);
        $deadline->setValue($limits, 0);
        $this->assertRefused('too_big', [$limits, 'checkTime']);
        $this->assertRefused('too_big', static fn () => (new WorkbookLimits(1))->addReading(PHP_INT_MAX));
        $memory = ini_set('memory_limit', '1G');
        try {
            WorkbookLimits::checkRoom();
            $this->assertRefused('no_memory', static fn () => WorkbookLimits::checkRoom(1 << 30));
        } finally {
            ini_set('memory_limit', (string)$memory);
        }
    }

    public function testRefusalNamesSizeAndPlace(): void
    {
        file_put_contents($this->dir . 'big', str_repeat('x', 1048577));
        $this->assertRefused('file_size', fn () => (new WorkbookGuard(1))->checkFile($this->dir . 'big'), ['size' => 1]);
        $this->assertRefused('unpacked_size', static fn () => (new WorkbookLimits(1))->addBytes(10485761), ['size' => 10]);
        $sheets = [
            ['unknown_sheet', '<other/>', []],
            ['foreign_tag', self::sheet('<row r="1"><' . str_repeat('t', 50) . '/></row>'), ['tag' => str_repeat('t', 40)]],
            ['bad_attribute', self::sheet('<row r="1"><c r="?"><v>1</v></c></row>'), ['name' => 'r']],
            ['bad_format', 'текст', []],
        ];
        foreach ($sheets as [$reason, $sheet, $params]) {
            $path = $this->parts(['sheet' => $sheet]);
            $this->assertRefused($reason, static fn () => (new WorkbookGuard(1))->checkBook($path), $params);
            unlink($path);
        }
    }
}
