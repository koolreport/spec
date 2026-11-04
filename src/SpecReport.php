<?php
/**
 * A KoolReport report defined by a declarative spec (JSON, or YAML with symfony/yaml) instead of
 * PHP code. The spec is validated before anything runs; data access goes only through the data
 * sources and datasets configured here in PHP; expressions are evaluated without eval().
 *
 *   $report = new \koolreport\spec\SpecReport(__DIR__ . "/sales.json", array(
 *       "dataSources" => array("shop" => array("connectionString" => "mysql:host=localhost;dbname=shop",
 *                                              "username" => "u", "password" => "p")),
 *       "datasets" => array(),          // optional: name => array("source", "query", "params")
 *       "params" => $_GET,              // values for the spec's declared params
 *       "strict" => false,              // true: datasets/rows/joins only, no queries, no JavaScript
 *       "today" => null,                // optional fixed "today" for relative dates, e.g. "2005-05-31"
 *       "timezone" => null,             // optional, default date_default_timezone_get()
 *       "weekStart" => "monday",        // or "sunday"
 *       "query" => $_GET,               // the URL query the input form keeps (default $_GET)
 *   ));
 *   $report->run()->render();
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 */

namespace koolreport\spec;

use koolreport\core\Utility;

class SpecReport extends \koolreport\KoolReport
{
    protected $spec;
    protected $specOptions;
    /**
     * @var Params
     */
    protected $specParams;

    /**
     * @param array|string $spec    The spec: an array, a JSON string, or a .json/.yaml file path
     * @param array        $options dataSources, datasets, params, strict, today, timezone,
     *                              weekStart (see the class comment)
     *
     * @throws SpecException When the spec is not valid
     */
    public function __construct($spec, $options = array())
    {
        $this->spec = static::load($spec);
        $this->specOptions = $options;
        $this->viewDir = __DIR__;
        if (isset($options["__params"])) {
            // a run of the stores that list a param's choices (see resolveChoices)
            $this->specParams = $options["__params"];
        } else {
            Validator::assertValid($this->spec, $options);
            $this->specParams = new Params(
                Utility::get($this->spec, "params", array()),
                Utility::get($options, "params", array()),
                $options
            );
            $this->resolveChoices();
        }
        parent::__construct($this->specParams->values());
    }

    /**
     * Read a spec from an array, a JSON string or a file
     *
     * @param array|string $spec The spec
     *
     * @return array
     * @throws SpecException When it cannot be read
     */
    public static function load($spec)
    {
        if (is_array($spec)) {
            return $spec;
        }
        $text = (string)$spec;
        $isYaml = false;
        if (strlen($text) < 4096 && strpos($text, "{") === false && is_file($text)) {
            $isYaml = (bool)preg_match('/\.ya?ml$/i', $text);
            $text = file_get_contents($text);
        }
        if ($isYaml) {
            if (!class_exists("Symfony\\Component\\Yaml\\Yaml")) {
                throw new SpecException("YAML specs need symfony/yaml: composer require symfony/yaml");
            }
            return call_user_func(array("Symfony\\Component\\Yaml\\Yaml", "parse"), $text);
        }
        $decoded = json_decode($text, true);
        if (!is_array($decoded)) {
            throw new SpecException("The spec is not valid JSON: " . json_last_error_msg());
        }
        return $decoded;
    }

    public function getSpec()
    {
        return $this->spec;
    }

    /**
     * Params with options from data ({"data": store, "value": column}): run each options store
     * first, parents before the params that depend on them, and keep each value within its
     * choices. A cascading child then always matches its parent's current value.
     */
    protected function resolveChoices()
    {
        $defs = Utility::get($this->spec, "params", array());
        $order = array();
        $visit = function ($name) use (&$visit, &$order, $defs) {
            if (in_array($name, $order, true)) {
                return;
            }
            foreach (Utility::get($defs[$name], "dependsOn", array()) as $parent) {
                $visit($parent);
            }
            $order[] = $name;
        };
        foreach (array_keys($defs) as $name) {
            $visit($name);
        }
        foreach ($order as $name) {
            $options = Utility::get($defs[$name], "options");
            if (!is_array($options) || !isset($options["data"])) {
                continue;
            }
            $sub = new SpecReport($this->spec, array_merge($this->specOptions, array(
                "__params" => $this->specParams,
                "__only" => array($options["data"]),
            )));
            $sub->run();
            $choices = array();
            foreach ($sub->dataStore($options["data"])->data() as $row) {
                $value = Utility::get($row, $options["value"]);
                if ($value !== null) {
                    $choices[] = array($value, isset($options["label"]) ? Utility::get($row, $options["label"], $value) : $value);
                }
            }
            $this->specParams->restrict($name, $choices);
        }
    }

    /**
     * The report's params: typed values (the defaults declared in the spec, overridden by valid
     * values in options["params"]; undeclared names are ignored) and the notices for invalid ones
     *
     * @return Params
     */
    public function getSpecParams()
    {
        return $this->specParams;
    }

    protected function settings()
    {
        $sources = Utility::get($this->specOptions, "dataSources", array());
        foreach (Utility::get($this->spec, "data", array()) as $store => $def) {
            if (isset($def["rows"])) {
                $sources["__rows_" . $store] = array(
                    "class" => "\\koolreport\\datasources\\ArrayDataSource",
                    "dataFormat" => "associate",
                    "data" => $def["rows"],
                );
            }
        }
        return array("dataSources" => $sources);
    }

    protected function setup()
    {
        $data = Utility::get($this->spec, "data", array());
        $nodes = array();
        $build = function ($store) use (&$build, &$nodes, $data) {
            if (isset($nodes[$store])) {
                return $nodes[$store];
            }
            $def = $data[$store];
            if (isset($def["join"])) {
                $j = $def["join"];
                $class = Utility::get($j, "type", "inner") === "left" ? "koolreport\\processes\\LeftJoin" : "koolreport\\processes\\Join";
                $node = new $class($build($j["left"]), $build($j["right"]), $j["on"]);
            } elseif (isset($def["rows"])) {
                $node = $this->src("__rows_" . $store);
            } elseif (isset($def["dataset"])) {
                $ds = $this->specOptions["datasets"][$def["dataset"]];
                $bound = array_merge(Utility::get($ds, "params", array()), $this->bindings(Utility::get($def, "params", array())));
                $node = $this->src($ds["source"])->query($ds["query"])->params($bound);
            } else {
                $node = $this->src($def["source"]);
                if (isset($def["query"])) {
                    $node = $node->query($def["query"])->params($this->bindings(Utility::get($def, "params", array())));
                }
            }
            foreach (Utility::get($def, "steps", array()) as $step) {
                $process = $this->buildStep(key($step), current($step));
                if ($process !== null) {
                    $node = $node->pipe($process);
                }
            }
            return $nodes[$store] = $node;
        };
        foreach (Utility::get($this->specOptions, "__only", array_keys($data)) as $store) {
            $build($store)->pipe($this->dataStore($store));
        }
    }

    /**
     * Query bindings: ":name" => literal, or "@param" (also "@period.start", "@period.end",
     * "@country.all") for a report param
     */
    protected function bindings($params)
    {
        $bound = array();
        foreach ($params as $key => $value) {
            $key = $key[0] === ":" ? $key : ":" . $key;
            $bound[$key] = Params::reference($value) !== null
                ? $this->specParams->get(substr($value, 1), true)
                : $value;
        }
        return $bound;
    }

    /**
     * Filter conditions with their "@param" values filled in. A condition on a param that is
     * "all" or empty is dropped; [column, "between", "@range"] keeps the range's both ends.
     */
    protected function filterConditions($conditions)
    {
        $result = array();
        foreach ($conditions as $condition) {
            $ref = isset($condition[2]) ? Params::reference($condition[2]) : null;
            if ($ref === null) {
                $result[] = $condition;
                continue;
            }
            if ($this->specParams->isUnset($ref[0])) {
                continue;
            }
            $value = $this->specParams->get(substr($condition[2], 1));
            if (is_array($value) && isset($value["start"])) {
                // a date range: both ends inclusive, the end through the end of its day
                $result[] = array($condition[0], $condition[1] === "notBetween" ? "notBetweenInclusive" : "betweenInclusive", $value["start"], $value["end"] . " 23:59:59");
            } else {
                $condition[2] = $value;
                if (isset($condition[3]) && Params::reference($condition[3]) !== null) {
                    $condition[3] = $this->specParams->get(substr($condition[3], 1));
                }
                $result[] = $condition;
            }
        }
        return $result;
    }

    /**
     * The process for one step, or null when it has nothing to do (a filter whose conditions
     * were all dropped)
     */
    protected function buildStep($name, $p)
    {
        $class = Registry::$steps[$name];
        switch ($name) {
        case "filter":
            $conditions = $this->filterConditions($p);
            return $conditions ? new $class($conditions) : null;
        case "limit":
            if (Params::reference($p) !== null) {
                $p = $this->specParams->get(substr($p, 1));
            }
            return new $class(is_array($p) ? $p : array($p));
        case "calculate":
            $columns = array();
            foreach ($p as $column => $expression) {
                $columns[$column] = Expression::compile($expression, $this->specParams);
            }
            return new $class($columns);
        case "group":
            $settings = array();
            foreach ($p as $key => $columns) {
                $settings[$key] = is_array($columns) ? implode(",", $columns) : $columns;
            }
            return new $class($settings);
        case "only":
        case "remove":
            return new $class(array_values($p));
        case "pivot":
            $dimensions = array();
            foreach (array("rows" => "row", "columns" => "column") as $from => $to) {
                if (isset($p[$from])) {
                    $dimensions[$to] = is_array($p[$from]) ? implode(",", $p[$from]) : $p[$from];
                }
            }
            $aggregates = array();
            foreach ($p["aggregates"] as $op => $columns) {
                $aggregates[$op] = is_array($columns) ? implode(",", $columns) : $columns;
            }
            return new $class(array("dimensions" => $dimensions, "aggregates" => $aggregates));
        }
        return new $class($p);
    }

    /**
     * Render: always the spec view, whatever the class name of a subclass
     */
    public function render($view = null, $return = false)
    {
        if (is_bool($view)) {
            $return = $view;
        }
        return parent::render("SpecReport", $return);
    }

    /**
     * The HTML of an input form
     *
     * @param array|null $names  The params to show; null: every param with a label
     * @param string     $submit The button text
     *
     * @return string
     */
    public function formHtml($names = null, $submit = "Apply")
    {
        if ($names === null) {
            $names = array();
            foreach ($this->specParams->defs() as $name => $def) {
                if (isset($def["label"])) {
                    $names[] = $name;
                }
            }
        }
        if (!$names) {
            return "";
        }
        return Form::render($this, $names, $submit, Utility::get($this->specOptions, "query", $_GET));
    }

    /**
     * The params to create a layout widget with
     *
     * @param array $node A layout node with "widget"
     *
     * @return array
     */
    public function widgetParams($node)
    {
        $params = $node;
        unset($params["widget"], $params["data"]);
        if (isset($node["data"])) {
            $params["dataSource"] = $this->dataStore($node["data"]);
            $params["dataStore"] = $params["dataSource"];
        }
        // Card: value/baseValue name a column of the data store; its first row is shown.
        foreach (array("value", "baseValue") as $key) {
            if (isset($node[$key], $node["data"]) && is_string($node[$key]) && !is_numeric($node[$key])) {
                $params[$key] = $this->dataStore($node["data"])->get(0, $node[$key]);
            }
        }
        if (Registry::widgetClass($node["widget"]) === "koolreport\\widgets\\koolphp\\Card") {
            unset($params["dataSource"], $params["dataStore"]);
        }
        if (isset($params["columns"]) && is_array($params["columns"])) {
            foreach ($params["columns"] as $column => $settings) {
                if (is_array($settings) && isset($settings["format"]) && is_string($settings["format"])) {
                    $ast = Expression::bindParams(Expression::parse($settings["format"]), $this->specParams);
                    $params["columns"][$column]["formatValue"] = function ($value, $row = null) use ($ast) {
                        return Expression::evaluate($ast, array_merge(is_array($row) ? $row : array(), array("value" => $value)));
                    };
                    unset($params["columns"][$column]["format"]);
                }
            }
        }
        return $params;
    }
}
