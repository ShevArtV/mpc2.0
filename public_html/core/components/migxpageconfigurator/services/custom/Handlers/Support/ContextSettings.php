<?php

namespace MpcServices\Handlers\Support;

/**
 * Выполняет работу с настройками контекста страницы: процессор живёт в mgr, а
 * статическая страница, словари и язык заданы там, где страница открывается.
 *
 * Объекты пакета создавать внутри $work — настройки они читают в конструкторе.
 * switchContext не подходит: он пересобирает пользователя.
 */
class ContextSettings
{
    private \modX $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    /** @return mixed результат $work */
    public function run(string $key, callable $work)
    {
        /** @var \modContext|null $target контекста может не быть, хотя ядро этого не объявляет */
        $target = $this->modx->getContext($key);
        if (!$target) {
            throw new WriteRefused('context', ['context' => $key]);
        }
        $context = $this->modx->context;
        $config  = $this->modx->config;
        try {
            $this->modx->context = $target;
            // Так же настройки контекста собирает само ядро (modX::_initContext).
            $this->modx->config = array_merge((array)$this->modx->_systemConfig, (array)$target->config);
            return $work();
        } finally {
            $this->modx->context = $context;
            $this->modx->config  = $config;
        }
    }
}
