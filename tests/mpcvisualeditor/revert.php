<?php
/** Откат записи журнала: что пишется в поле и что — в журнал. Подключается из previous.php. */

use MpcVEServices\Handlers\ChangeLog;
use MpcVEServices\Handlers\LogHandler;
use MpcVEServices\Handlers\Support\CheckedAddress;

$revert = static function (CheckedAddress $checked, string $old, array $config) use ($core): array {
    [$modx, $mpcve] = $core($config);
    $handler = new class ($modx, $mpcve) extends LogHandler {
        public array $entry = [];

        protected function journal(array $request, array $entry, array $address = []): void
        {
            $this->entry = $entry;
        }
    };
    $log = new class ($modx) extends ChangeLog {
        public bool $marked = false;

        public function markReverted(int $id): void
        {
            $this->marked = true;
        }
    };
    $method = new ReflectionMethod(LogHandler::class, 'revertField');
    $method->setAccessible(true);
    $res = $method->invoke($handler, [], $log, ['id' => 1, 'old_value' => $old], $checked);
    return [$res['success'], $mpcve->written, $handler->entry, $log->marked];
};

[$ok, $written, $entry, $marked] = $revert($at('title'), 'Было', $hero($fields));
$check('запись отката: текст записан и попал в журнал', $ok && $marked && $written === 'Было'
    && $entry['old_value'] === 'Свой' && $entry['new_value'] === 'Было' && $entry['revertable'] === 1);

[$ok, $written, $entry, $marked] = $revert($at('title'), 'hero_title', $hero($fields));
$check('запись отката: вместо ключа — текст', $ok && $marked && $written === 'Типовой' && $entry['new_value'] === 'Типовой');

[$ok, $written, , $marked] = $revert($at('lost'), 'hero_lost', $hero($fields));
$check('запись отката: ключ без текста — отказ, поле не тронуто', !$ok && !$marked && $written === null);

$tv = $at('promo', ['type' => 'tv']);
$dictionary(5, ['mpc_resource_tv_promo' => 'Текст TV']);
[$ok, $written, $entry] = $revert($tv, 'Было', []);
$check('запись отката: TV', $ok && $written === 'Было' && $entry['revertable'] === 1);

$dictionary(5, ['mpc_resource_tv_promo' => '@SELECT 1']);
[$ok, , $entry] = $revert($tv, 'Было', []);
$check('запись отката: команда из TV обратно не вернётся', $ok && $entry['revertable'] === 0);

$dictionary(2, ['mpc_resource_tv_promo' => '@SELECT 1']);
[$ok, $written] = $revert($tv, 'mpc_resource_tv_promo', []);
$check('запись отката: команда из словаря в TV не пишется', !$ok && $written === null);

$dictionary(5, ['hero_title' => '@SELECT 1']);
[$ok, , $entry] = $revert($at('title'), '@SELECT 2', $hero($fields));
$check('запись отката: в обычном поле «@SELECT» — просто текст', $ok && $entry['revertable'] === 1);
