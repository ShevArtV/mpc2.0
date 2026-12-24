<?php

namespace MpcServices\Handlers\Lexicon;

/**
 * Одна правка словарей за раз: «прочитал — изменил — записал» целиком под
 * блокировкой каталога словарей. LOCK_EX при записи защищает только сам файл, и
 * соседняя правка, сделанная между чтением и записью, терялась.
 *
 * Блокируется сам каталог: лишний файл не нужен, а права на запись не важны.
 * Вложенный вызов в том же процессе повторно не блокирует.
 */
class LexiconLock
{
    /** @var array<string,bool> */
    private static array $held = [];

    /** @return mixed результат $change */
    public static function run(string $lexiconBase, callable $change)
    {
        if (!is_dir($lexiconBase)) {
            @mkdir($lexiconBase, 0755, true);
        }
        $dir = realpath($lexiconBase) ?: $lexiconBase;
        if (isset(self::$held[$dir])) {
            return $change();
        }
        // Windows каталог не открывает — там блокируем файл во временном каталоге.
        $handle = @fopen($dir, 'r') ?: @fopen(sys_get_temp_dir() . '/mpc-lexicon-' . md5($dir) . '.lock', 'c');
        if ($handle) {
            flock($handle, LOCK_EX);
        }
        self::$held[$dir] = true;
        try {
            return $change();
        } finally {
            unset(self::$held[$dir]);
            if ($handle) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
    }
}
