<?php
/**
 * Validates a report spec before anything runs, and reports every problem at once with its
 * path in the spec, so an assistant (or a person) can fix them in one pass.
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 */

namespace koolreport\spec;


class Validator
{
    /**
     * What KoolReport writes into a page as JavaScript instead of text: at least all that Utility::looksLikeJs() takes for code (anything that
     * begins with "function" and ends with "}" or "()", or with "(" and has "=>"). The bare word "function" is a value
     */
    const SCRIPT = '/^[\s\x00\x0B]*(?!function\s*$)(function\b|function.*(\}|\(\))[\s\x00\x0B]*$|js:|javascript:|\(.*=>|[\w\s,]*=>)/is';


    protected $errors = array();
    protected $warnings = array();
    /**
     * Ids of layout nodes and steps: path ("layout[2]", "data.sales.steps[0]") => id; errors and warnings under
     * such a path name the id
     */
    protected $ids = array();
    /** "All matches nothing" warnings, decided once the layout is known: array(store, param, path, message) */
    protected $allWarnings = array();
    protected $spec;
    protected $paramDefs = array();
    protected $options;
    protected $classExists;
    protected $widgetOptions;

    /**
     * Validate a spec
     *
     * @param array         $spec        The decoded spec
     * @param array         $options     SpecReport options: dataSources, datasets, strict. Without them,
     *                                   source and dataset names are not checked.
     * @param callable|null $classExists How to check that a class exists (default: class_exists,
     *                                   with autoloading). The MCP server passes a static index.
     * @param callable|null $widgetOptions The options a widget class reads: function ($class) returning
     *                                   array(names, open[, verified types]) or null (default:
     *                                   WidgetOptions::of). The MCP server passes a lookup over the installed
     *                                   koolreport-options.json files.
     *
     * @return array List of array("path" => ..., "message" => ...); empty when valid
     */
    public static function validate($spec, $options = array(), $classExists = null, $widgetOptions = null)
    {
        $result = static::check($spec, $options, $classExists, $widgetOptions);
        return $result["errors"];
    }

    /**
     * Validate a spec, with warnings: things that run but are probably not what was meant
     *
     * @param array         $spec        The decoded spec
     * @param array         $options     As for validate()
     * @param callable|null $classExists As for validate()
     * @param callable|null $widgetOptions As for validate()
     *
     * @return array array("errors" => list, "warnings" => list), each of array("path", "message")
     */
    public static function check($spec, $options = array(), $classExists = null, $widgetOptions = null)
    {
        $v = new static();
        $v->spec = Registry::withoutEditorKeys($spec);
        $v->options = $options;
        $v->classExists = $classExists ?: function ($class, $base = null) {
            return class_exists($class) && ($base === null || is_a($class, $base, true));
        };
        $v->widgetOptions = $widgetOptions ?: array("koolreport\\spec\\WidgetOptions", "of");
        $v->run();
        return array("errors" => $v->errors, "warnings" => $v->warnings);
    }

    /**
     * @throws SpecException When the spec is not valid
     */
    public static function assertValid($spec, $options = array())
    {
        $errors = static::validate($spec, $options);
        if ($errors) {
            throw new SpecException($errors);
        }
    }

    /**
     * The data sources a spec names that are not among the given ones. SpecReport runs this once
     * the report's settings are final (after traits such as koolreport\\laravel\\Friendship
     * added their sources), so the names are checked against everything the report really has.
     *
     * @param array $spec    The spec
     * @param array $sources Names of the configured data sources
     *
     * @return array List of array("path" => ..., "message" => ...)
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function checkSourceNames($spec, $sources)
    {
        $errors = array();
        foreach (isset($spec["data"]) && is_array($spec["data"]) ? $spec["data"] : array() as $store => $def) {
            if (is_array($def) && isset($def["source"]) && is_string($def["source"]) && !in_array($def["source"], $sources, true)) {
                $errors[] = array("path" => "data.$store.source", "message" => "unknown data source \"{$def["source"]}\"; configured: " . implode(", ", $sources));
            }
        }
        return $errors;
    }

    protected function error($path, $message)
    {
        $this->errors[] = $this->entry($path, $message);
    }

    protected function warning($path, $message)
    {
        $this->warnings[] = $this->entry($path, $message);
    }

    // array("path", "message"), with "id" when the path is in a node or step that has one
    protected function entry($path, $message)
    {
        $entry = array("path" => $path, "message" => $message);
        $best = "";
        foreach ($this->ids as $prefix => $id) {
            if (strlen($prefix) > strlen($best) && strpos($path, $prefix) === 0
                && in_array(substr($path, strlen($prefix), 1), array("", ".", "["), true)) {
                $best = $prefix;
            }
        }
        if ($best !== "") {
            $entry["id"] = $this->ids[$best];
        }
        return $entry;
    }

    /**
     * The ids of layout nodes and steps: each a name, unique in the spec
     */
    protected function collectIds($spec)
    {
        $found = array();
        foreach (Exports::layouts($spec) as $path => $layout) {
            foreach (is_array($layout) ? $layout : array() as $i => $node) {
                if (is_array($node) && array_key_exists("id", $node)) {
                    $found["{$path}[$i]"] = $node["id"];
                }
                foreach (is_array($node) && isset($node["row"]) && is_array($node["row"]) ? $node["row"] : array() as $j => $child) {
                    if (is_array($child) && array_key_exists("id", $child)) {
                        $found["{$path}[$i].row[$j]"] = $child["id"];
                    }
                }
            }
        }
        foreach (Exports::sheets($spec) as $path => $sheet) {
            if (is_array($sheet) && array_key_exists("id", $sheet)) {
                $found[$path] = $sheet["id"];
            }
            foreach (is_array($sheet) && isset($sheet["layout"]) && is_array($sheet["layout"]) ? $sheet["layout"] : array() as $j => $block) {
                if (is_array($block) && array_key_exists("id", $block)) {
                    $found["$path.layout[$j]"] = $block["id"];
                }
            }
        }
        foreach (isset($spec["data"]) && is_array($spec["data"]) ? $spec["data"] : array() as $store => $def) {
            foreach (is_array($def) && isset($def["steps"]) && is_array($def["steps"]) ? $def["steps"] : array() as $i => $step) {
                if (is_array($step) && array_key_exists("id", $step)) {
                    $found["data.$store.steps[$i]"] = $step["id"];
                }
            }
        }
        $first = array();
        foreach ($found as $path => $id) {
            if (!is_string($id) || !preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', $id)) {
                $this->error("$path.id", "an id is a name: letters, digits, _ and -, starting with a letter (at most 64)");
            } elseif (isset($first[$id])) {
                $this->error("$path.id", "the id \"$id\" is already used at {$first[$id]}; ids are unique in the spec");
            } else {
                $first[$id] = $path;
                $this->ids[$path] = $id;
            }
        }
    }

    protected function isList($v)
    {
        return is_array($v) && ($v === array() || array_keys($v) === range(0, count($v) - 1));
    }

    protected function isObject($v)
    {
        return is_array($v) && !$this->isList($v);
    }

    protected function strict()
    {
        return !empty($this->options["strict"]);
    }

    /**
     * Names the developer registered in PHP: option "extensions" => array(kind => array(name => ...))
     *
     * @param string $kind "steps", "functions" or "layout"
     *
     * @return array
     */
    protected function extensionNames($kind)
    {
        $ext = isset($this->options["extensions"][$kind]) && is_array($this->options["extensions"][$kind]) ? $this->options["extensions"][$kind] : array();
        return array_map("strval", array_keys($ext));
    }

    /**
     * The registrations themselves: names that would be shadowed or that a spec cannot write
     */
    protected function checkExtensions()
    {
        $builtIn = array(
            "steps" => array_keys(Registry::$steps),
            "functions" => Expression::functionNames(),
            "layout" => array(),
        );
        foreach ($builtIn as $kind => $taken) {
            foreach ($this->extensionNames($kind) as $name) {
                $path = "options.extensions.$kind.$name";
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
                    $this->error($path, "names are letters, digits and _");
                } elseif (in_array($kind === "functions" ? strtolower($name) : $name, $taken, true)) {
                    $this->error($path, "is built in; choose another name");
                } elseif ($kind === "steps") {
                    $impl = $this->options["extensions"]["steps"][$name];
                    if (!is_callable($impl) && !(is_string($impl) && call_user_func($this->classExists, $impl, "koolreport\\core\\Process"))) {
                        $this->error($path, "must be a Process class name or a function(\$settings, \$report) returning a Process");
                    }
                } elseif (!is_callable($this->options["extensions"][$kind][$name])) {
                    $this->error($path, "must be a function");
                }
            }
        }
    }

    protected function run()
    {
        $spec = $this->spec;
        $this->checkExtensions();
        if (!$this->isObject($spec)) {
            $this->error("", "the spec must be a JSON object with \"data\" and \"layout\"");
            return;
        }
        $this->checkKeys("", $spec, Vocabulary::TOP_KEYS);
        $this->collectIds($spec);
        if (isset($spec["version"]) && !in_array($spec["version"], Vocabulary::VERSIONS, true)) {
            $this->error("version", "this runtime reads spec versions " . implode(" and ", Vocabulary::VERSIONS));
        }
        if (isset($spec["title"]) && !is_string($spec["title"])) {
            $this->error("title", "must be a string");
        }
        if (isset($spec["about"])) {
            $this->checkAbout($spec["about"]);
        }
        $params = isset($spec["params"]) ? $spec["params"] : array();
        if (!is_array($params) || ($params && !$this->isObject($params))) {
            $this->error("params", "must be an object: name => {\"type\": ..., \"default\": ...}");
            $params = array();
        }
        $data = isset($spec["data"]) ? $spec["data"] : null;
        if (!$this->isObject($data)) {
            $this->error("data", "required: an object of data store name => definition");
            $data = array();
        }
        $this->checkParams($params, $data);
        foreach ($data as $store => $def) {
            $this->checkStore("data.$store", $store, $def, $data);
        }
        $this->checkJoinCycles($data);
        $this->checkChoiceDependencies($data);
        $layout = isset($spec["layout"]) ? $spec["layout"] : null;
        if (!$this->isList($layout) || !$layout) {
            $this->error("layout", "required: a list of widgets, headings and texts");
            $layout = array();
        }
        $inForm = array();
        foreach ($layout as $i => $node) {
            if (is_array($node) && array_key_exists("row", $node)) {
                $this->checkRow("layout[$i]", $node, $data, $inForm);
            } else {
                $this->checkLayoutNode("layout[$i]", $node, $data, $inForm, null);
            }
        }
        $readers = array_key_exists("exports", $spec) ? $this->checkExports($spec["exports"], $data, $layout) : array();
        $this->decideAllWarnings($data, array_merge(array_values(Registry::layoutNodes($layout)), $readers));
        $this->checkInputsAsColumns($data, $layout, isset($spec["exports"]) && is_array($spec["exports"]) ? $spec["exports"] : array());
        // Columns known without running (inline rows, declared dataset columns, the stores they feed): a step reading
        // a column that is not there, a chart given one column. Only on a spec with no errors, which it can read.
        if (!$this->errors) {
            foreach (Columns::problems($spec, Columns::known($spec, $this->options)) as $p) {
                $this->warning($p["path"], $p["message"]);
            }
        }
    }

    /**
     * "@dim" where a column is named: an input gives a value and does not choose a column, so the report would run on a
     * column that is not there (a "group" by it gives one row). An error for a declared input, unless the data is known to
     * have a column of that very name; a new column may not take such a name. Any other "@name" is taken as a column's
     * name (data made from XML has them), with a warning where the columns are not known.
     */
    protected function checkInputsAsColumns($data, $layout, $exports)
    {
        $functions = $this->extensionNames("functions");
        $extensions = $this->extensionNames("steps");
        $found = array();   // list of array(path, name, new, stores, the number of steps before it, or null for all)
        $add = function ($path, $names, $stores, $steps = null) use (&$found) {
            foreach ($names as $n) {
                if (is_string($n[1]) && $this->inputNamed($n[1]) !== null) {
                    $found[] = array($path . $n[0], $n[1], $n[2], $stores, $steps);
                }
            }
        };
        foreach ($data as $store => $def) {
            foreach (isset($def["steps"]) && is_array($def["steps"]) ? array_values($def["steps"]) : array() as $i => $step) {
                if (is_array($step) && !in_array(Registry::stepName($step), $extensions, true)) {
                    $add("data.$store.steps[$i].", Columns::names($step, $functions), array($store), $i);
                }
            }
            foreach (isset($def["join"]["on"]) && is_array($def["join"]["on"]) ? $def["join"]["on"] : array() as $left => $right) {
                $add("data.$store.join.on.$left", array(array("", (string)$left, false)), array(isset($def["join"]["left"]) ? $def["join"]["left"] : null));
                $add("data.$store.join.on.$left", array(array("", $right, false)), array(isset($def["join"]["right"]) ? $def["join"]["right"] : null));
            }
        }
        foreach ($this->paramDefs as $name => $def) {
            foreach (array("value", "label") as $key) {
                if (isset($def["options"]["data"], $def["options"][$key])) {
                    $add("params.$name.options.$key", array(array("", $def["options"][$key], false)), array($def["options"]["data"]));
                }
            }
        }
        $nodes = Registry::layoutNodes($layout);
        foreach ($exports as $name => $export) {
            if (isset($export["layout"])) {
                $nodes += Registry::layoutNodes($export["layout"], "exports.$name.layout");
            }
            if (isset($export["type"]) && is_string($export["type"]) && isset(Vocabulary::EXPORT_TYPES[$export["type"]]) && Exports::isData($export)) {
                $nodes["exports.$name"] = $export;
            }
            foreach (isset($export["sheets"]) && is_array($export["sheets"]) ? $export["sheets"] : array() as $i => $sheet) {
                foreach (isset($sheet["layout"]) && is_array($sheet["layout"]) ? $sheet["layout"] : array() as $j => $item) {
                    $path = "exports.$name.sheets[$i].layout[$j]";
                    $nodes[$path] = $item;
                    foreach (isset($item["figures"]) && is_array($item["figures"]) ? $item["figures"] : array() as $k => $figure) {
                        foreach (array("value", "baseValue") as $key) {
                            if (isset($figure[$key])) {
                                $add("$path.figures[$k].$key", array(array("", $figure[$key], false)), array(isset($figure["data"]) ? $figure["data"] : null));
                            }
                        }
                    }
                }
            }
        }
        foreach ($nodes as $path => $node) {
            if (is_array($node) && !isset($node["extension"])) {
                $add("$path.", Columns::namedBy($node, $functions), array(isset($node["data"]) ? $node["data"] : null));
            }
        }
        $known = $found ? Columns::known($this->spec, $this->options) : array();
        foreach ($found as $f) {
            list($path, $name, $new, list($store), $steps) = $f;
            $columns = array();
            if (is_string($store) && isset($known[$store])) {
                $columns = array_column($steps === null ? $known[$store]["columns"] : $known[$store]["stages"][$steps]["columns"], "name");
            }
            $input = $this->inputNamed($name);
            if (isset($this->paramDefs[$input])) {
                if ($new || !in_array($name, $columns, true)) {
                    $this->error($path, $this->inputAsColumn($name, preg_match('/steps\[\d+\]\.filter\[/', $path) ? "filter"
                        : (preg_match('/\.calculate\.|\.format$/', $path) && !$new ? "expression" : "")));
                }
            } elseif (!$new && !$columns) {
                $this->warning($path, "\"$name\" is read as the name of a column: \"$input\" is not an input of this report");
            }
        }
    }

    /**
     * The input a text written as a reference ("@dim", "@period.start") names, declared or not; null for other texts
     */
    protected function inputNamed($text)
    {
        return is_string($text) && preg_match('/^@([A-Za-z_][A-Za-z0-9_]*)(\.\w+)?$/D', $text, $m) ? $m[1] : null;
    }

    protected function inputAsColumn($name, $where = "")
    {
        $input = $this->inputNamed($name);
        $instead = array(
            "filter" => "name the column first, and put the input third as the value: [\"column\", \"=\", \"$name\"]",
            "expression" => "for its value write param('" . substr($name, 1) . "')",
            "" => "write the name of the column. An input gives a value: in a filter, a \"limit\", the \"params\" of a query or dataset, or as {" . $input . "} in a text",
        );
        return "\"$name\" is the input \"$input\", and an input cannot be used as a column here; " . $instead[$where];
    }

    /**
     * A layout node; $row is the "when" of the row it is in (array() when it has none), null outside a row
     */
    protected function checkLayoutNode($path, $node, $data, &$inForm, $row)
    {
        // "when", "id" and "span" may go on any node: checked here, then the node is checked without them
        if (is_array($node) && array_key_exists("when", $node)) {
            $this->checkWhen("$path.when", $node["when"]);
            if (is_array($row) && is_array($node["when"])) {
                foreach (array_intersect_key($node["when"], $row) as $param => $condition) {
                    $this->error("$path.when.$param", "the row's \"when\" already names \"$param\"; put the condition on the row or on its nodes, not both");
                }
            }
            unset($node["when"]);
        }
        if (is_array($node) && array_key_exists("span", $node)) {
            if ($row === null) {
                $this->error("$path.span", "only a node in a row has a span; put the node in a {\"row\": [...]}");
            } elseif (!is_int($node["span"]) || $node["span"] < 1 || $node["span"] > 12) {
                $this->error("$path.span", "a whole number from 1 to 12: the node's width in twelfths of the row");
            }
            unset($node["span"]);
        }
        if (is_array($node)) {
            unset($node["id"]);   // checked by collectIds
            $node = $this->checkOnPaper($path, $node, $row !== null);
        }
        if (is_array($node) && isset($node["note"]) && !is_string($node["note"])) {
            $this->error("$path.note", "must be a text");
        }
        if (is_array($node) && array_key_exists("row", $node)) {
            $this->error("$path.row", "a row holds nodes, not rows");
        } elseif (is_array($node) && array_key_exists("form", $node)) {
            $this->checkForm($path, $node, $inForm);
        } elseif (is_array($node) && array_key_exists("breadcrumb", $node)) {
            $this->checkBreadcrumb($path, $node);
        } elseif (is_array($node) && array_key_exists("export", $node)) {
            $this->checkExport($path, $node, array_keys($data));
        } else {
            $this->checkNode($path, $node, array_keys($data));
            $this->checkPivotSource($path, $node, $data);
        }
    }

    /**
     * A PivotTable reads what a pivot step made: on any other store it fails in PHP. Its own settings
     * (rowDimension, measures...) only choose how that result is shown. The other way round, a pivot
     * step's result is an index other widgets cannot read: a cube step gives one column per value.
     */
    protected function checkPivotSource($path, $node, $data)
    {
        if (!is_array($node) || !isset($node["widget"], $node["data"]) || !is_string($node["data"]) || !isset($data[$node["data"]])) {
            return;
        }
        $class = Registry::widgetClass($node["widget"]);
        $pivotWidget = in_array($class, array("koolreport\\pivot\\widgets\\PivotTable", "koolreport\\pivot\\widgets\\PivotMatrix"), true);
        $steps = isset($data[$node["data"]]["steps"]) && is_array($data[$node["data"]]["steps"]) ? $data[$node["data"]]["steps"] : array();
        $last = $steps ? end($steps) : null;
        $pivoted = is_array($last) && array_key_exists("pivot", $last);
        $anyPivot = false;
        foreach ($steps as $step) {
            $anyPivot = $anyPivot || (is_array($step) && array_key_exists("pivot", $step));
        }
        if ($class !== null && !$pivotWidget && $anyPivot) {
            $this->error("$path.data", "\"" . $node["data"] . "\" has a \"pivot\" step, whose result only a PivotTable can show. For a "
                . "table or chart with one column per value, use {\"cube\": {\"row\": column, \"column\": column, \"sum\": column}} instead");
        }
        if ($pivotWidget && $pivoted) {
            $this->checkPivotNames($path, $node, $last["pivot"]);
        }
        if ($pivotWidget && !$pivoted) {
            $this->error("$path.data", "a PivotTable shows a store whose last step is \"pivot\" (rows, columns, aggregates); \""
                . $node["data"] . "\" has none. Add {\"pivot\": {\"rows\": [...], \"columns\": [...], \"aggregates\": {\"sum\": [...]}}}, or show it with a Table");
        }
    }

    /**
     * The measures and dimensions a PivotTable names, against those its pivot step makes: a wrong name
     * is no error in koolreport/pivot, it shows "-" in every cell, or the total alone
     */
    protected function checkPivotNames($path, $node, $pivot)
    {
        foreach (array("rowDimension", "columnDimension") as $key) {
            if (isset($node[$key]) && is_string($node[$key]) && !in_array($node[$key], array("row", "column"), true)) {
                $this->error("$path.$key", "must be \"row\" or \"column\": the \"rows\" or the \"columns\" of the pivot step, not the name of a column");
            }
        }
        $made = array();
        foreach (is_array($pivot) && isset($pivot["aggregates"]) && is_array($pivot["aggregates"]) ? $pivot["aggregates"] : array() as $operator => $columns) {
            foreach (is_string($columns) ? explode(",", $columns) : (is_array($columns) ? $columns : array()) as $column) {
                if (is_string($column)) {
                    $made[] = trim($column) . " - " . trim(strtolower($operator));
                }
            }
        }
        if (!$made || !isset($node["measures"]) || !is_array($node["measures"])) {
            return;
        }
        foreach ($node["measures"] as $key => $measure) {
            // "amount - sum", or "amount - sum": {settings}
            $name = is_array($measure) ? $key : $measure;
            if (is_string($name) && !in_array($name, $made, true)) {
                $this->error("$path.measures" . (is_int($key) ? "[$key]" : ".$key"), "there is no measure \"$name\"; the pivot step of \"" . $node["data"]
                    . "\" makes: " . implode(", ", $made));
            }
        }
    }

    /**
     * {"row": [nodes], "when", "id", "note"}: nodes side by side
     */
    protected function checkRow($path, $node, $data, &$inForm)
    {
        $node = $this->checkOnPaper($path, $node, false);
        $this->checkKeys($path, $node, array("row", "when", "id", "note"));
        if (isset($node["note"]) && !is_string($node["note"])) {
            $this->error("$path.note", "must be a text");
        }
        $when = array();
        if (array_key_exists("when", $node)) {
            $this->checkWhen("$path.when", $node["when"]);
            $when = is_array($node["when"]) ? $node["when"] : array();
        }
        if (!$this->isList($node["row"]) || !$node["row"]) {
            $this->error("$path.row", "a list of the nodes to show side by side");
            return;
        }
        $given = 0;
        $free = 0;
        foreach ($node["row"] as $j => $child) {
            $this->checkLayoutNode("$path.row[$j]", $child, $data, $inForm, $when);
            if (is_array($child) && isset($child["span"]) && is_int($child["span"])) {
                $given += $child["span"];
            } else {
                $free++;
            }
        }
        if ($given > 12 || $given + $free > 12) {
            $this->error("$path.row", "the spans add up to more than 12" . ($free ? " (a node without a span takes at least 1)" : "") . "; a row is 12 twelfths wide");
        }
    }

    /**
     * Keep an "All matches nothing" warning unless the store is shown only when the param is set
     * (a drill level: under All it is hidden, so matching nothing is intended)
     */
    protected function decideAllWarnings($data, $layout)
    {
        foreach ($this->allWarnings as $w) {
            list($store, $param, $path, $message) = $w;
            $guarded = false;
            $used = false;
            foreach ($layout as $node) {
                if (is_array($node) && isset($node["data"]) && $node["data"] === $store) {
                    $used = true;
                    $guarded = isset($node["when"][$param]) && $node["when"][$param] === "set";
                    if (!$guarded) {
                        break;
                    }
                }
            }
            // a store that also feeds another store (a join, a "from") or a param's choices is not guarded by the layout
            foreach ($data as $def) {
                if (in_array($store, Registry::storeInputs($def), true)) {
                    $guarded = false;
                }
            }
            foreach ($this->paramDefs as $def) {
                if (isset($def["options"]["data"]) && $def["options"]["data"] === $store) {
                    $guarded = false;
                }
            }
            if (!$used || !$guarded) {
                $this->warning($path, $message);
            }
        }
    }

    /**
     * "exports": the files the report can be downloaded as
     *
     * @return array What they show of their own, as layout nodes that read data
     */
    protected function checkExports($exports, $data, $page)
    {
        if (!is_array($exports) || ($exports && !$this->isObject($exports))) {
            $this->error("exports", "must be an object of name => export: {\"pdf-1\": {\"type\": \"pdf\"}, \"excel-1\": {\"type\": \"xlsx\"}}");
            return array();
        }
        $readers = array();
        $paper = 0;
        $follow = 0;
        foreach ($exports as $name => $export) {
            $path = "exports.$name";
            if (!preg_match("/" . Vocabulary::EXPORT_NAME . "/D", $name)) {
                $this->error($path, "the name of an export is letters, digits, _ and -, starting with a letter (at most 64)");
                continue;
            }
            $type = is_array($export) && isset($export["type"]) ? $export["type"] : null;
            if (!is_string($type) || !isset(Vocabulary::EXPORT_TYPES[$type])) {
                $this->error(is_array($export) ? "$path.type" : $path, "an export is an object with a \"type\", one of: " . implode(", ", array_keys(Vocabulary::EXPORT_TYPES)));
                continue;
            }
            $this->checkKeys($path, $export, Vocabulary::EXPORT_KEYS[$type]);
            if (array_key_exists("title", $export) && (!is_string($export["title"]) || mb_strlen($export["title"], "UTF-8") > 100)) {
                $this->error("$path.title", "what the download is called: a text of at most 100 characters");
            }
            if (Exports::onPaper($export)) {
                $paper++;
                $this->checkPaper($path, $export);
                if (array_key_exists("layout", $export)) {
                    $readers = array_merge($readers, array_values(Registry::layoutNodes($this->checkExportLayout("$path.layout", $export["layout"], $data))));
                } else {
                    $follow++;
                }
            } elseif (Exports::isData($export)) {
                $readers = array_merge($readers, $this->checkDataFile($path, $export, $data));
            } elseif (array_key_exists("sheets", $export)) {
                $readers = array_merge($readers, $this->checkSheets("$path.sheets", $export["sheets"], $data));
            }
        }
        foreach ($paper && !$follow ? Registry::layoutNodes($page) : array() as $path => $node) {
            if (is_array($node) && isset($node["only"]) && $node["only"] === "print") {
                $this->warning("$path.only", "is shown nowhere: every PDF and picture in \"exports\" has a layout of its own, so an item only for them belongs there");
            }
        }
        return $readers;
    }

    /**
     * An export of the type csv or json. Returns what it reads, as a layout node.
     */
    protected function checkDataFile($path, $export, $data)
    {
        $store = isset($export["data"]) ? $export["data"] : null;
        $columns = isset($export["columns"]) ? $export["columns"] : null;
        if (!is_string($store) || !isset($data[$store])) {
            $this->error("$path.data", "required: the data store whose rows are the file; defined: " . implode(", ", array_keys($data)));
        }
        if (array_key_exists("columns", $export)) {
            $list = $this->isList($columns) && $columns && $columns === array_filter($columns, "is_string");
            $map = $export["type"] === "csv" && is_array($columns) && $columns && $this->isObject($columns);
            if (!$list && !$map) {
                $this->error("$path.columns", "must be a list of the data's columns: [\"month\", \"amount\"]" . ($export["type"] === "csv" ? ", or {\"amount\": {\"label\": \"Revenue\"}}" : ""));
                $columns = null;
            } elseif ($list && count(array_unique($columns)) < count($columns)) {
                $this->error("$path.columns", "names a column twice");
            }
            foreach ($map && !$list ? $columns : array() as $key => $settings) {
                if (!is_array($settings) || array_diff(array_keys($settings), array("label")) || (isset($settings["label"]) && !is_string($settings["label"]))) {
                    $this->error("$path.columns.$key", "takes a \"label\" only: {\"label\": \"Revenue\"}");
                }
            }
        }
        if (array_key_exists("delimiter", $export) && !in_array($export["delimiter"], Vocabulary::DELIMITERS, true)) {
            $this->error("$path.delimiter", "must be one of: " . implode(" ", array_map("json_encode", Vocabulary::DELIMITERS)));
        }
        if (array_key_exists("header", $export) && !is_bool($export["header"])) {
            $this->error("$path.header", "true or false");
        }
        return is_string($store) ? array(array("data" => $store)) : array();
    }

    /**
     * What a PDF or picture shows, when it does not follow the page. Returns the layout.
     */
    protected function checkExportLayout($at, $layout, $data)
    {
        if (!$this->isList($layout) || !$layout) {
            $this->error($at, "must be a list of widgets, headings, texts and rows: [{\"widget\": \"Table\", \"data\": \"orders\"}]; without \"layout\" the export follows the page");
            return array();
        }
        $inForm = array();
        foreach ($layout as $i => $node) {
            $nodes = array("{$at}[$i]" => $node);
            $row = is_array($node) && array_key_exists("row", $node);
            foreach ($row && is_array($node["row"]) ? $node["row"] : array() as $j => $child) {
                $nodes["{$at}[$i].row[$j]"] = $child;
            }
            foreach ($nodes as $path => $n) {
                foreach (array("form" => "a form", "export" => "download links", "breadcrumb" => "a breadcrumb") as $key => $what) {
                    if (is_array($n) && array_key_exists($key, $n)) {
                        $this->error("$path.$key", "$what is never printed: keep it in the page's \"layout\"");
                    }
                }
                if (is_array($n) && array_key_exists("only", $n)) {
                    $this->error("$path.only", "everything in an export's layout is on paper and nowhere else: leave \"only\" out");
                }
                if (is_array($n) && array_key_exists("drill", $n)) {
                    $this->error("$path.drill", "nothing can be clicked on paper: leave \"drill\" out");
                }
            }
            if ($row) {
                $this->checkRow("{$at}[$i]", $node, $data, $inForm);
            } else {
                $this->checkLayoutNode("{$at}[$i]", $node, $data, $inForm, null);
            }
        }
        return $layout;
    }

    /**
     * "pageBreak" and "only" of a node: how it behaves on paper. Returns the node without them.
     *
     * @param string $path  The node's path
     * @param array  $node  The node
     * @param bool   $inRow Whether it is inside a row
     *
     * @return array
     */
    protected function checkOnPaper($path, $node, $inRow)
    {
        $unprinted = null;
        foreach (array("form" => "a form", "export" => "download links", "breadcrumb" => "a breadcrumb") as $key => $what) {
            $unprinted = $unprinted === null && array_key_exists($key, $node) ? $what : $unprinted;
        }
        foreach (array("pageBreak", "only") as $key) {
            if (!array_key_exists($key, $node)) {
                continue;
            }
            if ($unprinted !== null) {
                $this->error("$path.$key", "$unprinted is never printed: leave \"$key\" out");
            } elseif ($key === "pageBreak" && $inRow) {
                $this->error("$path.pageBreak", "put it on the row: the nodes of a row are side by side on one page");
            } elseif ($key === "pageBreak" && !is_bool($node[$key])) {
                $this->error("$path.pageBreak", "true to start on a new page (or leave it out)");
            } elseif ($key === "only" && !in_array($node[$key], Vocabulary::ONLY, true)) {
                $this->error("$path.only", "\"screen\" or \"print\"; leave it out to show the item on both");
            }
            unset($node[$key]);
        }
        return $node;
    }

    /**
     * The paper of a PDF or picture
     */
    protected function checkPaper($path, $print)
    {
        foreach (array("paper" => Vocabulary::PAPERS, "orientation" => Vocabulary::ORIENTATIONS) as $key => $values) {
            if (array_key_exists($key, $print) && !in_array($print[$key], $values, true)) {
                $this->error("$path.$key", "must be one of: " . implode(", ", $values));
            }
        }
        if (array_key_exists("margin", $print) && (!is_string($print["margin"]) || !preg_match("/" . Vocabulary::MARGIN_PATTERN . "/D", $print["margin"]))) {
            $this->error("$path.margin", "a size in cm, mm or in, e.g. \"1.5cm\"");
        }
        foreach (array("header", "footer") as $key) {
            if (array_key_exists($key, $print) && !is_string($print[$key])) {
                $this->error("$path.$key", "must be a text, e.g. \"Page {page} of {pages}\"");
            } elseif (isset($print[$key])) {
                foreach (PrintMode::TOKENS as $token) {
                    if (isset($this->paramDefs[$token]) && strpos($print[$key], "{" . $token . "}") !== false) {
                        $this->warning("$path.$key", "{" . $token . "} is the " . ($token === "date" ? "day of printing" : ($token === "page" ? "page number" : "number of pages")) . " here, not the input \"$token\"");
                    }
                }
            }
        }
    }

    /**
     * The sheets of a workbook, made by hand
     *
     * @return array Its blocks (and the figures of its "figures" blocks), as layout nodes that read data
     */
    protected function checkSheets($at, $sheets, $data)
    {
        if (!$this->isList($sheets) || !$sheets) {
            $this->error($at, "must be a list of sheets: [{\"name\": \"Sales\", \"layout\": [{\"widget\": \"Table\", \"data\": \"orders\"}]}]; without \"sheets\" the workbook follows the page");
            return array();
        }
        $names = array("chart_data" => true, "history" => true);   // koolreport/excel's own sheet, and a name Excel keeps for itself
        $readers = array();
        foreach ($sheets as $i => $sheet) {
            $path = "{$at}[$i]";
            if (!$this->isObject($sheet)) {
                $this->error($path, "must be an object: {\"name\": \"Sales\", \"layout\": [...]}");
                continue;
            }
            if (array_key_exists("blocks", $sheet) && !array_key_exists("layout", $sheet)) {
                $this->error("$path.blocks", "is called \"layout\": {\"name\": \"Sales\", \"layout\": [...]}");
                continue;
            }
            $this->checkKeys($path, $sheet, array("name", "layout", "id"));
            $name = isset($sheet["name"]) ? $sheet["name"] : null;
            if (!is_string($name) || trim($name) === "" || mb_strlen($name, "UTF-8") > 31 || preg_match('/[\\\\\/?*:\[\]\x00-\x1F]|^\'|\'$/', $name)) {
                $this->error("$path.name", "the sheet's tab: a text of at most 31 characters without \\ / ? * : [ ], not starting or ending with '");
            } elseif (isset($names[mb_strtolower($name, "UTF-8")])) {
                $this->error("$path.name", "\"$name\" is " . ($names[mb_strtolower($name, "UTF-8")] === true ? "a name Excel does not allow here" : "already the name of another sheet"));
            } else {
                $names[mb_strtolower($name, "UTF-8")] = $path;
            }
            if (!isset($sheet["layout"]) || !$this->isList($sheet["layout"])) {
                $this->error("$path.layout", "required: a list of what the sheet shows ([] for nothing yet)");
                continue;
            }
            foreach ($sheet["layout"] as $j => $block) {
                $readers = array_merge($readers, $this->checkBlock("$path.layout[$j]", $block, $data));
            }
        }
        return $readers;
    }

    protected function checkBlock($path, $block, $data)
    {
        $kinds = array_intersect(array("text", "inputs", "figures", "widget"), is_array($block) ? array_keys($block) : array());
        if (count($kinds) !== 1) {
            $this->error($path, "must be one of {\"text\": ...}, {\"inputs\": [...]}, {\"figures\": [...]} or {\"widget\": ..., \"data\": ...}");
            return array();
        }
        $kind = reset($kinds);
        if ($kind === "widget") {
            if (!is_string($block["widget"]) || !isset(Vocabulary::EXCEL_WIDGETS[$block["widget"]])) {
                $this->error("$path.widget", "Excel draws: " . implode(", ", array_keys(Vocabulary::EXCEL_WIDGETS)));
                return array();
            }
            $kind = Vocabulary::EXCEL_WIDGETS[$block["widget"]];
        }
        $this->checkKeys($path, $block, Vocabulary::EXCEL_BLOCKS[$kind]);
        if (isset($block["when"])) {
            $this->checkWhen("$path.when", $block["when"]);
        }
        foreach (array("text", "title", "xAxisTitle", "yAxisTitle", "note", "totalName", "grandTotalName") as $key) {
            if (array_key_exists($key, $block) && !is_string($block[$key])) {
                $this->error("$path.$key", "must be a text");
            }
        }
        foreach ($block as $key => $value) {
            if (in_array($key, array("bold", "showFooter", "stacked", "showValues", "showDataHeaders"), true) || strpos($key, "hide") === 0) {
                if (!is_bool($value)) {
                    $this->error("$path.$key", "true or false");
                }
            }
        }
        $sizes = array("text" => array("size" => array(6, 72), "width" => array(1, 50)), "chart" => array("width" => array(2, 50), "height" => array(5, 100)), "table" => array("limit" => array(1, PHP_INT_MAX)));
        foreach (isset($sizes[$kind]) ? $sizes[$kind] : array() as $key => $range) {
            if (array_key_exists($key, $block) && (!is_int($block[$key]) || $block[$key] < $range[0] || $block[$key] > $range[1])) {
                $this->error("$path.$key", "a whole number" . ($range[1] === PHP_INT_MAX ? ", at least 1" : " from {$range[0]} to {$range[1]}"));
            }
        }
        foreach (array("place" => Vocabulary::EXCEL_PLACES, "legend" => Vocabulary::EXCEL_LEGENDS) as $key => $values) {
            if (array_key_exists($key, $block) && !in_array($block[$key], $values, true)) {
                $this->error("$path.$key", "must be one of: " . implode(", ", $values) . ($key === "place" ? "; leave it out for below everything" : ""));
            }
        }
        $this->checkColors($path, $block, array("color"));
        if (isset($block["header"])) {
            if (!is_array($block["header"]) || (isset($block["header"]["bold"]) && !is_bool($block["header"]["bold"]))) {
                $this->error("$path.header", "must be an object: {\"bold\": true, \"color\": \"#FFFFFF\", \"background\": \"#1F4E79\"}");
            } else {
                $this->checkKeys("$path.header", $block["header"], array("bold", "color", "background"));
                $this->checkColors("$path.header", $block["header"], array("color", "background"));
            }
        }
        if ($kind === "inputs") {
            if (!$this->isList($block["inputs"]) || !$block["inputs"]) {
                $this->error("$path.inputs", "must be a list of params, e.g. [\"year\"]");
            } else {
                foreach ($block["inputs"] as $k => $name) {
                    $this->declared("$path.inputs[$k]", $name);
                }
            }
        }
        if ($kind === "figures") {
            return $this->checkFigures($path, $block, $data);
        }
        if (!isset($block["widget"])) {
            return array();
        }
        $this->checkBlockData($path, $block, $data);
        if ($kind === "pivot") {
            foreach (array("rowDimension", "columnDimension") as $key) {
                if (isset($block[$key]) && !is_string($block[$key])) {
                    $this->error("$path.$key", "must be the name of a dimension");
                }
            }
            if (isset($block["measures"]) && (!$this->isList($block["measures"]) || count(array_filter($block["measures"], "is_string")) !== count($block["measures"]))) {
                $this->error("$path.measures", "must be a list, e.g. [\"amount - sum\"]");
            }
            // koolreport/pivot also takes PHP functions here: a spec gives data only
            foreach (array("headerMap" => null, "rowSort" => array("asc", "desc"), "columnSort" => array("asc", "desc")) as $key => $values) {
                $bad = isset($block[$key]) && (!is_array($block[$key]) || array_filter($block[$key], function ($v) use ($values) {
                    return !is_string($v) || ($values !== null && !in_array($v, $values, true));
                }));
                if ($bad) {
                    $this->error("$path.$key", $values === null ? "must be an object: {\"amount - sum\": \"Revenue\"}" : "must be an object: {\"amount - sum\": \"desc\"}");
                }
            }
            $this->checkPivotSource($path, array("widget" => "pivot." . $block["widget"]) + $block, $data);
        } else {
            $this->checkPivotSource($path, array("widget" => "Table") + $block, $data);
            $this->checkBlockColumns($path, $block, $kind);
        }
        return array($block);
    }

    protected function checkColors($path, $set, $keys)
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $set) && (!is_string($set[$key]) || !preg_match('/^#[0-9A-Fa-f]{6}$/D', $set[$key]))) {
                $this->error("$path.$key", "a color such as \"#1F4E79\"");
            }
        }
    }

    protected function checkBlockData($path, $block, $data)
    {
        if (!isset($block["data"]) || !is_string($block["data"]) || !array_key_exists($block["data"], $data)) {
            $this->error("$path.data", "must name a data store in \"data\"; defined: " . implode(", ", array_keys($data)));
        }
    }

    protected function checkFigures($path, $block, $data)
    {
        if (!$this->isList($block["figures"]) || !$block["figures"]) {
            $this->error("$path.figures", "must be a list: [{\"title\": \"Revenue\", \"data\": \"totals\", \"value\": \"amount\"}]");
            return array();
        }
        $readers = array();
        foreach ($block["figures"] as $k => $figure) {
            $at = "$path.figures[$k]";
            if (!$this->isObject($figure)) {
                $this->error($at, "must be an object: {\"title\": \"Revenue\", \"data\": \"totals\", \"value\": \"amount\"}");
                continue;
            }
            $this->checkKeys($at, $figure, Vocabulary::EXCEL_FIGURE_KEYS);
            if (isset($figure["title"]) && !is_string($figure["title"])) {
                $this->error("$at.title", "must be a text");
            }
            if (!isset($figure["value"])) {
                $this->error("$at.value", "required: a number, or a column of the data store");
            }
            $column = false;
            foreach (array("value", "baseValue") as $key) {
                $named = isset($figure[$key]) && is_string($figure[$key]) && !is_numeric($figure[$key]);
                $column = $column || $named;
                if (isset($figure[$key]) && !is_numeric($figure[$key]) && (!$named || $figure[$key] === "")) {
                    $this->error("$at.$key", "a number, or the name of a column of the data store (its first row is shown)");
                }
            }
            if ($column || isset($figure["data"])) {
                $this->checkBlockData($at, $figure, $data);
            }
            if (isset($figure["format"])) {
                if (!is_array($figure["format"])) {
                    $this->error("$at.format", "must be an object: {\"prefix\": \"$\", \"decimals\": 2}");
                } else {
                    $this->checkKeys("$at.format", $figure["format"], Vocabulary::EXCEL_FORMAT_KEYS);
                    $this->checkNumberSettings("$at.format", $figure["format"]);
                }
            }
            if (isset($figure["when"])) {
                $this->checkWhen("$at.when", $figure["when"]);
            }
            $readers[] = $figure + (isset($block["when"]) && is_array($block["when"]) ? array("when" => $block["when"]) : array());
        }
        return $readers;
    }

    protected function checkBlockColumns($path, $block, $kind)
    {
        if (isset($block["sorting"]) && (!$this->isObject($block["sorting"]) || array_diff(array_filter($block["sorting"], "is_scalar"), array("asc", "desc"))
            || count(array_filter($block["sorting"], "is_string")) !== count($block["sorting"]))) {
            $this->error("$path.sorting", "must be an object: {\"amount\": \"desc\"}");
        }
        if (!array_key_exists("columns", $block)) {
            return;
        }
        $columns = $block["columns"];
        if (!is_array($columns) || !$columns || ($this->isList($columns) && count(array_filter($columns, "is_string")) !== count($columns))) {
            $this->error("$path.columns", "must be a list of column names or an object of column => settings; leave it out for every column");
            return;
        }
        if ($kind === "chart" && count($columns) < 2) {
            $this->error("$path.columns", "a chart needs the column that names its points, then at least one of numbers");
        }
        foreach ($this->isList($columns) ? array() : $columns as $name => $settings) {
            if (!is_array($settings)) {
                $this->error("$path.columns.$name", "must be an object of settings ({} for none)");
                continue;
            }
            $this->checkKeys("$path.columns.$name", $settings, Vocabulary::EXCEL_COLUMN_KEYS);
            $this->checkNumberSettings("$path.columns.$name", $settings);
        }
    }

    protected function checkNumberSettings($path, $settings)
    {
        foreach (array_intersect_key($settings, array_flip(Vocabulary::EXCEL_COLUMN_KEYS)) as $key => $value) {
            if ($key === "decimals") {
                $ok = is_int($value) && $value >= 0 && $value <= 10;
                $what = "a whole number from 0 to 10";
            } elseif ($key === "width") {
                $ok = (is_int($value) || is_float($value)) && $value >= 1 && $value <= 255;
                $what = "a number of characters from 1 to 255";
            } elseif ($key === "footer") {
                $ok = is_string($value) && in_array(strtolower($value), Excel::FOOTERS, true);
                $what = "one of: " . implode(", ", Excel::FOOTERS);
            } else {
                $ok = is_string($value);
                $what = "must be a text";
            }
            if (!$ok) {
                $this->error("$path.$key", $what);
            }
        }
    }

    /**
     * "about": what the report is for, what its terms mean and what it assumes
     */
    protected function checkAbout($about)
    {
        $shape = "an object: {\"purpose\": text, \"request\": text, \"definitions\": {term: meaning}, \"assumptions\": [text, ...]}";
        if (!$this->isObject($about)) {
            $this->error("about", "must be $shape");
            return;
        }
        foreach ($about as $key => $value) {
            if ($key === "purpose" || $key === "request") {
                if (!is_string($value)) {
                    $this->error("about.$key", "must be a text");
                }
            } elseif ($key === "definitions") {
                if (!$this->isObject($value)) {
                    $this->error("about.definitions", "must be an object of term => meaning");
                } else {
                    foreach ($value as $term => $meaning) {
                        if (!is_string($meaning)) {
                            $this->error("about.definitions.$term", "must be a text");
                        }
                    }
                }
            } elseif ($key === "assumptions") {
                if (!$this->isList($value)) {
                    $this->error("about.assumptions", "must be a list of texts");
                } else {
                    foreach ($value as $i => $text) {
                        if (!is_string($text)) {
                            $this->error("about.assumptions[$i]", "must be a text");
                        }
                    }
                }
            } else {
                $this->error("about.$key", "unknown key; allowed: purpose, request, definitions, assumptions");
            }
        }
    }

    protected function checkParams($params, $data)
    {
        foreach ($params as $name => $def) {
            $path = "params.$name";
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
                $this->error($path, "param names are letters, digits and _");
                continue;
            }
            if (!$this->isObject($def) && $def !== array()) {
                $this->error($path, "must be an object such as {\"type\": \"integer\", \"default\": 2004}");
                continue;
            }
            $this->paramDefs[$name] = $def;
            $this->checkKeys($path, $def, Params::$keys);
            $type = Params::typeOf($def);
            if (!in_array($type, Params::$types, true)) {
                $this->error("$path.type", "must be one of " . implode(", ", Params::$types));
                continue;
            }
            if (isset($def["label"]) && !is_string($def["label"])) {
                $this->error("$path.label", "must be a string");
            }
            if (isset($def["note"]) && !is_string($def["note"])) {
                $this->error("$path.note", "must be a text");
            }
            if (isset($def["allowAll"]) && !is_bool($def["allowAll"])) {
                $this->error("$path.allowAll", "must be true or false");
            }
            if (isset($def["control"])) {
                $allowed = Form::$controls[$type];
                if (!in_array($def["control"], $allowed, true)) {
                    $this->error("$path.control", "for a $type param: " . implode(", ", $allowed));
                } elseif (in_array($def["control"], array("select", "radio", "checkboxes"), true) && !isset($def["options"])) {
                    $this->error("$path.control", "\"{$def["control"]}\" needs \"options\"");
                }
            }
            $dataOptions = false;
            if (isset($def["options"])) {
                $o = $def["options"];
                if (in_array($type, array("boolean", "date", "dateRange"), true)) {
                    $this->error("$path.options", "a $type param does not take options");
                } elseif ($this->isObject($o)) {
                    $dataOptions = true;
                    if (!isset($o["data"]) || !is_string($o["data"]) || !isset($data[$o["data"]])) {
                        $this->error("$path.options.data", "must name a data store in \"data\" that lists the choices");
                    }
                    if (!isset($o["value"]) || !is_string($o["value"])) {
                        $this->error("$path.options.value", "required: the column holding each choice's value");
                    }
                    if (isset($o["label"]) && !is_string($o["label"])) {
                        $this->error("$path.options.label", "must be the column holding each choice's label");
                    }
                    $this->checkKeys("$path.options", $o, Vocabulary::OPTION_KEYS);
                } elseif (!$this->isList($o) || !$o) {
                    $this->error("$path.options", "must be a list of choices, e.g. [5, 10, 20] or [{\"value\": \"S\", \"label\": \"Shipped\"}], or {\"data\": store, \"value\": column}");
                } else {
                    foreach ($o as $i => $option) {
                        if (is_array($option) ? !isset($option["value"]) || !is_scalar($option["value"]) : !is_scalar($option)) {
                            $this->error("$path.options[$i]", "must be a value, or {\"value\": ..., \"label\": ...}");
                        }
                    }
                }
            }
            if (isset($def["dependsOn"])) {
                if (!$dataOptions) {
                    $this->error("$path.dependsOn", "only for options from a data store: {\"options\": {\"data\": ..., \"value\": ...}}");
                } elseif (!$this->isList($def["dependsOn"]) || !$def["dependsOn"]) {
                    $this->error("$path.dependsOn", "must be a list of param names");
                } else {
                    foreach ($def["dependsOn"] as $i => $parent) {
                        if (!is_string($parent) || !isset($params[$parent]) || $parent === $name) {
                            $this->error("$path.dependsOn[$i]", "must name another declared param");
                        }
                    }
                }
            }
            foreach (array("min", "max") as $bound) {
                if (!isset($def[$bound])) {
                    continue;
                }
                if (in_array($type, array("number", "integer"), true)) {
                    if (!is_int($def[$bound]) && !is_float($def[$bound])) {
                        $this->error("$path.$bound", "must be a number");
                    }
                } elseif (in_array($type, array("date", "dateRange"), true)) {
                    $today = RelativeDate::today();
                    if (RelativeDate::day($def[$bound], $today) === null && RelativeDate::range($def[$bound], $today) === null) {
                        $this->error("$path.$bound", "must be a date \"YYYY-MM-DD\" or a relative date such as \"5 years ago\"");
                    }
                } else {
                    $this->error("$path.$bound", "only for number, integer, date and dateRange params");
                }
            }
            if (array_key_exists("default", $def)) {
                $this->checkDefault($path, $def);
            } elseif (in_array($type, array("number", "integer", "boolean", "date", "dateRange"), true) && empty($def["allowAll"])) {
                $this->warning("$path.default", "give this $type param a default, so the report shows something before anyone picks a value, e.g. " . $this->defaultExample($type));
            }
        }
        $this->checkDependsOnCycles($params);
    }

    protected function defaultExample($type)
    {
        $examples = array("number" => "0", "integer" => "10", "boolean" => "false", "date" => "\"today\"", "dateRange" => "\"last 12 months\"");
        return $examples[$type];
    }

    protected function checkDefault($path, $def)
    {
        $type = Params::typeOf($def);
        $default = $def["default"];
        if ($default === "all" && empty($def["allowAll"])) {
            $this->error("$path.default", "\"all\" needs \"allowAll\": true");
            return;
        }
        if ($default === null || (isset($def["options"]["data"]) && $default !== "all")) {
            return; // options from data: checked when the report runs
        }
        $probe = new Params(array());
        list($ok) = $probe->coerce($def, $default);
        if (!$ok) {
            $hints = array(
                "date" => "a date \"YYYY-MM-DD\" or a relative date: today, yesterday, \"7 days ago\", \"start of current month\"",
                "dateRange" => "a relative range such as \"last 12 months\", \"current quarter\", \"year to date\", or [\"YYYY-MM-DD\", \"YYYY-MM-DD\"]",
                "list" => "a list of values" . (isset($def["options"]) ? " from \"options\"" : ""),
            );
            $this->error("$path.default", "not a valid $type value" . (isset($def["options"]) && $type !== "list" ? " among \"options\"" : "")
                . (isset($def["min"]) || isset($def["max"]) ? " within min/max" : "")
                . (isset($hints[$type]) ? "; use " . $hints[$type] : ""));
        }
    }

    protected function checkDependsOnCycles($params)
    {
        list(, $cycle) = Registry::dependencyOrder(array_keys($params), function ($name) use ($params) {
            return isset($params[$name]["dependsOn"]) && is_array($params[$name]["dependsOn"]) ? $params[$name]["dependsOn"] : array();
        });
        if ($cycle !== null) {
            $this->error("params.$cycle.dependsOn", "params depend on each other in a cycle");
        }
    }

    /**
     * Check a "@param" reference; returns the param's declaration, or null after reporting why not
     *
     * @param string $path    Where it is
     * @param string $value   The reference
     * @param string $context "sql", "filter", "limit" or "expression"
     *
     * @return array|null
     */
    protected function checkReference($path, $value, $context)
    {
        $ref = Params::reference($value);
        if ($ref === null) {
            $this->error($path, "a param reference is \"@name\", or \"@name.start\" / \"@name.end\" for a dateRange, \"@name.all\" for a param with allowAll");
            return null;
        }
        list($name, $part) = $ref;
        if (!isset($this->paramDefs[$name])) {
            $this->error($path, "refers to the report param \"$name\", which is not declared in \"params\"");
            return null;
        }
        $def = $this->paramDefs[$name];
        $type = Params::typeOf($def);
        if (($part === "start" || $part === "end") && $type !== "dateRange") {
            $this->error($path, ".$part is only for dateRange params; \"$name\" is $type");
        } elseif ($part === "all" && empty($def["allowAll"])) {
            $this->error($path, ".all is only for params with \"allowAll\": true");
        } elseif ($part === null && $type === "dateRange" && $context === "sql") {
            $this->error($path, "a dateRange binds as two values: \"@$name.start\" and \"@$name.end\" (the end is inclusive, to 23:59:59)");
        } elseif ($part === null && $type === "dateRange" && $context === "expression") {
            $this->error($path, "a dateRange is two dates: use param('$name.start') or param('$name.end')");
        } elseif ($context === "limit" && ($part !== null || $type !== "integer")) {
            $this->error($path, "limit takes an integer param");
        }
        return $def;
    }

    protected function checkStore($path, $name, $def, $data)
    {
        if (is_array($def) && isset($def["note"]) && !is_string($def["note"])) {
            $this->error("$path.note", "must be a text");
        }
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            $this->error($path, "data store names are letters, digits and _");
        }
        if (!$this->isObject($def)) {
            $this->error($path, "must be an object with \"source\" (+ \"query\" or \"dataset\"), \"rows\", \"join\" or \"from\"");
            return;
        }
        $this->checkKeys($path, $def, Vocabulary::STORE_KEYS);
        $kinds = array_values(array_intersect(array("source", "dataset", "rows", "join", "from"), array_keys($def)));
        if (count($kinds) !== 1) {
            $this->error($path, "needs exactly one of \"source\" (with an optional \"query\"), \"dataset\", \"rows\", \"join\" or \"from\"");
        }
        if ($this->strict() && isset($def["source"])) {
            $this->error("$path.source", "strict mode allows registered datasets, rows, joins and \"from\" only, not data sources directly");
        }
        if ($this->strict()) {
            $this->checkStrictNames($path, $def);
        }
        if (isset($def["from"])) {
            if (!is_string($def["from"]) || !isset($data[$def["from"]])) {
                $this->error("$path.from", "must name another data store in \"data\"" . (is_string($def["from"]) && $data ? "; there are: " . implode(", ", array_keys($data)) : ""));
            } elseif ($def["from"] === $name) {
                $this->error("$path.from", "names this store itself; name the store whose rows it takes");
            }
        }
        if (isset($def["source"])) {
            $sources = isset($this->options["dataSources"]) ? array_keys($this->options["dataSources"]) : null;
            if (!is_string($def["source"])) {
                $this->error("$path.source", "must be the name of a data source configured in PHP");
            } elseif ($sources !== null && !in_array($def["source"], $sources, true)) {
                $this->error("$path.source", "unknown data source \"{$def["source"]}\"; configured: " . implode(", ", $sources));
            }
            if (isset($def["query"]) && (!is_string($def["query"]) || trim($def["query"]) === "")) {
                $this->error("$path.query", "must be an SQL string; put values in \"params\" as :name, never inside the SQL");
            }
        } elseif (isset($def["query"])) {
            $this->error("$path.query", "a query needs a \"source\"");
        }
        if (isset($def["dataset"])) {
            $datasets = isset($this->options["datasets"]) ? $this->options["datasets"] : null;
            if (!is_string($def["dataset"])) {
                $this->error("$path.dataset", "must be the name of a registered dataset");
            } elseif ($datasets !== null && !isset($datasets[$def["dataset"]])) {
                $this->error("$path.dataset", "unknown dataset \"{$def["dataset"]}\"; registered: " . ($datasets ? implode(", ", array_keys($datasets)) : "none"));
            } elseif ($datasets !== null && isset($def["params"]) && $this->isObject($def["params"])) {
                // A value the developer set on the dataset in PHP is fixed: it may scope the data (a tenant,
                // a user), so a spec, which an end user or an assistant may have written, cannot change it.
                $fixed = isset($datasets[$def["dataset"]]["params"]) && is_array($datasets[$def["dataset"]]["params"])
                    ? $datasets[$def["dataset"]]["params"] : array();
                foreach (array_keys($def["params"]) as $name) {
                    if (array_key_exists($name, $fixed)) {
                        $this->error("$path.params.$name", "is fixed by the dataset \"{$def["dataset"]}\" in PHP; a spec cannot change it");
                    }
                }
            }
        }
        if (isset($def["params"])) {
            if (!isset($def["query"]) && !isset($def["dataset"])) {
                $this->error("$path.params", "params bind values into a \"query\" or \"dataset\"");
            } elseif (!$this->isObject($def["params"])) {
                $this->error("$path.params", "must be an object: \":name\" => value or \"@param\"");
            } else {
                $this->checkBindings($path, $def);
            }
        }
        if (isset($def["rows"])) {
            if (!$this->isList($def["rows"]) || !$def["rows"]) {
                $this->error("$path.rows", "must be a non-empty list of objects, e.g. [{\"region\": \"North\", \"sales\": 120500}]");
            } else {
                foreach ($def["rows"] as $i => $row) {
                    if (!$this->isObject($row)) {
                        $this->error("$path.rows[$i]", "must be an object of column => value");
                    } elseif ($this->strict()) {
                        $this->checkNoMarkup("$path.rows[$i]", $row);
                    }
                }
            }
        }
        if (isset($def["join"])) {
            $j = $def["join"];
            if (!$this->isObject($j) || !isset($j["left"], $j["right"], $j["on"])) {
                $this->error("$path.join", "needs \"left\", \"right\" (data store names) and \"on\" ({\"leftColumn\": \"rightColumn\"})");
            } else {
                foreach (array("left", "right") as $side) {
                    if (!is_string($j[$side]) || !isset($data[$j[$side]])) {
                        $this->error("$path.join.$side", "must name another data store in \"data\"");
                    }
                }
                if (!$this->isObject($j["on"])) {
                    $this->error("$path.join.on", "must be an object: {\"leftColumn\": \"rightColumn\"}");
                }
                if (isset($j["type"]) && !isset(Registry::$joins[$j["type"]])) {
                    $this->error("$path.join.type", "must be one of " . implode(", ", array_keys(Registry::$joins)) . " (default inner)");
                }
            }
        }
        if (isset($def["steps"])) {
            if (!$this->isList($def["steps"])) {
                $this->error("$path.steps", "must be a list of steps, each an object with one key");
            } else {
                foreach ($def["steps"] as $i => $step) {
                    $this->checkStep("$path.steps[$i]", $step);
                }
            }
        }
    }

    protected function checkBindings($path, $def)
    {
        $refs = array();
        $lists = array();
        $names = array();
        foreach ($def["params"] as $key => $value) {
            if (!is_string($key) || ltrim($key, ":") === "") {
                $this->error("$path.params", "a binding needs a name, such as \":year\" for :year in the query");
                continue;
            }
            // the SQL names, with the leading ":" the spec may leave out
            $names[$key] = $key[0] === ":" ? $key : ":" . $key;
            if (!is_string($value) || strpos($value, "@") !== 0) {
                if (is_array($value)) {
                    $lists[] = $names[$key];
                }
                continue;
            }
            $param = $this->checkReference("$path.params.$key", $value, "sql");
            $ref = Params::reference($value);
            if ($param !== null) {
                $refs[$ref[0]][] = array($key, $ref[1]);
                if (isset($param["type"]) && $param["type"] === "list" && $ref[1] === null) {
                    $lists[] = $names[$key];
                }
            }
        }
        // KoolReport spreads a list param :x into :x_arr_1, :x_arr_2, ... by text replacement,
        // which also rewrites any other name that starts with ":x" (such as ":x_all").
        foreach ($lists as $list) {
            foreach ($names as $other) {
                if ($other !== $list && strpos($other, $list) === 0) {
                    $this->error("$path.params.$other", "\"$other\" starts with the list param \"$list\", which KoolReport expands by text replacement; rename one, e.g. \":all_" . ltrim($list, ":") . "\"");
                }
            }
        }
        // An "All" choice binds "": the SQL must accept it, or All matches nothing.
        $sql = isset($def["query"]) && is_string($def["query"]) ? $def["query"] : null;
        foreach ($refs as $name => $uses) {
            if (empty($this->paramDefs[$name]["allowAll"]) || $sql === null) {
                continue;
            }
            $parts = array();
            foreach ($uses as $use) {
                $parts[] = $use[1];
            }
            if (!in_array("all", $parts, true) && strpos($sql, "''") === false) {
                $key = $uses[0][0];
                $isList = isset($this->paramDefs[$name]["type"]) && $this->paramDefs[$name]["type"] === "list";
                $this->allWarnings[] = array(preg_replace('/^data\./', "", $path), $name, "$path.params.$key", "\"$name\" allows All, which binds an empty value, so a plain condition matches nothing; write it so All matches everything: "
                    . ($isList
                        ? "(:all_$name = 1 OR column IN (:$name)) with \":all_$name\": \"@$name.all\""
                        : "(:$name = '' OR column = :$name)"));
            }
        }
    }

    /**
     * A param whose choices come from a store that reads other params should depend on them, so
     * that changing those re-lists the choices
     */
    protected function checkChoiceDependencies($data)
    {
        foreach ($this->paramDefs as $name => $def) {
            if (!isset($def["options"]["data"]) || !is_string($def["options"]["data"]) || !isset($data[$def["options"]["data"]])) {
                continue;
            }
            $used = array();
            $collect = function ($value) use (&$collect, &$used) {
                if (is_array($value)) {
                    array_map($collect, $value);
                } elseif (($ref = Params::reference($value)) !== null) {
                    $used[$ref[0]] = true;
                }
            };
            // the store, and the stores it reads its rows from
            $seen = array();
            $stores = array($def["options"]["data"]);
            while ($stores) {
                $store = array_shift($stores);
                if (isset($seen[$store]) || !isset($data[$store])) {
                    continue;
                }
                $seen[$store] = true;
                $collect($data[$store]);
                $stores = array_merge($stores, Registry::storeInputs($data[$store]));
            }
            $parents = isset($def["dependsOn"]) && is_array($def["dependsOn"]) ? $def["dependsOn"] : array();
            foreach (array_keys($used) as $other) {
                if ($other !== $name && !in_array($other, $parents, true)) {
                    $this->warning("params.$name.dependsOn", "the choices of \"$name\" come from \"{$def["options"]["data"]}\", which uses \"$other\"; add \"$other\" to dependsOn so they follow it");
                }
            }
        }
    }

    protected function checkJoinCycles($data)
    {
        list(, $cycle) = Registry::dependencyOrder(array_keys($data), function ($name) use ($data) {
            return Registry::storeInputs($data[$name]);
        });
        if ($cycle !== null) {
            $key = isset($data[$cycle]["from"]) ? "from" : "join";
            $this->error("data.$cycle.$key", "stores read each other in a cycle (through \"join\" or \"from\")");
        }
    }

    /**
     * An error for each key of $object that is not allowed
     */
    /**
     * Settings a widget does not read (KoolReport ignores them): warnings, with the setting probably meant
     */
    protected function checkWidgetSettings($path, $node, $class)
    {
        $known = call_user_func($this->widgetOptions, $class);
        if ($known === null) {
            return;   // not described
        }
        // A setting with a verified type (the kinds of value the widget's code works with) given another kind
        foreach (isset($known[2]) ? $known[2] : array() as $key => $type) {
            if (!array_key_exists($key, $node) || in_array($key, Vocabulary::WIDGET_NODE_KEYS, true)) {
                continue;
            }
            $v = $node[$key];
            $kind = is_string($v) ? "a string" : (is_int($v) || is_float($v) ? "a number" : (is_bool($v) ? ($v ? "true" : "false") : (is_array($v) ? "an array" : null)));
            $parts = explode("|", $type[0]);
            $fits = $kind === null || in_array(preg_replace('/^an? /', "", $kind), $parts, true)
                || is_bool($v) && in_array("bool", $parts, true) || is_string($v) && in_array("callable", $parts, true);
            if (!$fits) {
                $this->warning("$path.$key", "{$node["widget"]} setting \"$key\" takes {$type[0]}, not $kind" . ($type[1] !== null ? ". {$type[1]}" : ""));
            }
        }
        if ($known[1]) {
            return;   // the widget reads its settings as a whole
        }
        foreach (array_diff(array_keys($node), Vocabulary::WIDGET_NODE_KEYS, $known[0]) as $key) {
            $best = null;
            $bestDistance = 3;
            foreach ($known[0] as $name) {
                $d = levenshtein(strtolower($key), strtolower($name));
                if ($d < $bestDistance) {
                    $best = $name;
                    $bestDistance = $d;
                }
            }
            $this->warning("$path.$key", "{$node["widget"]} has no setting \"$key\"; KoolReport ignores it" . ($best !== null ? ". Did you mean \"$best\"?" : ""));
        }
    }

    protected function checkKeys($path, $object, $allowed)
    {
        foreach (array_keys($object) as $key) {
            if (!in_array($key, $allowed, true)) {
                $this->error($path === "" ? $key : "$path.$key", "unknown key; allowed: " . implode(", ", $allowed));
            }
        }
    }

    /**
     * Whether $name is a declared param; an error at $path when not
     */
    protected function declared($path, $name)
    {
        if (is_string($name) && isset($this->paramDefs[$name])) {
            return true;
        }
        $this->error($path, "must name a param declared in \"params\"");
        return false;
    }

    protected function checkStep($path, $step)
    {
        $name = Registry::stepName($step);
        if (!$this->isObject($step) || $name === null) {
            $this->error($path, "each step is an object with one step key (and an optional \"note\" and \"id\"): " . implode(", ", array_keys(Registry::$steps)));
            return;
        }
        if (isset($step["note"]) && !is_string($step["note"])) {
            $this->error("$path.note", "must be a text");
        }
        $p = $step[$name];
        $path .= ".$name";
        if (in_array($name, $this->extensionNames("steps"), true)) {
            return; // registered in PHP by the developer, who checks its settings
        }
        if (!isset(Registry::$steps[$name])) {
            $ext = $this->extensionNames("steps");
            $this->error($path, "unknown step; available: " . implode(", ", array_keys(Registry::$steps))
                . ($ext ? "; registered in PHP: " . implode(", ", $ext) : "; other processes can be registered in PHP (option \"extensions\")"));
            return;
        }
        if (in_array($name, array("pivot", "cube"), true) && !call_user_func($this->classExists, Registry::$steps[$name], null)) {
            $this->error($path, Registry::missingMessage("The \"$name\" step", Registry::$steps[$name]));
        }
        $columnMap = function ($what) use ($path, $p) {
            if ($p === array()) {   // {} arrives as an empty array: a step not filled in yet
                $this->error($path, "is empty: it needs $what");
                return false;
            }
            if (!$this->isObject($p)) {
                $this->error($path, "must be an object of $what");
                return false;
            }
            return true;
        };
        // Steps whose settings are an object of column => value, each value passing one test
        $each = array(
            "sort" => array("column => \"asc\" or \"desc\"", function ($v) {
                return in_array($v, array("asc", "desc"), true);
            }, "must be \"asc\" or \"desc\""),
            "meta" => array("column => settings", array($this, "isObject"), "must be an object such as {\"type\": \"number\", \"prefix\": \"$\"}"),
            "rename" => array("old name => new name", "is_string", "must be a column name"),
            "accumulate" => array("new column => source column", "is_string", "must be a column name"),
            "difference" => array("new column => source column", "is_string", "must be a column name"),
            "copy" => array("new column => column to copy", "is_string", "must be a column name"),
            "rowNumber" => array("new column => first number, e.g. {\"rank\": 1}", "is_int", "must be the first number, e.g. 1"),
            "timeBucket" => array("date column => bucket", function ($v) {
                return in_array($v, Registry::$timeBuckets, true);
            }, "bucket must be one of " . implode(", ", Registry::$timeBuckets)),
            "valueMap" => array("column => {from: to}", array($this, "isObject"), "must be an object of value => replacement"),
            "dateFormat" => array("column => format, e.g. {\"orderDate\": \"d/m/Y\"} or {\"orderDate\": {\"from\": \"Y-m-d H:i:s\", \"to\": \"d/m/Y\"}}", function ($v) {
                return is_string($v) || ($this->isObject($v) && isset($v["to"]) && is_string($v["to"]) && (!isset($v["from"]) || is_string($v["from"])));
            }, "must be a PHP date format such as \"d/m/Y\", or {\"from\": ..., \"to\": ...}"),
            "aggregate" => array("new column => [aggregate, column], e.g. {\"total\": [\"sum\", \"amount\"]}", function ($v) {
                return $this->isList($v) && count($v) === 2 && in_array($v[0], Registry::$aggregates, true) && is_string($v[1]);
            }, "must be [aggregate, column]; aggregates: " . implode(", ", Registry::$aggregates)),
        );
        if (isset($each[$name])) {
            list($what, $test, $message) = $each[$name];
            if ($columnMap($what)) {
                foreach ($p as $k => $v) {
                    if (!call_user_func($test, $v)) {
                        $this->error("$path.$k", $message);
                    }
                }
            }
            return;
        }
        if (in_array($name, array("only", "remove", "trim"), true)) {
            if (!$this->isList($p) || !$p) {
                $this->error($path, "must be a list of column names");
            }
            return;
        }
        switch ($name) {
        case "filter":
            if (!$this->isList($p) || !$p) {
                $this->error($path, "must be a list of conditions, e.g. [[\"qty\", \">\", 0], [\"line\", \"in\", [\"Ships\", \"Trains\"]]]");
                break;
            }
            foreach ($p as $i => $cond) {
                if (!$this->isList($cond) || count($cond) < 3 || !is_string($cond[0]) || !in_array($cond[1], Registry::$filterOperators, true)) {
                    $this->error("{$path}[$i]", "must be [column, operator, value]; operators: " . implode(" ", Registry::$filterOperators));
                    continue;
                }
                $range = false;
                foreach (array(2, 3) as $at) {
                    if (isset($cond[$at]) && is_string($cond[$at]) && strpos($cond[$at], "@") === 0) {
                        $param = $this->checkReference("{$path}[$i][$at]", $cond[$at], "filter");
                        $ref = Params::reference($cond[$at]);
                        if ($param !== null && $ref[1] === null && isset($param["type"]) && $param["type"] === "dateRange"
                            && (!in_array($cond[1], array("between", "notBetween"), true) || count($cond) !== 3)
                        ) {
                            $this->error("{$path}[$i]", "a dateRange param filters as [column, \"between\", \"@$ref[0]\"] (both ends included)");
                        }
                        if ($at === 2 && ($param === null || (isset($param["type"]) && $param["type"] === "dateRange"))) {
                            $range = true;   // a range input (or a reference already reported)
                        }
                    }
                }
                // between takes two ends; with one value (such as [from, to] as one list) it kept no rows, silently
                if (in_array($cond[1], array("between", "notBetween"), true) && count($cond) !== 4 && !(count($cond) === 3 && $range)) {
                    $this->error("{$path}[$i]", "$cond[1] takes two ends: [column, \"$cond[1]\", from, to] (both ends left out), or a dateRange input: [column, \"$cond[1]\", \"@period\"]");
                }
            }
            break;
        case "group":
            if (!$columnMap("{\"by\": columns, \"sum\"|\"count\"|\"avg\"|\"min\"|\"max\": columns}")) {
                break;
            }
            if (!isset($p["by"])) {
                $this->error($path, "needs \"by\": the column(s) to group by");
            }
            foreach (array_keys($p) as $key) {
                if ($key !== "by" && !in_array($key, Registry::$aggregates, true)) {
                    $this->error("$path.$key", "unknown aggregate; use " . implode(", ", Registry::$aggregates));
                }
            }
            if (count($p) < 2) {
                $this->error($path, "needs at least one aggregate, e.g. \"sum\": [\"amount\"]");
            }
            break;
        case "limit":
            if (is_string($p) && strpos($p, "@") === 0) {
                $this->checkReference($path, $p, "limit");
            } elseif (!(is_int($p) && $p > 0) && !($this->isList($p) && count($p) === 2 && is_int($p[0]) && is_int($p[1]))) {
                $this->error($path, "must be a number of rows, [rows, offset], or \"@param\" (an integer param)");
            }
            break;
        case "calculate":
            if ($columnMap("new column => expression")) {
                foreach ($p as $col => $expr) {
                    $this->checkExpression("$path.$col", $expr);
                }
            }
            break;
        case "numberRange":
            if ($columnMap("column => {label: [from, to]}")) {
                foreach ($p as $col => $ranges) {
                    foreach ((array)$ranges as $label => $r) {
                        if (!$this->isList($r) || count($r) !== 2 || !($r[0] === null || is_numeric($r[0])) || !($r[1] === null || is_numeric($r[1]))) {
                            $this->error("$path.$col.$label", "must be [from, to] with numbers, null for an open end");
                        }
                    }
                }
            }
            break;
        case "textCase":
            if ($columnMap("case => columns, e.g. {\"upper\": [\"code\"]}; cases: " . implode(", ", Registry::$cases))) {
                foreach ($p as $k => $v) {
                    if (!in_array($k, Registry::$cases, true)) {
                        $this->error("$path.$k", "must be one of " . implode(", ", Registry::$cases));
                    } elseif (!is_string($v) && !($this->isList($v) && $v)) {
                        $this->error("$path.$k", "must be a column or a list of columns");
                    }
                }
            }
            break;
        case "numberBucket":
            if ($columnMap("column => {\"step\": 1000, \"formatString\": \"{from} - {to}\"}")) {
                foreach ($p as $k => $v) {
                    if (!$this->isObject($v) || !isset($v["step"]) || !is_numeric($v["step"]) || $v["step"] <= 0) {
                        $this->error("$path.$k", "needs \"step\", a number above 0; optional formatString, decimals, prefix, suffix, thousandSeparator, decimalPoint");
                    } else {
                        foreach (array_keys($v) as $key) {
                            if (!in_array($key, array("step", "formatString", "decimals", "prefix", "suffix", "thousandSeparator", "decimalPoint"), true)) {
                                $this->error("$path.$k.$key", "unknown key; allowed: step, formatString, decimals, prefix, suffix, thousandSeparator, decimalPoint");
                            }
                        }
                    }
                }
            }
            break;
        case "appendRows":
            $rows = $this->isObject($p) ? array($p) : $p;
            if (!$this->isList($rows) || !$rows) {
                $this->error($path, "must be a row ({\"region\": \"Total\", ...}) or a list of rows");
            } else {
                foreach ($rows as $i => $row) {
                    if (!$this->isObject($row)) {
                        $this->error("{$path}[$i]", "must be an object of column => value");
                    }
                }
            }
            break;
        case "pivot":
            if ($columnMap("{\"rows\": [...], \"columns\": [...], \"aggregates\": {\"sum\": [...]}}")) {
                if (!isset($p["aggregates"]) || !$this->isObject($p["aggregates"])) {
                    $this->error("$path.aggregates", "required, e.g. {\"sum\": [\"amount\"]}");
                }
                if (!isset($p["rows"]) && !isset($p["columns"])) {
                    $this->error($path, "needs \"rows\" and/or \"columns\"");
                }
            }
            break;
        case "cube":
            if ($columnMap("{\"row\": column, \"column\": column, aggregate: column}")) {
                $aggregates = 0;
                foreach ($p as $k => $v) {
                    if ($k === "emptyValue") {
                        if ($v !== null && !is_int($v) && !is_float($v)) {
                            $this->error("$path.$k", "must be a number, or null for an empty cell");
                        }
                    } elseif ($k !== "row" && $k !== "column" && !in_array($k, Registry::$aggregates, true)) {
                        $this->error("$path.$k", "unknown key; use row, column, emptyValue and an aggregate: " . implode(", ", Registry::$aggregates));
                    } elseif (!is_string($v)) {
                        $this->error("$path.$k", "must be a column name");
                    } elseif ($k !== "row" && $k !== "column") {
                        $aggregates++;
                    }
                }
                if ($aggregates === 0) {
                    $this->error($path, "needs an aggregate, e.g. \"sum\": \"amount\"");
                }
            }
            break;
        case "shuffle":
        case "typeAssure":
            if ($p !== true) {
                $this->error($path, "must be true");
            }
            break;
        case "transpose":
            if ($p !== true && $p !== "firstColumn") {
                $this->error($path, "must be true (columns c0, c1, ...) or \"firstColumn\" (the first column's values name the columns)");
            }
            break;
        case "columnsSort":
            if (!in_array($p, array("asc", "desc"), true)) {
                $this->error($path, "must be \"asc\" or \"desc\"");
            }
            break;
        case "jsonSpread":
            $names = function ($list) {
                return $this->isList($list) && $list && !array_filter($list, function ($c) { return !is_string($c); });
            };
            if ($this->isObject($p) && $p) {
                foreach ($p as $col => $keys) {
                    if (!$names($keys)) {
                        $this->error("$path.$col", "must be a list of the JSON keys to keep");
                    }
                }
            } elseif (!$names($p)) {
                $this->error($path, "must be a list of columns holding JSON, or an object of column => keys to keep");
            }
            break;
        }
    }

    protected function checkExpression($path, $expr)
    {
        if (!is_string($expr)) {
            $this->error($path, "must be an expression string, e.g. \"price * qty\"");
            return;
        }
        try {
            $ast = Expression::parse($expr, $this->extensionNames("functions"));
            foreach (Expression::params($ast) as $ref) {
                $this->checkReference($path, "@" . $ref, "expression");
            }
        } catch (SpecException $e) {
            $this->error($path, preg_replace('/^Invalid report spec:\n- /', "", $e->getMessage()));
        }
    }

    /**
     * "when": param => "set" | "unset" | a value | a list of values; all must hold
     */
    protected function checkWhen($path, $when)
    {
        if (!$this->isObject($when)) {
            $this->error($path, "must be an object: {\"year\": \"set\"}, {\"month\": \"unset\"}, {\"level\": \"month\"} or {\"status\": [\"Shipped\", \"Resolved\"]}");
            return;
        }
        foreach ($when as $name => $condition) {
            if ($this->declared("$path.$name", $name) && !is_scalar($condition) && !($this->isList($condition) && $condition)) {
                $this->error("$path.$name", "must be \"set\", \"unset\", a value or a list of values");
            }
        }
    }

    /**
     * {"breadcrumb": [params, outermost first], "root": "text"}: the path down a drill, with links back up
     */
    protected function checkBreadcrumb($path, $node)
    {
        foreach (array_keys($node) as $key) {
            if (!in_array($key, array("breadcrumb", "root", "note"), true)) {
                $this->error("$path.$key", "a breadcrumb node takes \"breadcrumb\" (params, outermost first), \"root\" (the text of the top link) and \"note\"");
            }
        }
        if (!$this->isList($node["breadcrumb"]) || !$node["breadcrumb"]) {
            $this->error("$path.breadcrumb", "must be a list of params, outermost first, e.g. [\"year\", \"month\"]");
            return;
        }
        foreach ($node["breadcrumb"] as $j => $name) {
            $this->declared("$path.breadcrumb[$j]", $name);
        }
        if (isset($node["root"]) && !is_string($node["root"])) {
            $this->error("$path.root", "must be text, e.g. \"All years\"");
        }
    }

    /**
     * {"export": ["csv", "xlsx"], "data": store or [stores], "label": "Download"}: download links for data stores;
     * {"export": ["pdf-1", "excel-1"]}: for files of "exports"
     */
    protected function checkExport($path, $node, $stores)
    {
        foreach (array_keys($node) as $key) {
            if (!in_array($key, array("export", "data", "label", "note"), true)) {
                $this->error("$path.$key", "an export node takes \"export\" (formats, or names of \"exports\"), \"data\" (the data store or stores), \"label\" and \"note\"");
            }
        }
        $exports = array_keys(Exports::all($this->spec));
        $formats = array_keys(Vocabulary::EXPORT_FORMATS);
        $data = isset($node["data"]) ? $node["data"] : null;
        if (!$this->isList($node["export"]) || !$node["export"]) {
            $this->error("$path.export", "must be a list: with \"data\", of formats: \"csv\" (built in), \"xlsx\" (KoolReport Pro: koolreport/excel); without \"data\", of names of \"exports\"");
        } else {
            foreach ($node["export"] as $j => $name) {
                if ($data !== null ? in_array($name, $formats, true) : in_array($name, $exports, true)) {
                    continue;
                }
                if ($data !== null) {
                    $this->error("$path.export[$j]", "with \"data\", must be \"" . implode("\" or \"", $formats) . "\""
                        . (is_string($name) && (in_array($name, $exports, true) || isset(Vocabulary::EXPORT_TYPES[$name])) ? "; a file of \"exports\" goes in an export node of its own, without \"data\"" : ""));
                } else {
                    $this->error("$path.export[$j]", "without \"data\", must name a file of \"exports\" (" . ($exports ? "defined: " . implode(", ", $exports) : "none is defined: \"exports\": {\"pdf-1\": {\"type\": \"pdf\"}}") . ")"
                        . (in_array($name, $formats, true) ? "; to download a data store as $name, add \"data\", or make an export of that type" : ""));
                }
            }
        }
        foreach ($data === null ? array() : (array)$data as $j => $store) {
            if (!is_string($store) || !in_array($store, $stores, true)) {
                $this->error(is_array($data) ? "$path.data[$j]" : "$path.data", "must name a data store in \"data\"; defined: " . implode(", ", $stores));
            }
        }
        if (isset($node["label"]) && !is_string($node["label"])) {
            $this->error("$path.label", "must be the link text");
        }
    }

    /**
     * "drill" on a widget: clicking an item sets params from its row (and clears deeper ones)
     */
    protected function checkDrill($path, $node, $class)
    {
        $drill = $node["drill"];
        $event = Registry::drillEvent($class);
        if ($event === null) {
            $this->error("$path.drill", "drill works on Table and google.* charts in this version");
            return;
        }
        if (isset($node["clientEvents"][$event])) {
            $this->error("$path.clientEvents.$event", "drill uses this event; remove it, or drop \"drill\" and handle the click yourself");
        }
        if (!isset($node["data"])) {
            $this->error("$path.drill", "needs the widget's \"data\": the clicked row comes from it");
        }
        foreach (array("sorting", "grouping") as $key) {
            if ($event === "rowClick" && isset($node[$key])) {
                $this->error("$path.$key", "a Table with drill shows its rows in data order: sort with a \"sort\" step instead of the Table's \"$key\"");
            }
        }
        if (!$this->isObject($drill) || !isset($drill["set"]) || !$this->isObject($drill["set"])) {
            $this->error("$path.drill", "must be {\"set\": {param: column of the clicked row}, \"clear\": [params]}, e.g. {\"set\": {\"year\": \"year\"}, \"clear\": [\"month\"]}");
            return;
        }
        $this->checkKeys("$path.drill", $drill, Vocabulary::DRILL_KEYS);
        foreach ($drill["set"] as $name => $column) {
            if ($this->declared("$path.drill.set.$name", $name) && !is_string($column)) {
                $this->error("$path.drill.set.$name", "must be the column of the clicked row whose value the param takes");
            }
        }
        if (isset($drill["clear"])) {
            if (!$this->isList($drill["clear"])) {
                $this->error("$path.drill.clear", "must be a list of params");
            } else {
                foreach ($drill["clear"] as $j => $name) {
                    $this->declared("$path.drill.clear[$j]", $name);
                }
            }
        }
    }

    protected function checkForm($path, $node, &$inForm)
    {
        foreach (array_keys($node) as $key) {
            if (!in_array($key, array("form", "submit", "note"), true)) {
                $this->error("$path.$key", "a form node takes \"form\" (a list of param names), an optional \"submit\" (the button text) and \"note\"");
            }
        }
        if (isset($node["submit"]) && !is_string($node["submit"])) {
            $this->error("$path.submit", "must be the button text");
        }
        if (!$this->isList($node["form"])) {
            $this->error("$path.form", "must be a list of param names; [] hides the automatic form");
            return;
        }
        foreach ($node["form"] as $j => $name) {
            if (!$this->declared("$path.form[$j]", $name)) {
                continue;
            }
            if (isset($inForm[$name])) {
                $this->error("$path.form[$j]", "\"$name\" is already in the form at {$inForm[$name]}; a param goes in one form");
            } else {
                $inForm[$name] = $path;
            }
        }
    }

    protected function checkNode($path, $node, $stores)
    {
        if (!$this->isObject($node)) {
            $this->error($path, "must be an object: {\"widget\": ..., \"data\": ...}, {\"heading\": ...}, {\"text\": ...} or {\"form\": [...]}");
            return;
        }
        if (isset($node["extension"])) {
            if (!is_string($node["extension"]) || !in_array($node["extension"], $this->extensionNames("layout"), true)) {
                $ext = $this->extensionNames("layout");
                $this->error("$path.extension", "must name a layout extension registered in PHP" . ($ext ? ": " . implode(", ", $ext) : " (none is)"));
            }
            return;
        }
        if (isset($node["heading"]) || isset($node["text"])) {
            $key = isset($node["heading"]) ? "heading" : "text";
            if (!is_string($node[$key]) || count(array_diff(array_keys($node), array("note"))) !== 1) {
                $this->error($path, "\"$key\" takes a string, alone in its node (a \"note\" may go with it)");
            }
            return;
        }
        if (!isset($node["widget"])) {
            $this->error($path, "needs \"widget\" (or \"heading\" / \"text\" / \"form\" / \"extension\")");
            return;
        }
        $class = Registry::widgetClass($node["widget"]);
        if ($class === null) {
            $this->error("$path.widget", "unknown widget name \"" . (is_string($node["widget"]) ? $node["widget"] : "") . "\"; use e.g. \"Table\", \"Card\", \"google.ColumnChart\", \"chartjs.LineChart\", \"datagrid.DataTables\", \"pivot.PivotTable\"");
        } elseif (!call_user_func($this->classExists, $class, "koolreport\\core\\Widget")) {
            $this->error("$path.widget", Registry::missingMessage("\"{$node["widget"]}\"", $class));
        }
        if (isset($node["drill"]) && $class !== null) {
            $this->checkDrill($path, $node, $class);
        }
        if ($class !== null) {
            $this->checkWidgetSettings($path, $node, $class);
        }
        // A Card may show a literal number; everything else reads a data store.
        $needsData = !($class === "koolreport\\widgets\\koolphp\\Card" && isset($node["value"]) && is_numeric($node["value"]));
        if (!isset($node["data"])) {
            if ($needsData) {
                $this->error("$path.data", "required: the data store to show");
            }
        } elseif (!is_string($node["data"]) || !in_array($node["data"], $stores, true)) {
            $this->error("$path.data", "must name a data store in \"data\"; defined: " . implode(", ", $stores));
        }
        foreach (array("value", "baseValue") as $key) {
            if (isset($node[$key]) && !is_numeric($node[$key]) && !(is_string($node[$key]) && preg_match('/^\w+$/', $node[$key]))) {
                $input = $this->inputNamed($node[$key]);
                $this->error("$path.$key", $input !== null && isset($this->paramDefs[$input]) ? $this->inputAsColumn($node[$key])
                    : "a number, or the name of a column of the data store (its first row is shown)");
            }
        }
        if (isset($node["columns"]) && is_array($node["columns"])) {
            foreach ($node["columns"] as $col => $settings) {
                if (is_array($settings)) {
                    if (isset($settings["formatValue"])) {
                        $this->error("$path.columns.$col.formatValue", "not allowed in a spec; use \"format\": an expression with value, e.g. \"'$' & number(value, 2)\"");
                    }
                    if (isset($settings["format"]) && !is_array($settings["format"])) {
                        $this->checkExpression("$path.columns.$col.format", $settings["format"]);
                    }
                }
            }
        }
        if ($this->strict()) {
            if (isset($node["clientEvents"])) {
                $this->error("$path.clientEvents", "not allowed in strict mode");
            }
            $this->checkNoScript($path, $node);
            $settings = array_diff_key($node, array_flip(Vocabulary::WIDGET_NODE_KEYS));
            $this->checkNoMarkup($path, $settings);
            $this->checkNoAddress($path, $settings);
            if ($class !== null) {
                $this->checkStrictSettings($path, $node, $class);
            }
        }
    }

    /**
     * Strict mode: the settings on the allow-list (Registry::STRICT_SETTINGS) for this widget, with values
     * of the kind each takes
     */
    protected function checkStrictSettings($path, $node, $class)
    {
        $allowed = Registry::strictSettings($class);
        $allowed = $allowed["settings"];
        foreach ($node as $key => $value) {
            if (in_array($key, Vocabulary::WIDGET_NODE_KEYS, true)) {
                continue;
            }
            if (!isset($allowed[$key])) {
                $this->error("$path.$key", "not allowed in strict mode; {$node["widget"]} takes: " . implode(", ", array_keys($allowed)));
                continue;
            }
            if ($allowed[$key] === "columns") {
                $this->checkStrictColumns("$path.$key", $value, $class);
            } else {
                $this->checkStrictValue("$path.$key", $value, $allowed[$key]);
            }
        }
    }

    protected function checkStrictColumns($path, $columns, $class = null)
    {
        if (!is_array($columns)) {
            $this->error($path, "must be a list of column names or an object of column => settings");
            return;
        }
        $isList = $this->isList($columns);   // ["name", "amount"]; an object may have numeric names (2004)
        foreach ($columns as $name => $settings) {
            if ($isList) {
                $this->checkStrictValue("{$path}[$name]", $settings, "code");
                continue;
            }
            $this->checkStrictValue("$path.$name", $name, "code", "the column name");
            if (!is_array($settings)) {
                $this->error("$path.$name", "must be an object of settings");
                continue;
            }
            $allowed = Registry::strictSettings($class);
            $allowed = $allowed["columns"];
            foreach ($settings as $key => $value) {
                if (!isset($allowed[$key])) {
                    $this->error("$path.$name.$key", "not allowed in strict mode; column settings: " . implode(", ", array_keys($allowed)));
                } elseif ($allowed[$key] !== "expression") {
                    $this->checkStrictValue("$path.$name.$key", $value, $allowed[$key]);
                }
            }
        }
    }

    protected function checkStrictValue($path, $value, $kind, $what = "the value")
    {
        if ($kind === "series" || $kind === "series:options") {
            // A list of column lists, x then y (then size); "series:options" lets each end with an options object
            if (!$this->isList($value) || !$value) {
                $this->error($path, "in strict mode this takes a list of column lists, such as [[\"x\", \"y\"]]");
                return;
            }
            foreach ($value as $i => $item) {
                $columns = $this->isList($item) ? $item : null;
                if ($columns && $kind === "series:options" && is_array(end($columns)) && $this->isObject(end($columns))) {
                    $this->checkStrictValue("{$path}[$i][" . (count($columns) - 1) . "]", array_pop($columns), "options");
                }
                if (!$columns || count($columns) < 2) {
                    $this->error("{$path}[$i]", "in strict mode this takes a list of at least two column names" . ($kind === "series:options" ? ", then optionally an object of options" : ""));
                    continue;
                }
                foreach ($columns as $j => $column) {
                    $this->checkStrictValue("{$path}[$i][$j]", $column, "code", "a column name");
                }
            }
            return;
        }
        if (strpos($kind, "list:") === 0) {
            if (!$this->isList($value)) {
                $this->error($path, "must be a list");
                return;
            }
            foreach ($value as $i => $item) {
                $this->checkStrictValue("{$path}[$i]", $item, substr($kind, 5));
            }
            return;
        }
        switch ($kind) {
            case "bool":
                $ok = is_bool($value);
                break;
            case "int":
                $ok = is_int($value);
                break;
            case "number":
                $ok = is_int($value) || is_float($value);
                break;
            case "column":
                $ok = is_int($value) || is_float($value) || is_string($value) && preg_match('/^\w+$/', $value);
                break;
            case "options":
                $ok = $this->isObject($value);   // its strings are checked for script and HTML above
                break;
            case "style":   // "color:red" or {"th": ..., "td": ..., "tf": ...}
                if (is_array($value)) {
                    $ok = $this->isObject($value) && !array_diff(array_keys($value), array("th", "td", "tf"));
                    foreach ($ok ? $value : array() as $k => $v) {
                        $this->checkStrictValue("$path.$k", $v, "code");
                    }
                    break;
                }
                $this->checkStrictValue($path, $value, "code");
                return;
            case "cardFormat":   // {"value": {"prefix": "$", "decimals": 0}, "indicator": {...}}
                $ok = $this->isObject($value) && !array_diff(array_keys($value), array("value", "indicator"));
                $keys = array("prefix", "suffix", "decimals", "decimalPoint", "thousandSeparator", "decPoint", "thousandSep");
                foreach ($ok ? $value : array() as $k => $f) {
                    if (!$this->isObject($f) || array_diff(array_keys($f), $keys)) {
                        $this->error("$path.$k", "in strict mode this takes an object of " . implode(", ", $keys));
                        continue;
                    }
                    foreach ($f as $fk => $fv) {
                        $this->checkStrictValue("$path.$k.$fk", $fv, $fk === "decimals" ? "int" : "code");
                    }
                }
                break;
            case "plugin":
                $ok = in_array($value, Registry::DATATABLES_PLUGINS, true);
                break;
            case "headers":   // [{"Basic": {"colSpan": 1}, "Other": {"colSpan": 2}}]: header rows above the labels
                $ok = $this->isList($value);
                foreach ($ok ? $value : array() as $i => $row) {
                    if (!$this->isObject($row)) {
                        $this->error("{$path}[$i]", "must be an object of header text => {\"colSpan\": n}");
                        continue;
                    }
                    foreach ($row as $text => $attrs) {
                        if (!is_array($attrs) || ($attrs && !$this->isObject($attrs))) {
                            $this->error("{$path}[$i].$text", "must be an object such as {\"colSpan\": 2}");
                            continue;
                        }
                        foreach ($attrs as $k => $v) {
                            if ($k === "label") {
                                $this->checkStrictValue("{$path}[$i].$text.$k", $v, "text");
                            } elseif (!in_array($k, array("colSpan", "rowSpan"), true) || !is_int($v)) {
                                $this->error("{$path}[$i].$text.$k", "in strict mode a header takes colSpan, rowSpan (whole numbers) and label");
                            }
                        }
                    }
                }
                break;
            case "paging":
                $ok = is_bool($value) || $this->isObject($value) && !array_diff_key($value, array("pageSize" => 1, "pageIndex" => 1))
                    && !array_filter($value, function ($v) { return !is_int($v); });
                break;
            case "text":
                $ok = is_string($value) || is_int($value) || is_float($value);   // "<" ">" are checked above
                break;
            case "textMap":   // PivotTable headerMap: header text => the text shown ("amount - sum" => "Revenue")
                $ok = is_array($value) && $value && $this->isObject($value)
                    && !array_filter($value, function ($v) { return !(is_string($v) || is_int($v) || is_float($v)); });
                break;
            default:   // code: goes into JavaScript code or an HTML attribute in some widgets
                if (is_int($value) || is_float($value)) {
                    return;
                }
                if (!is_string($value)) {
                    $ok = false;
                    break;
                }
                if (preg_match('/[\'"`\\\\\r\n]|url\s*\(|expression\s*\(/i', $value)) {
                    $this->error($path, "in strict mode $what may not contain quotes, backticks, backslashes, line breaks or url(...)");
                }
                return;
        }
        if (!$ok) {
            $what = array("bool" => "true or false", "int" => "a whole number", "number" => "a number", "options" => "an object",
                "column" => "a number or a column name", "paging" => "true, false or {\"pageSize\": n}", "text" => "a string or a number",
                "code" => "a string or a number", "style" => "a string or {\"th\", \"td\", \"tf\"}",
                "cardFormat" => "{\"value\": {...}, \"indicator\": {...}}",
                "plugin" => "one of " . implode(", ", Registry::DATATABLES_PLUGINS), "headers" => "a list of header rows",
                "textMap" => "an object of text to text, such as {\"amount - sum\": \"Revenue\"}");
            $this->error($path, "in strict mode this takes " . $what[$kind]);
        }
    }

    // Strict mode: no HTML in what a widget shows or passes to its chart library, which may print strings
    // as HTML (an ECharts tooltip formatter, for one). Keys too: a column name is its default label.
    // Column "format" expressions are left out: ">" is an operator there, and their results are escaped.
    protected function checkNoMarkup($path, $value)
    {
        if (!is_array($value)) {
            if (is_string($value) && strpbrk($value, "<>") !== false) {
                $this->error($path, "HTML is not allowed in strict mode: remove \"<\" and \">\"");
            }
            return;
        }
        foreach ($value as $k => $v) {
            if (is_string($k) && strpbrk($k, "<>") !== false) {
                $this->error("$path.$k", "HTML is not allowed in strict mode: remove \"<\" and \">\" from the name");
                continue;
            }
            if ($k === "format" && preg_match('/\.columns\.[^.]+$/', $path)) {
                continue;
            }
            $this->checkNoMarkup("$path.$k", $v);
        }
    }

    // Strict mode: a chart library loads the pictures its options name. In a PDF the server would do it, from inside its own
    // network, so an address is refused: as the whole text anywhere, and in a setting for a picture or a link any path too.
    // Drawings ("path://M10...") and pictures written out in the spec ("data:image/png...") load nothing, and a picture beside
    // the page ("images/a.png") is the application's own.
    protected function checkNoAddress($path, $value, $key = "")
    {
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $this->checkNoAddress("$path.$k", $v, is_string($k) ? $k : $key);   // a list of pictures is under its key
            }
            return;
        }
        if (!is_string($value)) {
            return;
        }
        $text = preg_replace('/[\x00-\x20]+/', "", $value);   // browsers skip them too
        if (preg_match('~^(path://|data:image/(png|jpe?g|gif|webp);base64,[\w+/=]*$|(?!.*\.\.)[\w-][\w./-]*\.(png|jpe?g|gif|webp|svg)$)~i', $text)) {
            return;
        }
        if (preg_match('~^([a-z][a-z0-9+.-]+:[\\\\/]|(https?|file|ftp|blob|data):|[\\\\/]{2}|image://)|url\(~i', $text)
            || preg_match('/^(src|path|url|href|link|icon|symbol|pointStyle|.*image|images|img)$/i', $key) && preg_match('~[\\\\/]~', $text)) {
            $this->error($path, "addresses are not allowed in strict mode: a widget may not load anything from elsewhere");
        }
    }

    /** Whether it could run in a page: a tag, or JavaScript */
    protected static function runs($name)
    {
        return is_string($name) && (preg_match('/<[a-z!\/?]|[\'"].*\bon\w+\s*=/is', $name) || preg_match(self::SCRIPT, $name));
    }

    // Strict mode: the names and labels the rows and steps of a store give its columns. The run makes those it
    // finds harmless (Names); what is written in the spec is said here, and so never gets into ejected code
    protected function checkStrictNames($path, $def)
    {
        $say = function ($where, $name) {
            if (static::runs($name)) {
                $this->error($where, "HTML and JavaScript are not allowed in strict mode in the name or label of a column");
            }
        };
        $keys = function ($where, $value, $values) use (&$keys, $say) {
            foreach (is_array($value) ? $value : array($value) as $k => $v) {
                $say($where, is_string($k) ? $k : null);
                if (is_array($v)) {
                    $keys($where, $v, $values);
                } elseif ($values || $k === "label") {
                    $say($where, $v);
                }
            }
        };
        foreach (isset($def["rows"]) && is_array($def["rows"]) ? $def["rows"] : array() as $i => $row) {
            foreach (is_array($row) ? $row : array() as $k => $v) {
                $say("$path.rows[$i]", is_string($k) ? $k : null);
            }
        }
        foreach (isset($def["steps"]) && is_array($def["steps"]) ? $def["steps"] : array() as $i => $step) {
            foreach (is_array($step) ? $step : array() as $name => $p) {
                if ($name !== "note" && $name !== "id" && strpos((string) $name, "x-") !== 0) {
                    $keys("$path.steps[$i].$name", $p, in_array($name, array("rename", "trim", "textCase"), true));
                }
            }
        }
    }

    // Strict mode: KoolReport turns strings that look like JavaScript functions into code in the
    // page, so a spec from an untrusted author must not contain any.
    protected function checkNoScript($path, $value)
    {
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                if (is_string($k) && preg_match(self::SCRIPT, $k)) {   // a column's name, which a chart shows
                    $this->error("$path.$k", "JavaScript is not allowed in strict mode");
                }
                $this->checkNoScript("$path.$k", $v);
            }
        } elseif (is_string($value) && preg_match(self::SCRIPT, $value)) {
            $this->error($path, "JavaScript is not allowed in strict mode");
        }
    }
}
