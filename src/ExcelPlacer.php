<?php
/**
 * ExcelPlace for the Ejector: cells it can work out while it writes the code, and the source of the methods an ejected
 * report needs for the others.
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 */

namespace koolreport\spec;

/**
 * @internal Not part of the stable API: it may change in a 1.x release
 */
class ExcelPlacer
{
    use ExcelPlace;

    public function at($place, $columns, $rows, $range)
    {
        return $this->excelAt($place, $columns, $rows, $range);
    }

    /** The cell $right columns and $down rows from $cell */
    public function beside($cell, $right, $down = 0)
    {
        list($column, $row) = static::split($cell);
        return $this->excelLetters($column + $right) . ($row + $down);
    }

    /** A cell as array(column number, row) */
    public static function split($cell)
    {
        preg_match('/^([A-Z]+)(\d+)/', $cell, $m);
        $column = 0;
        foreach (str_split($m[1]) as $letter) {
            $column = $column * 26 + ord($letter) - 64;
        }
        return array($column, (int)$m[2]);
    }

    /** The source of methods of ExcelPlace, and of its properties with "excelSheet" */
    public static function source($names)
    {
        $out = array();
        foreach ($names as $name) {
            $method = new \ReflectionMethod("koolreport\\spec\\ExcelPlace", $name);
            $lines = array_slice(file($method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);
            $out[] = "    " . $method->getDocComment() . "\n" . implode("", $lines);
        }
        return implode("\n", $out);
    }
}
