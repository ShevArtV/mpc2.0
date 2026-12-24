<?php

namespace MpcServices\Handlers\Lexicon;

/**
 * Файл снимка выгрузки: обычный JSON, в котором словарь каждого языка лежит
 * на своей строке. Импорт берёт словари по одному, и большой снимок не
 * занимает память целиком. Снимки прежних версий (JSON одной строкой)
 * читаются как раньше.
 */
final class SnapshotFile
{
    private const HEAD = '"entries":{';
    private const TAIL = '}}';
    private const FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    /** Во сколько раз разобранный JSON больше своего текста. */
    private const MEMORY_FACTOR = 4;

    /** @var array поля снимка, кроме entries */
    public array $meta;
    /** @var resource|null */
    private $file = null;
    /** @var array<string,array<string,array{0:int,1:int}>> lang => rid => место строки */
    private array $places = [];
    /** @var array<string,array<string,array>> lang => rid => kv (прежний формат) */
    private array $parts = [];

    private function __construct(array $meta)
    {
        $this->meta = $meta;
    }

    public function __destruct()
    {
        if ($this->file !== null) {
            fclose($this->file);
        }
    }

    /** @param array $entries rid => lang => key => value */
    public static function write(string $path, array $meta, array $entries): void
    {
        $tmp  = $path . '.tmp';
        $file = @fopen($tmp, 'wb');
        if ($file === false) {
            throw new \RuntimeException('snapshot write failed: ' . $path);
        }
        try {
            self::line($file, substr(self::encode($meta), 0, -1) . ',' . self::HEAD);
            $nextRid = '';
            foreach ($entries as $rid => $byLang) {
                self::line($file, $nextRid . self::encode((string)$rid) . ':{');
                $left = count($byLang);
                foreach ($byLang as $lang => $kv) {
                    self::line($file, self::encode((string)$lang) . ':' . self::encode($kv) . (--$left > 0 ? ',' : ''));
                }
                self::line($file, '}');
                $nextRid = ',';
            }
            self::line($file, self::TAIL);
        } catch (\Throwable $e) {
            fclose($file);
            @unlink($tmp);
            throw $e;
        }
        if (!fclose($file) || !@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('snapshot write failed: ' . $path);
        }
    }

    /** null — файла нет или он испорчен. */
    public static function open(string $path): ?self
    {
        $file = is_file($path) ? @fopen($path, 'rb') : false;
        if ($file === false) {
            return null;
        }
        $head = rtrim((string)fgets($file, 65536));
        if (substr($head, -strlen(self::HEAD)) !== self::HEAD) {
            fclose($file);
            return self::openWhole($path);
        }
        $meta = json_decode($head . self::TAIL, true);
        if (!is_array($meta)) {
            fclose($file);
            return null;
        }
        unset($meta['entries']);
        $snapshot = new self($meta);
        $snapshot->file = $file;
        return $snapshot->index() ? $snapshot : null;
    }

    /** Словарь одного языка; в выгрузке его не было — пустой. */
    public function part(string $lang, string $rid): array
    {
        if (!isset($this->places[$lang][$rid])) {
            return $this->parts[$lang][$rid] ?? [];
        }
        [$offset, $length] = $this->places[$lang][$rid];
        WorkbookLimits::checkRoom(self::MEMORY_FACTOR * $length);
        fseek($this->file, $offset);
        $data = json_decode('{' . rtrim((string)fread($this->file, $length), ",\r\n") . '}', true);
        if (!is_array($data) || !isset($data[$lang]) || !is_array($data[$lang])) {
            throw new \RuntimeException('Снимок выгрузки повреждён: ' . $lang . '/' . $rid);
        }
        return $data[$lang];
    }

    /** @return array rid => lang => key => value */
    public function entries(): array
    {
        $out = [];
        foreach ([$this->places, $this->parts] as $map) {
            foreach ($map as $lang => $byRid) {
                foreach ($byRid as $rid => $_) {
                    $out[$rid][$lang] = $this->part((string)$lang, (string)$rid);
                }
            }
        }
        return $out;
    }

    private function index(): bool
    {
        $rid = $last = '';
        while (true) {
            $offset = (int)ftell($this->file);
            $line   = fgets($this->file);
            if ($line === false) {
                return $last === self::TAIL; // запись оборвалась — снимок негоден
            }
            $last = rtrim($line);
            if ($last === '}' || $last === self::TAIL) {
                continue;
            }
            $nameEnd = strpos($last, '":');
            if ($nameEnd === false) {
                return false;
            }
            if (substr($last, -1) === '{') {
                $rid = (string)json_decode(ltrim(substr($last, 0, $nameEnd + 1), ','));
                continue;
            }
            $this->places[(string)json_decode(substr($last, 0, $nameEnd + 1))][$rid] = [$offset, strlen($line)];
        }
    }

    private static function openWhole(string $path): ?self
    {
        WorkbookLimits::checkRoom(self::MEMORY_FACTOR * (int)filesize($path));
        $data = json_decode((string)file_get_contents($path), true);
        if (!is_array($data) || !isset($data['entries']) || !is_array($data['entries'])) {
            return null;
        }
        $snapshot = new self(array_diff_key($data, ['entries' => 1]));
        foreach ($data['entries'] as $rid => $byLang) {
            foreach ((array)$byLang as $lang => $kv) {
                $snapshot->parts[(string)$lang][(string)$rid] = (array)$kv;
            }
        }
        return $snapshot;
    }

    /** @param mixed $value */
    private static function encode($value): string
    {
        // Снимок с дырами хуже, чем его отсутствие: импорт по неполной базе
        // даст ложные «конфликтов нет».
        $json = json_encode($value, self::FLAGS);
        if ($json === false) {
            throw new \RuntimeException('snapshot encode failed: ' . json_last_error_msg());
        }
        return $json;
    }

    /** @param resource $file */
    private static function line($file, string $text): void
    {
        if (fwrite($file, $text . "\n") !== strlen($text) + 1) {
            throw new \RuntimeException('snapshot write failed');
        }
    }
}
