<?php

namespace MpcServices\Handlers\Support;

/** Список полей, которые не переводятся: файл из настройки `mpc_exclude_lexicons_filename`. */
final class ExcludedLexicons
{
    /** @var array<string,bool> о каком пути уже сообщили: список читается несколько раз за запрос */
    private static array $reported = [];

    /**
     * Файл подключается только из каталога core: путь с `..` или абсолютный путь мимо него отклоняется.
     *
     * @param callable(string):void $report
     */
    public static function load(string $corePath, string $setting, callable $report): array
    {
        if (trim($setting) === '') {
            return [];
        }
        $file = realpath($corePath . trim($setting));
        $core = realpath($corePath);
        if ($file === false || $core === false || !is_file($file) || strpos($file, rtrim($core, '/') . '/') !== 0) {
            if (!isset(self::$reported[$setting])) {
                self::$reported[$setting] = true;
                $report('Файл исключений «' . $setting . '» из настройки mpc_exclude_lexicons_filename не найден в каталоге core, '
                    . 'исключения не действуют. Укажите путь относительно core');
            }
            return [];
        }
        $excludeLexiconFields = [];
        include $file;
        /** @var mixed $excludeLexiconFields файл пользователя мог записать сюда что угодно */
        return is_array($excludeLexiconFields) ? $excludeLexiconFields : [];
    }
}
