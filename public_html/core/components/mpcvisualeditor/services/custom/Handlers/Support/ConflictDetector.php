<?php

namespace MpcVEServices\Handlers\Support;

use MpcVEServices\Handlers\ChangeLog;

/**
 * Не затрёт ли правка чужую, сделанную после того, как менеджер открыл страницу.
 * Точка отсчёта — номер последней записи журнала на момент открытия (rev).
 */
class ConflictDetector
{
    private ChangeLog $log;

    public function __construct(ChangeLog $log)
    {
        $this->log = $log;
    }

    /**
     * @return array|null ['level' => EditScope::SOFT|HARD, 'user' => имя] или null — помех нет
     */
    public function find(EditScope $mine, int $targetId, int $rev, string $client): ?array
    {
        $found = null;
        foreach ($this->log->since($rev) as $entry) {
            $address = json_decode((string)$entry['address'], true);
            $address = is_array($address) ? $address : [];
            $target = (int)($address['target'] ?? $address['resourceId'] ?? $entry['resource_id']);
            $other = $target === $targetId ? $this->scopeOf($entry, $address) : null;
            if ($other === null) {
                continue;
            }
            if ($client !== '' && ($address['client'] ?? '') === $client) {
                // Чужое значение этого поля менеджер уже видел и сознательно заменил.
                if ($found !== null && $found['level'] === EditScope::SOFT && $mine->same($other)) {
                    $found = null;
                }
                continue;
            }
            $level = $mine->against($other);
            if ($level !== null && ($found === null || $found['level'] !== EditScope::HARD)) {
                $found = ['level' => $level, 'user' => (string)$entry['username']];
            }
        }
        return $found;
    }

    private function scopeOf(array $entry, array $address): ?EditScope
    {
        switch ($entry['action']) {
            case 'field':
                return EditScope::field($address);
            case 'row':
                return EditScope::row($address);
            case 'section':
                return EditScope::section((string)$entry['field'], (string)$entry['section']);
            default:
                return null;
        }
    }
}
