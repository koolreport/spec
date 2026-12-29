<?php
/**
 * The rows of a data store as a file: CSV and JSON. The runtime (SpecReport::exportFile()) and ejected reports (which carry a
 * copy of csv() and json() below) write the same.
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

class DataFile
{
    const TYPES = array("csv" => "text/csv; charset=utf-8", "json" => "application/json");

    /**
     * Rows as CSV, UTF-8 with a byte order mark (spreadsheet programs read accents right)
     */
    public static function csvText($rows, $columns, $delimiter = ",", $header = true)
    {
        $line = function ($values) use ($delimiter) {
            foreach ($values as $i => $value) {
                $text = is_array($value) ? implode(", ", $value) : (string)$value;
                // a text a spreadsheet would run as a formula is written as text; "-12.50" is a number
                if ($text !== "" && strpos("=+-@\t\r\n", $text[0]) !== false && !is_numeric($text)) {
                    $text = "'" . $text;
                }
                // not fputcsv(): after a backslash it leaves a quote as it is, and a spreadsheet ends the text there
                $values[$i] = strpbrk($text, $delimiter . "\"\\ \t\r\n") === false ? $text : "\"" . str_replace("\"", "\"\"", $text) . "\"";
            }
            return implode($delimiter, $values) . "\n";
        };
        $content = "\xEF\xBB\xBF" . ($header ? $line(array_values($columns)) : "");
        foreach ($rows as $row) {
            $values = array();
            foreach (array_keys($columns) as $key) {
                $values[] = isset($row[$key]) ? $row[$key] : "";
            }
            $content .= $line($values);
        }
        return $content;
    }

    /**
     * Rows as JSON: a list of objects, their values as they are in the data
     */
    public static function jsonText($rows, $columns)
    {
        $list = array();
        foreach ($rows as $row) {
            $item = array();
            foreach (array_keys($columns) as $key) {
                $item[$key] = isset($row[$key]) ? $row[$key] : null;
            }
            $list[] = (object)$item;
        }
        $json = json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if ($json === false) {
            throw new \Exception("The data cannot be written as JSON: " . json_last_error_msg());
        }
        return $json;
    }
}
