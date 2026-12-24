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
            'лишнее перед адресом листа'  => [self::wide('x: A1:XFD3000')],
            'адрес листа с пробелом'      => [self::wide('A1: A1:XFD3000')],
            'строчные буквы в адресе'     => [self::wide('A1:a1 A1:XFD3000')],
            'перевод строки в адресе'     => [self::wide("A1:B2&#10;")],
            'два адреса листа'            => [self::wide('A1:XFD3000"/><dimension ref="A1')],
            'лишнее в ширине строки'      => [self::sheet('<row spans="1:2x"/>')],
            'лишнее в адресе ячейки'      => [self::sheet('<row><c r="A1:XFD1"/></row>')],
            'ячейка после вложенной строки' => [self::sheet(str_repeat('<row><row/><c r="XFD1"/></row>', 200))],
            'длинный текст в широкой строке' => ['<a><si><t>' . str_repeat('a', 90000) . '</t></si>'
                . self::sheet('<row>' . str_repeat('<c/>', 100) . '</row>') . '</a>'],
            'DTD'         => ['<!DOCTYPE a [<!ENTITY b "c">]>' . self::sheet('')],
        ];
    }

    private static function wide(string $ref): string
    {
        return '<worksheet><dimension ref="' . $ref . '"/>' . str_repeat('<row/>', 3000) . '</worksheet>';
    }

    /** Имя с косой чертой в конце не прячет лист от проверки. */
    public function testEntryNamedAsFolderIsChecked(): void
    {
        $path = $this->zip('dir.xlsx', ['xl/sheet1.xmlX' => self::wide('A1:XFD3000')]);
        file_put_contents($path, str_replace('xl/sheet1.xmlX', 'xl/sheet1.xml/', file_get_contents($path)));
        $this->expectException(\RuntimeException::class);
        (new WorkbookGuard(1))->checkBook($path);
    }

    public function testEmptyFolderEntryIsAccepted(): void
    {
        $zip = new \ZipArchive();
        $zip->open($path = $this->book());
        $zip->addEmptyDir('xl/media');
        $zip->close();
        $this->assertCount(1, WorkbookReader::read($path, $this->dir));
    }

    /** @dataProvider ordinarySheets */
    public function testOrdinaryNotationIsAccepted(string $sheet): void
    {
        (new WorkbookGuard(1))->checkBook($this->zip('ok1.xlsx', ['xl/worksheets/sheet1.xml' => $sheet]));
        $this->addToAssertionCount(1);
    }

    public static function ordinarySheets(): array
    {
        $rows = '<sheetData><row r="1" spans="1:2 5:6"><c r="A1"/><c r="F1"/></row><row><c/><c/></row></sheetData></worksheet>';
        return [
            'Excel'           => ['<worksheet><dimension ref="A1:F2"/>' . $rows],
            'одна ячейка'     => ['<worksheet><dimension ref="A1"/>' . $rows],
            'Google Таблицы'  => ['<worksheet>' . $rows],
        ];
    }

    /** Второй рубеж не зависит от проверки XML: считает то, что отдал разбор. */
    public function testReadCellsAreLimited(): void
    {
        $guard = new WorkbookGuard(1);
        $row   = array_fill(0, 16384, null);
        $this->expectException(\RuntimeException::class);
        for ($i = 0; $i < 184; $i++) {
            $guard->checkText($row);
        }
    }

    /** Книга на пределе либо читается, либо отклоняется — процесс не падает. */
    public function testBookAtTheLimitDoesNotExhaustMemory(): void
    {
        $path   = $this->dir . 'max.xlsx';
        $writer = WriterEntityFactory::createXLSXWriter();
        $writer->openToFile($path);
        for ($i = 0; $i < 60000; $i++) {
            $writer->addRow(WriterEntityFactory::createRowFromArray(["k$i", "v$i", 1, 1, 1, 1]));
        }
        $writer->close();
        $script = $this->dir . 'run.php';
        file_put_contents($script, '<?php error_reporting(E_ALL & ~E_DEPRECATED); require $argv[1];'
            . ' try { $n = count(' . WorkbookReader::class . '::read($argv[2], $argv[3])[0]["rows"]); echo "rows $n"; }'
            . ' catch (RuntimeException $e) { echo "refused"; }');
        foreach (['48M' => 'refused', '512M' => 'rows 59999'] as $limit => $expected) {
            $this->assertSame($expected, trim((string)shell_exec(implode(' ', array_map('escapeshellarg', [
                PHP_BINARY, '-d', 'memory_limit=' . $limit, $script, dirname(__DIR__, 3) . '/vendor/autoload.php', $path, $this->dir,
            ])) . ' 2>&1')), $limit);
        }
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
