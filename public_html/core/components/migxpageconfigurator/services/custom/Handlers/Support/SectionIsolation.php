<?php

namespace MpcServices\Handlers\Support;

use MpcServices\Handlers\LevelResolver;
use MpcServices\Handlers\Lexicon\LexiconStore;
use MpcServices\Handlers\LexiconWriter;

/** Своя копия секции у страницы: подготовить, проверить, записать вместе со словарём. */
class SectionIsolation
{
    private \modX $modx;
    private SectionCopy $copy;
    private string $tvName;
    /** null — словари выключены, тексты лежат прямо в mpc_config */
    private ?SectionLexiconCopy $lexicons = null;

    /** @param array $properties staticBlocksPageId, commonConfigTvName, useLexicons, culture, corePath, lexiconPath, cascade */
    public function __construct(\modX $modx, LevelResolver $levels, LexiconWriter $writer, array $properties)
    {
        $this->modx = $modx;
        $this->tvName = $properties['commonConfigTvName'];
        $this->copy = new SectionCopy(
            $levels,
            $properties['staticBlocksPageId'],
            $this->tvName,
            $properties['cascade'] ?? function (array $content, array $section): array {
                $render = (new \MpcServices\Mpc($this->modx))->render;
                return $render->applyCascadeOverrides($content, $section, $render->getCascadeFieldsMap());
            }
        );
        if ($properties['useLexicons']) {
            $path = rtrim($properties['corePath'], '/') . '/' . trim($properties['lexiconPath'], '/');
            $this->lexicons = new SectionLexiconCopy(new LexiconStore($path), $properties['culture'], [$writer, 'identifier']);
        }
    }

    public function prepare(int $rid, string $section): PreparedSection
    {
        return $this->copy->prepare($rid, $section);
    }

    public function save(PreparedSection $copy, int $rid): void
    {
        if (!$copy->changed) {
            return;
        }
        $save = fn(): bool => $copy->resource->setTVValue($this->tvName, $copy->json) !== false;
        if ($this->lexicons && $copy->lexicons) {
            $this->lexicons->save($copy, $rid, $save);
            $this->modx->getCacheManager()->refresh(['lexicon_topics' => []]);
        } elseif (!$save()) {
            throw new WriteRefused('storage');
        }
    }
}
