<?php

namespace MpcTests\Unit\Lexicon;

use MpcServices\Handlers\Lexicon\WorkbookGuard;
use MpcServices\Handlers\Lexicon\WorkbookReader;
use PHPUnit\Framework\TestCase;

/**
 * Каждое место, где библиотека чтения разворачивает часть книги в дерево, ищет
 * в нём теги или копит данные в массиве, и предел, который это место держит.
 */
class WorkbookStructureTest extends TestCase
{
    use BookFixture;

    /** @dataProvider places */
    public function testPlaceIsLimited(string $reason, array $parts): void
    {
        $path = $this->parts($parts);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Книга не принята: ' . $reason);
        (new WorkbookGuard())->checkBook($path);
    }

    public static function places(): array
    {
        $inline = static fn(string $body): array => ['rows' => '<row><c t="inlineStr"><is>' . $body . '</is></c></row>'];
        $shared = static fn(string $body): array => ['sst' => '<si>' . $body . '</si>'];
        $names  = implode('', array_map(static fn(int $i): string => "<n$i/>", range(1, 5000)));
        $many   = 60000;
        return [
            // RowIterator: expand() ячейки
            'ячейка: вложенный t'         => ['посторонний тег t', $inline('<t><t>a</t></t>')],
            'ячейка: вложенный r'         => ['посторонний тег r', $inline('<r><r><t>a</t></r></r>')],
            'ячейка: чужой тег'           => ['посторонний тег b', $inline('<b/>')],
            'ячейка: тег внутри v'        => ['посторонний тег v', ['rows' => '<row><c><v><v>1</v></v></c></row>']],
            'ячейка: известный тег в ext' => ['посторонний тег t', ['rows' => '<row><c><extLst><ext><t/></ext></extLst></c></row>']],
            'ячейка: число узлов'         => ['слишком сложное оформление', $inline(str_repeat('<t/>', $many))],
            'ячейка: узлы в ext'          => ['слишком сложное оформление', ['rows' => '<row><c><extLst><ext>' . str_repeat('<z/>', $many) . '</ext></extLst></c></row>']],
            'ячейка: комментарий'         => ['посторонняя запись', $inline('<!-- a --><t>a</t>')],
            'ячейка: инструкция'          => ['посторонняя запись', $inline('<?a b?><t>a</t>')],
            'ячейка: CDATA'               => ['в файле есть описание DTD или CDATA', $inline('<t><![CDATA[a]]></t>')],
            'ячейка вне строки'           => ['неизвестное устройство листа, тег c', ['sheet' => '<worksheet><cols><c/></cols></worksheet>']],
            'строка внутри строки'        => ['посторонний тег row', ['rows' => '<row><row/></row>']],
            // RowIterator, CellValueFormatter: getElementsByTagName('t')
            'ячейка: поиск текста'        => ['слишком сложная', $inline(str_repeat('<t/>', 40000))],
            // RowIterator: массив ячеек строки
            'строка: повтор адреса'       => ['слишком много ячеек в строке', ['rows' => '<row>' . str_repeat('<c r="A1"/>', 16385) . '</row>']],
            'лист: повтор адреса'         => ['слишком много ячеек', ['rows' => str_repeat('<row>' . str_repeat('<c r="A1"/>', 16000) . '</row>', 190)]],
            // SharedStringsManager: expand() и getElementsByTagName('t')
            'общая строка: вложенный t'   => ['посторонний тег t', $shared('<t><t>a</t></t>')],
            'общая строка: вложенный r'   => ['посторонний тег r', $shared('<r><r/></r>')],
            'общая строка: число узлов'   => ['слишком сложное оформление', $shared(str_repeat('<t/>', $many))],
            'общая строка: поиск текста'  => ['слишком сложная', $shared(str_repeat('<t/>', 40000))],
            'общие строки: вложенный si'  => ['посторонний тег si', $shared('<si/>')],
            // SheetManager: массив листов
            'листы: один файл дважды'     => ['лист без своего файла', ['sheets' => str_repeat('<sheet name="s" r:id="r1"/>', 2)]],
            'листы: файл под двумя Id'    => ['лист без своего файла', [
                'sheets'    => '<sheet name="s" r:id="r1"/><sheet name="z" r:id="r9"/>',
                'relations' => self::relation('r9', 'worksheet', '/xl/worksheets/sheet1.xml'),
            ]],
            'листы: нет ссылки'           => ['лист без своего файла', ['sheets' => '<sheet name="s" r:id="none"/>']],
            // WorkbookRelationshipsManager: массив ссылок
            'ссылки: повтор Id'           => ['повторная ссылка', ['relations' => self::relation('r1', 'worksheet', 'worksheets/a.xml')]],
            'ссылки: вторые общие строки' => ['повторная ссылка', ['sst' => '', 'relations' => self::relation('r9', 'sharedStrings', 'a.xml')]],
            'ссылки: вторые стили'        => ['повторная ссылка', ['styles' => '', 'relations' => self::relation('r9', 'styles', 'a.xml')]],
            'ссылки: знак # в пути'       => ['неверная ссылка', ['relations' => self::relation('r9', 'styles', 'a#b.xml')]],
            'ссылки: нет файла'           => ['нет файла xl/a.xml', ['relations' => self::relation('r9', 'styles', 'a.xml')]],
            // StyleManager: массивы стилей и форматов
            'стили: длинный формат'       => ['слишком длинный формат', ['styles' => '<numFmt formatCode="' . str_repeat('[a', 600) . '"/>']],
            'стили: другой корень'        => ['неизвестное устройство книги', ['xl/a.xml' => '<a/>', 'relations' => self::relation('r9', 'styles', 'a.xml')]],
            // Сам парсер: память вне memory_limit
            'имена тегов'                 => ['слишком много разных имён', ['sheet' => "<worksheet>$names</worksheet>"]],
            'атрибуты'                    => ['слишком много атрибутов', ['rows' => '<row' . implode('', array_map(static fn(int $i): string => " a$i=\"\"", range(1, 200))) . '/>']],
            'длинный текст'               => ['слишком длинный тег или текст', $inline('<t>' . str_repeat('a', 3 * 1048576) . '</t>')],
            'повреждённый файл'           => ['файл внутри книги повреждён', ['sheet' => '<worksheet><sheetData>']],
        ];
    }

    /** Число листов ограничено по тегам в книге, а не по файлам. */
    public function testSheetCountIsLimited(): void
    {
        $sheets = $relations = '';
        $files  = [];
        for ($i = 0; $i < 2001; $i++) {
            $sheets    .= "<sheet name=\"s$i\" r:id=\"q$i\"/>";
            $relations .= self::relation("q$i", 'worksheet', "worksheets/q$i.xml");
        }
        $path = $this->parts(['sheets' => $sheets, 'relations' => $relations] + $files);
        $this->expectExceptionMessage('слишком много листов');
        (new WorkbookGuard())->checkBook($path);
    }

    /** Стили библиотека держит в памяти отдельно для каждого листа. */
    public function testStylesAreCountedForEachSheet(): void
    {
        $sheets = $relations = '';
        $files  = [];
        for ($i = 0; $i < 300; $i++) {
            $sheets    .= "<sheet name=\"s$i\" r:id=\"q$i\"/>";
            $relations .= self::relation("q$i", 'worksheet', "worksheets/q$i.xml");
            $files["xl/worksheets/q$i.xml"] = self::sheet('');
        }
        $path = $this->parts(['sheets' => $sheets, 'relations' => $relations, 'styles' => str_repeat('<xf/>', 20000)] + $files);
        $this->expectExceptionMessage('не хватает памяти сервера');
        (new WorkbookGuard())->checkBook($path);
    }

    /** Объявленному числу общих строк не верим. */
    public function testDeclaredStringCountIsIgnored(): void
    {
        $path = $this->parts([
            'rows' => '<row><c t="s"><v>1</v></c><c t="s"><v>0</v></c></row>',
            'relations' => self::relation('r9', 'sharedStrings', 'strings.xml'),
            'xl/strings.xml' => '<sst uniqueCount="2000000000"><si><t>a</t></si><si><r><rPr><b/><sz val="9"/></rPr><t>b</t></r><r><t xml:space="preserve"> c</t></r></si></sst>',
        ]);
        $this->assertSame(['b c', 'a'], WorkbookReader::read($path, $this->dir)[0]['headers']);
    }

    /** Всё, что пишут программы таблиц внутри ячейки и общей строки. */
    public function testKnownStructureIsRead(): void
    {
        $rich = '<r><rPr><b/><i/><strike/><u/><vertAlign val="superscript"/><sz val="9"/><color rgb="FF0000"/><rFont val="A"/>'
            . '<family val="2"/><charset val="204"/><scheme val="minor"/></rPr><t>б</t></r>';
        $path = $this->parts([
            'sst'   => '<si><t>а</t>' . $rich . '<rPh sb="0" eb="1"><t></t></rPh><phoneticPr fontId="1"/></si><extLst><ext uri="x"><z/></ext></extLst>',
            'sheet' => "\xEF\xBB\xBF" . '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<!-- программа --><x:worksheet xmlns:x="urn:x">'
                . '<x:dimension ref="A1:D1"/><x:sheetData><x:row r="1" spans="1:4"> <x:c r="A1" t="s"><x:v>0</x:v></x:c>'
                . '<x:c r="B1"><x:f t="shared" si="0">1+1</x:f><x:v>2</x:v><x:extLst><x:ext><z/></x:ext></x:extLst></x:c>'
                . '<x:c r="C1" t="inlineStr"><x:is>' . str_replace(['<', '<x:/'], ['<x:', '</x:'], $rich) . '</x:is></x:c></x:row></x:sheetData>'
                . '<x:controls><x:from><x:row>5</x:row></x:from></x:controls></x:worksheet>',
        ]);
        $row = WorkbookReader::read($path, $this->dir)[0]['headers'];
        $this->assertSame(['аб', 'б'], [$row[0], $row[2]]);
    }

    /** Предел памяти — доля свободного остатка, а не всего расхода процесса. */
    public function testMemoryUsedBeforeImportIsNotCounted(): void
    {
        $path   = $this->parts([]);
        $script = $this->dir . 'run.php';
        file_put_contents($script, '<?php error_reporting(E_ALL & ~E_DEPRECATED); require $argv[1]; $used = str_repeat("a", 70 << 20);'
            . ' echo count(' . WorkbookReader::class . '::read($argv[2], $argv[3]));');
        $this->assertSame('1', trim((string)shell_exec(implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, '-d', 'memory_limit=128M', $script, dirname(__DIR__, 3) . '/vendor/autoload.php', $path, $this->dir,
        ])) . ' 2>&1')));
    }
}
