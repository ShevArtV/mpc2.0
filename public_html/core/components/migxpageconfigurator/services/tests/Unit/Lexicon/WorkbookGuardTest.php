<?php

namespace MpcTests\Unit\Lexicon;

use MpcServices\Handlers\Lexicon\WorkbookGuard;
use MpcServices\Handlers\Lexicon\WorkbookReader;
use OpenSpout\Writer\Common\Creator\WriterEntityFactory;
use PHPUnit\Framework\TestCase;

class WorkbookGuardTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mpc_guard_' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '*') as $file) {
            is_dir($file) ? rmdir($file) : unlink($file);
        }
        rmdir($this->dir);
    }

    private function zip(string $name, array $entries): string
    {
        $zip = new \ZipArchive();
        $zip->open($this->dir . $name, \ZipArchive::CREATE);
        foreach ($entries as $entry => $body) {
            $zip->addFromString($entry, $body);
        }
        $zip->close();
        return $this->dir . $name;
    }

    private function book(): string
    {
        $path   = $this->dir . 'ok.xlsx';
        $writer = WriterEntityFactory::createXLSXWriter();
        $writer->openToFile($path);
        $writer->addRow(WriterEntityFactory::createRowFromArray(['key', 'ru']));
        $writer->addRow(WriterEntityFactory::createRowFromArray(['title', 'Заголовок']));
        $writer->close();
        return $path;
    }

    private function sheet(string $rows): string
    {
        return '<worksheet xmlns="x"><sheetData>' . $rows . '</sheetData></worksheet>';
    }

    public function testOrdinaryBookIsRead(): void
    {
        $sheets = WorkbookReader::read($this->book(), $this->dir);
        $this->assertCount(1, $sheets);
        $this->assertStringContainsString('Заголовок', json_encode($sheets, JSON_UNESCAPED_UNICODE));
    }

    public function testZipOfBooksIsReadAndCleaned(): void
    {
        $zip = $this->zip('all.zip', ['a/ok.xlsx' => file_get_contents($this->book())]);
        $this->assertCount(1, WorkbookReader::read($zip, $this->dir));
        $this->assertSame([], glob($this->dir . 'x_*'));
    }

    /** @dataProvider rejected */
    public function testExcessiveBookIsRejected(string $body): void
    {
        $this->expectException(\RuntimeException::class);
        (new WorkbookGuard(1))->checkBook($this->zip('bad.xlsx', ['any/name.xml' => $body]));
    }

    public function rejected(): array
    {
        return [
            'распаковка'  => [str_repeat('a', 11 * 1048576)],
            'столбец'     => [$this->sheet('<row r="1"><c r="ZZZZ1"/></row>')],
            'номер столбца' => [$this->sheet('<row r="1"><c r="XFE1"/></row>')],
            'пустые ячейки' => [$this->sheet(str_repeat('<row><c r="XFD1"/></row>', 200))],
            'строки'      => [$this->sheet(str_repeat('<row/>', 300001))],
            'DTD'         => ['<!DOCTYPE a [<!ENTITY b "c">]>' . $this->sheet('')],
        ];
    }

    public function testUploadSizeIsLimited(): void
    {
        file_put_contents($this->dir . 'big.xlsx', str_repeat('a', 1048577));
        $this->expectException(\RuntimeException::class);
        WorkbookReader::read($this->dir . 'big.xlsx', $this->dir, 1);
    }

    public function testTemporaryFilesAreRemovedAfterRejection(): void
    {
        $bad = file_get_contents($this->zip('bad.xlsx', ['s.xml' => $this->sheet('<row><c r="ZZZZ1"/></row>')]));
        try {
            WorkbookReader::read($this->zip('all.zip', ['bad.xlsx' => $bad]), $this->dir);
            $this->fail('книга принята');
        } catch (\RuntimeException $e) {
            $this->assertSame([], glob($this->dir . 'x_*'));
        }
    }
}
