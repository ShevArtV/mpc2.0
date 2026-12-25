<?php

namespace MpcServices\Cli;

use MpcServices\Handlers\FenomFieldScan;

/** `fenom check`: какие поля с Fenom выведутся текстом. Ничего не меняет. */
class FenomCheck
{
    private \modX $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    /** @param string|null $allowed список полей вместо настройки — проверить его до сохранения */
    public function run(?string $allowed = null): array
    {
        $current = $allowed ?? (string)$this->modx->getOption('mpc_fenom_allowed_fields', null, '');
        $found   = (new FenomFieldScan($current))->scan($this->modx);
        if ($found === []) {
            return ['success' => true, 'message' => 'Полей с Fenom вне mpc_fenom_allowed_fields нет', 'data' => ['fields' => []]];
        }

        $lines = [];
        foreach ($found as $name => $row) {
            $lines[] = sprintf('  %s — значений: %d (%s). Например: %s', $name, $row['count'], self::places($row['where']), $row['sample']);
        }
        $list = trim($current . ',' . implode(',', array_keys($found)), ', ');
        return [
            'success' => false,
            'message' => 'Fenom в этих полях выводится текстом:' . PHP_EOL . implode(PHP_EOL, $lines) . PHP_EOL
                . 'Если он должен исполняться и поля заполняют доверенные менеджеры, задайте mpc_fenom_allowed_fields = ' . $list . PHP_EOL
                . 'Настройку контекста проверяйте отдельно: --ctx=<контекст>',
            'data' => ['fields' => $found, 'suggested' => $list],
        ];
    }

    private static function places(array $where): string
    {
        $more = count($where) - 5;
        return implode(', ', array_slice($where, 0, 5)) . ($more > 0 ? " и ещё {$more}" : '');
    }
}
