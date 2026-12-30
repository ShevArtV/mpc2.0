<?php
/**
 * Записать одно поле секции страницы.
 *
 * Параметры: id (страница), section, fieldName, value; для поля строки таблицы —
 * parentField и idx либо path = [{"field":"<таблица>","idx":<номер строки>}, …].
 * Унаследованная секция сначала копируется в страницу, источник не меняется.
 */
class MigxpageconfiguratorResourceFieldsaveProcessor extends modProcessor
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
            $saved = (new \MpcServices\Handlers\Support\ResourceWriteRequest($this->modx))->field([
                'id'          => $this->getProperty('id'),
                'section'     => $this->getProperty('section'),
                'fieldName'   => $this->getProperty('fieldName'),
                'parentField' => $this->getProperty('parentField'),
                'idx'         => $this->getProperty('idx'),
                'path'        => $this->getProperty('path'),
                'value'       => $this->getProperty('value'),
            ]);
        } catch (\MpcServices\Handlers\Support\WriteRefused $e) {
            return $this->failure($this->modx->lexicon($e->getMessage(), $e->params()));
        }
        return $this->success($this->modx->lexicon('mpc_write_ok'), $saved);
    }
}
return 'MigxpageconfiguratorResourceFieldsaveProcessor';
