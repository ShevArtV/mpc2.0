<?php

namespace MpcTests\Unit\Lexicon;

use MpcServices\Handlers\Lexicon\SnapshotFile;
use PHPUnit\Framework\TestCase;

/** Снимок выгрузки: чтение по частям, прежний формат, испорченный файл. */
class SnapshotFileTest extends TestCase
{
    private const ENTRIES = [
        '12'      => ['ru' => ['a' => 'Цена "1"', 'b' => ''], 'en' => ['a' => "Price\nnew"]],
        'главная' => ['ru' => ['t' => '{$x}/"entries":{']],
    ];
    private string $path;

    protected function setUp(): void
    {
        $this->path = (string)tempnam(sys_get_temp_dir(), 'mpc');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testRoundTrip(): void
    {
        SnapshotFile::write($this->path, ['id' => 'x1'], self::ENTRIES);
        $snapshot = SnapshotFile::open($this->path);
        $this->assertNotNull($snapshot);
        $this->assertSame('x1', $snapshot->meta['id']);
        $this->assertSame(self::ENTRIES['12']['en'], $snapshot->part('en', '12'));
        $this->assertSame([], $snapshot->part('de', '12'));
        $this->assertEquals(self::ENTRIES, $snapshot->entries());
        $this->assertEquals(self::ENTRIES, json_decode((string)file_get_contents($this->path), true)['entries']);
    }

    public function testPreviousFormat(): void
    {
        file_put_contents($this->path, json_encode(['id' => 'old', 'entries' => self::ENTRIES], JSON_UNESCAPED_UNICODE));
        $snapshot = SnapshotFile::open($this->path);
        $this->assertNotNull($snapshot);
        $this->assertSame('old', $snapshot->meta['id']);
        $this->assertEquals(self::ENTRIES, $snapshot->entries());
    }

    public function testBrokenFileIsNotASnapshot(): void
    {
        SnapshotFile::write($this->path, ['id' => 'x1'], self::ENTRIES);
        $text = (string)file_get_contents($this->path);
        foreach ([0, 5, (int)(strlen($text) / 2), strlen($text) - 4] as $length) {
            file_put_contents($this->path, substr($text, 0, $length));
            $this->assertNull(SnapshotFile::open($this->path), 'длина ' . $length);
        }
        $this->assertNull(SnapshotFile::open($this->path . '.none'));
    }
}
