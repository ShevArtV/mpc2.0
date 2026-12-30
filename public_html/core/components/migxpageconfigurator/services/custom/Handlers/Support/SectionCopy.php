<?php

namespace MpcServices\Handlers\Support;

use MpcServices\Handlers\LevelResolver;

/**
 * Готовит секцию страницы к правке, не трогая страниц, с которых она наследуется.
 *
 * Секцию со `is_static` показ берёт со статической страницы целиком, поэтому копия
 * из типа правку не показала бы: содержимое переносится со статической страницы, а
 * настройки и стили остаются от страницы или типа — так же, как при показе.
 */
class SectionCopy
{
    /** Эти поля показ берёт у страницы или типа, даже когда они пустые. */
    private const IDENTITY = ['hide_section', 'position', 'MIGX_id', 'section_name', 'MIGX_formname', 'lexicon_prefix'];

    private LevelResolver $levels;
    private int $staticId;
    private string $tvName;
    /** @var callable(array, array): array содержимое статической страницы с настройками секции, как при показе */
    private $cascade;

    public function __construct(LevelResolver $levels, int $staticId, string $tvName, callable $cascade)
    {
        $this->levels = $levels;
        $this->staticId = $staticId;
        $this->tvName = $tvName;
        $this->cascade = $cascade;
    }

    public function prepare(int $rid, string $name): PreparedSection
    {
        $resource = $this->levels->resolve('resource', $rid);
        if (!$resource) {
            throw new WriteRefused('resource', ['id' => $rid]);
        }
        if ($rid === $this->staticId || (int)$resource->get('parent') === $this->staticId) {
            throw new WriteRefused('source_page', ['id' => $rid]);
        }
        $json = (string)$resource->getTVValue($this->tvName);
        $own = $this->decode($json, $rid);
        $type = $this->levels->resolve('type', $rid);
        $typeId = $type ? (int)$type->get('id') : 0;
        $inherited = $type ? $this->decode((string)$type->getTVValue($this->tvName), $typeId) : [];

        $key = self::find($own, $name);
        $new = $key === null;
        if ($new) {
            $from = self::find($inherited, $name);
            if ($from === null) {
                throw new WriteRefused('section', [
                    'section' => $name,
                    'sections' => implode(', ', array_unique(array_filter(array_column(array_merge($own, $inherited), 'section_name')))),
                ]);
            }
            $section = $inherited[$from];
            $section['position'] = self::position($inherited, $from);
            $section['MIGX_id'] = (string)self::next(array_column($own, 'MIGX_id'));
            $key = isset($own[$from]) ? self::next(array_keys($own)) : $from;
        } else {
            $section = $own[$key];
        }
        $was = $section;

        $prepared = new PreparedSection($resource, $section, $json);
        if ($new) {
            $prepared->sources[] = $typeId;
            $prepared->lexicons[$typeId] = self::prefix($section);
        }
        $static = [];
        if (!empty($section['is_static'])) {
            $prepared->sources[] = $this->staticId;
            $static = $this->staticSections();
            $section = $this->withStaticContent($section, $static, $prepared);
        }
        if (!empty($section['copy_from_origin'])) {
            // Иначе ближайшее сохранение страницы вернёт содержимое типа.
            $section['copy_from_origin'] = '0';
        }
        $prepared->prefixes = array_map([self::class, 'prefix'], array_merge(
            array_values($own),
            array_values($inherited),
            array_values($static)
        ));
        $prepared->section = $section;
        if ($new || $section !== $was) {
            $own[$key] = $section;
            $prepared->json = (string)json_encode($own, JSON_UNESCAPED_UNICODE);
            $prepared->changed = true;
        }
        return $prepared;
    }

    private function staticSections(): array
    {
        $page = $this->levels->resolve('global', 0);
        return $page ? $this->decode((string)$page->getTVValue($this->tvName), $this->staticId) : [];
    }

    private function withStaticContent(array $section, array $static, PreparedSection $prepared): array
    {
        // Показ ищет секцию статической страницы по section_name; одноимённых — берёт последнюю.
        $content = array_column($static, null, 'section_name')[$section['section_name'] ?? ''] ?? null;
        if ($content !== null) {
            $own = array_intersect_key($section, array_flip(self::IDENTITY));
            $section = $own + ($this->cascade)($content, $section);
            $prepared->lexicons[$this->staticId] = self::prefix($content);
        }
        $section['is_static'] = '0';
        return $section;
    }

    /** Непустой неразбираемый JSON — отказ: запись затёрла бы данные, которые можно починить. */
    private function decode(string $json, int $rid): array
    {
        if (trim($json) === '') {
            return [];
        }
        $config = json_decode($json, true);
        if (!is_array($config)) {
            throw new WriteRefused('config', ['id' => $rid]);
        }
        return $config;
    }

    /** @return int|string|null */
    private static function find(array $config, string $name)
    {
        foreach ($config as $key => $section) {
            if (is_array($section) && (($section['section_name'] ?? null) === $name || ($section['MIGX_formname'] ?? null) === $name)) {
                return $key;
            }
        }
        return null;
    }

    /**
     * Место секции на странице. Пустое показ считает по порядку среди пустых
     * ({@see \MpcServices\Handlers\Render}), а в копии порядок уже другой.
     *
     * @param int|string $target
     */
    private static function position(array $config, $target): int
    {
        $empty = 0;
        foreach ($config as $key => $section) {
            $position = (int)($section['position'] ?? 0);
            if (!$position) {
                $position = ++$empty;
            }
            if ($key === $target) {
                return $position;
            }
        }
        return $empty;
    }

    private static function next(array $numbers): int
    {
        return max(array_merge([0], array_map('intval', $numbers))) + 1;
    }

    /** @param mixed $section */
    private static function prefix($section): string
    {
        return !is_array($section) ? '' : (string)($section['lexicon_prefix'] ?? $section['MIGX_formname'] ?? '');
    }
}
