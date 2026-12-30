<?php
/**
 * Добавить, удалить или переставить строку таблицы секции страницы.
 *
 * Параметры: id (страница), section, parentField (таблица), op = add|delete|move,
 * idx для delete, fromIdx и toIdx для move; вложенная таблица — path =
 * [{"field":"<таблица>","idx":<номер строки>}, …]. Новая строка пустая, её поля
 * пишет resource/fieldsave.
 */
class MigxpageconfiguratorResourceRowopProcessor extends modProcessor
{
    public function checkPermissions()
    {
        return $this->modx->hasPermission('save_document');
    }

    public function process()
    {
        $this->modx->lexicon->load('migxpageconfigurator:default');

        $corePath = $this->modx->getOption('migxpageconfigurator_core_path', null,
            $this->modx->getOption('core_path') . 'components/migxpageconfigurator/');
        require_once $corePath . 'services/vendor/autoload.php';

        try {
            $saved = (new \MpcServices\Handlers\Support\ResourceWriteRequest($this->modx))->row([
                'id'          => $this->getProperty('id'),
                'section'     => $this->getProperty('section'),
                'parentField' => $this->getProperty('parentField'),
                'op'          => $this->getProperty('op'),
                'idx'         => $this->getProperty('idx'),
                'fromIdx'     => $this->getProperty('fromIdx'),
                'toIdx'       => $this->getProperty('toIdx'),
                'path'        => $this->getProperty('path'),
            ]);
        } catch (\MpcServices\Handlers\Support\WriteRefused $e) {
            return $this->failure($this->modx->lexicon($e->getMessage(), $e->params()));
        }
        return $this->success($this->modx->lexicon('mpc_write_ok'), $saved);
    }
}
return 'MigxpageconfiguratorResourceRowopProcessor';
