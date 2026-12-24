<?php

namespace MpcVEServices\Handlers\Support;

/**
 * Что затрагивает правка: одно поле, список строк или секцию целиком. Умеет сказать,
 * мешает ли ей чужая правка того же ресурса.
 */
class EditScope
{
    /** Чужую правку можно сознательно перезаписать. */
    public const SOFT = 'soft';
    /** Номера строк или секции на экране устарели: нужна перезагрузка страницы. */
    public const HARD = 'hard';

    private string $kind;
    private string $op;
    private string $section;
    private string $place;
    private string $language;

    private function __construct(string $kind, string $op, string $section, string $place, string $language)
    {
        $this->kind = $kind;
        $this->op = $op;
        $this->section = $section;
        $this->place = $place;
        $this->language = $language;
    }

    public static function field(array $address): self
    {
        $type = (string)($address['type'] ?? 'field');
        if ($type === 'lexicon') {
            $place = (string)($address['topic'] ?? '') . ':' . (string)($address['key'] ?? $address['fieldName'] ?? '');
        } else {
            $place = self::path($address) . (string)($address['fieldName'] ?? '');
        }
        return new self($type, '', $type === 'field' ? (string)($address['section'] ?? '') : '', $place,
            (string)($address['culture_scope'] ?? ''));
    }

    public static function row(array $address): self
    {
        $place = self::path($address, true) . (string)($address['parentField'] ?? '');
        $op = (string)($address['op'] ?? '');
        if ($op === 'delete') {
            $op .= '#' . (int)($address['idx'] ?? 0);
        }
        return new self('row', $op, (string)($address['section'] ?? ''), $place, '');
    }

    public static function section(string $op, string $section): self
    {
        return new self('section', $op, $section, '', '');
    }

    /** Та же самая правка: то же поле на том же месте. */
    public function same(self $other): bool
    {
        return $this->kind === $other->kind && $this->kind !== 'row' && $this->op === $other->op
            && $this->section === $other->section && $this->place === $other->place
            && $this->sharesLanguage($other);
    }

    /** Мешает ли этой правке чужая, сделанная после открытия страницы: null, SOFT или HARD. */
    public function against(self $other): ?string
    {
        if ($this->kind === 'section' || $other->kind === 'section') {
            return $this->againstSection($other);
        }
        if (in_array($this->kind, ['rfield', 'tv', 'lexicon'], true)) {
            return $this->same($other) ? self::SOFT : null;
        }
        if (!in_array($other->kind, ['field', 'row'], true) || $this->section !== $other->section) {
            return null;
        }
        if ($other->kind === 'row' && $this->place === $other->place) {
            return self::HARD;
        }
        if ($this->inside($other)) {
            return self::HARD;
        }
        if ($this->kind === 'row') {
            if ($this->place === $other->place) {
                return self::HARD;
            }
            return strpos($this->op, 'delete#') === 0
                && strpos($other->place, $this->place . substr($this->op, 6) . '/') === 0 ? self::SOFT : null;
        }
        return $other->inside($this) || $this->same($other) ? self::SOFT : null;
    }

    private function againstSection(self $other): ?string
    {
        $mineConfig = in_array($this->kind, ['field', 'row', 'section'], true);
        $otherConfig = in_array($other->kind, ['field', 'row', 'section'], true);
        if (!$mineConfig || !$otherConfig) {
            return null;
        }
        if ($other->replacesAll()) {
            return self::HARD;
        }
        if ($this->replacesAll()) {
            return self::SOFT;
        }
        if ($this->kind !== $other->kind || $this->op !== $other->op) {
            return null;
        }
        return $this->op === 'move' || $this->section === $other->section ? self::SOFT : null;
    }

    private function replacesAll(): bool
    {
        return $this->kind === 'section' && in_array($this->op, ['clear', 'from_type:overwrite'], true);
    }

    /** Место этой правки — внутри списка, который другая изменила целиком. */
    private function inside(self $other): bool
    {
        return strpos($this->place, $other->place . '#') === 0;
    }

    private function sharesLanguage(self $other): bool
    {
        return $this->language === '' || $other->language === '' || $this->language === $other->language;
    }

    /** Путь к строке: «список#номер/вложенный#номер/». */
    private static function path(array $address, bool $row = false): string
    {
        $path = '';
        foreach ((array)($address['path'] ?? []) as $step) {
            if (is_array($step) && isset($step['field'], $step['idx'])) {
                $path .= $step['field'] . '#' . (int)$step['idx'] . '/';
            }
        }
        // У операции со строками parentField — сам список, у поля — список, где лежит строка.
        if ($path === '' && !$row && !empty($address['parentField']) && isset($address['idx'])
            && $address['idx'] !== '') {
            $path = $address['parentField'] . '#' . (int)$address['idx'] . '/';
        }
        return $path;
    }
}
