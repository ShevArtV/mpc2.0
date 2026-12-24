<?php

namespace MpcServices\Handlers\Lexicon;

/**
 * Один XML-файл книги: проверка записи до разбора и потоковый разбор тем же
 * парсером, что у библиотеки чтения, — сущности и кавычки понимаются одинаково.
 *
 * Память парсера в memory_limit не входит, поэтому длинные теги и описание DTD
 * отсеиваются по исходному тексту, раньше самого парсера.
 */
final class WorkbookXml
{
    private const CHUNK          = 1048576;
    /** Тег вместе с текстом до следующего тега, не попавший в одну порцию чтения. */
    private const MAX_TOKEN      = 1048576;
    private const MAX_ATTRIBUTES = 128;
    /** Разные имена парсер держит в памяти до конца файла; программы таблиц пишут десятки. */
    private const MAX_NAMES      = 4096;
    private const MAX_NAMES_SIZE = 262144;
    private const ERRORS_EVERY   = 256;
    private const DECLARATION    = '/^<\?xml\s+version\s*=\s*(["\'])1\.\d\1'
        . '(\s+encoding\s*=\s*(["\'])(utf-8|us-ascii)\3)?(\s+standalone\s*=\s*(["\'])(yes|no)\6)?\s*\?>/i';

    private WorkbookLimits $limits;
    private \XMLReader $xml;
    private int $bytes = 0;
    private int $nodes = 0; // вместе с атрибутами
    /** @var array<string,int> */
    private array $names    = [];
    private int $namesSize  = 0;
    private int $attributes = 0; // длина значений атрибутов текущего элемента
    /** @var resource */
    private $file;

    /** @param resource $stream */
    public function __construct(WorkbookLimits $limits, $stream)
    {
        $this->limits = $limits;
        $file         = tmpfile();
        if ($file === false) {
            WorkbookLimits::fail('нет места для временного файла');
        }
        $this->file = $file;
        while (!feof($stream)) {
            $chunk = fread($stream, self::CHUNK);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $this->bytes += strlen($chunk);
            $limits->addBytes(strlen($chunk));
            if (fwrite($file, $chunk) !== strlen($chunk)) {
                WorkbookLimits::fail('нет места для временного файла');
            }
        }
        $this->checkSource();
        libxml_clear_errors();
        $this->xml = new \XMLReader();
        if (!$this->xml->open(stream_get_meta_data($file)['uri'], null, LIBXML_NONET)) {
            WorkbookLimits::fail('файл внутри книги не читается');
        }
    }

    public function __destruct()
    {
        if (isset($this->file)) {
            fclose($this->file);
        }
    }

    /**
     * Работа с XML, при которой ошибки разбора не выводятся, а копятся: по ним
     * {@see self::read} отклоняет файл. Прежний режим возвращается сразу после неё.
     *
     * @return mixed результат $work
     */
    public static function quiet(callable $work)
    {
        $previous = libxml_use_internal_errors(true);
        try {
            return $work();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public function reader(): \XMLReader
    {
        return $this->xml;
    }

    /** Следующий узел; ошибка в XML — отказ, как и при самом чтении. */
    public function read(): bool
    {
        $read = $this->xml->read();
        if ((!$read || ++$this->nodes % self::ERRORS_EVERY === 0) && libxml_get_last_error() !== false) {
            WorkbookLimits::fail('файл внутри книги повреждён');
        }
        if ($read && ($this->xml->nodeType === \XMLReader::ELEMENT || $this->xml->nodeType === \XMLReader::PI)) {
            $this->name($this->xml->name);
            $this->attributes = 0;
            if ($this->xml->hasAttributes) {
                $this->readAttributes();
            }
        }
        return $read;
    }

    private function readAttributes(): void
    {
        while ($this->xml->moveToNextAttribute()) {
            $name = $this->xml->name;
            $this->name(strncmp($name, 'xmlns', 5) === 0 ? $name . '=' . $this->xml->value : $name);
            $this->attributes += strlen($this->xml->value);
            $this->nodes++;
        }
        $this->xml->moveToElement();
    }

    private function name(string $name): void
    {
        if (isset($this->names[$name])) {
            return;
        }
        $this->names[$name] = 1;
        $this->namesSize   += strlen($name);
        if (count($this->names) > self::MAX_NAMES || $this->namesSize > self::MAX_NAMES_SIZE) {
            WorkbookLimits::fail('слишком много разных имён в файле');
        }
    }

    /** Следующий элемент: имя без префикса или null в конце файла. */
    public function nextElement(): ?string
    {
        while ($this->read()) {
            if ($this->xml->nodeType === \XMLReader::ELEMENT) {
                return $this->xml->localName;
            }
        }
        return null;
    }

    /** Суммарная длина значений атрибутов текущего элемента. */
    public function attributesLength(): int
    {
        return $this->attributes;
    }

    /** Прочитано узлов и атрибутов. */
    public function nodes(): int
    {
        return $this->nodes;
    }

    /** Во что обходится один проход по прочитанному файлу. */
    public function cost(): int
    {
        return $this->nodes + intdiv($this->bytes, 32);
    }

    private function checkSource(): void
    {
        rewind($this->file);
        $rest  = '';
        $first = true;
        while (($chunk = (string)fread($this->file, self::CHUNK)) !== '') {
            if ($first) {
                $chunk = $this->checkStart($chunk);
                $first = false;
            }
            $rest .= $chunk;
            $last  = strrpos($rest, '<');
            // Последний тег может продолжиться в следующей порции.
            $this->checkTags(substr($rest, 0, (int)$last));
            $rest = substr($rest, (int)$last);
            if (strlen($rest) > self::MAX_TOKEN) {
                WorkbookLimits::fail('слишком длинный тег или текст');
            }
        }
        $this->checkTags($rest);
        if ($first) {
            WorkbookLimits::fail('пустой файл внутри книги');
        }
    }

    private function checkStart(string $chunk): string
    {
        $chunk = strncmp($chunk, "\xEF\xBB\xBF", 3) === 0 ? substr($chunk, 3) : $chunk;
        if (preg_match('/^<\?xml\s/i', $chunk) ? !preg_match(self::DECLARATION, $chunk) : !preg_match('/^\s*</', $chunk)) {
            WorkbookLimits::fail('неподдерживаемая кодировка или формат файла');
        }
        return $chunk;
    }

    private function checkTags(string $text): void
    {
        if (strpos($text, "\0") !== false) {
            WorkbookLimits::fail('неподдерживаемая кодировка');
        }
        if (preg_match('/<!(?!--)/', $text) !== 0) {
            WorkbookLimits::fail('в файле есть описание DTD или CDATA');
        }
        $attributes = '/<[^<>"\']*+(?:(?:"[^"<]*+"|\'[^\'<]*+\')[^<>"\']*+){' . (self::MAX_ATTRIBUTES + 1) . '}/';
        if (preg_match($attributes, $text) !== 0) {
            WorkbookLimits::fail('слишком много атрибутов');
        }
    }
}
