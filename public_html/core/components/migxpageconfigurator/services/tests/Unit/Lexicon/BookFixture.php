<?php

namespace MpcTests\Unit\Lexicon;

/** Книга xlsx из заданных частей; незаданные — обычные. */
trait BookFixture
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

    private static function sheet(string $rows): string
    {
        return '<worksheet xmlns="urn:x"><sheetData>' . $rows . '</sheetData></worksheet>';
    }

    private static function relation(string $id, string $type, string $target): string
    {
        return "<Relationship Id=\"$id\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/$type\" Target=\"$target\"/>";
    }

    /** @param string[] $parts sheet — лист целиком, rows — его строки, sst, styles, sheets, relations; прочее — файлы архива */
    private function parts(array $parts): string
    {
        $known = array_intersect_key($parts, array_flip(['sheet', 'rows', 'sst', 'styles', 'sheets', 'relations']));
        $files = array_diff_key($parts, $known);
        $links = self::relation('r1', 'worksheet', 'worksheets/sheet1.xml') . ($known['relations'] ?? '');
        if (isset($known['sst'])) {
            $files['xl/sharedStrings.xml'] = '<sst>' . $known['sst'] . '</sst>';
            $links .= self::relation('r2', 'sharedStrings', 'sharedStrings.xml');
        }
        if (isset($known['styles'])) {
            $files['xl/styles.xml'] = '<styleSheet>' . $known['styles'] . '</styleSheet>';
            $links .= self::relation('r3', 'styles', 'styles.xml');
        }
        return $this->zip('parts.xlsx', $files + [
            'xl/workbook.xml' => '<workbook xmlns:r="urn:r"><sheets>' . ($known['sheets'] ?? '<sheet name="s" r:id="r1"/>') . '</sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships>' . $links . '</Relationships>',
            'xl/worksheets/sheet1.xml'   => $known['sheet'] ?? self::sheet($known['rows'] ?? '<row><c><v>1</v></c></row>'),
        ]);
    }
}
