<?php
/**
 * The columns of a spec's data stores, step by step, and the mistakes they show that the rest of the checks let
 * through (the report runs, but not as meant):
 *
 *   Columns::reads($step)               the columns a step reads
 *   Columns::makes($step)               the new columns a step makes
 *   Columns::names($step)               every column name a step's settings hold, and where
 *   Columns::namedBy($node)             the same for a widget, or an item of an Excel sheet
 *   Columns::after($step, $columns)     the columns after a step, or null when they are not known (a pivot names
 *                                       its columns after values; an extension step is not known)
 *   Columns::known($spec, $options)     per store, the columns known without running the spec (inline rows,
 *                                       datasets with declared columns, the stores those feed), stage by stage
 *   Columns::problems($spec, $stores)   steps that read a column the store does not have at that point, and charts
 *                                       given one column; $stores from known() or from Catalog::stores() (which
 *                                       runs the spec, so it knows every column)
 *
 * The Validator returns problems() over known() as warnings, so every assistant checking a spec gets them.
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 */

namespace koolreport\spec;

class Columns
{
    /** Steps after which the columns are named after values (or no longer known) */
    const OPAQUE = array("cube", "pivot", "transpose", "jsonSpread");

    /** Steps that leave the columns as they are (they change rows or values in place) */
    const KEEP = array("filter", "sort", "limit", "meta", "timeBucket", "numberRange", "valueMap", "textCase", "trim",
        "dateFormat", "numberBucket", "appendRows", "columnsSort", "shuffle", "typeAssure");

    /**
     * Charts whose first column is the category and the others the values (checked in each package's code), so one
     * column draws nothing. Not ApexCharts or D3: with one column they number the rows and draw the column.
     */
    const CATEGORY_CHARTS = array(
        "google.ColumnChart", "google.BarChart", "google.LineChart", "google.AreaChart", "google.SteppedAreaChart",
        "google.ComboChart", "google.ScatterChart", "google.PieChart", "google.DonutChart",
        "chartjs.ColumnChart", "chartjs.BarChart", "chartjs.LineChart", "chartjs.AreaChart", "chartjs.ComboChart",
        "chartjs.RadarChart", "chartjs.PieChart", "chartjs.DonutChart", "chartjs.PolarChart",
    );

    /**
     * The columns a step reads, in order, without {{...}} names
     *
     * @param array $step One step, {kind: settings} (other keys such as "id" or "note" are ignored)
     *
     * @return array list of column names
     */
    public static function reads($step)
    {
        $out = array();
        foreach (is_array($step) ? $step : array() as $kind => $p) {
            $p = is_array($p) ? $p : ($p === null ? array() : array($p));
            switch ($kind) {
            case "filter":
                foreach ($p as $cond) {
                    if (is_array($cond) && isset($cond[0])) {
                        $out[] = $cond[0];
                    }
                }
                break;
            case "group":
            case "cube":
                foreach (array_merge(array("by", "row", "column"), Vocabulary::AGGREGATES) as $k) {
                    if (isset($p[$k])) {
                        $out = array_merge($out, (array)$p[$k]);
                    }
                }
                break;
            case "pivot":
                foreach (array("rows", "columns", "row", "column") as $k) {
                    if (isset($p[$k])) {
                        $out = array_merge($out, (array)$p[$k]);
                    }
                }
                foreach (isset($p["aggregates"]) && is_array($p["aggregates"]) ? $p["aggregates"] : array() as $cols) {
                    $out = array_merge($out, (array)$cols);
                }
                break;
            case "sort":
            case "rename":
            case "timeBucket":
            case "numberRange":
            case "valueMap":
            case "dateFormat":
            case "numberBucket":
                $out = array_merge($out, array_keys($p));
                break;
            case "only":
            case "remove":
            case "trim":
            case "copy":
            case "accumulate":
            case "difference":
                $out = array_merge($out, array_values($p));
                break;
            case "aggregate":
                foreach ($p as $v) {
                    if (is_array($v) && isset($v[1])) {
                        $out[] = $v[1];
                    }
                }
                break;
            case "textCase":
                foreach ($p as $cols) {
                    $out = array_merge($out, (array)$cols);
                }
                break;
            case "jsonSpread":
                $out = array_merge($out, array_keys($p) === range(0, count($p) - 1) ? $p : array_keys($p));
                break;
            case "calculate":
                foreach ($p as $exp) {
                    try {
                        $out = array_merge($out, Expression::columns(Expression::parse((string)$exp)));
                    } catch (\Exception $e) {
                        // not an expression: the Validator reports it
                    }
                }
                break;
            }
        }
        $clean = array();
        foreach ($out as $c) {
            if (is_string($c) && $c !== "" && strpos($c, "{{") !== 0 && !in_array($c, $clean, true)) {
                $clean[] = $c;
            }
        }
        return $clean;
    }

    /**
     * The new columns a step makes (a rename's new names, a calculate's columns, ...)
     *
     * @param array $step One step
     *
     * @return array list of column names
     */
    public static function makes($step)
    {
        $out = array();
        foreach (is_array($step) ? $step : array() as $kind => $p) {
            if (!is_array($p)) {
                continue;
            }
            switch ($kind) {
            case "rename":
                $out = array_merge($out, array_values($p));
                break;
            case "calculate":
            case "copy":
            case "accumulate":
            case "difference":
            case "rowNumber":
            case "aggregate":
                $out = array_merge($out, array_keys($p));
                break;
            }
        }
        return array_values(array_filter($out, "is_string"));
    }

    /**
     * Every column name in a step's settings, read or new, with its place. Wider than reads() and makes(): also the
     * columns of "meta", "rowNumber" and "appendRows", which need not be there before.
     *
     * @param array $step      One step
     * @param array $functions Names of the expression functions registered in PHP
     *
     * @return array list of array(path within the step, column name, whether it is a new column's name)
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function names($step, $functions = array())
    {
        $kind = Registry::stepName($step);
        $p = $kind !== null ? $step[$kind] : null;
        if (is_string($p) && in_array($kind, array("only", "remove", "trim", "jsonSpread"), true)) {
            return array(array($kind, $p, false));
        }
        if (!is_array($p)) {
            return array();
        }
        $out = array();
        $keys = function ($map, $new = false, $at = "") use (&$out, $kind) {
            foreach (array_keys($map) as $name) {
                $out[] = array("$kind$at.$name", (string)$name, $new);
            }
        };
        switch ($kind) {
        case "filter":
            foreach ($p as $i => $cond) {
                if (is_array($cond) && isset($cond[0])) {
                    $out[] = array("filter[$i][0]", $cond[0], false);
                }
            }
            break;
        case "group":
        case "cube":
        case "textCase":
            foreach ($p as $key => $columns) {
                $out = array_merge($out, static::listed("$kind.$key", $columns));
            }
            break;
        case "pivot":
            foreach (array("rows", "columns", "row", "column") as $key) {
                $out = array_merge($out, static::listed("pivot.$key", isset($p[$key]) ? $p[$key] : array()));
            }
            foreach (isset($p["aggregates"]) && is_array($p["aggregates"]) ? $p["aggregates"] : array() as $key => $columns) {
                $out = array_merge($out, static::listed("pivot.aggregates.$key", $columns));
            }
            break;
        case "sort":
        case "meta":
        case "timeBucket":
        case "numberRange":
        case "valueMap":
        case "dateFormat":
        case "numberBucket":
            $keys($p);
            break;
        case "rowNumber":
            $keys($p, true);
            break;
        case "rename":
            $keys($p);
            foreach ($p as $old => $new) {
                $out[] = array("rename.$old", $new, true);
            }
            break;
        case "copy":
        case "accumulate":
        case "difference":
        case "aggregate":
            $keys($p, true);
            foreach ($p as $new => $from) {
                $out[] = array("$kind.$new", $kind !== "aggregate" ? $from : (is_array($from) && isset($from[1]) ? $from[1] : null), false);
            }
            break;
        case "calculate":
            $keys($p, true);
            foreach ($p as $new => $expr) {
                foreach (static::inExpression($expr, $functions) as $name) {
                    $out[] = array("calculate.$new", $name, false);
                }
            }
            break;
        case "only":
        case "remove":
        case "trim":
            $out = static::listed($kind, $p);
            break;
        case "jsonSpread":
            if ($p && array_keys($p) === range(0, count($p) - 1)) {
                $out = static::listed($kind, $p);
            } else {
                $keys($p);
            }
            break;
        case "appendRows":
            if ($p && array_keys($p) === range(0, count($p) - 1)) {
                foreach ($p as $i => $row) {
                    $keys(is_array($row) ? $row : array(), false, "[$i]");
                }
            } else {
                $keys($p);
            }
            break;
        }
        return array_values(array_filter($out, function ($n) { return is_string($n[1]); }));
    }

    /**
     * The column names in the settings of a widget, or of an item of an Excel sheet, with their places. A Card's value
     * is left out: the Validator checks it by itself.
     *
     * @param array $node      The widget
     * @param array $functions Names of the expression functions registered in PHP
     *
     * @return array list of array(path within the widget, column name, false)
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function namedBy($node, $functions = array())
    {
        $out = array();
        foreach (array("columns", "sorting", "grouping", "removeDuplicate", "rowspan") as $key) {
            $value = isset($node[$key]) ? $node[$key] : null;
            if (is_string($value)) {
                $out[] = array($key, $value, false);
            }
            foreach (is_array($value) ? $value : array() as $k => $v) {
                if (is_int($k)) {
                    $out[] = array("{$key}[$k]", $v, false);
                    continue;
                }
                $out[] = array("$key.$k", $k, false);
                if ($key === "columns" && is_array($v)) {
                    foreach (static::inExpression(isset($v["format"]) ? $v["format"] : null, $functions) as $name) {
                        $out[] = array("columns.$k.format", $name, false);
                    }
                    $out = array_merge($out, static::listed("columns.$k.combination", isset($v["combination"]) ? $v["combination"] : array()));
                }
            }
        }
        foreach (isset($node["series"]) && is_array($node["series"]) ? $node["series"] : array() as $i => $columns) {
            $out = array_merge($out, is_array($columns) && isset($columns[0]) ? static::listed("series[$i]", $columns) : array());
        }
        foreach (isset($node["drill"]["set"]) && is_array($node["drill"]["set"]) ? $node["drill"]["set"] : array() as $param => $column) {
            $out[] = array("drill.set.$param", $column, false);
        }
        return array_values(array_filter($out, function ($n) { return is_string($n[1]); }));
    }

    /** A column, or a list of them, as names() gives them */
    private static function listed($path, $columns)
    {
        if (!is_array($columns)) {
            return array(array($path, $columns, false));
        }
        $out = array();
        foreach ($columns as $i => $name) {
            $out[] = array("{$path}[$i]", $name, false);
        }
        return $out;
    }

    /** The columns an expression reads; none when it is not a valid one, which the Validator reports */
    private static function inExpression($expr, $functions)
    {
        try {
            return is_string($expr) ? Expression::columns(Expression::parse($expr, $functions)) : array();
        } catch (SpecException $e) {
            return array();
        }
    }

    /**
     * Whether the columns after the step are named after values
     *
     * @param array $step One step
     *
     * @return bool
     */
    public static function opaque($step)
    {
        return is_array($step) && (bool)array_intersect(array_keys($step), static::OPAQUE);
    }

    /**
     * The columns after a step, from the columns before it
     *
     * @param array      $step    One step
     * @param array|null $columns The column names before it (null: not known)
     *
     * @return array|null The column names after it, or null when they are not known
     */
    public static function after($step, $columns)
    {
        if ($columns === null || !is_array($step)) {
            return null;
        }
        $name = Registry::stepName($step);
        $p = $name !== null ? $step[$name] : null;
        if ($name === null || static::opaque($step)) {
            return null;
        }
        if (in_array($name, static::KEEP, true)) {
            return $columns;
        }
        switch ($name) {
        case "calculate":
        case "copy":
        case "accumulate":
        case "difference":
        case "rowNumber":
        case "aggregate":
            return array_values(array_unique(array_merge($columns, static::makes($step))));
        case "rename":
            $out = array();
            foreach ($columns as $c) {
                $out[] = is_array($p) && isset($p[$c]) && is_string($p[$c]) ? $p[$c] : $c;
            }
            return array_values(array_unique($out));
        case "only":
            return is_array($p) ? array_values(array_filter($p, "is_string")) : null;
        case "remove":
            return is_array($p) ? array_values(array_diff($columns, array_filter($p, "is_string"))) : null;
        case "group":
            return is_array($p) ? Registry::groupColumns($p) : null;
        }
        return null;   // a step registered in PHP: its columns are not known
    }

    /**
     * Per data store, the columns known without running the spec: from inline rows, from a dataset's declared
     * columns (hidden ones left out), from the stores a "from" or a join reads; carried through the steps until a
     * step whose columns are not known
     *
     * @param array $spec    The spec
     * @param array $options The SpecReport options (its "datasets" give the declared columns)
     *
     * @return array store => array("columns" => list of array("name") at the end, "stages" => list of
     *               array("step" => null for the start, else the step's index, "columns" => list of array("name"))),
     *               as Catalog::stores() gives them; an empty list where the columns are not known
     */
    public static function known($spec, $options = array())
    {
        $data = isset($spec["data"]) && is_array($spec["data"]) ? $spec["data"] : array();
        $datasets = isset($options["datasets"]) && is_array($options["datasets"]) ? $options["datasets"] : array();
        list($order) = Registry::dependencyOrder(array_keys($data), function ($store) use ($data) {
            return Registry::storeInputs($data[$store]);
        });
        $end = array();   // store => column names at its end, or null
        $out = array();
        $list = function ($names) {
            return $names === null ? array() : array_map(function ($n) {
                return array("name" => $n);
            }, $names);
        };
        foreach ($order as $store) {
            $def = is_array($data[$store]) ? $data[$store] : array();
            $columns = null;
            if (isset($def["rows"]) && is_array($def["rows"])) {
                $columns = array();
                foreach ($def["rows"] as $row) {
                    $columns = array_merge($columns, is_array($row) ? array_map("strval", array_keys($row)) : array());
                }
                $columns = array_values(array_unique($columns));
            } elseif (isset($def["dataset"]) && is_string($def["dataset"]) && isset($datasets[$def["dataset"]])) {
                $declared = Catalog::declaredColumns($datasets[$def["dataset"]]);
                $columns = $declared === null ? null : array_column($declared, "name");
            } elseif (isset($def["from"]) && is_string($def["from"])) {
                $columns = isset($end[$def["from"]]) ? $end[$def["from"]] : null;
            } elseif (isset($def["join"]) && is_array($def["join"])) {
                $l = isset($def["join"]["left"]) && is_string($def["join"]["left"]) && isset($end[$def["join"]["left"]]) ? $end[$def["join"]["left"]] : null;
                $r = isset($def["join"]["right"]) && is_string($def["join"]["right"]) && isset($end[$def["join"]["right"]]) ? $end[$def["join"]["right"]] : null;
                $columns = $l !== null && $r !== null ? array_values(array_unique(array_merge($l, $r))) : null;
            }
            $stages = array(array("step" => null, "columns" => $list($columns)));
            foreach (isset($def["steps"]) && is_array($def["steps"]) ? $def["steps"] : array() as $i => $step) {
                $columns = static::after($step, $columns);
                $stages[] = array("step" => $i, "columns" => $list($columns));
            }
            $end[$store] = $columns;
            $out[$store] = array("columns" => $list($columns), "stages" => $stages);
        }
        return $out;
    }

    /**
     * Mistakes that the other checks let through but that leave a step working on empty values or a chart empty:
     * a step reading a column the store does not have at that point (with the columns it has, and a hint when a
     * copy is written the wrong way round), a chart whose "columns" names one column
     *
     * @param array $spec   The spec
     * @param array $stores Per store, its stages with their columns: Columns::known() or Catalog::stores()
     *
     * @return array list of array("path", "message")
     */
    public static function problems($spec, $stores)
    {
        $out = array();
        foreach (is_array($stores) ? $stores : array() as $name => $info) {
            $steps = isset($spec["data"][$name]["steps"]) && is_array($spec["data"][$name]["steps"]) ? $spec["data"][$name]["steps"] : array();
            $stages = isset($info["stages"]) ? array_values($info["stages"]) : array();
            for ($k = 1; $k < count($stages); $k++) {
                $i = $stages[$k]["step"];
                if (!is_int($i) || !isset($steps[$i]) || !is_array($steps[$i])) {
                    continue;
                }
                $before = array_column(isset($stages[$k - 1]["columns"]) ? $stages[$k - 1]["columns"] : array(), "name");
                if (!$before) {
                    continue;
                }
                $missing = array_values(array_diff(static::reads($steps[$i]), $before));
                if (!$missing) {
                    continue;
                }
                // written the wrong way round: {"amount": "Sales"} copies Sales into amount
                $hint = "";
                foreach (array("copy", "accumulate", "difference") as $kind) {
                    if (!isset($steps[$i][$kind]) || !is_array($steps[$i][$kind])) {
                        continue;
                    }
                    $flipped = array();
                    foreach ($steps[$i][$kind] as $new => $from) {
                        if (in_array($from, $missing, true) && in_array($new, $before, true)) {
                            $flipped[$from] = $new;
                        }
                    }
                    if ($flipped) {
                        $hint = " (\"$kind\" is {\"new column\": \"existing column\"}: you may mean {\"$kind\": "
                            . json_encode($flipped, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "})";
                    }
                }
                $out[] = array("path" => "data.$name.steps[$i]", "message" => "reads " . (count($missing) > 1 ? "columns " : "column ")
                    . "\"" . implode("\", \"", $missing) . "\", which the store does not have at this step" . $hint . "; it has: " . implode(", ", $before));
            }
        }
        $check = function ($n, $path) use (&$out, $stores) {
            if (!isset($n["widget"]) || !in_array($n["widget"], static::CATEGORY_CHARTS, true)
                || !isset($n["columns"]) || !is_array($n["columns"]) || count($n["columns"]) !== 1
            ) {
                return;
            }
            $values = array();
            foreach (isset($n["data"]) && is_string($n["data"]) && isset($stores[$n["data"]]["columns"]) ? $stores[$n["data"]]["columns"] : array() as $c) {
                if (isset($c["type"]) && $c["type"] === "number" && strpos($c["name"], "{{") !== 0) {
                    $values[] = $c["name"];
                }
            }
            $out[] = array("path" => "$path.columns", "message" => "lists only one column, so the chart draws no values: list the category column and the value columns"
                . ($values ? " (number columns of \"" . $n["data"] . "\" after its steps: " . implode(", ", array_slice($values, 0, 12)) . ")" : ""));
        };
        foreach (Exports::layouts($spec) as $at => $layout) {
            foreach (Registry::layoutNodes($layout, $at) as $path => $n) {
                if (is_array($n)) {
                    $check($n, $path);
                }
            }
        }
        return $out;
    }
}
