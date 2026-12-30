<?php

namespace MpcServices\Handlers\Support;

use MpcServices\Handlers\FieldWriter;

/**
 * Запись в секцию страницы по присланным параметрам — общая часть процессоров
 * resource/fieldsave и resource/rowop.
 *
 * Права проверяются в исходном контексте, секция читается и пишется с настройками
 * контекста страницы; чтение и запись — под одной очередью с редактором.
 */
class ResourceWriteRequest
{
    private \modX $modx;
    private ResourceAccess $access;
    private array $writerProperties;

    /** @param array $writerProperties настройки {@see FieldWriter} поверх системных */
    public function __construct(\modX $modx, array $writerProperties = [])
    {
        $this->modx = $modx;
        $this->access = new ResourceAccess($modx, false);
        $this->writerProperties = $writerProperties;
    }

    /**
     * @param array $sent id, section, fieldName, parentField, idx, path, value
     * @return array что записано
     */
    public function field(array $sent): array
    {
        $rid = $this->page($sent['id'] ?? null);
        $address = WriteAddress::field($rid, $sent);
        return $this->write($address, function (array $section) use ($address, $sent): array {
            return $address + ['value' => (new SectionFields($this->modx))->field($section, $address, $sent['value'] ?? null)];
        }, static fn(FieldWriter $writer, array $ready): array => $writer->write($ready, $ready['value']));
    }

    /**
     * @param array $sent id, section, parentField, op, idx, fromIdx, toIdx, path
     * @return array что записано
     */
    public function row(array $sent): array
    {
        $rid = $this->page($sent['id'] ?? null);
        $address = WriteAddress::row($rid, $sent);
        return $this->write($address, function (array $section) use ($address): array {
            (new SectionFields($this->modx))->rows($section, $address);
            return $address;
        }, static fn(FieldWriter $writer, array $ready): array => $writer->writeRowOp($ready));
    }

    /** @param mixed $id */
    private function page($id): int
    {
        $rid = WriteAddress::id($id);
        if (!$this->modx->hasPermission('save_document') || !$this->access->canSave($rid)) {
            throw new WriteRefused('access', ['id' => $rid]);
        }
        return $rid;
    }

    /**
     * @param callable(array): array $check проверка по схеме секции, возвращает готовый адрес
     * @param callable(FieldWriter, array): array $write
     */
    private function write(array $address, callable $check, callable $write): array
    {
        $rid = $address['resourceId'];
        $page = $this->modx->getObject('modResource', $rid);
        if (!$page) {
            throw new WriteRefused('resource', ['id' => $rid]);
        }
        $context = (string)$page->get('context_key');
        return (new WriteLock($this->modx))->run(function () use ($context, $rid, $address, $check, $write): array {
            $settings = new ContextSettings($this->modx);
            $ready = $settings->run($context, function () use ($rid, $address, $check): array {
                $found = $this->writer()->inspectSection($rid, $address['section']);
                return ['sources' => $found['sources'], 'address' => $check($found['section'])];
            });
            foreach ($ready['sources'] as $source) {
                if (!$this->access->canRead($source)) {
                    throw new WriteRefused('source_access', ['id' => $source]);
                }
            }
            $result = $settings->run($context, fn(): array => $this->writer()->guarded(
                $rid,
                static fn(FieldWriter $writer): array => $write($writer, $ready['address'])
            ));
            if (empty($result['success'])) {
                throw new WriteRefused('failed', ['reason' => (string)($result['message'] ?? '')]);
            }
            return ['id' => $rid, 'section' => $address['section']];
        });
    }

    /** Создаётся внутри настроек контекста страницы: читает их в конструкторе. */
    private function writer(): FieldWriter
    {
        return new FieldWriter($this->modx, $this->writerProperties + [
            // Без cookie: она принадлежит браузеру вызывающего, а не странице.
            'culture' => PathName::culture((string)$this->modx->getOption('cultureKey', null, 'en'), 'en'),
        ]);
    }
}
