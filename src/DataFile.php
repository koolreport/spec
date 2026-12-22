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
        $out = fopen("php://temp", "w+");
        fwrite($out, "\xEF\xBB\xBF");
        if ($header) {
            fputcsv($out, array_values($columns), $delimiter, "\"", "\\");
        }
        foreach ($rows as $row) {
            $line = array();
            foreach (array_keys($columns) as $key) {
                $value = isset($row[$key]) ? $row[$key] : "";
                // a text a spreadsheet would run as a formula is written as text
                if (is_string($value) && $value !== "" && strpos("=+-@\t\r", $value[0]) !== false) {
                    $value = "'" . $value;
                }
                $line[] = is_array($value) ? implode(", ", $value) : $value;
            }
            fputcsv($out, $line, $delimiter, "\"", "\\");
        }
        rewind($out);
        $content = stream_get_contents($out);
        fclose($out);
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
