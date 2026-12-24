<?php

namespace MpcServices\Handlers\Lexicon;

/**
 * Лист и общие строки: принимается только известное устройство файла.
 *
 * Библиотека чтения разворачивает каждую ячейку и каждую общую строку в дерево
 * целиком, поэтому внутри них разрешены лишь теги, которые пишут программы
 * таблиц, а число узлов ограничено. Остальное — отказ до начала чтения.
 */
final class WorkbookTree
{
    private const MAX_COLUMN     = 16384;
    private const MAX_ITEM_NODES = 50000;
    /** Поиск каждого тега `t` проходит узлы заново; столько узлов — единица работы. */
    private const SEARCH_SHARE   = 16;
    private const FLUSH          = 4096;
    private const DIMENSION      = '/^[A-Z]{1,3}\d+(:[A-Z]{1,3}\d+)?\z/';
    private const SPANS          = '/^\d+:\d+( \d+:\d+)*\z/';
    /** Дата текстом (`t="d"`) длиннее не бывает; чтение разбирает её целиком. */
    private const MAX_DATE       = 64;
    /** Цена чтения одной ячейки по её типу, мкс. */
    private const READING        = ['str' => 16, 'd' => 12, 'n' => 12, 'e' => 12, '' => 12];
    private const READING_OTHER  = 9;
    private const READING_EMPTY  = 4;
    private const ADDRESS        = '/^[A-Z]{1,3}\d+\z/';

    /** Часть листа вне ячеек: состав свободный. */
    private const FREE = '#free';
    /** Содержимое `ext`: любые теги, кроме известных разбору. */
    private const ANY  = '#any';
    private const LEAF = '#leaf';

    private const TEXT = ['t' => 1, 'r' => 1, 'rPh' => 1, 'phoneticPr' => 1, 'extLst' => 1];
    /** Кто в ком может лежать; тега в списке нет — вложенных у него быть не может. */
    private const CHILDREN = [
        'sst'       => ['si' => 1, 'extLst' => 1],
        'sheetData' => ['row' => 1],
        'row'       => ['c' => 1, 'extLst' => 1],
        'c'         => ['f' => 1, 'v' => 1, 'is' => 1, 'extLst' => 1],
        'si'        => self::TEXT,
        'is'        => self::TEXT,
        'r'         => ['rPr' => 1, 't' => 1],
        'rPh'       => ['t' => 1],
        'rPr'       => [
            'rFont' => 1, 'name' => 1, 'charset' => 1, 'family' => 1, 'b' => 1, 'i' => 1, 'strike' => 1, 'outline' => 1,
            'shadow' => 1, 'condense' => 1, 'extend' => 1, 'color' => 1, 'sz' => 1, 'u' => 1, 'vertAlign' => 1, 'scheme' => 1,
        ],
        'extLst'    => ['ext' => 1],
    ];
    private const RESERVED = [
        'worksheet' => 1, 'dimension' => 1, 'sheetData' => 1, 'row' => 1, 'c' => 1, 'f' => 1, 'v' => 1, 'is' => 1,
        'sst' => 1, 'si' => 1, 't' => 1, 'r' => 1, 'rPh' => 1, 'rPr' => 1,
    ];

    private WorkbookLimits $limits;
    private WorkbookXml $source;
    private \XMLReader $xml;
    /** Больше всего занятых ячеек в строке и самый длинный текст ячейки или общей строки. */
    public int $rowCells = 0;
    public int $cellText = 0;

    private int $width  = 0; // ширина строки по <dimension>
    private int $column = 0; // последний занятый столбец строки
    private int $next   = 0; // столбец предыдущей ячейки
    private int $filled = 0; // ячеек с начала строки

    private ?int $item  = null; // глубина открытой ячейки или общей строки
    private int $nodes  = 0;
    private int $text   = 0;
    private int $texts  = 0;
    private string $type = '';  // атрибут t открытой ячейки
    private int $value   = 0;  // длина текста в её <v>
    private int $reading = 0;
    private bool $table  = false;

    public function __construct(WorkbookLimits $limits)
    {
        $this->limits = $limits;
    }

    /**
     * @param array<string,int> $roots допустимые корневые теги
     * @return bool есть ли в файле таблица
     */
    public function scan(WorkbookXml $source, array $roots): bool
    {
        $this->source = $source;
        $this->xml    = $xml = $source->reader();
        $this->width  = $this->column = $this->next = $this->filled = 0;
        $this->item   = null;
        $this->table  = false;
        $path = [];
        $done = 0;
        while ($source->read()) {
            if ($source->nodes() - $done >= self::FLUSH) {
                $this->limits->addWork($source->nodes() - $done);
                $done = $source->nodes();
            }
            switch ($xml->nodeType) {
                case \XMLReader::ELEMENT:
                    $depth = $xml->depth;
                    $name  = $xml->localName;
                    if ($depth === 0) {
                        if (!isset($roots[$name])) {
                            WorkbookLimits::fail('неизвестный вид листа или справочника');
                        }
                        $path[0] = $name === 'sst' ? 'sst' : self::FREE;
                        break;
                    }
                    $path[$depth] = $this->place($path[$depth - 1], $name, $depth);
                    $this->element($name, $depth, $path[$depth]);
                    break;
                case \XMLReader::END_ELEMENT:
                    if ($xml->depth === $this->item) {
                        $this->closeItem($path[$this->item] === 'si');
                    }
                    break;
                case \XMLReader::TEXT:
                case \XMLReader::WHITESPACE:
                case \XMLReader::SIGNIFICANT_WHITESPACE:
                    if ($this->item !== null) {
                        $this->grow(1, strlen($xml->value));
                        $this->value += $path[$xml->depth - 1] === 'v' ? strlen($xml->value) : 0;
                    }
                    break;
                default:
                    if ($this->item !== null) {
                        WorkbookLimits::fail('посторонняя запись в ячейке');
                    }
            }
        }
        $this->closeRow();
        $this->limits->addWork($source->nodes() - $done);
        return $this->table;
    }

    /** Место тега в дереве; неизвестное место — отказ. */
    private function place(string $parent, string $name, int $depth): string
    {
        if ($parent === self::FREE) {
            if ($name === 'row') {
                return self::LEAF; // привязка элемента управления; разбор примет её за пустую строку
            }
            if ($name === 'c' || $name === 'worksheet' || (($name === 'dimension' || $name === 'sheetData') && $depth !== 1)) {
                WorkbookLimits::fail('неизвестное устройство листа, тег ' . $name);
            }
            $this->table = $this->table || $name === 'sheetData';
            return $name === 'sheetData' ? $name : self::FREE;
        }
        if ($parent === self::ANY ? isset(self::RESERVED[$name]) : !isset(self::CHILDREN[$parent][$name])) {
            WorkbookLimits::fail('посторонний тег ' . substr($name, 0, 40) . ' в ячейке или строке');
        }
        return $parent === self::ANY || $name === 'ext' ? self::ANY : $name;
    }

    private function element(string $name, int $depth, string $place): void
    {
        if ($this->item !== null) {
            $this->grow(1 + $this->xml->attributeCount, $this->source->attributesLength());
            $this->texts += $name === 't' ? 1 : 0;
        } elseif ($place === 'c' || $place === 'si') {
            $this->item  = $depth;
            $this->nodes = 1;
            $this->text  = $this->texts = $this->value = 0;
            if ($place === 'c') {
                $this->type = (string)$this->xml->getAttribute('t');
                $this->cell();
            }
            if ($this->xml->isEmptyElement) {
                $this->closeItem($place === 'si');
            }
        } elseif ($name === 'row') {
            $this->openRow();
        } elseif ($name === 'dimension') {
            // Повторный тег ширину не уменьшает: разбор мог запомнить прежнюю.
            $range       = explode(':', $this->attribute('ref', self::DIMENSION));
            $this->width = max($this->width, isset($range[1]) ? $this->columnOf($range[1]) : 0);
        }
    }

    private function grow(int $nodes, int $text): void
    {
        $this->nodes += $nodes;
        $this->text  += $text;
        if ($this->nodes > self::MAX_ITEM_NODES) {
            WorkbookLimits::fail('слишком сложное оформление в ячейке');
        }
    }

    private function closeItem(bool $shared): void
    {
        $this->item     = null;
        $this->cellText = max($this->cellText, $this->text);
        $this->limits->addWork(intdiv($this->texts * $this->nodes, self::SEARCH_SHARE));
        if (!$shared) {
            if ($this->type === 'd' && $this->value > self::MAX_DATE) {
                WorkbookLimits::fail('неверная дата в ячейке');
            }
            $this->reading += $this->nodes === 1 ? self::READING_EMPTY : self::READING[$this->type] ?? self::READING_OTHER;
        }
        if ($shared) {
            $this->limits->retain($this->text + intdiv($this->text, 3) + 96);
        }
    }

    private function openRow(): void
    {
        $this->closeRow();
        $this->limits->addRow();
        // Разбор сразу заводит столько ячеек, сколько объявлено.
        $spans        = explode(':', $this->attribute('spans', self::SPANS));
        $this->column = isset($spans[1]) ? (int)$spans[1] : $this->width;
        $this->checkColumn();
    }

    private function closeRow(): void
    {
        $this->limits->addCells(max($this->column, $this->filled));
        $this->limits->addReading($this->reading);
        $this->reading  = 0;
        $this->rowCells = max($this->rowCells, $this->filled);
        $this->column   = $this->next = $this->filled = 0;
    }

    private function cell(): void
    {
        $this->next   = $this->columnOf($this->attribute('r', self::ADDRESS)) ?: $this->next + 1;
        $this->column = max($this->column, $this->next);
        $this->checkColumn();
        // Ячейки с одним адресом тоже разбираются каждая.
        if (++$this->filled > self::MAX_COLUMN) {
            WorkbookLimits::fail('слишком много ячеек в строке');
        }
    }

    private function checkColumn(): void
    {
        if ($this->column > self::MAX_COLUMN) {
            WorkbookLimits::fail('слишком много столбцов');
        }
    }

    /**
     * Значение атрибута, только если оно записано ровно по формату: библиотека
     * чтения ищет адрес внутри строки, и лишний текст рядом она понимает иначе.
     */
    private function attribute(string $name, string $format): string
    {
        $value = $this->xml->getAttribute($name);
        if ($value === null) {
            return '';
        }
        if (!preg_match($format, $value)) {
            WorkbookLimits::fail('неверная запись ' . $name . ' в листе');
        }
        return $value;
    }

    /** Номер столбца по адресу ячейки (`B7` → 2), 0 — адреса нет. */
    private function columnOf(string $address): int
    {
        $index = 0;
        for ($i = 0, $length = strspn($address, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'); $i < $length; $i++) {
            $index = $index * 26 + ord($address[$i]) - 64;
        }
        return $index;
    }
}
