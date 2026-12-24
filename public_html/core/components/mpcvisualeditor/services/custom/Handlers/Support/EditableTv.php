<?php

namespace MpcVEServices\Handlers\Support;

/**
 * TV, которые разрешено читать и править с витрины: размечены в шаблоне
 * (data-mpc-tv) или перечислены в mpcve_editable_tvs, привязаны к шаблону страницы и
 * доступны менеджеру по группам ресурсов. Служебные TV — никогда.
 */
class EditableTv
{
    private \modX $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    /** TV, если её можно править на этой странице; иначе null. */
    public function find(string $name, int $pageId): ?\modTemplateVar
    {
        if (!$this->isDeclared($name)) {
            return null;
        }
        $q = $this->modx->newQuery('modTemplateVar');
        $q->innerJoin('modTemplateVarTemplate', 'Link', 'Link.tmplvarid = modTemplateVar.id');
        $q->innerJoin('modResource', 'Page', 'Page.template = Link.templateid');
        $q->where(['modTemplateVar.name' => $name, 'Page.id' => $pageId]);
        /** @var \modTemplateVar|null $tv */
        $tv = $this->modx->getObject('modTemplateVar', $q);
        if (!$tv) {
            return null;
        }
        $sudo = $this->modx->user && $this->modx->user->get('sudo');
        return $sudo || $tv->checkResourceGroupAccess(null, 'mgr') ? $tv : null;
    }

    /** Имя разрешено разметкой или настройкой — без проверки страницы. */
    public function isDeclared(string $name): bool
    {
        return $name !== '' && !in_array($name, $this->reserved(), true)
            && (in_array($name, (new TemplateMarkers($this->modx))->tvNames(), true)
                || in_array($name, NameList::fromOption($this->modx, 'mpcve_editable_tvs'), true));
    }

    /**
     * Исполнит ли ядро значение TV как команду (@SELECT, @SNIPPET, …). Разбирает само
     * ядро, поэтому список команд и правила записи всегда те же, что при выводе.
     */
    public static function isBinding(\modTemplateVar $tv, $value): bool
    {
        $value = self::stored($tv, $value);
        if (!is_scalar($value)) {
            return false;
        }
        $text = trim((string)$value);
        if ($text === '' || $text[0] !== '@') {
            return false;
        }
        // Команду PHP-кода не принимаем и там, где сборка MODX убрала её из своего списка.
        return stripos($text, '@EVAL') !== false || !empty($tv->parseBinding($text)[0]);
    }

    /** То же по имени TV; неизвестная TV — тоже отказ. */
    public function holdsBinding(string $name, $value): bool
    {
        $tv = $this->modx->getObject('modTemplateVar', ['name' => $name]);
        return !$tv || self::isBinding($tv, $value);
    }

    /** Что окажется в TV: у простой картинки MIGXPageConfigurator берёт из записи только адрес. */
    private static function stored(\modTemplateVar $tv, $value)
    {
        if ($tv->get('type') !== 'image') {
            return $value;
        }
        $record = is_string($value) ? json_decode($value, true) : $value;
        $first = is_array($record) ? reset($record) : null;
        return is_array($first) ? ($first['src'] ?? $first['url'] ?? '') : $value;
    }

    /** @return string[] */
    private function reserved(): array
    {
        return [
            'mpc_config',
            (string)$this->modx->getOption('mpc_common_config_name', null, 'mpc_config'),
            (string)$this->modx->getOption('mpc_contacts_tv_name', null, 'contacts'),
        ];
    }
}
