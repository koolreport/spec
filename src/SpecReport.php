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
     * @param array|string $spec    The spec: an array, a JSON string, or a .json/.yaml file path
     * @param array        $options dataSources, datasets, params, strict (see the class comment)
     *
     * @throws SpecException When the spec is not valid
     */
    public function __construct($spec, $options = array())
    {
        $this->spec = static::load($spec);
        $this->specOptions = $options;
        Validator::assertValid($this->spec, $options);
        $this->viewDir = __DIR__;
        parent::__construct($this->paramValues());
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
     * Param values: the defaults declared in the spec, overridden by options["params"], cast to the
     * declared types. Undeclared values are ignored, so a request cannot inject other params.
     */
    protected function paramValues()
    {
        $given = Utility::get($this->specOptions, "params", array());
        $values = array();
        foreach (Utility::get($this->spec, "params", array()) as $name => $def) {
            $value = array_key_exists($name, $given) ? $given[$name] : Utility::get($def, "default");
            switch (Utility::get($def, "type", "string")) {
            case "integer": $value = $value === null ? null : (int)$value; break;
            case "number": $value = $value === null ? null : $value + 0; break;
            case "boolean": $value = (bool)$value; break;
            case "list": $value = $value === null ? array() : (array)$value; break;
            default: $value = $value === null ? null : (is_array($value) ? reset($value) : (string)$value);
            }
            $values[$name] = $value;
        }
        return $values;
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
                $node = $node->pipe($this->buildStep(key($step), current($step)));
            }
            return $nodes[$store] = $node;
        };
        foreach (array_keys($data) as $store) {
            $build($store)->pipe($this->dataStore($store));
        }
    }

    /**
     * Query bindings: ":name" => literal, or "@param" for a report param
     */
    protected function bindings($params)
    {
        $bound = array();
        foreach ($params as $key => $value) {
            $key = $key[0] === ":" ? $key : ":" . $key;
            $bound[$key] = is_string($value) && strpos($value, "@") === 0
                ? Utility::get($this->params, substr($value, 1))
                : $value;
        }
        return $bound;
    }

    protected function buildStep($name, $p)
    {
        $class = Registry::$steps[$name];
        switch ($name) {
        case "limit":
            return new $class(is_array($p) ? $p : array($p));
        case "calculate":
            $columns = array();
            foreach ($p as $column => $expression) {
                $columns[$column] = Expression::compile($expression);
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
                    $ast = Expression::parse($settings["format"]);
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
