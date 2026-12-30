<?php

namespace MpcServices\Handlers\Support;

use MpcServices\Handlers\Grabber\LexiconPrefixMatcher;
use MpcServices\Handlers\Lexicon\LexiconStore;

/**
 * Тексты скопированной секции: в mpc_config лежат ключи, а значения — в словаре
 * страницы-источника. Копируются все языки, иначе перевод остался бы у источника.
 */
class SectionLexiconCopy
{
    private LexiconStore $store;
    private string $culture;
    /** @var callable(int): string имя файла словаря страницы */
    private $identifier;

    public function __construct(LexiconStore $store, string $culture, callable $identifier)
    {
        $this->store = $store;
        $this->culture = $culture;
        $this->identifier = $identifier;
    }

    /**
     * Записать словарь копии, затем выполнить $save; не вышло — словарь вернуть.
     *
     * @param callable(): bool $save
     */
    public function save(PreparedSection $copy, int $rid, callable $save): void
    {
        $target = ($this->identifier)($rid);
        $sources = [];
        foreach ($copy->lexicons as $id => $prefix) {
            $source = ($this->identifier)($id);
            if ($source === '' || $target === '' || $source === $target) {
                throw new WriteRefused('lexicon_file', ['id' => $rid, 'source' => $id]);
            }
            $sources[$source] = $prefix;
        }
        $this->store->withLock(function () use ($copy, $target, $sources, $save): void {
            [$before, $planned] = $this->plan($copy, $target, $sources);
            $restore = static fn(string $lang): array => $before[$lang];
            if ($this->store->commit($planned, $restore)['failed']) {
                throw new WriteRefused('storage');
            }
            if (!$save()) {
                foreach (array_keys($planned) as $lang) {
                    $this->store->write((string)$lang, $target, $before[$lang]);
                }
                throw new WriteRefused('storage');
            }
        });
    }

    /** @return array{0:array,1:array} прежние словари страницы и то, что записать */
    private function plan(PreparedSection $copy, string $target, array $sources): array
    {
        $matcher = new LexiconPrefixMatcher($copy->prefixes);
        $mentioned = [];
        self::strings($copy->section, $mentioned);
        $before = [];
        $planned = [];
        foreach (array_unique(array_merge($this->store->languages(), [$this->culture])) as $lang) {
            $entries = [];
            foreach ($sources as $source => $prefix) {
                $all = $this->store->read($lang, (string)$source);
                // Секцию без префикса выдают только ключи в её полях.
                $entries = $matcher->filter($all, $prefix) + array_intersect_key($all, $mentioned) + $entries;
            }
            $now = $this->store->read($lang, $target);
            if (array_diff_assoc($entries, $now)) {
                $before[$lang] = $now;
                $planned[$lang][$target] = $entries + $now;
            }
        }
        return [$before, $planned];
    }

    /** @param mixed $value */
    private static function strings($value, array &$out): void
    {
        if (is_string($value) && in_array($value[0] ?? '', ['[', '{'], true)) {
            $value = json_decode($value, true) ?? $value;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                self::strings($item, $out);
            }
        } elseif (is_string($value) && $value !== '') {
            $out[$value] = true;
        }
    }
}
