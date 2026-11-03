<?php
/**
 * Names a spec may use: widget names (short aliases or full koolreport\ class names) and pipeline
 * steps, with the KoolReport class each maps to.
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 */

namespace koolreport\spec;

class Registry
{
    /**
     * Widget name prefixes: "google.PieChart" => koolreport\widgets\google\PieChart
     */
    public static $widgetPrefixes = array(
        "google" => "koolreport\\widgets\\google\\",
        "koolphp" => "koolreport\\widgets\\koolphp\\",
        "chartjs" => "koolreport\\chartjs\\",
        "apexcharts" => "koolreport\\apexcharts\\",
        "echarts" => "koolreport\\echarts\\",
        "d3" => "koolreport\\d3\\",
        "morris" => "koolreport\\morris_chart\\",
        "sparklines" => "koolreport\\sparklines\\",
        "datagrid" => "koolreport\\datagrid\\",
        "pivot" => "koolreport\\pivot\\widgets\\",
        "amazing" => "koolreport\\amazing\\",
    );

    /**
     * Bare widget names
     */
    public static $widgetNames = array(
        "Table" => "koolreport\\widgets\\koolphp\\Table",
        "Card" => "koolreport\\widgets\\koolphp\\Card",
        "DataTables" => "koolreport\\datagrid\\DataTables",
        "PivotTable" => "koolreport\\pivot\\widgets\\PivotTable",
    );

    /**
     * Pipeline steps: step name => process class
     */
    public static $steps = array(
        "filter" => "koolreport\\processes\\Filter",
        "group" => "koolreport\\processes\\Group",
        "sort" => "koolreport\\processes\\Sort",
        "limit" => "koolreport\\processes\\Limit",
        "calculate" => "koolreport\\processes\\CalculatedColumn",
        "meta" => "koolreport\\processes\\ColumnMeta",
        "rename" => "koolreport\\processes\\ColumnRename",
        "only" => "koolreport\\processes\\OnlyColumn",
        "remove" => "koolreport\\processes\\RemoveColumn",
        "timeBucket" => "koolreport\\processes\\TimeBucket",
        "numberRange" => "koolreport\\processes\\NumberRange",
        "valueMap" => "koolreport\\processes\\ValueMap",
        "accumulate" => "koolreport\\processes\\AccumulativeColumn",
        "difference" => "koolreport\\processes\\DifferenceColumn",
        "pivot" => "koolreport\\pivot\\processes\\Pivot",
        "cube" => "koolreport\\cube\\processes\\Cube",
    );

    public static $timeBuckets = array("date", "week", "month", "quarter", "year", "hourofday", "dayofweek", "dayofmonth", "monthofyear", "hour");
    public static $filterOperators = array("=", "!=", ">", ">=", "<", "<=", "contain", "notContain", "startWith", "notStartWith", "endWith", "notEndWith", "between", "notBetween", "in", "notIn");
    public static $aggregates = array("sum", "count", "avg", "min", "max");

    /**
     * The class a widget name refers to
     *
     * @param string $name "Table", "google.ColumnChart" or a full koolreport\ class name
     *
     * @return string|null Fully qualified class name, null when the name has no known form
     */
    public static function widgetClass($name)
    {
        if (!is_string($name) || $name === "") {
            return null;
        }
        if (isset(static::$widgetNames[$name])) {
            return static::$widgetNames[$name];
        }
        if (strpos($name, ".") !== false) {
            list($prefix, $short) = explode(".", $name, 2);
            if (isset(static::$widgetPrefixes[$prefix]) && preg_match('/^\w+$/', $short)) {
                return static::$widgetPrefixes[$prefix] . $short;
            }
            return null;
        }
        $fq = ltrim($name, "\\");
        return stripos($fq, "koolreport\\") === 0 ? $fq : null;
    }
}
