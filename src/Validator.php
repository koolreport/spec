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
    protected $errors = array();
    protected $spec;
    protected $options;
    protected $classExists;

    /**
     * Validate a spec
     *
     * @param array         $spec        The decoded spec
     * @param array         $options     SpecReport options: dataSources, datasets, strict. Without them,
     *                                   source and dataset names are not checked.
     * @param callable|null $classExists How to check that a class exists (default: class_exists,
     *                                   with autoloading). The MCP server passes a static index.
     *
     * @return array List of array("path" => ..., "message" => ...); empty when valid
     */
    public static function validate($spec, $options = array(), $classExists = null)
    {
        $v = new static();
        $v->spec = $spec;
        $v->options = $options;
        $v->classExists = $classExists ?: function ($class, $base = null) {
            return class_exists($class) && ($base === null || is_a($class, $base, true));
        };
        $v->run();
        return $v->errors;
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

    protected function error($path, $message)
    {
        $this->errors[] = array("path" => $path, "message" => $message);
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

    protected function run()
    {
        $spec = $this->spec;
        if (!$this->isObject($spec)) {
            $this->error("", "the spec must be a JSON object with \"data\" and \"layout\"");
            return;
        }
        $known = array('$schema', "version", "title", "params", "data", "layout");
        foreach (array_keys($spec) as $key) {
            if (!in_array($key, $known, true)) {
                $this->error($key, "unknown key; allowed: " . implode(", ", $known));
            }
        }
        if (isset($spec["version"]) && $spec["version"] !== 0) {
            $this->error("version", "this runtime reads spec version 0");
        }
        if (isset($spec["title"]) && !is_string($spec["title"])) {
            $this->error("title", "must be a string");
        }
        $params = isset($spec["params"]) ? $spec["params"] : array();
        if (!is_array($params) || ($params && !$this->isObject($params))) {
            $this->error("params", "must be an object: name => {\"type\": ..., \"default\": ...}");
            $params = array();
        }
        foreach ($params as $name => $def) {
            $types = array("string", "number", "integer", "boolean", "date", "list");
            if (!$this->isObject($def) && $def !== array()) {
                $this->error("params.$name", "must be an object such as {\"type\": \"integer\", \"default\": 2004}");
            } elseif (isset($def["type"]) && !in_array($def["type"], $types, true)) {
                $this->error("params.$name.type", "must be one of " . implode(", ", $types));
            }
        }
        $data = isset($spec["data"]) ? $spec["data"] : null;
        if (!$this->isObject($data)) {
            $this->error("data", "required: an object of data store name => definition");
            $data = array();
        }
        foreach ($data as $store => $def) {
            $this->checkStore("data.$store", $store, $def, $data, array_keys($params));
        }
        $this->checkJoinCycles($data);
        $layout = isset($spec["layout"]) ? $spec["layout"] : null;
        if (!$this->isList($layout) || !$layout) {
            $this->error("layout", "required: a list of widgets, headings and texts");
            $layout = array();
        }
        foreach ($layout as $i => $node) {
            $this->checkNode("layout[$i]", $node, array_keys($data));
        }
    }

    protected function checkStore($path, $name, $def, $data, $paramNames)
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            $this->error($path, "data store names are letters, digits and _");
        }
        if (!$this->isObject($def)) {
            $this->error($path, "must be an object with \"source\" (+ \"query\" or \"dataset\"), \"rows\" or \"join\"");
            return;
        }
        $known = array("source", "query", "dataset", "params", "rows", "join", "steps");
        foreach (array_keys($def) as $key) {
            if (!in_array($key, $known, true)) {
                $this->error("$path.$key", "unknown key; allowed: " . implode(", ", $known));
            }
        }
        $kinds = array_values(array_intersect(array("source", "dataset", "rows", "join"), array_keys($def)));
        if (count($kinds) !== 1) {
            $this->error($path, "needs exactly one of \"source\" (with an optional \"query\"), \"dataset\", \"rows\" or \"join\"");
        }
        if ($this->strict() && isset($def["source"])) {
            $this->error("$path.source", "strict mode allows registered datasets, rows and joins only, not data sources directly");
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
            }
        }
        if (isset($def["params"])) {
            if (!isset($def["query"]) && !isset($def["dataset"])) {
                $this->error("$path.params", "params bind values into a \"query\" or \"dataset\"");
            } elseif (!$this->isObject($def["params"])) {
                $this->error("$path.params", "must be an object: \":name\" => value or \"@param\"");
            } else {
                foreach ($def["params"] as $key => $value) {
                    if (is_string($value) && strpos($value, "@") === 0 && !in_array(substr($value, 1), $paramNames, true)) {
                        $this->error("$path.params.$key", "refers to the report param \"" . substr($value, 1) . "\", which is not declared in \"params\"");
                    }
                }
            }
        }
        if (isset($def["rows"])) {
            if (!$this->isList($def["rows"]) || !$def["rows"]) {
                $this->error("$path.rows", "must be a non-empty list of objects, e.g. [{\"region\": \"North\", \"sales\": 120500}]");
            } else {
                foreach ($def["rows"] as $i => $row) {
                    if (!$this->isObject($row)) {
                        $this->error("$path.rows[$i]", "must be an object of column => value");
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
                if (isset($j["type"]) && !in_array($j["type"], array("inner", "left"), true)) {
                    $this->error("$path.join.type", "must be \"inner\" (default) or \"left\"");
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

    protected function checkJoinCycles($data)
    {
        $visit = function ($name, $seen) use (&$visit, $data) {
            if (in_array($name, $seen, true)) {
                return $name;
            }
            $j = isset($data[$name]["join"]) ? $data[$name]["join"] : null;
            if (!is_array($j)) {
                return null;
            }
            foreach (array("left", "right") as $side) {
                if (isset($j[$side]) && is_string($j[$side]) && isset($data[$j[$side]])) {
                    $loop = $visit($j[$side], array_merge($seen, array($name)));
                    if ($loop !== null) {
                        return $loop;
                    }
                }
            }
            return null;
        };
        foreach (array_keys($data) as $name) {
            if ($visit($name, array()) !== null) {
                $this->error("data.$name.join", "joins form a cycle");
                return;
            }
        }
    }

    protected function checkStep($path, $step)
    {
        if (!$this->isObject($step) || count($step) !== 1) {
            $this->error($path, "each step is an object with exactly one key: " . implode(", ", array_keys(Registry::$steps)));
            return;
        }
        $name = key($step);
        $p = current($step);
        $path .= ".$name";
        if (!isset(Registry::$steps[$name])) {
            $this->error($path, "unknown step; available: " . implode(", ", array_keys(Registry::$steps)));
            return;
        }
        if (in_array($name, array("pivot", "cube"), true) && !call_user_func($this->classExists, Registry::$steps[$name], null)) {
            $this->error($path, "needs the koolreport/$name package, which is not installed");
        }
        $columnMap = function ($what) use ($path, $p) {
            if (!$this->isObject($p)) {
                $this->error($path, "must be an object of $what");
                return false;
            }
            return true;
        };
        switch ($name) {
        case "filter":
            if (!$this->isList($p) || !$p) {
                $this->error($path, "must be a list of conditions, e.g. [[\"qty\", \">\", 0], [\"line\", \"in\", [\"Ships\", \"Trains\"]]]");
                break;
            }
            foreach ($p as $i => $cond) {
                if (!$this->isList($cond) || count($cond) < 3 || !is_string($cond[0]) || !in_array($cond[1], Registry::$filterOperators, true)) {
                    $this->error("{$path}[$i]", "must be [column, operator, value]; operators: " . implode(" ", Registry::$filterOperators));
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
        case "sort":
            if ($columnMap("column => \"asc\" or \"desc\"")) {
                foreach ($p as $col => $dir) {
                    if (!in_array($dir, array("asc", "desc"), true)) {
                        $this->error("$path.$col", "must be \"asc\" or \"desc\"");
                    }
                }
            }
            break;
        case "limit":
            if (!(is_int($p) && $p > 0) && !($this->isList($p) && count($p) === 2 && is_int($p[0]) && is_int($p[1]))) {
                $this->error($path, "must be a number of rows, or [rows, offset]");
            }
            break;
        case "calculate":
            if ($columnMap("new column => expression")) {
                foreach ($p as $col => $expr) {
                    $this->checkExpression("$path.$col", $expr);
                }
            }
            break;
        case "meta":
            if ($columnMap("column => settings")) {
                foreach ($p as $col => $settings) {
                    if (!$this->isObject($settings)) {
                        $this->error("$path.$col", "must be an object such as {\"type\": \"number\", \"prefix\": \"$\"}");
                    }
                }
            }
            break;
        case "rename":
        case "accumulate":
        case "difference":
            if ($columnMap($name === "rename" ? "old name => new name" : "new column => source column")) {
                foreach ($p as $k => $v) {
                    if (!is_string($v)) {
                        $this->error("$path.$k", "must be a column name");
                    }
                }
            }
            break;
        case "only":
        case "remove":
            if (!$this->isList($p) || !$p) {
                $this->error($path, "must be a list of column names");
            }
            break;
        case "timeBucket":
            if ($columnMap("date column => bucket")) {
                foreach ($p as $col => $bucket) {
                    if (!in_array($bucket, Registry::$timeBuckets, true)) {
                        $this->error("$path.$col", "bucket must be one of " . implode(", ", Registry::$timeBuckets));
                    }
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
        case "valueMap":
            if ($columnMap("column => {from: to}")) {
                foreach ($p as $col => $map) {
                    if (!$this->isObject($map)) {
                        $this->error("$path.$col", "must be an object of value => replacement");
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
                if (!isset($p["row"], $p["column"])) {
                    $this->error($path, "needs \"row\" and \"column\"");
                }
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
            Expression::parse($expr);
        } catch (SpecException $e) {
            $this->error($path, preg_replace('/^Invalid report spec:\n- /', "", $e->getMessage()));
        }
    }

    protected function checkNode($path, $node, $stores)
    {
        if (!$this->isObject($node)) {
            $this->error($path, "must be an object: {\"widget\": ..., \"data\": ...}, {\"heading\": ...} or {\"text\": ...}");
            return;
        }
        if (isset($node["heading"]) || isset($node["text"])) {
            $key = isset($node["heading"]) ? "heading" : "text";
            if (!is_string($node[$key]) || count($node) !== 1) {
                $this->error($path, "\"$key\" takes a string, alone in its node");
            }
            return;
        }
        if (!isset($node["widget"])) {
            $this->error($path, "needs \"widget\" (or \"heading\" / \"text\")");
            return;
        }
        $class = Registry::widgetClass($node["widget"]);
        if ($class === null) {
            $this->error("$path.widget", "unknown widget name \"" . (is_string($node["widget"]) ? $node["widget"] : "") . "\"; use e.g. \"Table\", \"Card\", \"google.ColumnChart\", \"chartjs.LineChart\", \"datagrid.DataTables\", \"pivot.PivotTable\"");
        } elseif (!call_user_func($this->classExists, $class, "koolreport\\core\\Widget")) {
            $this->error("$path.widget", "\"{$node["widget"]}\" ($class) is not an installed KoolReport widget");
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
                $this->error("$path.$key", "a number, or the name of a column of the data store (its first row is shown)");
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
        }
    }

    // Strict mode: KoolReport turns strings that look like JavaScript functions into code in the
    // page, so a spec from an untrusted author must not contain any.
    protected function checkNoScript($path, $value)
    {
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $this->checkNoScript("$path.$k", $v);
            }
        } elseif (is_string($value) && preg_match('/^\s*(function\b|js:|javascript:|\(?[\w\s,]*\)?\s*=>)/i', $value)) {
            $this->error($path, "JavaScript is not allowed in strict mode");
        }
    }
}
