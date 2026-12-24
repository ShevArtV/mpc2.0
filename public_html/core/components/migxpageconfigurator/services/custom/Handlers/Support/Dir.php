<?php

namespace MpcServices\Handlers\Support;

/** Создание каталогов пакета: права 0755, неудача — ошибка с путём. */
final class Dir
{
    public static function make(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('Не удалось создать каталог ' . $dir . ': проверьте права на запись');
        }
    }
}
