<?php

namespace MpcVEServices\Handlers\Support;

use MpcVEServices\Mpcve;

/**
 * Единая проверка адреса правки для сохранения поля, операции со строками и отката.
 * Адрес приходит из запроса, поэтому до записи: форма проверена, уровень известен, право
 * подтверждено на ресурсе, в который запись действительно уйдёт.
 */
class AddressGuard
{
    private const TYPES = ['rfield', 'tv', 'field', 'lexicon'];
    /** Служебные пометки журнала: ставит только сервер. */
    private const INTERNAL = ['source', 'target', 'client', 'culture_scope'];

    private \modX $modx;
    private Mpcve $mpcve;
    private TargetResolver $targets;

    /** Ключ лексикона последнего отказа. */
    public string $error = '';

    public function __construct(\modX $modx, Mpcve $mpcve)
    {
        $this->modx = $modx;
        $this->mpcve = $mpcve;
        $this->targets = new TargetResolver($modx, $mpcve);
    }

    /** Правка значения; null — отказ, причина в $error. */
    public function field($raw, int $pageId, $value): ?CheckedAddress
    {
        $address = $this->prepare($raw, $pageId);
        if ($address === null) {
            return null;
        }
        $type = $address['type'] ?? '';
        if (!is_string($type) || !in_array($type, self::TYPES, true)) {
            return $this->reject('mpcve_err_address');
        }
        if ($type === 'lexicon') {
            // Словарь определяется topic и key: другое имя поля в адресе не нужно.
            $address['fieldName'] = $address['key'] ?? '';
        }
        if (!self::isName($address['fieldName'] ?? null)
            || ($type === 'field' && !self::isName($address['section'] ?? null))) {
            return $this->reject('mpcve_err_address');
        }
        if ($type !== 'field') {
            unset($address['level'], $address['inherit']);
        }
        if ($type === 'lexicon' && !$this->allowsLexicon($address)) {
            return $this->reject('mpcve_err_permission');
        }
        if ($type === 'tv') {
            $tv = (new EditableTv($this->modx))->find((string)$address['fieldName'], (int)$address['resourceId']);
            if ($tv === null) {
                return $this->reject('mpcve_err_permission');
            }
            if (EditableTv::isBinding($tv, $value)) {
                return $this->reject('mpcve_err_tv_command');
            }
        }
        return $this->authorize($address);
    }

    /** Операция со строками списка; null — отказ, причина в $error. */
    public function row($raw, int $pageId): ?CheckedAddress
    {
        $address = $this->prepare($raw, $pageId);
        if ($address === null) {
            return null;
        }
        if (!self::isName($address['section'] ?? null) || !self::isName($address['parentField'] ?? null)) {
            return $this->reject('mpcve_err_address');
        }
        unset($address['type']);
        return $this->authorize($address);
    }

    private function prepare($raw, int $pageId): ?array
    {
        $address = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($address)) {
            return $this->reject('mpcve_err_address');
        }
        $address = array_diff_key($address, array_flip(self::INTERNAL));
        $level = TargetResolver::normalizeLevel($address['level'] ?? null);
        $page = $address['resourceId'] ?? 0;
        $address['resourceId'] = is_scalar($page) && (int)$page > 0 ? (int)$page : $pageId;
        if ($level === null || $address['resourceId'] <= 0
            || (isset($address['path']) && !is_array($address['path']))
            || (isset($address['inherit']) && !is_string($address['inherit']))) {
            return $this->reject('mpcve_err_address');
        }
        $address['level'] = $level;
        return $address;
    }

    private function authorize(array $address): ?CheckedAddress
    {
        $target = $this->targets->forAddress($address);
        $pageId = (int)$address['resourceId'];
        if (!$this->targets->canWrite($pageId, $target) || !$this->mayInherit($address, $pageId)) {
            return $this->reject('mpcve_err_permission');
        }
        return new CheckedAddress($address, $target);
    }

    /** «Скопировать секцию из типа и править» читает страницу-тип — нужно право её видеть. */
    private function mayInherit(array $address, int $pageId): bool
    {
        if (($address['inherit'] ?? '') !== 'copy' || ($address['level'] ?? '') !== TargetResolver::RESOURCE
            || $this->targets->pageHasSection($pageId, (string)($address['section'] ?? ''))) {
            return true;
        }
        $type = $this->targets->at(TargetResolver::TYPE, $pageId);
        return $type === null || $this->targets->canRead($type);
    }

    private function allowsLexicon(array $address): bool
    {
        $topic = $address['topic'] ?? '';
        return is_string($topic) && (new EditableLexicon($this->modx))->isAllowed($topic);
    }

    private static function isName($value): bool
    {
        return is_string($value) && $value !== '';
    }

    /** @return null */
    private function reject(string $error)
    {
        $this->error = $error;
        return null;
    }
}
