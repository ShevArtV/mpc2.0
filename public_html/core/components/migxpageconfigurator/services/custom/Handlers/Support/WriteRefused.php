<?php

namespace MpcServices\Handlers\Support;

/** Отказ в записи до любых изменений: ключ словаря и подстановки к нему. */
class WriteRefused extends \RuntimeException
{
    private array $params;

    public function __construct(string $reason, array $params = [])
    {
        parent::__construct('mpc_write_err_' . $reason);
        $this->params = $params;
    }

    public function params(): array
    {
        return $this->params;
    }
}
