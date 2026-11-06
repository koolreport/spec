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
        "copy" => "koolreport\\processes\\CopyColumn",
        "rowNumber" => "koolreport\\processes\\RowNumColumn",
        "textCase" => "koolreport\\processes\\StringCase",
        "trim" => "koolreport\\processes\\StringTrim",
        "dateFormat" => "koolreport\\processes\\DateTimeFormat",
        "numberBucket" => "koolreport\\processes\\NumberBucket",
        "aggregate" => "koolreport\\processes\\AggregatedColumn",
        "appendRows" => "koolreport\\processes\\AppendRow",
        "pivot" => "koolreport\\pivot\\processes\\Pivot",
        "cube" => "koolreport\\cube\\processes\\Cube",
    );

    /**
     * Join types and their process
     */
    public static $joins = array(
        "inner" => "koolreport\\processes\\Join",
        "left" => "koolreport\\processes\\LeftJoin",
        "right" => "koolreport\\processes\\RightJoin",
        "full" => "koolreport\\processes\\FullJoin",
    );

    public static $cases = array("upper", "lower", "first-cap", "all-cap");

    public static $timeBuckets = array("date", "week", "month", "quarter", "year", "hourofday", "dayofweek", "dayofmonth", "monthofyear", "hour");
    public static $filterOperators = array("=", "!=", ">", ">=", "<", "<=", "contain", "notContain", "startWith", "notStartWith", "endWith", "notEndWith", "between", "notBetween", "in", "notIn");
    public static $aggregates = array("sum", "count", "avg", "min", "max");
    /**
     * Export formats and their names on download links: csv built in, xlsx with KoolReport Pro (koolreport/excel)
     */
    public static $exportFormats = array("csv" => "CSV", "xlsx" => "Excel");

    /**
     * The client event a widget fires when an item is clicked, with the clicked row's index in
     * its data: what "drill" listens to. Null for widgets drill does not support yet.
     *
     * @param string $class Fully qualified widget class
     *
     * @return string|null
     */
    public static function drillEvent($class)
    {
        $class = ltrim((string)$class, "\\");
        if ($class === "koolreport\\widgets\\koolphp\\Table") {
            return "rowClick";
        }
        return strpos($class, "koolreport\\widgets\\google\\") === 0 ? "select" : null;
    }

    /**
     * The name of a step: its one key besides "note"
     *
     * @param mixed $step A step, e.g. {"group": {...}, "note": "why"}
     *
     * @return string|null
     */
    public static function stepName($step)
    {
        if (!is_array($step)) {
            return null;
        }
        $keys = array_values(array_diff(array_keys($step), array("note")));
        return count($keys) === 1 && is_string($keys[0]) ? $keys[0] : null;
    }

    /**
     * A step's settings as its Process takes them: column lists of group and pivot joined with commas, pivot's
     * rows/columns as its dimensions; only/remove as a plain list; other steps as written. The report and the
     * ejected code build each process from the same settings.
     *
     * @param string $name The step name
     * @param mixed  $p    The step's settings in the spec
     *
     * @return mixed
     */
    public static function stepSettings($name, $p)
    {
        $joined = function ($columns) {
            return is_array($columns) ? implode(",", $columns) : $columns;
        };
        switch ($name) {
        case "group":
            return array_map($joined, $p);
        case "only":
        case "remove":
            return array_values($p);
        case "pivot":
            $dimensions = array();
            foreach (array("rows" => "row", "columns" => "column") as $from => $to) {
                if (isset($p[$from])) {
                    $dimensions[$to] = $joined($p[$from]);
                }
            }
            return array("dimensions" => $dimensions, "aggregates" => array_map($joined, $p["aggregates"]));
        }
        return $p;
    }

    /**
     * Names in dependency order (each after those it depends on, otherwise in the given order), and the name whose
     * dependencies were being followed when a cycle showed up (null when there is none)
     *
     * @param array    $names   The names
     * @param callable $parents function ($name): the names it depends on; names not in $names are left out
     *
     * @return array array(order, name or null)
     */
    public static function dependencyOrder($names, $parents)
    {
        $known = array_flip($names);
        $order = array();
        $state = array();   // 1 while its dependencies are followed, 2 when placed
        $cycle = null;
        $root = null;
        $visit = function ($name) use (&$visit, &$order, &$state, &$cycle, &$root, $known, $parents) {
            if (isset($state[$name])) {
                if ($state[$name] === 1 && $cycle === null) {
                    $cycle = $root;
                }
                return;
            }
            $state[$name] = 1;
            foreach ($parents($name) as $parent) {
                if (is_string($parent) && isset($known[$parent])) {
                    $visit($parent);
                }
            }
            $state[$name] = 2;
            $order[] = $name;
        };
        foreach ($names as $root) {
            $visit($root);
        }
        return array($order, $cycle);
    }

    /**
     * The Composer package a KoolReport class comes from: "core" for koolreport\widgets\..., else the
     * second namespace segment (koolreport\chartjs\LineChart => "chartjs"). Everything but core is part
     * of KoolReport Pro.
     *
     * @param string $class Fully qualified class name
     *
     * @return string|null
     */
    public static function packageOf($class)
    {
        $parts = explode("\\", ltrim($class, "\\"));
        if (count($parts) < 3 || strtolower($parts[0]) !== "koolreport") {
            return null;
        }
        return in_array($parts[1], array("widgets", "processes", "core", "datasources")) ? "core" : $parts[1];
    }

    /**
     * What to say when a class is not installed: Pro packages name KoolReport Pro and where to get it.
     *
     * @param string $what  What needs it, e.g. "\"chartjs.LineChart\""
     * @param string $class The class that is missing
     *
     * @return string
     */
    public static function missingMessage($what, $class)
    {
        $package = static::packageOf($class);
        if ($package !== null && $package !== "core") {
            return "$what needs KoolReport Pro (package koolreport/$package), which is not installed: https://www.koolreport.com/pro";
        }
        return "$what ($class) is not an installed KoolReport widget";
    }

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
