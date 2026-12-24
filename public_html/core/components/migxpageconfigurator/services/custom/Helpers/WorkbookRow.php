<?php

namespace MpcServices\Helpers;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;

/**
 * Строка выгрузки XLSX. Текст всегда пишется текстом: сам OpenSpout превращает
 * значение, начинающееся с `=`, в формулу.
 */
class WorkbookRow
{
    public static function fromValues(array $values, ?Style $style = null): Row
    {
        return new Row(array_map(static function ($value) {
            $cell = new Cell($value);
            if (is_string($value) && $value !== '') {
                $cell->setType(Cell::TYPE_STRING);
            }
            return $cell;
        }, $values), $style);
    }
}
