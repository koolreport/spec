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
    protected $warnings = array();
    protected $spec;
    protected $paramDefs = array();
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
        $result = static::check($spec, $options, $classExists);
        return $result["errors"];
    }

    /**
     * Validate a spec, with warnings: things that run but are probably not what was meant
     *
     * @param array         $spec        The decoded spec
     * @param array         $options     As for validate()
     * @param callable|null $classExists As for validate()
     *
     * @return array array("errors" => list, "warnings" => list), each of array("path", "message")
     */
    public static function check($spec, $options = array(), $classExists = null)
    {
        $v = new static();
        $v->spec = $spec;
        $v->options = $options;
        $v->classExists = $classExists ?: function ($class, $base = null) {
            return class_exists($class) && ($base === null || is_a($class, $base, true));
        };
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

    protected function error($path, $message)
    {
        $this->errors[] = array("path" => $path, "message" => $message);
    }

    protected function warning($path, $message)
    {
        $this->warnings[] = array("path" => $path, "message" => $message);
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
        $known = array('$schema', "version", "title", "about", "params", "data", "layout");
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
            if (is_array($node) && array_key_exists("form", $node)) {
                $this->checkForm("layout[$i]", $node, $inForm);
            } else {
                $this->checkNode("layout[$i]", $node, array_keys($data));
            }
        }
    }

    /**
     * "about": what the report is for, what its terms mean and what it assumes
     */
    protected function checkAbout($about)
    {
        $shape = "an object: {\"purpose\": text, \"definitions\": {term: meaning}, \"assumptions\": [text, ...]}";
        if (!$this->isObject($about)) {
            $this->error("about", "must be $shape");
            return;
        }
        foreach ($about as $key => $value) {
            if ($key === "purpose") {
                if (!is_string($value)) {
                    $this->error("about.purpose", "must be a text");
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
                $this->error("about.$key", "unknown key; allowed: purpose, definitions, assumptions");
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
            foreach (array_keys($def) as $key) {
                if (!in_array($key, Params::$keys, true)) {
                    $this->error("$path.$key", "unknown key; allowed: " . implode(", ", Params::$keys));
                }
            }
            $type = isset($def["type"]) ? $def["type"] : "string";
            if (!in_array($type, Params::$types, true)) {
                $this->error("$path.type", "must be one of " . implode(", ", Params::$types));
                continue;
            }
            if (isset($def["label"]) && !is_string($def["label"])) {
                $this->error("$path.label", "must be a string");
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
                    foreach (array_keys($o) as $key) {
                        if (!in_array($key, array("data", "value", "label"), true)) {
                            $this->error("$path.options.$key", "unknown key; allowed: data, value, label");
                        }
                    }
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
        $type = isset($def["type"]) ? $def["type"] : "string";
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
        $visit = function ($name, $seen) use (&$visit, $params) {
            if (in_array($name, $seen, true)) {
                return true;
            }
            $parents = isset($params[$name]["dependsOn"]) && is_array($params[$name]["dependsOn"]) ? $params[$name]["dependsOn"] : array();
            foreach ($parents as $parent) {
                if (is_string($parent) && isset($params[$parent]) && $visit($parent, array_merge($seen, array($name)))) {
                    return true;
                }
            }
            return false;
        };
        foreach (array_keys($params) as $name) {
            if ($visit($name, array())) {
                $this->error("params.$name.dependsOn", "params depend on each other in a cycle");
                return;
            }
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
        $type = isset($def["type"]) ? $def["type"] : "string";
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

    protected function checkBindings($path, $def)
    {
        $refs = array();
        $lists = array();
        foreach ($def["params"] as $key => $value) {
            if (!is_string($value) || strpos($value, "@") !== 0) {
                if (is_array($value)) {
                    $lists[] = $key[0] === ":" ? $key : ":" . $key;
                }
                continue;
            }
            $param = $this->checkReference("$path.params.$key", $value, "sql");
            $ref = Params::reference($value);
            if ($param !== null) {
                $refs[$ref[0]][] = array($key, $ref[1]);
                if (isset($param["type"]) && $param["type"] === "list" && $ref[1] === null) {
                    $lists[] = $key[0] === ":" ? $key : ":" . $key;
                }
            }
        }
        // KoolReport spreads a list param :x into :x_arr_1, :x_arr_2, ... by text replacement,
        // which also rewrites any other name that starts with ":x" (such as ":x_all").
        $names = array();
        foreach (array_keys($def["params"]) as $key) {
            $names[] = $key[0] === ":" ? $key : ":" . $key;
        }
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
                $this->warning("$path.params.$key", "\"$name\" allows All, which binds an empty value, so a plain condition matches nothing; write it so All matches everything: "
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
            $collect($data[$def["options"]["data"]]);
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
            $this->error($path, Registry::missingMessage("The \"$name\" step", Registry::$steps[$name]));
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
                    continue;
                }
                foreach (array(2, 3) as $at) {
                    if (isset($cond[$at]) && is_string($cond[$at]) && strpos($cond[$at], "@") === 0) {
                        $param = $this->checkReference("{$path}[$i][$at]", $cond[$at], "filter");
                        $ref = Params::reference($cond[$at]);
                        if ($param !== null && $ref[1] === null && isset($param["type"]) && $param["type"] === "dateRange"
                            && (!in_array($cond[1], array("between", "notBetween"), true) || count($cond) !== 3)
                        ) {
                            $this->error("{$path}[$i]", "a dateRange param filters as [column, \"between\", \"@$ref[0]\"] (both ends included)");
                        }
                    }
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
            $ast = Expression::parse($expr);
            foreach (Expression::params($ast) as $ref) {
                $this->checkReference($path, "@" . $ref, "expression");
            }
        } catch (SpecException $e) {
            $this->error($path, preg_replace('/^Invalid report spec:\n- /', "", $e->getMessage()));
        }
    }

    protected function checkForm($path, $node, &$inForm)
    {
        foreach (array_keys($node) as $key) {
            if (!in_array($key, array("form", "submit"), true)) {
                $this->error("$path.$key", "a form node takes \"form\" (a list of param names) and an optional \"submit\" (the button text)");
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
            if (!is_string($name) || !isset($this->paramDefs[$name])) {
                $this->error("$path.form[$j]", "must name a param declared in \"params\"");
            } elseif (isset($inForm[$name])) {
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
            $this->error("$path.widget", Registry::missingMessage("\"{$node["widget"]}\"", $class));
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
