<?php

namespace MpcVEServices\Handlers\Support;

/** Какие файлы редактор вправе положить в источник: перечень расширений и содержимое. */
class FileRules
{
    private const DOCUMENT_EXT = [
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf',
        'txt', 'csv', 'epub', 'zip', 'rar', '7z', 'gz', 'vtt', 'srt', 'ico',
        'woff', 'woff2', 'ttf', 'otf', 'heic', 'tif', 'tiff', 'bmp', 'psd', 'ai', 'eps',
    ];

    /** Содержимое, которое браузер исполнит в домене сайта, как его ни назови. */
    private const ACTIVE_MIME = ['html', 'xml', 'svg', 'javascript', 'ecmascript', 'php'];

    public static function isStorable(string $ext): bool
    {
        return in_array($ext, array_merge(
            MediaLibrary::IMAGE_EXT,
            MediaLibrary::VIDEO_EXT,
            MediaLibrary::AUDIO_EXT,
            self::DOCUMENT_EXT
        ), true);
    }

    /** Сервер источника сам объявил ответ страницей или скриптом (SVG — картинка). */
    public static function isActiveType(string $contentType, string $ext): bool
    {
        $mime = strtolower(trim(explode(';', $contentType)[0]));
        if (($ext === 'svg' && $mime === 'image/svg+xml') || strpos($mime, 'openxmlformats') !== false) {
            return false;
        }
        foreach (self::ACTIVE_MIME as $needle) {
            if (strpos($mime, $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    /** Содержимое документа не выдаёт себя за страницу или скрипт. SVG чистится отдельно. */
    public static function isPassiveContent(string $file, string $ext): bool
    {
        if ($ext === 'svg') {
            return true;
        }
        $mime = strtolower(MediaLibrary::finfoMime($file));
        // Офисные форматы — zip с XML внутри, их тип содержит «openxmlformats».
        if (strpos($mime, 'openxmlformats') !== false || strpos($mime, 'opendocument') !== false) {
            return true;
        }
        foreach (self::ACTIVE_MIME as $needle) {
            if (strpos($mime, $needle) !== false) {
                return false;
            }
        }
        return true;
    }

    /**
     * Новое имя файла при переименовании. Расширение сохраняется: смена типа — это уже
     * другой файл, его загружают и проверяют заново. null — попытка сменить расширение.
     */
    public static function renamed(string $path, string $name): ?string
    {
        $old = MediaLibrary::extOf($path);
        $new = MediaLibrary::extOf($name);
        if ($new === '') {
            return $old === '' ? $name : rtrim($name, '. ') . '.' . $old;
        }
        return $new === $old ? $name : null;
    }
}
