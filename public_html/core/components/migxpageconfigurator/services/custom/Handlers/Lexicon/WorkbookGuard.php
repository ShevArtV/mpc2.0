<?php

namespace MpcServices\Handlers\Lexicon;

/**
 * Проверка книги импорта ДО разбора: объём после распаковки, число строк и
 * ячеек, номера столбцов. Библиотека чтения XLSX сама таких пределов не ставит
 * (исправленной версии под PHP 7.4 нет), а небольшой файл может развернуться в
 * гигабайты.
 *
 * Считается фактически распакованное, а не размеры из заголовков архива.
 *
 * PURE file-IO, без modX.
 */
class WorkbookGuard
{
    public const DEFAULT_MAX_MB = 20;

    private const MAX_ENTRIES   = 5000;
    private const MAX_BOOKS     = 200;
    private const MAX_SHEETS    = 2000;
    private const MAX_ROWS      = 300000;
    /** С учётом пустых ячеек, которыми разбор дополняет строку до последней занятой. */
    private const MAX_CELLS     = 3000000;
    private const MAX_COLUMN    = 16384;
    private const UNPACK_FACTOR = 10;
    private const CHUNK         = 1048576;

    private int $maxUpload;
    private int $maxUnpacked;
    private int $unpacked = 0;
    private int $books    = 0;
    private int $sheets   = 0;
    private int $rows     = 0;
    private int $cells    = 0;

    public function __construct(int $maxMb = self::DEFAULT_MAX_MB)
    {
        $this->maxUpload   = ($maxMb > 0 ? $maxMb : self::DEFAULT_MAX_MB) * 1048576;
        $this->maxUnpacked = $this->maxUpload * self::UNPACK_FACTOR;
    }

    public function checkFile(string $path): void
    {
        clearstatcache(true, $path);
        if ((int)@filesize($path) > $this->maxUpload) {
            $this->fail('файл больше ' . (int)($this->maxUpload / 1048576) . ' МБ');
        }
    }

    public function checkEntries(\ZipArchive $zip): void
    {
        if ($zip->numFiles > self::MAX_ENTRIES) {
            $this->fail('слишком много файлов в архиве');
        }
    }

    /**
     * Скопировать поток, не выходя за предел распаковки.
     *
     * @param resource $in
     * @param resource $out
     */
    public function copy($in, $out): void
    {
        while (!feof($in)) {
            $chunk = fread($in, self::CHUNK);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $this->count(strlen($chunk));
            fwrite($out, $chunk);
        }
    }

    /** Проверить книгу xlsx целиком; нарушение — исключение. */
    public function checkBook(string $path): void
    {
        if (++$this->books > self::MAX_BOOKS) {
            $this->fail('слишком много книг в архиве');
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return; // не архив — об этом сообщит сам разбор
        }
        try {
            $this->checkEntries($zip);
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name   = (string)$zip->getNameIndex($i);
                $stream = substr($name, -1) === '/' ? false : $zip->getStream($name);
                if ($stream === false) {
                    continue;
                }
                try {
                    $this->scan($stream);
                } finally {
                    fclose($stream);
                }
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Лист узнаётся по содержимому, а не по имени: путь к нему задаёт сам архив.
     *
     * @param resource $stream
     */
    private function scan($stream): void
    {
        $tail    = '';
        $column  = 0;
        $isSheet = false;
        while (!feof($stream)) {
            $chunk = fread($stream, self::CHUNK);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $this->count(strlen($chunk));
            $buffer = $tail . $chunk;
            // Тег может лежать на границе порций: незакрытый хвост — в следующую.
            $cut = strrpos($buffer, '<');
            if ($cut === false || strpos($buffer, '>', $cut) !== false) {
                $cut = strlen($buffer);
            }
            $tail = (string)substr($buffer, $cut);
            if (strlen($tail) > self::CHUNK) {
                $tail = ''; // двоичные данные: тегов такой длины в листах нет
            }
            $column = $this->scanTags(substr($buffer, 0, $cut), $column, $isSheet);
        }
        $this->cells += $column;
        $this->checkCounters();
    }

    /** @return int последний занятый столбец незаконченной строки */
    private function scanTags(string $xml, int $column, bool &$isSheet): int
    {
        if (strpos($xml, '<!DOCTYPE') !== false || strpos($xml, '<!ENTITY') !== false) {
            $this->fail('в файле есть описание DTD');
        }
        $offset = 0;
        while (preg_match('/<(?:\w+:)?(worksheet|row|c)(?=[\s>\/])([^>]*+)>/', $xml, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $offset = $m[0][1] + strlen($m[0][0]);
            $tag    = $m[1][0];
            if ($tag === 'worksheet') {
                $isSheet = true;
                $this->sheets++;
            } elseif (!$isSheet) {
                continue;
            } elseif ($tag === 'row') {
                $this->rows++;
                $this->cells += $column;
                $column = 0;
            } else {
                $column = max($column + 1, $this->columnOf($m[2][0]));
            }
            if ($column > self::MAX_COLUMN) {
                $this->fail('слишком много столбцов');
            }
            $this->checkCounters();
        }
        return $column;
    }

    private function columnOf(string $attributes): int
    {
        if (!preg_match('/(?:^|\s)r\s*=\s*["\']([A-Za-z]+)/', $attributes, $m)) {
            return 0;
        }
        if (strlen($m[1]) > 3) {
            return self::MAX_COLUMN + 1;
        }
        $index = 0;
        foreach (str_split(strtoupper($m[1])) as $letter) {
            $index = $index * 26 + ord($letter) - 64;
        }
        return $index;
    }

    private function count(int $bytes): void
    {
        $this->unpacked += $bytes;
        if ($this->unpacked > $this->maxUnpacked) {
            $this->fail('после распаковки файл больше ' . (int)($this->maxUnpacked / 1048576) . ' МБ');
        }
    }

    private function checkCounters(): void
    {
        if ($this->sheets > self::MAX_SHEETS) {
            $this->fail('слишком много листов');
        }
        if ($this->rows > self::MAX_ROWS) {
            $this->fail('слишком много строк');
        }
        if ($this->cells > self::MAX_CELLS) {
            $this->fail('слишком много ячеек');
        }
    }

    private function fail(string $reason): void
    {
        throw new \RuntimeException('Книга не принята: ' . $reason);
    }
}
