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
    private int $text     = 0;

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
                if (substr($name, -1) === '/') {
                    continue;
                }
                $stream = $zip->getStream($name);
                if ($stream === false) {
                    $this->fail('файл внутри книги не читается');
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
     * Разбирает тот же потоковый парсер, что и библиотека чтения, поэтому
     * кодировка, сущности и кавычки понимаются одинаково.
     *
     * @param resource $stream
     */
    private function scan($stream): void
    {
        $tmp = tmpfile();
        if ($tmp === false) {
            $this->fail('нет места для временного файла');
        }
        $errors = libxml_use_internal_errors(true);
        $xml    = new \XMLReader();
        try {
            $this->copy($stream, $tmp);
            fflush($tmp);
            libxml_clear_errors();
            if ($xml->open(stream_get_meta_data($tmp)['uri'], null, LIBXML_NONET)) {
                $this->scanNodes($xml);
                $xml->close();
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($errors);
            fclose($tmp);
        }
    }

    private function scanNodes(\XMLReader $xml): void
    {
        $default = 0;     // ширина строки по <dimension>
        $column  = 0;     // последний занятый столбец строки
        $inRow   = false;
        while ($xml->read()) {
            if ($xml->nodeType === \XMLReader::DOC_TYPE) {
                $this->fail('в файле есть описание DTD');
            }
            $name = $xml->localName;
            if ($xml->nodeType === \XMLReader::END_ELEMENT) {
                if ($name === 'row') {
                    $this->cells += $column;
                    $column = 0;
                    $inRow  = false;
                }
            } elseif ($xml->nodeType === \XMLReader::ELEMENT) {
                if ($name === 'worksheet') {
                    $this->sheets++;
                } elseif ($name === 'dimension') {
                    $range   = explode(':', (string)$xml->getAttribute('ref'));
                    $default = isset($range[1]) ? $this->columnOf($range[1]) : 0;
                } elseif ($name === 'row') {
                    $this->rows++;
                    $this->cells += $column;
                    // Разбор сразу заводит столько ячеек, сколько объявлено.
                    $spans  = explode(':', (string)$xml->getAttribute('spans'));
                    $column = isset($spans[1]) ? (int)$spans[1] : $default;
                    $inRow  = !$xml->isEmptyElement;
                    $next   = 0;
                } elseif ($name === 'c' && $inRow) {
                    $next   = $this->columnOf((string)$xml->getAttribute('r')) ?: $next + 1;
                    $column = max($column, $next);
                } elseif ($name === 'c') {
                    $this->cells++;
                }
            } else {
                continue;
            }
            if ($column > self::MAX_COLUMN) {
                $this->fail('слишком много столбцов');
            }
            $this->checkCounters();
        }
        $this->cells += $column;
        $this->checkCounters();
        $this->checkEncoding();
    }

    /** Кодировку, которую парсер не знает, проверить нельзя — такую книгу не берём. */
    private function checkEncoding(): void
    {
        foreach (libxml_get_errors() as $error) {
            if (in_array($error->code, [31, 32], true)) { // XML_ERR_UNKNOWN_ENCODING, XML_ERR_UNSUPPORTED_ENCODING
                $this->fail('неподдерживаемая кодировка');
            }
        }
    }

    /** Номер столбца по адресу ячейки (`B7` → 2), 0 — адреса нет. */
    private function columnOf(string $address): int
    {
        $length = strspn($address, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz');
        if ($length > 3) {
            return self::MAX_COLUMN + 1;
        }
        $index = 0;
        for ($i = 0; $i < $length; $i++) {
            $index = $index * 26 + ord(strtoupper($address[$i])) - 64;
        }
        return $index;
    }

    /** Общая строка книги повторяется в ячейках сколько угодно раз — считаем прочитанный текст. */
    public function checkText(array $cells): void
    {
        foreach ($cells as $cell) {
            $this->text += is_string($cell) ? strlen($cell) : 0;
        }
        if ($this->text > $this->maxUnpacked) {
            $this->fail('слишком много текста');
        }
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
