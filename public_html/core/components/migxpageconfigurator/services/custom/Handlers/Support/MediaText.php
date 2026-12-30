<?php

namespace MpcServices\Handlers\Support;

/**
 * Какие части картинки, picture, видео и аудио шаблон выводит через словарь и под каким
 * именем. Повторяет нарезку ({@see \MpcServices\Handlers\Cutter\PlaceholderProcessor}):
 * размеры, media, autoplay и прочие атрибуты она выводит как есть при любых настройках.
 */
final class MediaText
{
    private const NAMED = ['src' => '', 'alt' => '_alt', 'title' => '_title'];

    /**
     * @param array $steps путь до строки: [{field, idx, fields: поля её таблицы}]
     * @return array|null|false null — поле не из медиазаписи; false — выводится без словаря;
     *         иначе type, name и parent для проверки исключений, lead — сколько шагов входит в ключ
     */
    public static function rule(array $steps, string $leaf)
    {
        $last = count($steps) - 1;
        if ($last < 0) {
            return null;
        }
        $owner = $last > 0 ? self::kind($steps[$last - 1]['fields']) : '';
        if ($owner !== '' && $steps[$last]['field'] === 'sources') {
            return self::source($steps, $last - 1, $owner, $leaf);
        }
        $kind = self::kind($steps[$last]['fields']);
        if ($kind === '') {
            return null;
        }
        // Картинка внутри picture называется именем самого picture.
        $lead = $owner === 'picture' && $steps[$last]['field'] === 'img' ? $last - 1 : $last;
        $name = $steps[$lead]['field'];
        if ($leaf === 'poster' && $kind === 'video') {
            return ['type' => 'poster', 'name' => 'poster', 'parent' => self::parent($steps, $lead + 1), 'lead' => $lead + 1];
        }
        if ($kind === 'picture' || !isset(self::NAMED[$leaf])) {
            return false;
        }
        return [
            'type' => $leaf === 'src' ? $kind : 'text',
            'name' => $name . self::NAMED[$leaf],
            'parent' => self::parent($steps, $lead),
            'lead' => $lead,
        ];
    }

    /** @return array|false */
    private static function source(array $steps, int $media, string $owner, string $leaf)
    {
        if ($leaf !== ($owner === 'picture' ? 'srcset' : 'src')) {
            return false;
        }
        return [
            'type' => $owner === 'picture' ? 'image' : $owner,
            'name' => 'source',
            // У picture нарезка не добавляет имена внешних таблиц.
            'parent' => $owner === 'picture' ? $steps[$media]['field'] : self::parent($steps, $media + 1),
            'lead' => $media + 1,
        ];
    }

    /** Вид медиазаписи по составу полей: имена схем на сайтах бывают свои. */
    private static function kind(array $fields): string
    {
        if (isset($fields['img'], $fields['sources'])) {
            return 'picture';
        }
        if (!isset($fields['src'])) {
            return '';
        }
        if (isset($fields['poster'])) {
            return 'video';
        }
        if (isset($fields['autoplay']) || isset($fields['controls'])) {
            return 'audio';
        }
        return isset($fields['alt']) ? 'image' : '';
    }

    private static function parent(array $steps, int $length): string
    {
        return implode('_', array_column(array_slice($steps, 0, $length), 'field'));
    }
}
