<?php
/**
 * How an Excel download writes its cells: a text stays a text. PhpSpreadsheet's own rule makes a formula of "=1+1",
 * 100000 of "1e5" and 84912345678 of "+84912345678", whoever wrote them in the database.
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 *
 * @internal Not part of the stable API: it may change in a 1.x release
 */

namespace koolreport\spec;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

class ExcelText extends DefaultValueBinder
{
    /** A text that is a plain number, as a database driver may return one; up to 15 digits, which Excel keeps */
    const NUMBER = '/^-?(0|[1-9]\d{0,14})(\.\d+)?$/D';

    public function bindValue(Cell $cell, $value): bool
    {
        if (is_string($value) && !preg_match(static::NUMBER, $value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);
            return true;
        }
        return parent::bindValue($cell, $value);
    }
}
