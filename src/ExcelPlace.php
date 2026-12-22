<?php
/**
 * Where the blocks of an Excel sheet go. koolreport/excel puts tables one right under another and every chart after all
 * of them, and a chart at a fixed cell covers a table that has grown: here each block's cells follow from the size of
 * the blocks before it, as they are when the file is made. Eject copies these methods into the report.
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
trait ExcelPlace
{
    protected $excelLast;
    protected $excelBottom;

    /**
     * A new sheet: no block placed yet (excelLast: column, row, columns and rows of the last one; excelBottom: the last row used)
     */
    protected function excelSheet()
    {
        $this->excelLast = null;
        $this->excelBottom = 0;
    }

    /**
     * The first cell of the next block, or its range, one column or row away from the others: to the "right" of the
     * block before it, "under" it, or below everything (null)
     */
    protected function excelAt($place, $columns, $rows, $range = false)
    {
        $last = $this->excelLast;
        $column = 1;
        $row = $this->excelBottom > 0 ? $this->excelBottom + 2 : 1;
        if ($last !== null && $place === "right") {
            $column = $last[0] + $last[2] + 1;
            $row = $last[1];
        } elseif ($last !== null && $place === "under") {
            $column = $last[0];
            $row = $last[1] + $last[3] + 1;
        }
        $this->excelLast = array($column, $row, $columns, $rows);
        $this->excelBottom = max($this->excelBottom, $row + $rows - 1);
        return $this->excelLetters($column) . $row . ($range ? ":" . $this->excelLetters($column + $columns - 1) . ($row + $rows - 1) : "");
    }

    /**
     * A column's letters: 1 is A, 27 is AA
     */
    protected function excelLetters($column)
    {
        for ($letters = ""; $column > 0; $column = (int)(($column - 1) / 26)) {
            $letters = chr(65 + ($column - 1) % 26) . $letters;
        }
        return $letters;
    }

    /**
     * How many columns and rows a pivot takes: array(columns, rows)
     */
    protected function excelPivotSize($store, $settings, $matrix = false)
    {
        $util = new \koolreport\pivot\PivotUtil($store, $settings);
        $util->process();
        $pivot = $util->getFieldsNodesIndexes();
        $shown = function ($indexes, $info, $fields, $hideTotal, $hideSubtotals) {
            return count(array_filter($indexes, function ($index) use ($info, $fields, $hideTotal, $hideSubtotals) {
                foreach (array_values($fields) as $i => $field) {
                    if (isset($info[$index][$field]["numChildren"], $info[$index][$field]["total"]) && ($i > 0 ? $hideSubtotals : $hideTotal)) {
                        return false;
                    }
                }
                return true;
            }));
        };
        $settings += array("hideGrandTotalRow" => !empty($settings["hideTotalRow"]), "hideGrandTotalColumn" => !empty($settings["hideTotalColumn"]),
            "hideSubTotalRows" => false, "hideSubTotalColumns" => false, "showDataHeaders" => false);
        $columns = $shown($pivot["colIndexes"], $pivot["colNodesInfo"], $pivot["colFields"], $settings["hideGrandTotalColumn"], $settings["hideSubTotalColumns"]);
        $rows = $shown($pivot["rowIndexes"], $pivot["rowNodesInfo"], $pivot["rowFields"], $settings["hideGrandTotalRow"], $settings["hideSubTotalRows"]);
        return array(count($pivot["rowFields"]) + $columns * count($pivot["dataFields"]),
            count($pivot["colFields"]) * ($matrix ? 2 : 1) + ($settings["showDataHeaders"] ? 1 : 0) + $rows);
    }
}
