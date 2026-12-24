<?php

namespace MpcVEServices\Handlers\Support;

/**
 * TV, которые разрешено читать и править с витрины: размечены в шаблоне
 * (data-mpc-tv) или перечислены в mpcve_editable_tvs, привязаны к шаблону страницы и
 * доступны менеджеру по группам ресурсов. Служебные TV — никогда.
 */
class EditableTv
{
    /** Команды привязок MODX: значение с такой командой ядро исполнит при выводе. */
    private const BINDING = '/^\s*@(FILE|CHUNK|DOCUMENT|RESOURCE|SELECT|EVAL|INHERIT|DIRECTORY)\b/i';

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

    /** Значение начинается с команды-привязки (@FILE, @SELECT, …). */
    public static function isBinding($value): bool
    {
        return is_string($value) && preg_match(self::BINDING, $value) === 1;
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
