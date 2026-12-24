<?php

namespace MpcServices\Handlers\Lexicon;

/**
 * Проверка книги импорта ДО разбора. Библиотека чтения XLSX своих пределов не
 * ставит (исправленной версии под PHP 7.4 нет), поэтому принимается только
 * известное устройство книги, а всё, что библиотека откроет, проходит через
 * общие пределы {@see WorkbookLimits}.
 *
 * Файлы ищутся по тем же ссылкам, что и при чтении; картинки, темы и прочее,
 * чего чтение не открывает, не проверяются.
 *
 * PURE file-IO, без modX.
 */
class WorkbookGuard
{
    public const DEFAULT_MAX_MB = 20;

    private const MAX_ENTRIES     = 5000;
    private const MAX_BOOKS       = 200;
    private const CHUNK           = 1048576;
    /** Наибольший текст, который может оказаться в одной строке листа. */
    private const MAX_ROW_TEXT    = 8388608;
    private const MAX_FORMAT_CODE = 1024;
    /** Память на один стиль ячейки; стили разбор держит отдельно для каждого листа. */
    private const STYLE_BYTES     = 512;
    private const SHEET_BYTES     = 8192;

    private const RELATIONS   = 'xl/_rels/workbook.xml.rels';
    private const SHEET_ROOTS = ['worksheet' => 1, 'chartsheet' => 1, 'dialogsheet' => 1];
    private const TARGET      = '~^(?!.*\.\.)[^#\\\\?*:\x00-\x1F]{1,255}\z~u';

    private WorkbookLimits $limits;
    private int $books = 0;
    /** @var array<int,bool> номера листов без таблицы в последней проверенной книге */
    private array $skipped = [];

    public function __construct(int $maxMb = self::DEFAULT_MAX_MB)
    {
        $this->limits = new WorkbookLimits($maxMb > 0 ? $maxMb : self::DEFAULT_MAX_MB);
    }

    public function checkFile(string $path): void
    {
        clearstatcache(true, $path);
        if ((int)@filesize($path) > $this->limits->maxUpload) {
            WorkbookLimits::fail('файл больше ' . (int)($this->limits->maxUpload / 1048576) . ' МБ');
        }
    }

    public function checkEntries(\ZipArchive $zip): void
    {
        if ($zip->numFiles > self::MAX_ENTRIES) {
            WorkbookLimits::fail('слишком много файлов в архиве');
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
            $this->limits->addBytes(strlen($chunk));
            fwrite($out, $chunk);
        }
    }

    /** Второй рубеж: строка листа такая, какой её отдал разбор. */
    public function checkText(array $cells): void
    {
        $this->limits->addReadRow($cells);
    }

    public function checkTime(): void
    {
        $this->limits->checkTime();
    }

    /** Лист без таблицы (диаграмма, диалог, пустой) чтение не открывает. */
    public function isSkipped(int $sheet): bool
    {
        return isset($this->skipped[$sheet]);
    }

    /** Проверить книгу xlsx целиком; нарушение — исключение. */
    public function checkBook(string $path): void
    {
        WorkbookXml::quiet(function () use ($path): void {
            $this->checkArchive($path);
        });
    }

    private function checkArchive(string $path): void
    {
        $this->skipped = [];
        if (++$this->books > self::MAX_BOOKS) {
            WorkbookLimits::fail('слишком много книг в архиве');
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return; // не архив — об этом сообщит сам разбор
        }
        try {
            $this->checkEntries($zip);
            $this->checkParts($zip);
        } finally {
            $zip->close();
        }
    }

    private function checkParts(\ZipArchive $zip): void
    {
        $this->limits->startBook();
        [$targets, $strings, $styles, $relationsCost] = $this->relations($zip);
        $sheets = $this->sheets($zip, $targets);

        // Ссылки и стили разбор перечитывает для каждого листа.
        $this->limits->addWork(2 * $relationsCost * count($sheets));
        if ($styles !== null) {
            $this->checkStyles($this->part($zip, $styles), count($sheets));
        }
        $tree = new WorkbookTree($this->limits);
        if ($strings !== null) {
            $tree->scan($this->part($zip, $strings), ['sst' => 1]);
        }
        foreach ($sheets as $index => $sheet) {
            if ($sheet === null || !$tree->scan($this->part($zip, $sheet), self::SHEET_ROOTS)) {
                $this->skipped[$index] = true;
            }
        }
        // Общая строка может стоять в каждой ячейке: до проверки прочитанного
        // разбор успевает собрать строку листа целиком.
        if ($tree->rowCells * $tree->cellText > self::MAX_ROW_TEXT) {
            WorkbookLimits::fail('слишком много текста в строке');
        }
    }

    private function part(\ZipArchive $zip, string $name): WorkbookXml
    {
        $stream = $zip->getStream($name);
        if ($stream === false) {
            WorkbookLimits::fail('нет файла ' . $name);
        }
        try {
            return new WorkbookXml($this->limits, $stream);
        } finally {
            fclose($stream);
        }
    }

    private function root(WorkbookXml $xml, string $expected): void
    {
        if ($xml->nextElement() !== $expected) {
            WorkbookLimits::fail('неизвестное устройство книги');
        }
    }

    /** @return array{0:array<string,array{0:string,1:bool}>,1:?string,2:?string,3:int} таблицы по Id, общие строки, стили, цена чтения */
    private function relations(\ZipArchive $zip): array
    {
        $xml = $this->part($zip, self::RELATIONS);
        $this->root($xml, 'Relationships');
        $targets = $single = [];
        while (($name = $xml->nextElement()) !== null) {
            if ($name !== 'Relationship') {
                WorkbookLimits::fail('неизвестное устройство книги');
            }
            $id     = (string)$xml->reader()->getAttribute('Id');
            $target = (string)$xml->reader()->getAttribute('Target');
            $type   = (string)$xml->reader()->getAttribute('Type');
            if ($id === '' || isset($targets[$id])) {
                WorkbookLimits::fail('повторная ссылка внутри книги');
            }
            $kind         = substr((string)strrchr($type, '/'), 1);
            $targets[$id] = [$target, $kind === 'worksheet'];
            $this->limits->retain(strlen($id) + strlen($target) + strlen($type) + self::STYLE_BYTES);
            if ($kind === 'sharedStrings' || $kind === 'styles') {
                if (isset($single[$kind])) {
                    WorkbookLimits::fail('повторная ссылка внутри книги');
                }
                $single[$kind] = $this->entry(strpos($target, 'xl/') === false ? 'xl/' . $target : $target);
            }
        }
        $this->limits->addWork($xml->cost());
        return [$targets, $single['sharedStrings'] ?? null, $single['styles'] ?? null, $xml->cost()];
    }

    private function entry(string $target): string
    {
        if (!preg_match(self::TARGET, $target)) {
            WorkbookLimits::fail('неверная ссылка внутри книги');
        }
        return ltrim($target, '/');
    }

    /** @return array<int,?string> файлы листов по порядку, null — лист не таблица; один файл — один лист */
    private function sheets(\ZipArchive $zip, array $targets): array
    {
        $xml = $this->part($zip, 'xl/workbook.xml');
        $this->root($xml, 'workbook');
        $files = $order = [];
        while (($name = $xml->nextElement()) !== null) {
            if ($name !== 'sheet') {
                continue;
            }
            $this->limits->addSheet();
            $this->limits->retain($xml->attributesLength() + self::SHEET_BYTES);
            [$target, $table] = $targets[(string)$xml->reader()->getAttribute('r:id')] ?? ['', false];
            $file   = $this->entry(strpos($target, '/xl/') === 0 ? $target : '/xl/' . $target);
            if ($target === '' || isset($files[$file])) {
                WorkbookLimits::fail('лист без своего файла');
            }
            $files[$file] = true;
            $order[]      = $table ? $file : null;
        }
        $this->limits->addWork($xml->cost());
        return $order;
    }

    private function checkStyles(WorkbookXml $xml, int $sheets): void
    {
        $this->root($xml, 'styleSheet');
        while (($name = $xml->nextElement()) !== null) {
            if ($name !== 'xf' && $name !== 'numFmt') {
                continue;
            }
            if (strlen((string)$xml->reader()->getAttribute('formatCode')) > self::MAX_FORMAT_CODE) {
                WorkbookLimits::fail('слишком длинный формат ячейки');
            }
            $this->limits->retain((self::STYLE_BYTES + $xml->attributesLength()) * $sheets);
        }
        $this->limits->addWork($xml->cost() * max(1, $sheets));
    }
}
