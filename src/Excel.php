<?php
/**
 * The report as an Excel workbook: the data behind the page. What is on its sheets is the export's "sheets", or, without
 * them, draft(): one sheet per table, the charts of the same data to the right of its rows as Excel charts, the cards on
 * a first sheet "Summary". The runtime (SpecExcel.view.php) and the ejected view are both written from book().
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 */

namespace koolreport\spec;

class Excel
{
    /** Widget names (without their package) that Excel draws => array(class in koolreport\excel, horizontal) */
    const CHARTS = array(
        "ColumnChart" => array("BarChart", false), "BarChart" => array("BarChart", true), "ComboChart" => array("BarChart", false),
        "LineChart" => array("LineChart", false), "SplineChart" => array("LineChart", false),
        "AreaChart" => array("AreaChart", false), "SteppedAreaChart" => array("AreaChart", false),
        "PieChart" => array("PieChart", false), "PolarChart" => array("PieChart", false), "PolarAreaChart" => array("PieChart", false),
        "DonutChart" => array("DonutChart", false), "RadarChart" => array("RadarChart", false),
    );

    /** A bar chart, its first bar on top as on the page (koolreport/excel gives its "yAxis" to the axis of the names) */
    const HORIZONTAL = array("direction" => "horizontal", "yAxis" => array("axis_orientation" => "maxMin"));

    /** morris.* has names of its own */
    const MORRIS = array("Bar" => "ColumnChart", "Line" => "LineChart", "Area" => "AreaChart", "Donut" => "DonutChart");

    /** Column settings that mean something in a sheet; "format" (an expression) is for the page: a sheet keeps the value */
    const COLUMN_KEYS = array("label", "type", "decimals", "prefix", "suffix", "footer", "footerText", "excelFormatCode");

    /** The space of a text and a chart in columns, and a chart's in rows, when the block does not say */
    const TEXT_WIDTH = 8;
    const CHART_WIDTH = 10;
    const CHART_HEIGHT = 19;

    /** The types of file a workbook can be; only the first has charts */
    const TYPES = array("xlsx" => "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
        "ods" => "application/vnd.oasis.opendocument.spreadsheet", "xls" => "application/vnd.ms-excel");

    const FOOTERS = array("count", "sum", "avg", "min", "max", "mode");

    /**
     * What goes where in a workbook that follows the page, whatever the inputs: a node's "when" is left to whoever writes it
     *
     * @param array $spec The spec
     *
     * @return array array("cards" => list of nodes, "sheets" => list of array("name", "store",
     *               "table" => the node that shows the store as a table, or null, "columns" => columns() or null for all,
     *               "nodes" => the nodes the sheet is for, "charts" => list of array("node", "type", "horizontal", "stacked",
     *               "columns")), "undrawn" => list of array(path, node, reason, sheet name or null))
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function plan($spec)
    {
        $cards = array();
        $sheets = array();
        $others = array();
        $undrawn = array();
        $layout = isset($spec["layout"]) && is_array($spec["layout"]) ? $spec["layout"] : array();
        $at = 0;
        foreach (Registry::layoutNodes($layout) as $path => $node) {
            $at++;   // the item's place on the page
            $row = $layout[(int)substr($path, 7)];
            if ((isset($node["only"]) && $node["only"] === "print") || (isset($row["only"]) && $row["only"] === "print")) {
                continue;
            }
            if (isset($node["extension"])) {
                $undrawn[] = array($path, $node, "extension", null);
            }
            if (!isset($node["widget"])) {
                continue;
            }
            $class = Registry::widgetClass($node["widget"]);
            if (static::isCard($class) && isset($node["value"])) {
                $cards[] = $node;
            } elseif (!isset($node["data"]) || !is_string($node["data"])) {
                $undrawn[] = array($path, $node, "widget", null);
            } elseif (static::isTable($class)) {
                $sheets[$at] = array("name" => null, "store" => $node["data"], "table" => $node, "nodes" => array($node), "charts" => array(),
                    "columns" => static::isPivot($class) ? null : static::columns($node));
            } else {
                $others[$at] = array($path, $node, $class);
            }
        }
        $tables = $sheets;
        foreach ($others as $place => $other) {
            list($path, $node, $class) = $other;
            $at = static::sheetFor($node, $tables);
            if ($at === null) {   // data that no table shows: a sheet for it, with the columns its charts use
                foreach ($sheets as $i => $sheet) {
                    $at = $sheet["table"] === null && $sheet["store"] === $node["data"] ? $i : $at;
                }
                if ($at === null) {
                    $at = $place;
                    $sheets[$at] = array("name" => null, "store" => $node["data"], "table" => null, "nodes" => array(), "charts" => array(), "columns" => array());
                }
                $columns = static::columns($node);
                $sheets[$at]["columns"] = $columns === null || $sheets[$at]["columns"] === null ? null : $sheets[$at]["columns"] + $columns;
            }
            $sheets[$at]["nodes"][] = $node;
            $chart = static::chart($node, $class);
            if ($chart === null || $class === "koolreport\\widgets\\google\\ComboChart" || substr($class, -11) === "\\ComboChart") {
                $undrawn[] = array($path, $node, $chart === null ? "widget" : "combo", $at);
            }
            if ($chart !== null) {
                $sheets[$at]["charts"][] = $chart;
            }
        }
        ksort($sheets);
        $used = array("summary", "chart_data", "history");
        foreach ($sheets as $i => $sheet) {
            $sheets[$i]["name"] = $used[] = static::sheetName($sheet["store"], $used);
        }
        foreach ($undrawn as $i => $u) {
            $undrawn[$i][3] = $u[3] === null ? null : $sheets[$u[3]]["name"];
        }
        return array("cards" => $cards, "sheets" => array_values($sheets), "undrawn" => $undrawn);
    }

    /**
     * What a workbook does not show as the page does: for the developer who offers it
     *
     * @param array       $spec The spec
     * @param string|null $name The export; null: one that follows the page
     *
     * @return array list of array("path", "message", "id" (when the node has one))
     */
    public static function warnings($spec, $name = null)
    {
        $out = array();
        if (isset(Exports::get($spec, $name)["sheets"])) {   // made by hand: it shows what it says
            return static::shows($spec, $name) ? static::noCharts($spec, $name) : array(array("path" => "exports.$name", "message" => "The Excel file would be empty: no sheet has anything on it."));
        }
        $plan = static::plan($spec);
        $out = static::noCharts($spec, $name);
        foreach ($plan["undrawn"] as $u) {
            list($path, $node, $reason, $sheet) = $u;
            if ($out && $sheet !== null) {
                continue;   // a chart: none is drawn
            }
            if ($reason === "combo") {
                $message = $node["widget"] . " is drawn with columns only in Excel.";
            } elseif ($reason === "extension") {
                $message = "The section \"" . $node["extension"] . "\" is left out of the Excel file.";
            } else {
                $message = $node["widget"] . " is not drawn in Excel" . ($sheet === null ? "." : ": its data is on the sheet \"$sheet\".");
            }
            $out[] = array("path" => $path, "message" => $message) + (isset($node["id"]) ? array("id" => $node["id"]) : array());
        }
        if (!$plan["cards"] && !$plan["sheets"]) {
            $out[] = array("path" => "layout", "message" => "The Excel file would be empty: no table, chart or card shows data.");
        }
        return $out;
    }

    /** That the charts of an .ods or .xls are left out, when it would have some */
    protected static function noCharts($spec, $name)
    {
        $export = Exports::get($spec, $name);
        if (!static::chartless($export)) {
            return array();
        }
        foreach (isset($export["sheets"]) ? $export["sheets"] : static::draft($spec)["sheets"] as $sheet) {
            foreach ($sheet["layout"] as $block) {
                if (isset($block["widget"]) && Vocabulary::EXCEL_WIDGETS[$block["widget"]] === "chart") {
                    return array(array("path" => "exports.$name", "message" => "A file of the type " . $export["type"] . " has no charts: only xlsx has."));
                }
            }
        }
        return array();
    }

    protected static function chartless($export)
    {
        return isset($export["type"]) && $export["type"] !== "xlsx";
    }

    /** Whether the workbook has anything on it, whatever the inputs */
    protected static function shows($spec, $name)
    {
        return (bool)array_filter(static::book($spec, $name), function ($sheet) {
            return (bool)$sheet["layout"];
        });
    }

    /**
     * The workbook that follows the page, written as an export's own sheets: what an editor starts from to change it. The
     * file it makes is the same.
     *
     * @param array $spec The spec
     *
     * @return array array("sheets" => list of array("name", "layout"))
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function draft($spec)
    {
        $plan = static::plan($spec);
        $sheets = array();
        if ($plan["cards"]) {
            $blocks = isset($spec["title"]) && $spec["title"] !== "" ? array(array("text" => $spec["title"], "bold" => true, "size" => 16)) : array();
            $inputs = array();
            foreach (isset($spec["params"]) && is_array($spec["params"]) ? $spec["params"] : array() as $name => $def) {
                if (isset($def["label"])) {
                    $inputs[] = (string)$name;
                }
            }
            if ($inputs) {
                $blocks[] = array("inputs" => $inputs);
            }
            $figures = array();
            foreach ($plan["cards"] as $node) {
                $format = isset($node["format"]["value"]) && is_array($node["format"]["value"]) ? static::kept($node["format"]["value"], Vocabulary::EXCEL_FORMAT_KEYS) : array();
                $figures[] = array("title" => isset($node["title"]) && is_string($node["title"]) ? $node["title"] : (string)$node["value"])
                    + array_intersect_key($node, array_flip(array("data", "value", "baseValue", "when"))) + ($format ? array("format" => $format) : array());
            }
            $blocks[] = array("figures" => $figures);
            $sheets[] = array("name" => "Summary", "layout" => $blocks);
        }
        foreach ($plan["sheets"] as $sheet) {
            $sheets[] = array("name" => $sheet["name"], "layout" => static::draftBlocks($sheet));
        }
        return array("sheets" => $sheets);
    }

    /** Whether a table of the page has a row of totals: as the page does it, also without "showFooter" when a column has a total */
    protected static function totals($node)
    {
        if (isset($node["showFooter"])) {
            return (bool)$node["showFooter"];
        }
        foreach (isset($node["columns"]) && is_array($node["columns"]) ? $node["columns"] : array() as $settings) {
            if (is_array($settings) && (isset($settings["footer"]) || isset($settings["footerText"]))) {
                return true;
            }
        }
        return false;
    }

    protected static function draftBlocks($sheet)
    {
        $node = $sheet["table"];
        $class = $node === null ? "" : Registry::widgetClass($node["widget"]);
        $pivot = static::isPivot($class);
        $table = array("widget" => $pivot ? substr(strrchr($class, "\\"), 1) : "Table", "data" => $sheet["store"]);
        if ($pivot) {
            $table += static::pivotSettings($node);
        } else {
            $sorting = $node === null ? array() : static::sorting($node, $sheet["columns"]);
            $table += ($sheet["columns"] !== null ? array("columns" => static::draftColumns($sheet)) : array()) + ($sorting ? array("sorting" => $sorting) : array())
                + (static::totals($node) ? array("showFooter" => true) : array());
        }
        $whens = array();   // data that only charts show: hidden with them, when all are
        foreach ($node === null ? $sheet["nodes"] : array($node) as $n) {
            $whens[] = isset($n["when"]) ? $n["when"] : null;
        }
        if ($whens[0] !== null && !array_filter($whens, function ($when) use ($whens) { return $when !== $whens[0]; })) {
            $table["when"] = $whens[0];
        }
        $blocks = array($table);
        foreach ($sheet["charts"] as $j => $chart) {
            $n = $chart["node"];
            $blocks[] = array("widget" => $chart["horizontal"] ? "BarChart" : ($chart["type"] === "BarChart" ? "ColumnChart" : $chart["type"]), "data" => $sheet["store"])
                + ($chart["columns"] !== null ? array("columns" => static::draftColumns(array("nodes" => array($n), "columns" => $chart["columns"]))) : array())
                + (isset($n["title"]) && is_string($n["title"]) ? array("title" => $n["title"]) : array())
                + ($chart["stacked"] ? array("stacked" => true) : array()) + array("place" => $j ? "under" : "right")
                + (isset($n["when"]) ? array("when" => $n["when"]) : array());
        }
        return $blocks;
    }

    /** The columns of a sheet or a chart as the page's own settings of them; names alone when none has any */
    protected static function draftColumns($sheet)
    {
        $columns = array();
        foreach ($sheet["columns"] as $key => $unused) {
            $columns[$key] = array();
            foreach ($sheet["nodes"] as $node) {
                if (isset($node["columns"][$key]) && is_array($node["columns"][$key])) {
                    $columns[$key] = static::kept($node["columns"][$key], array_diff(Vocabulary::EXCEL_COLUMN_KEYS, array("width")));
                    break;
                }
            }
        }
        return array_filter($columns) ? $columns : array_map("strval", array_keys($columns));
    }

    protected static function kept($settings, $keys)
    {
        foreach (array("thousandSeparator", "thousand_sep") as $key) {
            if (isset($settings[$key]) && !isset($settings["thousandSep"])) {
                $settings["thousandSep"] = $settings[$key];
            }
        }
        return array_filter(array_intersect_key($settings, array_flip($keys)), "is_scalar");
    }

    /**
     * The sheets and their blocks, ready to be written: the export's own, or draft()
     *
     * @param array       $spec The spec
     * @param string|null $name The export; null: one that follows the page
     *
     * @return array list of array("name", "layout" => list of array("kind" (text, inputs, figures, table, pivot, chart), "path",
     *               "node" => the block in the spec) and what its kind needs: "name", "store", "columns", "settings", "footers",
     *               "type", "horizontal", "own" => the name of the table whose cells a chart draws, or null)
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function book($spec, $name = null)
    {
        $export = Exports::get($spec, $name);
        $excel = isset($export["sheets"]) ? $export : static::draft($spec);
        $at = $name === null ? "" : "exports.$name.";
        $book = array();
        foreach ($excel["sheets"] as $i => $sheet) {
            $tables = array();
            $blocks = array();
            $many = count(array_filter($sheet["layout"], function ($b) { return isset($b["widget"]) && Vocabulary::EXCEL_WIDGETS[$b["widget"]] === "table"; })) > 1;
            foreach ($sheet["layout"] as $j => $node) {
                if (isset($node["widget"]) && Vocabulary::EXCEL_WIDGETS[$node["widget"]] === "chart" && static::chartless($export)) {
                    continue;
                }
                $kind = isset($node["widget"]) ? Vocabulary::EXCEL_WIDGETS[$node["widget"]] : (isset($node["figures"]) ? "figures" : (isset($node["inputs"]) ? "inputs" : "text"));
                $block = array("kind" => $kind, "path" => "{$at}sheets[$i].layout[$j]", "node" => $node, "place" => isset($node["place"]) ? $node["place"] : null);
                if (isset($node["widget"])) {
                    $block["store"] = $node["data"];
                }
                if ($kind === "pivot") {
                    $block["settings"] = static::pivotSettings($node);
                } elseif ($kind === "table") {
                    $block["name"] = $many ? "sheet{$i}_$j" : "sheet$i";
                    $block["columns"] = static::columns($node);
                    $block["footers"] = static::footers($node, $block["columns"]);
                    $block["settings"] = static::tableSettings($node, $block["columns"]);
                    // a chart can draw these cells: no total that would be one more point, the data's own rows and order
                    if (empty($node["showFooter"]) && empty($node["sorting"]) && !isset($node["limit"])) {
                        $tables[] = $block;
                    }
                } elseif ($kind === "chart") {
                    $block += array("type" => $node["widget"] === "ColumnChart" ? "BarChart" : $node["widget"], "horizontal" => $node["widget"] === "BarChart",
                        "columns" => static::columns($node), "own" => null);
                    foreach ($tables as $table) {
                        if ($table["store"] === $node["data"] && static::labels($table["columns"]) === static::labels($block["columns"])
                            && (!isset($table["node"]["when"]) || $table["node"]["when"] === (isset($node["when"]) ? $node["when"] : null))) {
                            $block["own"] = $table["name"];
                            break;
                        }
                    }
                }
                $blocks[] = $block;
            }
            $book[] = array("name" => $sheet["name"], "layout" => $blocks);
        }
        return $book;
    }

    /**
     * What the page shows and a workbook made by hand does not: sheets as draft() makes them, for data no block reads
     *
     * @param array  $spec The spec
     * @param string $name The export
     *
     * @return array list of array("name", "layout")
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function missing($spec, $name)
    {
        $used = array();
        $names = array();
        $export = Exports::get($spec, $name);
        foreach (isset($export["sheets"]) ? $export["sheets"] : array() as $sheet) {
            $names[] = mb_strtolower($sheet["name"], "UTF-8");
            foreach ($sheet["layout"] as $block) {
                foreach (isset($block["figures"]) ? $block["figures"] : array($block) as $item) {
                    $used[] = isset($item["data"]) ? $item["data"] : null;
                }
            }
        }
        $missing = array();
        foreach (static::draft($spec)["sheets"] as $sheet) {
            $stores = array();
            foreach ($sheet["layout"] as $block) {
                foreach (isset($block["figures"]) ? $block["figures"] : array($block) as $item) {
                    $stores[] = isset($item["data"]) ? $item["data"] : null;
                }
            }
            if (array_diff(array_filter($stores), $used)) {
                if (in_array(mb_strtolower($sheet["name"], "UTF-8"), $names, true)) {
                    $sheet["name"] = static::sheetName($sheet["name"], $names);
                }
                $names[] = mb_strtolower($sheet["name"], "UTF-8");
                $missing[] = $sheet;
            }
        }
        return $missing;
    }

    public static function isPivot($class)
    {
        return strpos($class, "koolreport\\pivot\\widgets\\") === 0;
    }

    protected static function isTable($class)
    {
        return in_array($class, array("koolreport\\widgets\\koolphp\\Table", "koolreport\\datagrid\\DataTables", "koolreport\\widgets\\google\\Table"), true)
            || static::isPivot($class);
    }

    protected static function isCard($class)
    {
        return $class === "koolreport\\widgets\\koolphp\\Card" || strpos($class, "koolreport\\amazing\\") === 0;
    }

    /** The table sheet a chart belongs to: the same data, shown with the same "when", else always shown, else the first */
    protected static function sheetFor($node, $tables)
    {
        $found = null;
        $best = 0;
        foreach ($tables as $i => $sheet) {
            if ($sheet["store"] !== $node["data"] || static::isPivot(Registry::widgetClass($sheet["table"]["widget"]))) {
                continue;
            }
            $when = isset($sheet["table"]["when"]) ? $sheet["table"]["when"] : null;
            $score = $when === (isset($node["when"]) ? $node["when"] : null) ? 3 : ($when === null ? 2 : 1);
            if ($score > $best) {
                $best = $score;
                $found = $i;
            }
        }
        return $found;
    }

    protected static function chart($node, $class)
    {
        $name = substr($class, strrpos($class, "\\") + 1);
        if (strpos($class, "koolreport\\morris_chart\\") === 0) {
            $name = isset(static::MORRIS[$name]) ? static::MORRIS[$name] : $name;
        } elseif (!preg_match('/^koolreport\\\\(widgets\\\\google|chartjs|apexcharts|echarts|d3)\\\\/', $class)) {
            return null;
        }
        if (!isset(static::CHARTS[$name])) {
            return null;
        }
        $options = isset($node["options"]) && is_array($node["options"]) ? $node["options"] : array();
        $columns = static::columns($node);
        if ($columns !== null) {   // the first column names the points; a text column after it (a tooltip, a color) is no series
            $first = true;
            foreach ($columns as $key => $settings) {
                if (!$first && isset($settings["type"]) && $settings["type"] !== "number") {
                    unset($columns[$key]);
                }
                $first = false;
            }
            if (count($columns) < 2) {
                return null;
            }
        }
        return array("node" => $node, "type" => static::CHARTS[$name][0], "horizontal" => static::CHARTS[$name][1],
            "stacked" => !empty($node["stacked"]) || !empty($options["isStacked"]) || !empty($options["chart"]["stacked"]), "columns" => $columns);
    }

    /**
     * A widget's columns as a sheet's: key => settings koolreport/excel reads; null when the widget shows them all
     *
     * @param array $node The widget node
     *
     * @return array|null
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function columns($node)
    {
        if (!isset($node["columns"]) || !is_array($node["columns"]) || !$node["columns"]) {
            return null;
        }
        $columns = array();
        foreach ($node["columns"] as $key => $settings) {
            if (is_int($key) && !is_array($settings)) {
                $key = $settings;
                $settings = array();
            }
            $settings = is_array($settings) ? $settings : array();
            if (isset($settings["role"])) {
                continue;
            }
            $kept = array_intersect_key($settings, array_flip(static::COLUMN_KEYS));
            if (isset($kept["type"]) && in_array($kept["type"], array("date", "datetime", "time"), true)) {
                $code = isset($settings["displayFormat"]) ? static::dateCode($settings["displayFormat"]) : null;
                $kept += ($code === null ? array() : array("excelFormatCode" => $code)) + ($kept["type"] === "date" ? array("format" => "!Y-m-d") : array());
            } elseif (static::needsCode($settings)) {
                $kept += array("excelFormatCode" => static::numberCode($settings));
            }
            $columns[$key] = $kept;
        }
        return $columns;
    }

    // koolreport/excel writes a number's format itself, but not one without thousands separators or with a quote in it
    protected static function needsCode($settings)
    {
        foreach (array("thousandSep", "thousandSeparator", "thousand_sep") as $key) {
            if (isset($settings[$key]) && $settings[$key] === "") {
                return true;
            }
        }
        return strpbrk((isset($settings["prefix"]) ? $settings["prefix"] : "") . (isset($settings["suffix"]) ? $settings["suffix"] : ""), "\"\\") !== false;
    }

    /**
     * Number settings (decimals, prefix, suffix, thousands separator) as an Excel number format
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function numberCode($settings)
    {
        if (isset($settings["excelFormatCode"])) {
            return $settings["excelFormatCode"];
        }
        $code = "#,##0";   // and "#0", not "0": koolreport/excel takes "0" for no format
        foreach (array("thousandSep", "thousandSeparator", "thousand_sep") as $key) {
            $code = isset($settings[$key]) && $settings[$key] === "" ? "#0" : $code;
        }
        $decimals = isset($settings["decimals"]) ? (int)$settings["decimals"] : 0;
        return static::literal(isset($settings["prefix"]) ? $settings["prefix"] : "") . $code . ($decimals > 0 ? "." . str_repeat("0", $decimals) : "")
            . static::literal(isset($settings["suffix"]) ? $settings["suffix"] : "");
    }

    protected static function literal($text)
    {
        $out = "";
        foreach (preg_split('/(")/', (string)$text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $part) {
            $out .= $part === "\"" ? "\\\"" : "\"$part\"";
        }
        return $out;
    }

    /**
     * A PHP date format as an Excel number format; null when Excel has no such part (the week number, for one)
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function dateCode($format)
    {
        $parts = array("Y" => "yyyy", "y" => "yy", "m" => "mm", "n" => "m", "M" => "mmm", "F" => "mmmm", "d" => "dd", "j" => "d", "D" => "ddd", "l" => "dddd",
            "H" => "hh", "G" => "h", "h" => "hh", "g" => "h", "i" => "mm", "s" => "ss", "A" => "AM/PM", "a" => "AM/PM");
        $code = "";
        $escaped = false;
        foreach (preg_split('//u', (string)$format, -1, PREG_SPLIT_NO_EMPTY) as $c) {
            if ($escaped || !preg_match('/[A-Za-z\\\\]/', $c)) {
                $code .= !$escaped && strpos(" -/:.,", $c) !== false ? $c : static::literal($c);
                $escaped = false;
            } elseif ($c === "\\") {
                $escaped = true;
            } elseif (isset($parts[$c])) {
                $code .= $parts[$c];
            } else {
                return null;
            }
        }
        return $code;
    }

    protected static function labels($columns)
    {
        $labels = array();
        foreach ($columns === null ? array() : $columns as $key => $settings) {
            $labels[] = array($key, isset($settings["label"]) ? $settings["label"] : null);
        }
        return $columns === null ? null : $labels;
    }

    /** A store's name as a sheet's: "top_products" and "topProducts" => "Top products"; at most 31 characters, none Excel refuses, not used yet */
    protected static function sheetName($store, $used)
    {
        $store = preg_replace_callback('/([a-z0-9])([A-Z])(?=[a-z])/', function ($m) { return $m[1] . " " . strtolower($m[2]); }, $store);
        $name = trim(preg_replace('/[\\\\\/?*:\[\]_\'\s\x00-\x1F]+/u', " ", $store));
        $name = $name === "" ? "Data" : strtoupper(substr($name, 0, 1)) . substr($name, 1);
        $try = trim(mb_substr($name, 0, 31, "UTF-8"));
        for ($i = 2; in_array(mb_strtolower($try, "UTF-8"), array_map(function ($n) { return mb_strtolower($n, "UTF-8"); }, $used), true); $i++) {
            $try = trim(mb_substr($name, 0, 30 - strlen((string)$i), "UTF-8")) . " $i";
        }
        return $try;
    }

    /**
     * A table's order as koolreport/excel's "sorting": the Table's own "sorting", or the "order" of DataTables
     *
     * @return array column => "asc" or "desc"
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function sorting($node, $columns)
    {
        if (isset($node["sorting"]) && is_array($node["sorting"])) {
            return $node["sorting"];
        }
        $order = isset($node["options"]["order"]) && is_array($node["options"]["order"]) ? $node["options"]["order"] : array();
        $keys = $columns === null ? array() : array_keys($columns);
        $sorting = array();
        foreach (isset($order[0]) && !is_array($order[0]) ? array($order) : $order as $by) {
            if (is_array($by) && isset($by[0], $by[1], $keys[$by[0]]) && in_array($by[1], array("asc", "desc"), true)) {
                $sorting[$keys[$by[0]]] = $by[1];
            }
        }
        return $sorting;
    }

    /**
     * The settings of a table that koolreport/excel takes, without the data source and what takes a function (footers(),
     * "header")
     *
     * @param array      $node    The table's block
     * @param array|null $columns Its columns()
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function tableSettings($node, $columns)
    {
        $settings = (!empty($node["sorting"]) ? array("sorting" => $node["sorting"]) : array())
            + (isset($node["limit"]) ? array("paging" => array($node["limit"], 0)) : array())
            + (!empty($node["showFooter"]) ? array("showFooter" => true) : array());
        foreach ($columns !== null ? $columns : array() as $key => $column) {
            $settings["columns"][$key] = $column + (isset($node["columns"][$key]["width"]) ? array("width" => $node["columns"][$key]["width"]) : array());
        }
        return $settings;
    }

    /**
     * The settings of a pivot that koolreport/excel takes, by its names
     */
    protected static function pivotSettings($node)
    {
        $names = array("hideSubtotalRow" => "hideSubTotalRows", "hideSubtotalRows" => "hideSubTotalRows", "hideSubtotalColumn" => "hideSubTotalColumns",
            "hideSubtotalColumns" => "hideSubTotalColumns", "hideTotalRow" => "hideGrandTotalRow", "hideTotalColumn" => "hideGrandTotalColumn");
        $settings = array();
        foreach ($node as $key => $value) {
            $key = isset($names[$key]) ? $names[$key] : $key;
            if (in_array($key, Vocabulary::EXCEL_BLOCKS["pivot"], true) && !in_array($key, array("widget", "data", "place", "when", "id", "note"), true) && !isset($settings[$key])) {
                $settings[$key] = $value;
            }
        }
        return $settings;
    }

    /**
     * The footers written as numbers in their column's format; with a "footerText" a footer is a text, as on the page
     *
     * @return array column => array(method, the column's settings; the data's own ones are under them)
     */
    protected static function footers($node, $columns)
    {
        $footers = array();
        foreach (!empty($node["showFooter"]) && $columns !== null ? $columns : array() as $key => $settings) {
            if (isset($settings["footer"]) && is_string($settings["footer"]) && !isset($settings["footerText"]) && in_array(strtolower($settings["footer"]), static::FOOTERS, true)) {
                $footers[$key] = array(strtolower($settings["footer"]), array_intersect_key($settings, array_flip(array("prefix", "suffix", "decimals", "excelFormatCode"))));
            }
        }
        return $footers;
    }

    /**
     * A table's "header" or a text's style as PhpSpreadsheet's; null for none
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function style($set)
    {
        $font = (!empty($set["bold"]) ? array("bold" => true) : array()) + (isset($set["size"]) ? array("size" => $set["size"]) : array())
            + (isset($set["color"]) ? array("color" => array("rgb" => substr($set["color"], 1))) : array());
        $style = ($font ? array("font" => $font) : array())
            + (isset($set["background"]) ? array("fill" => array("fillType" => "solid", "color" => array("rgb" => substr($set["background"], 1)))) : array());
        return $style ?: null;
    }

    /**
     * The settings of a chart that koolreport/excel takes, without its data and title
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function chartSettings($block)
    {
        $node = $block["node"];
        return ($block["horizontal"] ? static::HORIZONTAL : array()) + (!empty($node["stacked"]) ? array("stacked" => true) : array())
            + (isset($node["xAxisTitle"]) ? array("xAxisTitle" => $node["xAxisTitle"]) : array()) + (isset($node["yAxisTitle"]) ? array("yAxisTitle" => $node["yAxisTitle"]) : array())
            + (isset($node["legend"]) ? array("legend" => array("position" => substr($node["legend"], 0, 1))) : array())
            + (!empty($node["showValues"]) ? array("layout" => array("showValue" => true)) : array());
    }

    /**
     * Whether a sheet's columns are made as wide as what is in them by a table of no rows after its blocks (PIVOT_WIDTHS):
     * koolreport/excel sizes a pivot's row headers only, and the first columns of the sheet for a table that starts further right
     *
     * @param array $blocks The sheet's blocks (book())
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function sizesColumns($blocks)
    {
        $tables = 0;
        $widths = false;
        foreach ($blocks as $j => $block) {
            $tables += in_array($block["kind"], array("table", "figures"), true) ? 1 : 0;
            foreach (isset($block["settings"]["columns"]) ? $block["settings"]["columns"] : array() as $column) {
                $widths = $widths || isset($column["width"]);
            }
            if ($block["kind"] === "pivot" || ($j && $block["place"] !== null && in_array($block["kind"], array("table", "figures"), true))) {
                return true;
            }
        }
        return $widths && $tables > 1;
    }

    /**
     * What a pivot's sheet needs besides the pivot: a table of no rows, whose columns koolreport/excel makes as wide as
     * what is in them (it does so for a pivot's row headers only, and Excel shows ### for a number that does not fit)
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    const PIVOT_WIDTHS = array("dataSource" => array(), "showHeader" => false);

    /**
     * A value that koolreport/excel would run as one of its own instructions, as a text; any other value as it is
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function text($value)
    {
        return is_string($value) && strpos(ltrim($value), "{") === 0 && isset(((array)json_decode($value, true))["excelWidget"]) ? "'" . $value : $value;
    }

    /**
     * Run an export of koolreport/excel with the data as data: a text is written as a text (ExcelText), a value cannot be
     * one of the package's own instructions ({"excelWidget": true, "type": "image", "path": ...} puts a file of the
     * server in the sheet), and a day has no time of day.
     *
     * @param array    $stores The report's data stores, given back as they were
     * @param callable $export Makes the export
     * @param string   $type   The type of the file: "xlsx", "ods" or "xls"
     *
     * @return string The workbook's bytes
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function write($stores, $export, $type = "xlsx")
    {
        $before = array();
        foreach ($stores as $name => $store) {
            $before[$name] = array($store->data(), $store->meta());
            $rows = $store->data();
            foreach ($rows as $i => $row) {
                foreach ($row as $key => $value) {
                    $rows[$i][$key] = static::text($value);
                }
            }
            $store->data($rows);
            $meta = $store->meta();
            foreach (isset($meta["columns"]) ? $meta["columns"] : array() as $key => $column) {
                if (isset($column["type"]) && $column["type"] === "date" && !isset($column["format"])) {
                    $meta["columns"][$key]["format"] = "!Y-m-d";
                }
            }
            $store->meta($meta);
        }
        $binder = \PhpOffice\PhpSpreadsheet\Cell\Cell::getValueBinder();
        \PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new ExcelText());
        $level = error_reporting(error_reporting() & ~E_DEPRECATED);   // an empty date is one, and would be printed into the file
        $tmp = tempnam(sys_get_temp_dir(), "krspec");
        try {
            call_user_func($export)->saveAs($tmp);
            if ($type !== "xlsx") {
                ExcelAs::workbookAs($tmp, $type);
            }
            return file_get_contents($tmp);
        } finally {
            unlink($tmp);
            error_reporting($level);
            \PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder($binder);
            foreach ($before as $name => $was) {
                $stores[$name]->data($was[0]);
                $stores[$name]->meta($was[1]);
            }
        }
    }
}
