<?php

namespace MpcServices\Handlers\Support;

use MpcServices\Handlers\Lexicon\LexiconStore;

/**
 * Хранилище секций страницы для процессоров: mpc_config и словари всех языков.
 *
 * Ответу setTVValue верить нельзя: в MODX 2 он возвращает true, даже когда база запись
 * отклонила или обрезала. Поэтому записанное перечитывается запросом, а при любом сбое
 * прежние mpc_config и словари возвращаются.
 */
class PageStorage
{
    private \modX $modx;
    private string $tvName;
    /** null — словари выключены */
    private ?LexiconStore $lexicons;
    private string $culture;
    /** @var callable(int): string имя файла словаря страницы */
    private $identifier;

    public function __construct(\modX $modx, string $tvName, ?LexiconStore $lexicons, string $culture, callable $identifier)
    {
        $this->modx = $modx;
        $this->tvName = $tvName;
        $this->lexicons = $lexicons;
        $this->culture = $culture;
        $this->identifier = $identifier;
    }

    /**
     * Записать mpc_config и убедиться, что база его приняла.
     *
     * @param \modResource $resource
     */
    public function put($resource, string $json): bool
    {
        $resource->setTVValue($this->tvName, $json);
        return $this->stored((int)$resource->get('id')) === $json;
    }

    /**
     * Выполнить запись целиком или не оставить от неё следов.
     *
     * @param callable(): array $write возвращает success
     */
    public function guard(int $rid, callable $write): array
    {
        $config = $this->stored($rid);
        $dictionaries = $this->dictionaries($rid);
        try {
            $result = $write();
        } catch (\Throwable $e) {
            $this->restore($rid, $config, $dictionaries);
            throw $e;
        }
        if (empty($result['success'])) {
            $this->restore($rid, $config, $dictionaries);
        }
        return $result;
    }

    /** Значение в базе, мимо объектов xPDO; null — прочитать не удалось. */
    private function stored(int $rid): ?string
    {
        $stmt = $this->modx->prepare(
            'SELECT COALESCE(v.value, t.default_text, \'\') FROM ' . $this->modx->getTableName('modTemplateVar') . ' t LEFT JOIN '
            . $this->modx->getTableName('modTemplateVarResource') . ' v ON v.tmplvarid = t.id AND v.contentid = ? WHERE t.name = ?'
        );
        if (!$stmt || !$stmt->execute([$rid, $this->tvName])) {
            return null;
        }
        $value = $stmt->fetchColumn();
        $stmt->closeCursor();
        return is_string($value) ? $value : null;
    }

    /** @return array<string,array> язык => прежний словарь страницы */
    private function dictionaries(int $rid): array
    {
        $file = ($this->identifier)($rid);
        $out = [];
        if ($this->lexicons && $file !== '') {
            foreach (array_unique(array_merge($this->lexicons->languages(), [$this->culture])) as $lang) {
                $out[$lang] = $this->lexicons->read($lang, $file);
            }
        }
        return $out;
    }

    private function restore(int $rid, ?string $config, array $dictionaries): void
    {
        $clean = $this->restoreConfig($rid, $config);
        if (!$this->restoreDictionaries($rid, $dictionaries) || !$clean) {
            throw new WriteRefused('not_restored', ['id' => $rid]);
        }
    }

    private function restoreConfig(int $rid, ?string $config): bool
    {
        if ($config === null || $this->stored($rid) === $config) {
            return true;
        }
        $page = $this->modx->getObject('modResource', $rid);
        return $page && $this->put($page, $config);
    }

    private function restoreDictionaries(int $rid, array $dictionaries): bool
    {
        if (!$this->lexicons || $this->dictionaries($rid) === $dictionaries) {
            return true;
        }
        $file = ($this->identifier)($rid);
        $clean = $this->lexicons->withLock(static function (LexiconStore $store) use ($file, $dictionaries): bool {
            $clean = true;
            foreach ($dictionaries as $lang => $entries) {
                if ($store->read((string)$lang, $file) !== $entries) {
                    $clean = $store->write((string)$lang, $file, $entries) && $clean;
                }
            }
            return $clean;
        });
        $this->modx->getCacheManager()->refresh(['lexicon_topics' => []]);
        return $clean;
    }
}
