<?php

namespace MpcTests\Unit\Lexicon;

use MpcServices\Handlers\Lexicon\WorkbookGuard;
use MpcServices\Handlers\Lexicon\WorkbookReader;
use PHPUnit\Framework\TestCase;

/** Что читается из книги: значения ячеек всех видов, листы без таблицы, цена чтения. */
class WorkbookCellsTest extends TestCase
{
    use BookFixture;

    private const STYLES = '<numFmts><numFmt numFmtId="170" formatCode="[h]:mm"/></numFmts><cellXfs><xf numFmtId="0"/>'
        . '<xf numFmtId="14" applyNumberFormat="1"/><xf numFmtId="21" applyNumberFormat="1"/><xf numFmtId="170" applyNumberFormat="1"/></cellXfs>';

    /** @dataProvider cells */
    public function testCellIsReadAsPlainValue(string $cell, string $expected): void
    {
        $value = $this->read(['rows' => '<row><c t="inlineStr"><is><t>key</t></is></c>' . $cell . '</row>', 'sst' => '<si><r><t>об</t></r><r><t>щая</t></r></si>', 'styles' => self::STYLES])[0]['headers'][1];
        $this->assertTrue($value === null || is_scalar($value));
        $this->assertStringContainsString($expected, (string)$value);
    }

    public static function cells(): array
    {
        return [
            'общая строка'      => ['<c t="s"><v>0</v></c>', 'общая'],
            'строка на месте'   => ['<c t="inlineStr"><is><t>текст</t></is></c>', 'текст'],
            'итог формулы'      => ['<c t="str"><f>A1</f><v>итог</v></c>', 'итог'],
            'флаг'              => ['<c t="b"><v>1</v></c>', '1'],
            'число'             => ['<c><v>1.25</v></c>', '1.25'],
            'ошибка'            => ['<c t="e"><v>#N/A</v></c>', ''],
            'дата текстом'      => ['<c t="d"><v>2026-01-02</v></c>', '2026'],
            'число как дата'    => ['<c s="1"><v>45000</v></c>', '2023'],
            'число как время'   => ['<c s="2"><v>0.5</v></c>', '12:00'],
            'длительность'      => ['<c s="3"><v>1.5</v></c>', ':00'],
            'пробелы в ячейке'  => ['<c> <v>1.25</v> </c>', '1.25'],
            'незначимые пробелы' => ['<c xml:space="default"> <v>1.25</v> </c>', '1.25'],
            'формула с датой'   => ['<c s="1"><f>NOW()</f><v>45000</v></c>', '2023'],
        ];
    }

    /** @dataProvider expensive */
    public function testExpensiveBookIsRejectedBeforeReading(string $reason, string $rows): void
    {
        $path  = $this->parts(['rows' => $rows, 'styles' => self::STYLES]);
        $start = hrtime(true);
        try {
            (new WorkbookGuard())->checkBook($path);
            $this->fail('книга принята');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($reason, $e->getMessage());
        }
        $this->assertLessThan(10, (hrtime(true) - $start) / 1e9);
    }

    public static function expensive(): array
    {
        $rows = static fn(string $cell, int $cells, int $rows): string => str_repeat('<row>' . str_repeat($cell, $cells) . '</row>', $rows);
        return [
            'пустые ячейки'    => ['слишком много ячеек', $rows('<c/>', 3000, 170)],
            'строки формул'    => ['слишком большая', $rows('<c t="str"><v>a</v></c>', 1000, 480)],
            'длинная дата'     => ['неверная дата', '<row><c t="d"><v>' . str_repeat('1', 65) . '</v></c></row>'],
            'дата вне границ'  => ['неверная дата', '<row><c t="d"><v>' . str_repeat('9', 5000) . '</v></c></row>'],
            'лишние строки'    => ['слишком много строк', str_repeat('<row/>', 100001)],
        ];
    }

    /** Лист-диаграмма, диалог и пустой лист пропускаются, таблицы рядом читаются. */
    public function testSheetsWithoutTableAreSkipped(): void
    {
        $sheets = $this->read([
            'sheets'    => '<sheet name="Диаграмма" r:id="r5"/><sheet name="Пустой" r:id="r6"/><sheet name="Static" r:id="r1"/>',
            'relations' => self::relation('r5', 'chartsheet', 'chartsheets/sheet1.xml') . self::relation('r6', 'worksheet', 'worksheets/sheet2.xml'),
            'xl/chartsheets/sheet1.xml' => '<chartsheet><sheetViews/></chartsheet>',
            'xl/worksheets/sheet2.xml'  => '<worksheet/>',
        ]);
        $this->assertSame(['Static'], array_column($sheets, 'sheet'));
    }

    public function testLibxmlModeIsRestored(): void
    {
        foreach ([false, true] as $mode) {
            $was = libxml_use_internal_errors($mode);
            $this->read([]);
            $this->assertSame($mode, libxml_use_internal_errors($was));
        }
    }

    private function read(array $parts): array
    {
        $path = $this->parts($parts);
        $read = WorkbookReader::read($path, $this->dir);
        unlink($path);
        return $read;
    }
}
