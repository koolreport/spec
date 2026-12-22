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

/**
 * @internal Not part of the stable API: it may change in a 1.x release
 */
class Registry
{
    /**
     * Strict mode: the only widget settings a spec may give, and the kind of value each takes. Kept here, not
     * read from the installed packages, so the boundary does not depend on their versions. Some widgets paste
     * settings into JavaScript code or HTML attributes, hence the "code" kind (no quotes, backticks,
     * backslashes or line breaks). Kinds: text, code, bool, int, number, column (a column name), columns,
     * options, paging, textMap (an object of text to text), list:<kind>.
     */
    const STRICT_SETTINGS = array(
        '*' => array('title' => 'text', 'columns' => 'columns', 'options' => 'options', 'showFooter' => 'bool',
            'height' => 'code', 'width' => 'code', 'colorScheme' => 'list:code'),
        'koolreport\\widgets\\koolphp\\Table' => array('paging' => 'paging', 'showHeader' => 'bool',
            'removeDuplicate' => 'list:column', 'headers' => 'headers'),
        'koolreport\\datagrid\\DataTables' => array('plugins' => 'list:plugin', 'rowspan' => 'list:column'),
        'koolreport\\widgets\\koolphp\\Card' => array('value' => 'column', 'baseValue' => 'column', 'format' => 'cardFormat'),
        'koolreport\\amazing\\' => array('value' => 'column', 'baseValue' => 'column', 'format' => 'cardFormat'),
        'koolreport\\pivot\\widgets\\' => array('rowDimension' => 'code', 'columnDimension' => 'code',
            'measures' => 'list:code', 'rowCollapseLevels' => 'list:int', 'columnCollapseLevels' => 'list:int',
            'totalName' => 'text', 'grandTotalName' => 'text', 'hideTotalRow' => 'bool', 'hideTotalColumn' => 'bool',
            'hideSubtotalRow' => 'bool', 'hideSubtotalColumn' => 'bool', 'headerMap' => 'textMap'),
        // Charts that take their points as column lists, x column, y column (and size): [["height", "weight", "smokers"]];
        // Chart.js lets each list end with the dataset's options
        'koolreport\\chartjs\\BubbleChart' => array('series' => 'series:options', 'scale' => 'number'),
        'koolreport\\chartjs\\ScatterChart' => array('series' => 'series:options'),
        'koolreport\\d3\\ScatterChart' => array('series' => 'series'),
    );
    /**
     * Strict mode: the DataTables plugins a spec may load by name (DataTables also takes .js and .css file paths)
     */
    const DATATABLES_PLUGINS = array('AutoFill', 'Buttons', 'ColReorder', 'FixedColumns', 'FixedHeader', 'KeyTable',
        'Responsive', 'RowGroup', 'RowReorder', 'RowsGroup', 'Scroller', 'SearchPanes', 'Select');

    /**
     * Strict mode: the column settings a spec may give ("format" is an expression, checked as one)
     */
    const STRICT_COLUMN_SETTINGS = array('label' => 'text', 'type' => 'code', 'decimals' => 'int',
        'prefix' => 'code', 'suffix' => 'code', 'decPoint' => 'code', 'thousandSep' => 'code', 'format' => 'expression',
        'footer' => 'code', 'footerText' => 'text', 'cssStyle' => 'style');

    /**
     * Strict mode: column settings some widgets add (prefix => settings), as STRICT_SETTINGS: ApexCharts makes one
     * series of several columns, {"range": {"combination": ["low", "high"]}}
     */
    const STRICT_COLUMN_SETTINGS_FOR = array(
        'koolreport\\apexcharts\\' => array('combination' => 'list:code'),
    );

    /**
     * Strict mode: the settings and column settings a widget class may take, with the kind of value each takes
     * (from STRICT_SETTINGS, STRICT_COLUMN_SETTINGS and STRICT_COLUMN_SETTINGS_FOR)
     *
     * @param string $class A widget class
     *
     * @return array array("settings" => name => kind, "columns" => name => kind)
     */
    public static function strictSettings($class)
    {
        $settings = array();
        foreach (static::STRICT_SETTINGS as $prefix => $more) {
            if (static::classMatches($class, $prefix)) {
                $settings += $more;
            }
        }
        $columns = static::STRICT_COLUMN_SETTINGS;
        foreach (static::STRICT_COLUMN_SETTINGS_FOR as $prefix => $more) {
            if (static::classMatches($class, $prefix)) {
                $columns += $more;
            }
        }
        return array("settings" => $settings, "columns" => $columns);
    }

    /**
     * Whether $class is $prefix, or in the namespace $prefix names (ending in a backslash); "*" is every class
     */
    public static function classMatches($class, $prefix)
    {
        return $prefix === "*" || $class === $prefix || substr($prefix, -1) === "\\" && strpos((string) $class, $prefix) === 0;
    }

    /**
     * Widget name prefixes: "google.PieChart" => koolreport\widgets\google\PieChart
     */
    public static $widgetPrefixes = Vocabulary::WIDGET_PREFIXES;

    /**
     * Bare widget names
     */
    public static $widgetNames = Vocabulary::WIDGET_NAMES;

    /**
     * Pipeline steps: step name => process class
     */
    public static $steps = Vocabulary::STEPS;

    /**
     * Join types and their process
     */
    public static $joins = Vocabulary::JOINS;

    public static $cases = Vocabulary::CASES;

    public static $timeBuckets = Vocabulary::TIME_BUCKETS;
    public static $filterOperators = Vocabulary::FILTER_OPERATORS;
    public static $aggregates = Vocabulary::AGGREGATES;
    /**
     * Export formats and their names on download links: csv built in, xlsx with KoolReport Pro (koolreport/excel)
     */
    public static $exportFormats = Vocabulary::EXPORT_FORMATS;

    /**
     * Whether a widget prints its "title" setting as HTML (cards, drill-down panels), so a param value put
     * into it must be escaped; charts pass the title to their library as text
     *
     * @param string $class Fully qualified widget class
     *
     * @return bool
     */
    public static function titleIsHtml($class)
    {
        $class = ltrim((string)$class, "\\");
        foreach (array("koolreport\\widgets\\koolphp\\", "koolreport\\amazing\\", "koolreport\\drilldown\\") as $ns) {
            if (strpos($class, $ns) === 0) {
                return true;
            }
        }
        return false;
    }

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
        $keys = array_values(array_diff(array_keys($step), array("note", "id")));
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
        case "shuffle":
        case "transpose":
        case "typeAssure":
            return array();
        case "columnsSort":
            return array("{name}" => $p);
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
     * The KoolReport process class of a built-in step: the "transpose" step is Transpose, or Transpose2 when its
     * value is "firstColumn"
     *
     * @param string $name The step name
     * @param mixed  $p    Its settings
     *
     * @return string class name
     */
    public static function stepClass($name, $p)
    {
        if ($name === "transpose" && $p === "firstColumn") {
            return "koolreport\\processes\\Transpose2";
        }
        return static::$steps[$name];
    }

    /**
     * The columns a group step keeps: its "by" columns, then the aggregated ones in the order given. KoolReport's
     * Group keeps every column (a column it does not aggregate holds the group's first value), so the report and
     * the ejected code pipe an OnlyColumn after it: a spec's group shows only what it means.
     *
     * @param array $p The group step's settings
     *
     * @return array list of column names
     */
    public static function groupColumns($p)
    {
        $columns = array();
        foreach (is_array($p) ? $p : array() as $key => $value) {
            if (in_array($key, array("by", "sum", "count", "avg", "min", "max"), true)) {
                $columns = array_merge($columns, array_map("strval", (array)$value));
            }
        }
        $by = isset($p["by"]) ? array_map("strval", (array)$p["by"]) : array();
        return array_values(array_unique(array_merge($by, $columns)));
    }

    /**
     * The data stores a store reads its rows from: the two sides of a "join", the store named by "from"; none for a
     * store with its own source. Names that are not text are left out.
     *
     * @param mixed $def A store's definition
     *
     * @return array list of store names
     */
    public static function storeInputs($def)
    {
        $out = array();
        if (!is_array($def)) {
            return $out;
        }
        if (isset($def["join"]) && is_array($def["join"])) {
            foreach (array("left", "right") as $side) {
                if (isset($def["join"][$side]) && is_string($def["join"][$side])) {
                    $out[] = $def["join"][$side];
                }
            }
        }
        if (isset($def["from"]) && is_string($def["from"])) {
            $out[] = $def["from"];
        }
        return $out;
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

    /**
     * The layout's nodes in order, those of a row in its place, each with the row's "when" merged into its own (a
     * node may not name a param its row's "when" names, so nothing is lost). Rows themselves are left out: they
     * show nothing but their nodes.
     *
     * @param mixed  $layout The spec's "layout" (or an export's)
     * @param string $path   Where it is in the spec
     *
     * @return array path ("layout[1]", "layout[2].row[0]") => node
     */
    public static function layoutNodes($layout, $path = "layout")
    {
        $nodes = array();
        foreach (is_array($layout) ? $layout : array() as $i => $node) {
            if (!is_array($node) || !isset($node["row"]) || !is_array($node["row"])) {
                $nodes["{$path}[$i]"] = $node;
                continue;
            }
            foreach ($node["row"] as $j => $child) {
                if (is_array($child) && isset($node["when"]) && is_array($node["when"])) {
                    $child["when"] = $node["when"] + (isset($child["when"]) && is_array($child["when"]) ? $child["when"] : array());
                }
                $nodes["{$path}[$i].row[$j]"] = $child;
            }
        }
        return $nodes;
    }

    /**
     * The width of each node of a row in twelfths: its "span", or a share of what the others leave
     *
     * @param array $row The row's nodes
     *
     * @return array list of spans, 1-12
     */
    public static function rowSpans($row)
    {
        $left = 12;
        $free = 0;
        foreach ($row as $node) {
            if (is_array($node) && isset($node["span"]) && is_int($node["span"])) {
                $left -= $node["span"];
            } else {
                $free++;
            }
        }
        $spans = array();
        $share = $free ? intdiv(max($left, 0), $free) : 0;
        $extra = $free ? max($left, 0) % $free : 0;
        foreach ($row as $node) {
            if (is_array($node) && isset($node["span"]) && is_int($node["span"])) {
                $spans[] = $node["span"];
            } else {
                $spans[] = max(1, $share + ($extra-- > 0 ? 1 : 0));
            }
        }
        return $spans;
    }

    /**
     * The spec without its "x-" keys: data for editors and other tools (a note, a position, a collapsed state),
     * which the runtime, the validator, the explanation and eject ignore. They are taken from the spec's own
     * objects (the top level, about, params, stores, steps, nodes, drill, column settings), never from maps
     * keyed by names (store, param and column names, renames, rows) or from what goes to a chart library
     * ("options"), where a key is data.
     *
     * @param mixed $spec A decoded spec
     *
     * @return mixed The same spec without "x-" keys (anything that is not an object comes back unchanged)
     */
    public static function withoutEditorKeys($spec)
    {
        $spec = static::dropEditorKeys($spec);
        if (!is_array($spec)) {
            return $spec;
        }
        foreach (array("about", "params", "data", "layout", "exports") as $part) {
            if (!isset($spec[$part]) || !is_array($spec[$part])) {
                continue;
            }
            if ($part === "about") {
                $spec[$part] = static::dropEditorKeys($spec[$part]);
                continue;
            }
            foreach ($spec[$part] as $name => $item) {
                if ($part === "params") {
                    $item = static::dropEditorKeys($item);
                    if (is_array($item) && isset($item["options"]) && is_array($item["options"])) {
                        $item["options"] = static::dropEditorKeys($item["options"]);   // {"data", "label", "value"}
                        foreach ($item["options"] as $k => $choice) {
                            if (is_int($k)) {
                                $item["options"][$k] = static::dropEditorKeys($choice);   // {"label", "value"}
                            }
                        }
                    }
                } elseif ($part === "data") {
                    $item = static::storeWithoutEditorKeys($item);
                } elseif ($part === "exports") {
                    $item = static::exportWithoutEditorKeys($item);
                } else {
                    $item = static::nodeWithoutEditorKeys($item);
                }
                $spec[$part][$name] = $item;
            }
        }
        return $spec;
    }

    protected static function storeWithoutEditorKeys($store)
    {
        $store = static::dropEditorKeys($store);
        if (!is_array($store)) {
            return $store;
        }
        if (isset($store["join"])) {
            $store["join"] = static::dropEditorKeys($store["join"]);
        }
        if (isset($store["steps"]) && is_array($store["steps"])) {
            foreach ($store["steps"] as $i => $step) {
                $step = static::dropEditorKeys($step);
                if (is_array($step) && isset($step["group"])) {
                    $step["group"] = static::dropEditorKeys($step["group"]);
                }
                foreach (array("numberBucket", "dateFormat") as $kind) {   // column => settings
                    if (is_array($step) && isset($step[$kind]) && is_array($step[$kind])) {
                        foreach ($step[$kind] as $col => $settings) {
                            $step[$kind][$col] = static::dropEditorKeys($settings);
                        }
                    }
                }
                $store["steps"][$i] = $step;
            }
        }
        return $store;
    }

    protected static function exportWithoutEditorKeys($export)
    {
        $export = static::dropEditorKeys($export);
        if (isset($export["layout"]) && is_array($export["layout"])) {
            $export["layout"] = array_map(function ($node) { return static::nodeWithoutEditorKeys($node); }, $export["layout"]);
        }
        if (isset($export["columns"]) && is_array($export["columns"])) {   // of a CSV: key => {"label"}
            $export["columns"] = array_map(function ($settings) { return static::dropEditorKeys($settings); }, $export["columns"]);
        }
        foreach (isset($export["sheets"]) && is_array($export["sheets"]) ? $export["sheets"] : array() as $i => $sheet) {
            $sheet = static::dropEditorKeys($sheet);
            foreach (is_array($sheet) && isset($sheet["blocks"]) && is_array($sheet["blocks"]) ? $sheet["blocks"] : array() as $j => $block) {
                $sheet["blocks"][$j] = static::nodeWithoutEditorKeys($block);
                if (is_array($block) && isset($block["header"])) {
                    $sheet["blocks"][$j]["header"] = static::dropEditorKeys($block["header"]);
                }
                foreach (is_array($block) && isset($block["figures"]) && is_array($block["figures"]) ? $block["figures"] : array() as $k => $figure) {
                    $figure = static::dropEditorKeys($figure);
                    if (is_array($figure) && isset($figure["format"])) {
                        $figure["format"] = static::dropEditorKeys($figure["format"]);
                    }
                    $sheet["blocks"][$j]["figures"][$k] = $figure;
                }
            }
            $export["sheets"][$i] = $sheet;
        }
        return $export;
    }

    protected static function nodeWithoutEditorKeys($node)
    {
        $node = static::dropEditorKeys($node);
        if (!is_array($node)) {
            return $node;
        }
        if (isset($node["drill"])) {
            $node["drill"] = static::dropEditorKeys($node["drill"]);
        }
        if (isset($node["row"]) && is_array($node["row"])) {
            foreach ($node["row"] as $j => $child) {
                $node["row"][$j] = static::nodeWithoutEditorKeys($child);
            }
        }
        if (isset($node["columns"]) && is_array($node["columns"])) {
            foreach ($node["columns"] as $col => $settings) {
                if (is_string($col)) {
                    $node["columns"][$col] = static::dropEditorKeys($settings);
                }
            }
        }
        return $node;
    }

    // An object's own "x-" keys; a list or a value comes back as it is
    protected static function dropEditorKeys($object)
    {
        if (!is_array($object)) {
            return $object;
        }
        foreach (array_keys($object) as $key) {
            if (is_string($key) && strncmp($key, "x-", 2) === 0) {
                unset($object[$key]);
            }
        }
        return $object;
    }
}
