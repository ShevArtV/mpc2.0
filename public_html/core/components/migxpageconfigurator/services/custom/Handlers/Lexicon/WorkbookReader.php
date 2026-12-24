<?php

namespace MpcServices\Handlers\Lexicon;

use MpcServices\Handlers\Support\Dir;
use MpcServices\Handlers\Support\PathName;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\Exception\InvalidValueException;

/**
 * Чтение книги импорта (xlsx или ZIP из xlsx) в плоский список листов.
 *
 * Вынесено из процессора импорта, чтобы админка и релизный CLI читали книгу
 * ОДНИМ кодом: расхождение в разборе листов означало бы, что CI/CD применяет
 * не то, что показало превью менеджеру.
 *
 * PURE file-IO, без modX.
 */
class WorkbookReader
{
    /**
     * @param string $tmpDir каталог для распаковки ZIP (создаётся вызывающим)
     * @return array<int,array{file:string,book:string,sheet:string,headers:array,rows:array}>
     */
    public static function read(string $path, string $tmpDir, int $maxMb = WorkbookGuard::DEFAULT_MAX_MB): array
    {
        return WorkbookXml::quiet(static function () use ($path, $tmpDir, $maxMb): array {
            try {
                return self::readFile($path, $tmpDir, new WorkbookGuard($maxMb));
            } catch (InvalidValueException $e) {
                WorkbookLimits::fail('неверное число или дата в ячейке');
            }
        });
    }

    private static function readFile(string $path, string $tmpDir, WorkbookGuard $guard): array
    {
        $guard->checkFile($path);
        if (!preg_match('/\.zip$/i', $path)) {
            $guard->checkBook($path);
            $name = PathName::base($path);
            return self::readXlsx($path, $name, $name, $guard);
        }

        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return [];
        }
        $exDir = rtrim($tmpDir, '/') . '/x_' . bin2hex(random_bytes(8)) . '/';
        Dir::make($exDir);

        try {
            return self::readZip($zip, $exDir, $guard);
        } finally {
            $zip->close();
            foreach (glob($exDir . '*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($exDir);
        }
    }

    private static function readZip(\ZipArchive $zip, string $exDir, WorkbookGuard $guard): array
    {
        $guard->checkEntries($zip);

        // ZIP-slip: НЕ доверяем extractTo (его защита от '../' версионно-
        // зависима и обходилась). Извлекаем вручную только *.xlsx, по
        // basename имени записи — '../foo' схлопывается в 'foo' и не может
        // выбраться из $exDir; ничего исполняемого не распаковываем.
        $written = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = (string)$zip->getNameIndex($i);
            if ($entry === '' || substr($entry, -1) === '/') {
                continue; // каталоги
            }
            $name = PathName::base($entry);
            if (!preg_match('/\.xlsx$/i', $name)) {
                continue;
            }
            $stream = $zip->getStream($entry);
            if ($stream === false) {
                continue;
            }
            // путь без имени из архива: совпадения и знак # в имени чтению не мешают
            $dest = $exDir . $i . '.xlsx';
            $out  = @fopen($dest, 'wb');
            if ($out !== false) {
                $guard->copy($stream, $out);
                fclose($out);
                // label — для показа, book — уникальный ключ книги: basename
                // в ZIP может повторяться (файлы из разных папок), а по book
                // группируются манифесты
                $written[] = ['path' => $dest, 'label' => $name, 'book' => $i . '_' . $name];
            }
            fclose($stream);
        }

        $sheets = [];
        foreach ($written as $w) {
            $guard->checkBook($w['path']);
            foreach (self::readXlsx($w['path'], $w['label'], $w['book'], $guard) as $s) {
                $sheets[] = $s;
            }
        }
        return $sheets;
    }

    /** @return array<int,array{file:string,book:string,sheet:string,headers:array,rows:array}> */
    private static function readXlsx(string $path, string $fileLabel, string $book, WorkbookGuard $guard): array
    {
        $reader = WorkbookStrings::reader($guard);
        $reader->open($path);
        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            if ($guard->isSkipped($sheet->getIndex())) {
                continue;
            }
            $guard->checkTime();
            $headers = [];
            $rows    = [];
            $idx = 0;
            foreach ($sheet->getRowIterator() as $row) {
                $cells = array_map([self::class, 'value'], $row->getCells());
                $guard->checkText($cells);
                if ($idx === 0) {
                    $headers = $cells;
                } else {
                    $rows[] = $cells;
                }
                $idx++;
            }
            $sheets[] = [
                'file'    => $fileLabel,
                'book'    => $book,
                'sheet'   => $sheet->getName(),
                'headers' => $headers,
                'rows'    => $rows,
            ];
        }
        $reader->close();
        return $sheets;
    }

    /**
     * Значение ячейки одним числом, строкой или флагом. Дата приходит объектом,
     * если библиотека не нашла для неё формата, длительность — интервалом.
     *
     * @return string|int|float|bool|null
     */
    private static function value(Cell $cell)
    {
        // Текст, начатый со знака «=», библиотека тоже считает формулой — без итога.
        $value = ($cell instanceof FormulaCell ? $cell->getComputedValue() : null) ?? $cell->getValue();
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if ($value instanceof \DateInterval) {
            $hours = (is_int($value->days) ? $value->days : $value->d) * 24 + $value->h;
            return $value->format('%r') . $hours . $value->format(':%I:%S');
        }
        if ($value !== null && !is_scalar($value)) {
            WorkbookLimits::fail('значение ячейки не читается');
        }
        return $value;
    }
}
