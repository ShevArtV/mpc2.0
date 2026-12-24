<?php

namespace MpcServices\Handlers\Lexicon;

/**
 * Общие пределы одного импорта: счётчики копятся по всем книгам архива,
 * превышение любого — исключение.
 */
final class WorkbookLimits
{
    private const MAX_SHEETS    = 2000;
    private const MAX_ROWS      = 300000;
    /** С учётом пустых ячеек, которыми разбор дополняет строку до последней занятой. */
    private const MAX_CELLS     = 3000000;
    /** Работа разбора; единица — примерно один узел XML. */
    private const MAX_WORK      = 20000000;
    private const UNPACK_FACTOR = 10;
    /** Часть свободной памяти, которую импорт может занять. */
    private const MEMORY_SHARE  = 2;
    /** Если memory_limit снят. */
    private const MEMORY_MAX    = 1073741824;

    public int $maxUpload;
    private int $maxUnpacked;
    private int $memory;
    private int $unpacked  = 0;
    private int $sheets    = 0;
    private int $rows      = 0;
    private int $cells     = 0;
    private int $work      = 0;
    private int $retained  = 0; // справочники текущей книги, которые разбор держит в памяти
    private int $readCells = 0;
    private int $readText  = 0;

    public function __construct(int $maxMb)
    {
        $this->maxUpload   = $maxMb * 1048576;
        $this->maxUnpacked = $this->maxUpload * self::UNPACK_FACTOR;
        $limit             = self::bytes((string)ini_get('memory_limit'));
        $used              = memory_get_usage();
        $free              = ($limit > 0 ? min($limit, self::MEMORY_MAX) : self::MEMORY_MAX) - $used;
        $this->memory      = $used + intdiv(max(0, $free), self::MEMORY_SHARE);
    }

    /** Значение настройки PHP вида `256M` в байтах; 0 и меньше — без предела. */
    private static function bytes(string $value): int
    {
        $shift = ['k' => 10, 'm' => 20, 'g' => 30][strtolower(substr(trim($value), -1))] ?? 0;
        return (int)$value << $shift;
    }

    public function startBook(): void
    {
        $this->retained = 0;
    }

    public function addBytes(int $bytes): void
    {
        $this->unpacked += $bytes;
        if ($this->unpacked > $this->maxUnpacked) {
            self::fail('после распаковки файл больше ' . (int)($this->maxUnpacked / 1048576) . ' МБ');
        }
    }

    public function addSheet(): void
    {
        if (++$this->sheets > self::MAX_SHEETS) {
            self::fail('слишком много листов');
        }
    }

    public function addRow(): void
    {
        if (++$this->rows > self::MAX_ROWS) {
            self::fail('слишком много строк');
        }
    }

    public function addCells(int $cells): void
    {
        $this->cells += $cells;
        if ($this->cells > self::MAX_CELLS) {
            self::fail('слишком много ячеек');
        }
    }

    public function addWork(int $units): void
    {
        $this->work += $units;
        if ($this->work > self::MAX_WORK) {
            self::fail('слишком сложная, разделите её на части');
        }
    }

    /** Учесть память, которую разбор займёт до конца чтения книги. */
    public function retain(int $bytes): void
    {
        $this->retained += $bytes;
        $this->checkMemory($this->retained);
    }

    /** Второй рубеж: строка листа такая, какой её отдал разбор. */
    public function addReadRow(array $cells): void
    {
        $this->readCells += count($cells);
        foreach ($cells as $cell) {
            $this->readText += is_string($cell) ? strlen($cell) : 0;
        }
        if ($this->readCells > self::MAX_CELLS) {
            self::fail('слишком много ячеек');
        }
        if ($this->readText > $this->maxUnpacked) {
            self::fail('слишком много текста');
        }
        $this->checkMemory(0);
    }

    private function checkMemory(int $expected): void
    {
        if (memory_get_usage() + $expected > $this->memory) {
            self::fail('не хватает памяти сервера, разделите её на части');
        }
    }

    /** @return never */
    public static function fail(string $reason): void
    {
        throw new \RuntimeException('Книга не принята: ' . $reason);
    }
}
