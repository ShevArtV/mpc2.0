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
    /** Наибольший текст, который может оказаться в одной строке листа. */
    private const MAX_ROW_TEXT  = 8388608;
    /** Доля memory_limit на справочники книги и столько же — на прочитанные строки. */
    private const MEMORY_SHARE  = 3;
    private const DIMENSION     = '/^[A-Z]{1,3}\d+(:[A-Z]{1,3}\d+)?\z/';
    private const SPANS         = '/^\d+:\d+( \d+:\d+)*\z/';
    private const ADDRESS       = '/^[A-Z]{1,3}\d+\z/';

    private int $maxUpload;
    private int $maxUnpacked;
    private int $unpacked = 0;
    private int $books    = 0;
    private int $sheets   = 0;
    private int $rows     = 0;
    private int $cells    = 0;
    private int $text     = 0;
    private int $readCells  = 0;
    private int $retained   = 0;  // справочники книги, которые разбор держит в памяти
    private int $rowCells   = 0;  // больше всего занятых ячеек в строке
    private int $cellText   = 0;  // самый длинный текст ячейки
    private int $memory;

    public function __construct(int $maxMb = self::DEFAULT_MAX_MB)
    {
        $this->maxUpload   = ($maxMb > 0 ? $maxMb : self::DEFAULT_MAX_MB) * 1048576;
        $this->maxUnpacked = $this->maxUpload * self::UNPACK_FACTOR;
        $limit             = self::bytes((string)ini_get('memory_limit'));
        $this->memory      = $limit > 0 ? intdiv($limit, self::MEMORY_SHARE) : PHP_INT_MAX;
    }

    /** Значение настройки PHP вида `256M` в байтах; 0 и меньше — без предела. */
    private static function bytes(string $value): int
    {
        $shift = ['k' => 10, 'm' => 20, 'g' => 30][strtolower(substr(trim($value), -1))] ?? 0;
        return (int)$value << $shift;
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
        $this->retained = $this->rowCells = $this->cellText = 0;
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return; // не архив — об этом сообщит сам разбор
        }
        try {
            $this->checkEntries($zip);
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stream = $zip->getStream((string)$zip->getNameIndex($i));
                if ($stream === false) {
                    $this->fail('файл внутри книги не читается');
                }
                try {
                    $this->scan($stream);
                } finally {
                    fclose($stream);
                }
            }
            // Общая строка может стоять в каждой ячейке: до проверки прочитанного
            // разбор успевает собрать строку листа целиком.
            if ($this->rowCells * $this->cellText > self::MAX_ROW_TEXT) {
                $this->fail('слишком много текста в строке');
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
        $next    = 0;     // столбец предыдущей ячейки
        $filled  = 0;     // занятых ячеек с начала строки
        $hasRows = false; // до первой строки <c> — не ячейка листа (calcChain)
        $textAt  = null;  // глубина ячейки или общей строки, чей текст считается
        $text    = 0;
        while ($xml->read()) {
            $name = $xml->localName;
            switch ($xml->nodeType) {
                case \XMLReader::DOC_TYPE:
                    $this->fail('в файле есть описание DTD');
                    // no break: fail() бросает исключение
                case \XMLReader::TEXT:
                case \XMLReader::CDATA:
                case \XMLReader::SIGNIFICANT_WHITESPACE:
                    $text += $textAt === null ? 0 : strlen($xml->value);
                    continue 2;
                case \XMLReader::END_ELEMENT:
                    if ($name === 'row') {
                        $this->cells += $column;
                        $column = 0;
                    } elseif ($name === 'c' || $name === 'si') {
                        $this->cellText = max($this->cellText, $text);
                        // Строка справочника живёт в памяти и при чтении копируется.
                        $this->retained += $name === 'si' ? 3 * $text + 64 : 0;
                        $textAt = $textAt === $xml->depth ? null : $textAt;
                    }
                    break;
                case \XMLReader::ELEMENT:
                    if (($name === 'c' || $name === 'si') && $textAt === null && !$xml->isEmptyElement) {
                        $textAt = $xml->depth;
                        $text   = 0;
                    }
                    if ($name === 'worksheet') {
                        $this->sheets++;
                    } elseif ($name === 'dimension') {
                        // Повторный тег ширину не уменьшает: разбор мог запомнить прежнюю.
                        $range   = explode(':', $this->attribute($xml, 'ref', self::DIMENSION));
                        $default = max($default, isset($range[1]) ? $this->columnOf($range[1]) : 0);
                    } elseif ($name === 'row') {
                        $this->rows++;
                        $this->cells += $column;
                        // Разбор сразу заводит столько ячеек, сколько объявлено.
                        $spans   = explode(':', $this->attribute($xml, 'spans', self::SPANS));
                        $column  = isset($spans[1]) ? (int)$spans[1] : $default;
                        $next    = 0;
                        $filled  = 0;
                        $hasRows = true;
                    } elseif ($name === 'c' && $hasRows) {
                        $next   = $this->columnOf($this->attribute($xml, 'r', self::ADDRESS)) ?: $next + 1;
                        $column = max($column, $next);
                        $this->rowCells = max($this->rowCells, ++$filled);
                    } elseif ($name === 'c') {
                        $this->cells++;
                    } elseif ($name === 'si' && $xml->isEmptyElement) {
                        $this->retained += 64;
                    } elseif (in_array($name, ['xf', 'numFmt', 'sheet', 'Relationship'], true)) {
                        $this->retained += 512 + $this->attributesLength($xml);
                    }
                    break;
                default:
                    continue 2;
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

    /**
     * Значение атрибута, только если оно записано ровно по формату: библиотека
     * чтения ищет адрес внутри строки, и лишний текст рядом она понимает иначе.
     */
    private function attribute(\XMLReader $xml, string $name, string $format): string
    {
        $value = $xml->getAttribute($name);
        if ($value === null) {
            return '';
        }
        if (!preg_match($format, $value)) {
            $this->fail('неверная запись ' . $name . ' в листе');
        }
        return $value;
    }

    private function attributesLength(\XMLReader $xml): int
    {
        $length = 0;
        while ($xml->moveToNextAttribute()) {
            $length += strlen($xml->value);
        }
        $xml->moveToElement();
        return $length;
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

    /**
     * Второй рубеж: прочитанная строка листа считается такой, какой её отдал
     * разбор, — без оглядки на то, что показала проверка XML.
     */
    public function checkText(array $cells): void
    {
        $this->readCells += count($cells);
        foreach ($cells as $cell) {
            $this->text += is_string($cell) ? strlen($cell) : 0;
        }
        if ($this->readCells > self::MAX_CELLS) {
            $this->fail('слишком много ячеек');
        }
        if ($this->text > $this->maxUnpacked) {
            $this->fail('слишком много текста');
        }
        if (memory_get_usage() > $this->memory) {
            $this->fail('не хватает памяти сервера, разделите её на части');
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
        if ($this->retained > $this->memory) {
            $this->fail('не хватает памяти сервера, разделите её на части');
        }
    }

    private function fail(string $reason): void
    {
        throw new \RuntimeException('Книга не принята: ' . $reason);
    }
}
