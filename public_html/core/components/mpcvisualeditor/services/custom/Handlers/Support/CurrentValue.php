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

    public function __construct(\modX $modx, Mpcve $mpcve)
    {
        $this->modx = $modx;
        $this->mpcve = $mpcve;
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
                return $page ? $this->asText((string)$page->get($name), TargetResolver::RESOURCE, $pageId) : null;
            case 'tv':
                $tv = $this->modx->getObject('modTemplateVar', ['name' => $name]);
                return $tv ? $this->asText((string)$tv->getValue($pageId), TargetResolver::RESOURCE, $pageId) : null;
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
        return $value === null ? '' : $this->asText($value, $level, $pageId);
    }

    private function lexicon(array $address): ?string
    {
        $culture = (string)\MpcServices\Handlers\Support\Culture::resolve($this->modx);
        $topics = NameList::fromOption($this->modx, 'mpc_arbitrary_lexicon_topics');
        $topic = (string)($address['topic'] ?? '');
        $this->forgetCompiled($culture, $topic !== '' ? [$topic] : $topics);
        $found = (new \MpcServices\Handlers\ArbitraryLexiconResolver(
            $this->corePath() . $this->lexiconPath(),
            (string)\MpcServices\Handlers\Support\Culture::defaultLanguage($this->modx),
            $topics
        ))->resolve($topic, (string)$address['key'], $culture);
        if ($found === null || !empty($found['fromDefault'])) {
            return null;
        }
        $all = $this->dictionary($culture)->all((string)$found['topic']);
        return isset($all[$address['key']]) ? (string)$all[$address['key']] : null;
    }

    private function dictionary(string $culture): \MpcServices\Handlers\LexiconWriter
    {
        return new \MpcServices\Handlers\LexiconWriter($this->modx, [
            'culture'              => $culture,
            'corePath'             => $this->corePath(),
            'lexiconPath'          => $this->lexiconPath(),
            'lexiconFilenameField' => (string)$this->modx->getOption('mpc_lexicon_filename_field', null, 'id'),
            'allowedTags'          => explode(',', (string)$this->modx->getOption('mpc_allowed_tags', null, '')),
            'allowModxTags'        => (bool)$this->modx->getOption('mpc_allow_modx_tags', null, false),
        ]);
    }

    private function corePath(): string
    {
        return (string)$this->modx->getOption('core_path', null, MODX_CORE_PATH);
    }

    private function lexiconPath(): string
    {
        return (string)$this->modx->getOption(
            'mpc_lexicon_path',
            null,
            'components/migxpageconfigurator/lexicon/'
        );
    }

    /**
     * Словарь — PHP-файл, и opcache ещё пару секунд после правки отдаёт прежний текст.
     * При правках подряд в журнал попало бы устаревшее значение.
     *
     * @param string[] $names
     */
    private function forgetCompiled(string $culture, array $names): void
    {
        if (!function_exists('opcache_invalidate')) {
            return;
        }
        $dir = rtrim($this->corePath(), '/') . '/' . trim($this->lexiconPath(), '/') . '/' . basename($culture) . '/';
        foreach ($names as $name) {
            $file = $dir . basename((string)$name) . '.inc.php';
            if (is_file($file)) {
                @opcache_invalidate($file, true);
            }
        }
    }

    /**
     * В полях страницы с включёнными лексиконами лежат ключи — подставляем их тексты,
     * в том числе внутри строк списка.
     *
     * @param mixed $value
     * @return mixed
     */
    private function asText($value, string $level, int $pageId)
    {
        if ($this->modx->getOption('mpc_use_lexicons', null, false)) {
            $target = (new TargetResolver($this->modx, $this->mpcve))->at($level, $pageId);
            $culture = (string)\MpcServices\Handlers\Support\Culture::resolve($this->modx);
            if ($target !== null) {
                $this->forgetCompiled($culture, [$this->dictionary($culture)->identifier($target->resourceId)]);
            }
        }
        $map = $this->mpcve->readLexicons($level, $pageId);
        return $map ? $this->replaceKeys($value, $map) : $value;
    }

    /** @return mixed */
    private function replaceKeys($value, array $map)
    {
        if (is_array($value)) {
            foreach ($value as $k => $item) {
                $value[$k] = $this->replaceKeys($item, $map);
            }
            return $value;
        }
        if (!is_string($value)) {
            return $value;
        }
        if (isset($map[$value])) {
            return $map[$value];
        }
        $rows = $value !== '' && $value[0] === '[' ? json_decode($value, true) : null;
        return is_array($rows) ? json_encode($this->replaceKeys($rows, $map), JSON_UNESCAPED_UNICODE) : $value;
    }
}
