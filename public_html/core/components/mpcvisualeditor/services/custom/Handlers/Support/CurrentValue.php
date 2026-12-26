<?php

namespace MpcVEServices\Handlers\Support;

use MpcVEServices\Mpcve;

/**
 * Значение поля до правки — для журнала и отката. Читает сервер: значению, присланному
 * браузером, верить нельзя. null — прочитать не удалось, такая правка не откатывается.
 */
class CurrentValue
{
    private \modX $modx;
    private Mpcve $mpcve;
    private Dictionaries $dictionaries;

    public function __construct(\modX $modx, Mpcve $mpcve)
    {
        $this->modx = $modx;
        $this->mpcve = $mpcve;
        $this->dictionaries = new Dictionaries($modx);
    }

    public function read(CheckedAddress $checked): ?string
    {
        try {
            $value = $this->readRaw($checked);
        } catch (\Throwable $e) {
            $this->mpcve->logger->warning('previous value: ' . $e->getMessage(), [], 'changelog');
            return null;
        }
        if ($value === null) {
            return null;
        }
        return is_scalar($value) ? (string)$value : (string)json_encode($value, JSON_UNESCAPED_UNICODE);
    }

    /** @return mixed */
    private function readRaw(CheckedAddress $checked)
    {
        $address = $checked->address;
        $pageId = (int)$address['resourceId'];
        $name = (string)$address['fieldName'];
        switch ($address['type']) {
            case 'rfield':
                $page = $this->modx->getObject('modResource', $pageId);
                return $page ? $this->asText((string)$page->get($name), TargetResolver::RESOURCE, $pageId, [$name]) : null;
            case 'tv':
                $tv = $this->modx->getObject('modTemplateVar', ['name' => $name]);
                return $tv ? $this->asText((string)$tv->getValue($pageId), TargetResolver::RESOURCE, $pageId, [$name]) : null;
            case 'lexicon':
                return $this->lexicon($address);
            default:
                return $this->sectionField($checked);
        }
    }

    /** @return mixed */
    private function sectionField(CheckedAddress $checked)
    {
        $address = $checked->address;
        $pageId = (int)$address['resourceId'];
        $level = $checked->target->level;
        if (($address['inherit'] ?? '') === 'copy' && $level === TargetResolver::RESOURCE
            && !(new TargetResolver($this->modx, $this->mpcve))->pageHasSection($pageId, (string)$address['section'])) {
            $level = TargetResolver::TYPE;
        }
        $config = $this->mpcve->readConfig($level, $pageId)['data']['config'] ?? null;
        if (!is_array($config)) {
            return null;
        }
        $res = (new \MpcServices\Handlers\ConfigFieldWriter())->getValue((string)json_encode($config), $address);
        if (empty($res['success'])) {
            return null;
        }
        $value = $res['data']['value'] ?? null;
        // Поля в секции ещё нет: до правки оно было пустым.
        return $value === null ? '' : $this->asText($value, $level, $pageId, self::names($address));
    }

    private function lexicon(array $address): ?string
    {
        $topics = NameList::fromOption($this->modx, 'mpc_arbitrary_lexicon_topics');
        $topic = (string)($address['topic'] ?? '');
        $this->dictionaries->forgetCompiled($topic !== '' ? [$topic] : $topics);
        $found = (new \MpcServices\Handlers\ArbitraryLexiconResolver(
            $this->dictionaries->path(),
            (string)\MpcServices\Handlers\Support\Culture::defaultLanguage($this->modx),
            $topics
        ))->resolve($topic, (string)$address['key'], $this->dictionaries->culture());
        if ($found === null || !empty($found['fromDefault'])) {
            return null;
        }
        $all = $this->dictionaries->texts((string)$found['topic']);
        return isset($all[$address['key']]) ? (string)$all[$address['key']] : null;
    }

    /**
     * Прежнее значение из журнала — таким, каким его можно записать обратно. До 1.2.16 вместо
     * текста, унаследованного от типа или page-types, в журнал попадал ключ: берём текст,
     * который виден без собственной правки. null — текста нет, откат стёр бы нынешний.
     */
    public function restorable(CheckedAddress $checked, string $old): ?string
    {
        if ($checked->address['type'] === 'lexicon') {
            return $old;
        }
        try {
            $texts = $this->texts($checked->target->level, (int)$checked->address['resourceId'], $checked->target->resourceId);
        } catch (\Throwable $e) {
            $this->mpcve->logger->warning('previous value: ' . $e->getMessage(), [], 'changelog');
            return null;
        }
        $value = $texts === null ? $old : $texts->resolve($old, self::names($checked->address));
        return $value === null ? null : (string)$value;
    }

    /** @return string[] */
    private static function names(array $address): array
    {
        return [(string)($address['parentField'] ?? ''), (string)$address['fieldName']];
    }

    /**
     * В полях страницы с включёнными лексиконами лежат ключи — подставляем их тексты,
     * в том числе внутри строк списка.
     *
     * @param mixed $value
     * @param string[] $fields
     * @return mixed null — текст ключа не найден
     */
    private function asText($value, string $level, int $pageId, array $fields)
    {
        $texts = $this->texts($level, $pageId);
        return $texts === null ? $value : $texts->resolve($value, $fields);
    }

    /**
     * Тексты, которые видит уровень: page-types, затем тип, затем сама страница — как при
     * выводе. null — лексиконы выключены, в полях лежат сами тексты.
     */
    private function texts(string $level, int $pageId, int $exceptId = 0): ?KeyTexts
    {
        if (!$this->modx->getOption('mpc_use_lexicons', null, false)) {
            return null;
        }
        $targets = new TargetResolver($this->modx, $this->mpcve);
        $found = [];
        foreach ([TargetResolver::GLOBAL_LEVEL, TargetResolver::TYPE, TargetResolver::RESOURCE] as $current) {
            $target = $targets->at($current, $pageId);
            if ($target !== null && $target->resourceId !== $exceptId) {
                $found[] = $this->dictionaries->textsOfPage($target->resourceId);
            }
            if ($current === $level) {
                break;
            }
        }
        return new KeyTexts($found);
    }
}
