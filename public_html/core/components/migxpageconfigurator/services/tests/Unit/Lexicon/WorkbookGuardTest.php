<?php

namespace MpcTests\Unit\Lexicon;

use MpcServices\Handlers\Lexicon\WorkbookGuard;
use MpcServices\Handlers\Lexicon\WorkbookReader;
use MpcServices\Helpers\WorkbookRow;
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
        $writer->addRow(WorkbookRow::fromValues(['key', 'ru']));
        $writer->addRow(WorkbookRow::fromValues(['title', 'Заголовок']));
        $writer->close();
        return $path;
    }

    private static function sheet(string $rows): string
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

    public static function rejected(): array
    {
        return [
            'распаковка'  => [str_repeat('a', 11 * 1048576)],
            'столбец'     => [self::sheet('<row r="1"><c r="ZZZZ1"/></row>')],
            'номер столбца' => [self::sheet('<row r="1"><c r="XFE1"/></row>')],
            'пустые ячейки' => [self::sheet(str_repeat('<row><c r="XFD1"/></row>', 200))],
            'строки'      => [self::sheet(str_repeat('<row/>', 300001))],
            'знак > в атрибуте' => [self::sheet(str_repeat('<row><c x=">" r="XFD1"/></row>', 200))],
            'сущность в адресе' => [self::sheet(str_repeat('<row><c r="&#88;FD1"/></row>', 200))],
            'UTF-16'      => ["\xFF\xFE" . iconv('UTF-8', 'UTF-16LE', self::sheet(str_repeat('<row><c r="XFD1"/></row>', 200)))],
            'чужая кодировка' => ['<?xml version="1.0" encoding="x-none"?>' . self::sheet('<row/>')],
            'корень не worksheet' => ['<a>' . str_repeat('<row><c r="XFD1"/></row>', 200) . '</a>'],
            'ширина строки' => [self::sheet(str_repeat('<row spans="1:16384"/>', 200))],
            'ширина листа' => ['<worksheet><dimension ref="A1:XFD9"/>' . str_repeat('<row/>', 200) . '</worksheet>'],
            'DTD'         => ['<!DOCTYPE a [<!ENTITY b "c">]>' . self::sheet('')],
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
        $bad = file_get_contents($this->zip('bad.xlsx', ['s.xml' => self::sheet('<row><c r="ZZZZ1"/></row>')]));
        try {
            WorkbookReader::read($this->zip('all.zip', ['bad.xlsx' => $bad]), $this->dir);
            $this->fail('книга принята');
        } catch (\RuntimeException $e) {
            $this->assertSame([], glob($this->dir . 'x_*'));
        }
    }

    /** Служебные части книги ячейками листа не считаются. */
    public function testCalcChainIsNotCountedAsRow(): void
    {
        $chain = '<calcChain>' . str_repeat('<c r="A1"/>', 20000) . '</calcChain>';
        (new WorkbookGuard(1))->checkBook($this->zip('chain.xlsx', ['xl/calcChain.xml' => $chain, 'a.png' => "\x89PNG\0\1"]));
        $this->addToAssertionCount(1);
    }

    public function testRepeatedTextIsLimited(): void
    {
        $guard = new WorkbookGuard(1);
        $this->expectException(\RuntimeException::class);
        for ($i = 0; $i < 20; $i++) {
            $guard->checkText([str_repeat('a', 1048576), 5, null]);
        }
    }

    public function testFormulaLikeTextSurvivesRoundTrip(): void
    {
        $values = ['=1+2', '=HYPERLINK("a")', '+7 495', '-5', '@x', '0012', ''];
        $path   = $this->dir . 'text.xlsx';
        $writer = WriterEntityFactory::createXLSXWriter();
        $writer->openToFile($path);
        $writer->addRow(WorkbookRow::fromValues(['key', 'a', 'b', 'c', 'd', 'e', 'f']));
        $writer->addRow(WorkbookRow::fromValues($values));
        $writer->close();

        $zip = new \ZipArchive();
        $zip->open($path);
        $this->assertStringNotContainsString('<f>', (string)$zip->getFromName('xl/worksheets/sheet1.xml'));
        $zip->close();
        $this->assertSame($values, WorkbookReader::read($path, $this->dir)[0]['rows'][0]);
    }
}
