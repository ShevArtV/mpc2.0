<?php

namespace MpcServices\Handlers\Support;

/** Запись файла целиком: читатель видит либо прежнее содержимое, либо новое, обрыв записи файл не портит. */
final class AtomicFile
{
    public static function write(string $file, string $content): bool
    {
        // Ссылку сохраняем: заменяется файл, на который она указывает.
        $target = is_link($file) ? (realpath($file) ?: $file) : $file;
        $temp   = $target . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($temp, $content) !== strlen($content)) {
            @unlink($temp);
            return false;
        }
        if (is_file($target)) {
            @chmod($temp, fileperms($target) & 0777);
        }
        if (!@rename($temp, $target)) {
            @unlink($temp);
            return false;
        }
        if (substr($target, -4) === '.php') {
            // Иначе сборка кэша сразу после записи возьмёт прежний байт-код и сохранит старые значения.
            \MpcServices\Handlers\Lexicon\LexiconStore::forgetCompiled($target);
        }
        return true;
    }
}
