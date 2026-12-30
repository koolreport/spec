<?php
/**
 * A KoolReport report defined by a declarative spec (JSON, or YAML with symfony/yaml) instead of
 * PHP code. The spec is validated before anything runs; data access goes only through the data
 * sources and datasets configured here in PHP; expressions are evaluated without eval().
 *
 *   $report = new \koolreport\spec\SpecReport(__DIR__ . "/sales.json", array(
 *       "dataSources" => array("shop" => array("connectionString" => "mysql:host=localhost;dbname=shop",
 *                                              "username" => "u", "password" => "p")),
 *       "datasets" => array(),          // optional: name => array("source", "query", "params" (fixed),
 *                                       //   "defaults" (values the spec may replace), "label", "description",
 *                                       //   "columns" => name => array("label", "type", "hidden" => true))
 *       "params" => $_GET,              // values for the spec's declared params
 *       "strict" => false,              // true: datasets/rows/joins/from only, no queries, no JavaScript
 *       "today" => null,                // optional fixed "today" for relative dates, e.g. "2005-05-31"
 *       "timezone" => null,             // optional, default date_default_timezone_get()
 *       "weekStart" => "monday",        // or "sunday"
 *       "request" => $_GET,             // the URL values the input form keeps (default $_GET; "query"
 *                                       //   before 1.0, still read)
 *       "extensions" => array(           // PHP the spec may use by name (see docs/SPEC.md, Extensions)
 *           "steps" => array(),             //   name => Process class, or function ($settings, $report): Process
 *           "functions" => array(),         //   name => function (...$args), usable in expressions
 *           "layout" => array(),            //   name => function ($report, $node): HTML (returned or printed)
 *       ),
 *       "explain" => false,             // true: "how this report works" and, under each widget,
 *                                       // "how was this computed" (queries, bound values, row counts)
 *       "export" => array("pdf" => array(    // how the PDF download is made (see Pdf)
 *           "engine" => "phantomjs",          //   or "chrome" ("binary"), "mpdf" (no charts), "cloud" ("token")
 *       )),
 *       "limits" => null,               // array("rows" => 100000, "seconds" => 20) by default in strict mode,
 *                                       //   none otherwise: the run stops with a LimitException when a source,
 *                                       //   a join or a data store has more rows, or the report runs longer;
 *                                       //   false: no limits; a key set to null: no limit of that kind
 *   ));
 *   $report->run()->render();
 *
 * A subclass may add data sources in settings() or with traits, e.g. in Laravel:
 *
 *   class Report extends \koolreport\spec\SpecReport { use \koolreport\laravel\Friendship; }
 *
 * makes the app's database connections ("mysql", ...) available to specs by name. A subclass keeps
 * this constructor's signature (choices from data are computed with new static(...)).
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
    use ExcelPlace;

    protected $spec;
    protected $specOptions;
    /**
     * @var Params
     */
    protected $specParams;

    /**
     * With the "explain" option: per data store, where its rows came from and each stage's row
     * count (see lineage())
     */
    protected $lineage = array();

    /**
     * While printHtml() renders: array("engine" => ..., "boxes" => ...), else null
     */
    protected $printing;

    /**
     * While an Excel file is made: koolreport/excel's handler, which its widgets look for here
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public $excelExportHandler;

    /**
     * Where the last workbook has its blocks, for editors: list of array("sheet" => name, "path" => the block in the spec,
     * "kind", "range" => cells)
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public $excelBlocks = array();

    /**
     * The export the workbook is made for
     *
     * @var string|null
     */
    protected $excelName;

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
        if (!isset($options["__started"])) {
            $options["__started"] = microtime(true);   // the "seconds" limit counts from here (choices included)
        }
        $this->specOptions = $options;
        static::limitsOf($options);   // a wrong "limits" option is an error before anything runs
        Pdf::options($options);       // and so is a wrong "export"
        $this->viewDir = __DIR__;
        if (isset($options["__params"])) {
            // a run of the stores that list a param's choices (see resolveChoices)
            $this->specParams = $options["__params"];
        } else {
            // Data source names are checked in setup(), once settings() and traits such as
            // koolreport\laravel\Friendship have added their sources.
            Validator::assertValid($this->spec, array_diff_key($options, array("dataSources" => true)));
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
     * Read a spec from an array, a JSON string or a file, without its "x-" keys (data for editors and other
     * tools, see Registry::withoutEditorKeys)
     *
     * @param array|string $spec The spec
     *
     * @return array
     * @throws SpecException When it cannot be read
     */
    public static function load($spec)
    {
        return Registry::withoutEditorKeys(static::read($spec));
    }

    /**
     * A spec as given, "x-" keys included (the editor's own keys; load() leaves them out)
     *
     * @param array|string $spec The spec
     *
     * @return array
     * @throws SpecException When it cannot be read
     */
    public static function read($spec)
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
        list($order) = Registry::dependencyOrder(array_keys($defs), function ($name) use ($defs) {
            return Utility::get($defs[$name], "dependsOn", array());
        });
        foreach ($order as $name) {
            $options = Utility::get($defs[$name], "options");
            if (!is_array($options) || !isset($options["data"])) {
                continue;
            }
            // the same class, so a subclass's traits (and their data sources) apply
            $sub = new static($this->spec, array_merge($this->specOptions, array(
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

    /** @internal Whether it runs in strict mode */
    public function isStrict()
    {
        return !empty($this->specOptions["strict"]);
    }

    /**
     * The report's params: typed values (the defaults declared in the spec, overridden by valid
     * values in options["params"]; undeclared names are ignored) and the notices for invalid ones
     *
     * @return Params
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function getSpecParams()
    {
        return $this->specParams;
    }

    /**
     * The report's inputs as JSON Schema, for an assistant that turns a person's words ("France, last
     * quarter") into the URL values: names, types, labels, notes, choices (also those from data, for the
     * values in effect), defaults, limits, and the values in effect. The report still checks every value.
     *
     * @return array JSON Schema (draft 2020-12), ready for json_encode
     */
    public function describeInputs()
    {
        return Params::schema($this->spec, $this->specParams);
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

    /** The default "limits" in strict mode */
    const LIMITS = array("rows" => 100000, "seconds" => 20);

    /**
     * The limits a run has, from the "limits" option (by default LIMITS in strict mode, none otherwise)
     *
     * @param array $options The report's options
     *
     * @return array|null array("rows" => int|null, "seconds" => float|null), or null for none
     * @throws SpecException When the option is not false, null or an array of rows and seconds
     *
     * @internal Not part of the stable API: the "limits" option is
     */
    public static function limitsOf($options)
    {
        $given = array_key_exists("limits", $options) ? $options["limits"] : null;
        if ($given === false || ($given === null && empty($options["strict"]))) {
            return null;
        }
        if ($given !== null && !is_array($given)) {
            throw new SpecException(array(array("path" => "", "message" => "the option \"limits\" must be false or an array with \"rows\" and \"seconds\"")));
        }
        $limits = array_merge(static::LIMITS, (array) $given);
        foreach ($limits as $key => $value) {
            if (!array_key_exists($key, static::LIMITS)) {
                throw new SpecException(array(array("path" => "", "message" => "the option \"limits\" has \"$key\": it takes \"rows\" and \"seconds\"")));
            }
            if ($value === false) {
                $limits[$key] = $value = null;
            }
            if ($value !== null && (!is_numeric($value) || $value <= 0 || ($key === "rows" && (int) $value != $value))) {
                throw new SpecException(array(array("path" => "", "message" => "the option \"limits\": \"$key\" must be " . ($key === "rows" ? "a whole number" : "a number") . " above 0, or null for no limit")));
            }
        }
        if ($limits["rows"] === null && $limits["seconds"] === null) {
            return null;
        }
        return array("rows" => $limits["rows"] === null ? null : (int) $limits["rows"], "seconds" => $limits["seconds"] === null ? null : (float) $limits["seconds"]);
    }

    protected function setup()
    {
        $sources = array();
        foreach (array_keys(Utility::get($this->reportSettings, "dataSources", array())) as $name) {
            if (strpos($name, "__rows_") !== 0) {
                $sources[] = $name;
            }
        }
        $errors = Validator::checkSourceNames($this->spec, $sources);
        if ($errors) {
            throw new SpecException($errors);
        }
        $data = Utility::get($this->spec, "data", array());
        $nodes = array();
        // guards for the "limits" option: after each source and join, and before each data store
        $limits = static::limitsOf($this->specOptions);
        $started = $this->specOptions["__started"];
        $guard = function ($node, $path, $what) use ($limits, $started) {
            return $limits === null ? $node : $node->pipe(new Limit($path, $what, $limits["rows"], $limits["seconds"], $started));
        };
        $build = function ($store) use (&$build, &$nodes, $data, $guard) {
            if (isset($nodes[$store])) {
                return $nodes[$store];
            }
            $def = $data[$store];
            $bound = array();   // the values bound into its query, also for the explanation
            if (isset($def["join"])) {
                $j = $def["join"];
                $class = Registry::$joins[Utility::get($j, "type", "inner")];
                $node = $guard(new $class($build($j["left"]), $build($j["right"]), $j["on"]), "data.$store", "the join makes");
            } elseif (isset($def["from"])) {
                // the other store's last node: its rows go to both stores (a node pipes to every destination)
                $node = $build($def["from"]);
            } elseif (isset($def["rows"])) {
                $node = $this->src("__rows_" . $store);
            } elseif (isset($def["dataset"])) {
                $ds = $this->specOptions["datasets"][$def["dataset"]];
                // The dataset's "defaults", then the spec's values, then its "params", which are fixed (the
                // validator rejects a spec that sets one)
                $bound = array_merge(Utility::get($ds, "defaults", array()),
                    $this->bindings(Utility::get($def, "params", array())), Utility::get($ds, "params", array()));
                $node = $this->src($ds["source"])->query($ds["query"])->params($bound);
                foreach (static::datasetProcesses($ds) as $process) {   // hidden columns out, labels and types in
                    $node = $node->pipe(new $process[0]($process[1]));
                }
            } else {
                $node = $this->src($def["source"]);
                if (isset($def["query"])) {
                    $bound = $this->bindings(Utility::get($def, "params", array()));
                    $node = $node->query($def["query"])->params($bound);
                }
            }
            if (!isset($def["join"]) && !isset($def["from"])) {
                $node = $guard($node, "data.$store", "it reads");
            }
            $explain = !empty($this->specOptions["explain"]);
            if ($explain) {
                $counter = new Counter();
                $node = $node->pipe($counter);
                $this->lineage[$store] = array("source" => $def, "rows" => $counter, "bound" => $bound, "steps" => array());
            }
            foreach (Utility::get($def, "steps", array()) as $step) {
                $name = Registry::stepName($step);
                $process = $this->buildStep($name, $step[$name]);
                foreach ($process === null ? array() : (is_array($process) ? $process : array($process)) as $p) {
                    $node = $node->pipe($p);
                }
                if ($explain) {
                    $counter = new Counter();
                    $node = $node->pipe($counter);
                    $this->lineage[$store]["steps"][] = array("step" => $step, "rows" => $counter, "skipped" => $process === null);
                }
            }
            return $nodes[$store] = $node;
        };
        foreach (Utility::get($this->specOptions, "__only", array_keys($data)) as $store) {
            $node = $guard($build($store), "data.$store", "it holds");
            if (!empty($this->specOptions["strict"])) {
                $node = $node->pipe(new Names());
            }
            $node->pipe($this->dataStore($store));
        }
    }

    /**
     * With the "explain" option, after run(): per data store, its source, the values bound into
     * its query, the rows the source gave, and each step with the rows after it
     *
     * @return array store => array("source", "bound", "rows" (int), "columns", "sample", "steps" => list of
     *               array("step", "rows", "skipped", "columns", "sample")); columns as Counter::columns(), sample the
     *               first rows
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function lineage()
    {
        $out = array();
        foreach ($this->lineage as $store => $l) {
            $steps = array();
            foreach ($l["steps"] as $s) {
                $steps[] = array("step" => $s["step"], "rows" => $s["rows"]->rows, "skipped" => $s["skipped"],
                    "columns" => $s["rows"]->columns(), "sample" => $s["rows"]->sample);
            }
            $out[$store] = array("source" => $l["source"], "bound" => $l["bound"], "rows" => $l["rows"]->rows, "steps" => $steps,
                "columns" => $l["rows"]->columns(), "sample" => $l["rows"]->sample);
        }
        return $out;
    }

    /**
     * With the "explain" option: the folded "how was this computed?" panel under a widget showing
     * a data store: the inputs in effect, then where its rows came from, each step and the rows
     * after it (joined stores first)
     *
     * @param string $store The data store
     *
     * @return string HTML
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function computedHtml($store)
    {
        $explainer = new Explainer($this->spec);
        $lineage = $this->lineage();
        $html = "<details class=\"koolreport-spec-computed\"><summary>How was this computed?</summary>";
        $inputs = "";
        foreach ($this->specParams->defs() as $name => $def) {
            $inputs .= "<li>" . htmlspecialchars($explainer->inputName($name)) . ": <b>" . htmlspecialchars($this->specParams->display($name)) . "</b></li>";
        }
        if ($inputs !== "") {
            $html .= "<p>Inputs in effect:</p><ul>$inputs</ul>";
        }
        $html .= $this->lineageHtml($store, $lineage, $explainer, array());
        return $html . "</details>";
    }

    protected function lineageHtml($store, $lineage, $explainer, $seen)
    {
        if (!isset($lineage[$store]) || in_array($store, $seen, true)) {
            return "";
        }
        $seen[] = $store;
        $l = $lineage[$store];
        $def = $l["source"];
        $html = "";
        foreach (Registry::storeInputs($def) as $input) {   // the stores it reads first
            $html .= $this->lineageHtml($input, $lineage, $explainer, $seen);
        }
        $rows = function ($n) {
            return " <b>→ " . number_format($n) . " row" . ($n === 1 ? "" : "s") . "</b>";
        };
        $html .= "<p><b>" . htmlspecialchars($store) . "</b></p><ol><li>" . preg_replace('/\*\*(.+?)\*\*/', '<b>$1</b>', htmlspecialchars(ucfirst($explainer->describeSource($def))));
        if (isset($def["query"]) && isset($def["source"])) {
            $html .= "<pre style=\"white-space:pre-wrap\"><code>" . htmlspecialchars(Explainer::formatSql($def["query"])) . "</code></pre>";
        }
        if ($l["bound"]) {
            $refs = Utility::get($def, "params", array());
            $values = array();
            foreach ($l["bound"] as $key => $value) {
                $text = is_array($value) ? "(" . implode(", ", array_map("json_encode", $value)) . ")" : json_encode($value);
                // the empty value that stands for "All"
                $ref = isset($refs[$key]) ? Params::reference($refs[$key]) : null;
                $all = $ref !== null && $ref[1] === null && $this->specParams->isAll($ref[0]) ? " (All)" : "";
                $values[] = htmlspecialchars($key) . " = <code>" . htmlspecialchars($text) . "</code>" . $all;
            }
            $html .= "Values used: " . implode(", ", $values) . "<br>";
        }
        $html .= $rows($l["rows"]);
        if (isset($def["note"])) {
            $html .= "<br><i>Note: " . htmlspecialchars($def["note"]) . "</i>";
        }
        $html .= "</li>";
        foreach ($l["steps"] as $s) {
            $name = Registry::stepName($s["step"]);
            $html .= "<li>" . htmlspecialchars(ucfirst($explainer->describeStep($name, $s["step"][$name])));
            $html .= $s["skipped"] ? " <i>(not applied: its inputs are All or empty)</i>" : $rows($s["rows"]);
            if (isset($s["step"]["note"])) {
                $html .= "<br><i>Note: " . htmlspecialchars($s["step"]["note"]) . "</i>";
            }
            $html .= "</li>";
        }
        return $html . "</ol>";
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
            // A condition on an input that is All or empty is left out; each @reference takes the input's value
            foreach (array(2, 3) as $at) {
                $ref = isset($condition[$at]) ? Params::reference($condition[$at]) : null;
                if ($ref !== null) {
                    if ($this->specParams->isUnset($ref[0])) {
                        continue 2;
                    }
                    $condition[$at] = $this->specParams->get(substr($condition[$at], 1));
                }
            }
            if (is_array($condition[2]) && isset($condition[2]["start"])) {
                // a date range: both ends inclusive, the end through the end of its day
                $condition = array($condition[0], $condition[1] === "notBetween" ? "notBetweenInclusive" : "betweenInclusive",
                    $condition[2]["start"], $condition[2]["end"] . " 23:59:59");
            }
            $result[] = $condition;
        }
        return $result;
    }

    /**
     * The process for one step, or null when it has nothing to do (a filter whose conditions
     * were all dropped)
     */
    protected function buildStep($name, $p)
    {
        $extension = $this->extension("steps", $name);
        if ($extension !== null) {
            // registered in PHP: a Process class, or a function that returns a Process
            $process = is_string($extension) ? new $extension($p) : call_user_func($extension, $p, $this);
            if (!$process instanceof \koolreport\core\Process) {
                throw new SpecException(array(array("path" => "options.extensions.steps.$name", "message" => "must return a koolreport\\core\\Process")));
            }
            return $process;
        }
        $class = Registry::stepClass($name, $p);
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
                $exp = Expression::compile($expression, $this->specParams, $this->extensions("functions"));
                // a column of text is typed so (KoolReport takes a calculated column for a number)
                $type = Expression::resultType(Expression::bindParams(Expression::parse($expression, array_keys($this->extensions("functions"))), $this->specParams));
                $columns[$column] = $type === "string" ? array("exp" => $exp, "type" => "string") : $exp;
            }
            return new $class($columns);
        case "group":   // then only the grouped and aggregated columns (Registry::groupColumns)
            return array(new $class(Registry::stepSettings($name, $p)), new \koolreport\processes\OnlyColumn(Registry::groupColumns($p)));
        }
        return new $class(Registry::stepSettings($name, $p));
    }

    /**
     * Render: always the spec view, whatever the class name of a subclass
     */
    public function render($view = null, $return = false)
    {
        if (is_bool($view)) {
            $return = $view;
        }
        if ($this->excelExportHandler !== null) {   // the workbook's page (SpecExcel.view.php), asked for by the handler
            return parent::render($view, $return);
        }
        // An export link was followed: send the file instead of the page and end the request.
        // (A page that prints HTML before render() calls sendExport() first.)
        if (!$return && $this->exportRequest() !== null) {
            if (!headers_sent()) {
                $this->sendExport();
                exit;
            }
            // the page printed HTML first: say how to serve downloads instead of failing quietly
            echo "<p class=\"koolreport-spec-notice\">The download cannot start: this page printed HTML before the report. "
                . "Call \$report->sendExport() after run() and before any output.</p>\n";
        }
        return parent::render("SpecReport", $return);
    }

    /**
     * The export the URL asks for, if a shown export node offers it: array(format, store) for ?__export=csv&__export_data=orders,
     * array(name, null) for ?__export=pdf-1, else null
     *
     * @return array|null
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function exportRequest()
    {
        $query = $this->requestValues();
        $format = Utility::get($query, "__export");
        $store = Utility::get($query, "__export_data");
        if (!is_string($format) || ($store !== null && !is_string($store))) {
            return null;
        }
        foreach (Registry::layoutNodes(Utility::get($this->spec, "layout", array())) as $node) {
            if (isset($node["export"]) && $this->visible($node) && in_array($format, (array)$node["export"], true)
                && ($store === null ? !isset($node["data"]) : in_array($store, (array)Utility::get($node, "data", array()), true))
            ) {
                return array($format, $store);
            }
        }
        return null;
    }

    /**
     * If the URL asks for an export, send the file (headers and content) and return true. Call it
     * before any output when the page prints HTML before render():
     *
     *   $report->run();
     *   if ($report->sendExport()) { exit; }
     *
     * @return bool
     */
    public function sendExport()
    {
        $request = $this->exportRequest();
        if ($request === null) {
            return false;
        }
        $file = $this->exportFile($request[0], $request[1]);
        if (!headers_sent()) {
            header("Content-Type: " . $file["type"]);
            header("Content-Disposition: attachment; filename=\"" . $file["name"] . "\"");
            header("Content-Length: " . strlen($file["content"]));
            header("Cache-Control: no-store");
        }
        echo $file["content"];
        return true;
    }

    /**
     * The report as a file: one of the spec's "exports", or a data store with the columns and labels it is shown with
     *
     * @param string      $name  The name of an export (exportFile("pdf-1")); its PDF or picture is made by the engine of the option
     *                           "export", a workbook by KoolReport Pro (koolreport/excel), csv and json are built in. With a store, a format: "csv" (built in)
     *                           or "xlsx" (koolreport/excel)
     * @param string|null $store The data store
     *
     * @return array array("name" => file name, "type" => media type, "content" => bytes)
     * @throws SpecException When the format needs a package that is not installed, or the PDF engine fails
     */
    public function exportFile($name, $store = null)
    {
        if ($store === null) {
            $export = Exports::get($this->spec, $name);
            $type = $export["type"];
            $file = Exports::fileName($export, isset($this->spec["title"]) ? $this->specParams->interpolate($this->spec["title"]) : "") . "-" . date("Y-m-d") . ".$type";
            $content = Exports::onPaper($export) ? Pdf::make($this, $name, Pdf::options($this->specOptions, $type))
                : (Exports::isData($export) ? $this->dataFile($name, $export) : $this->workbook($name));
            return array("name" => $file, "type" => Exports::mediaType($type), "content" => $content);
        }
        if (!isset(Vocabulary::EXPORT_FORMATS[$name])) {
            throw new SpecException("A data store can be downloaded as: " . implode(", ", array_keys(Vocabulary::EXPORT_FORMATS)));
        }
        $file = $store . "-" . date("Y-m-d");
        if ($name === "xlsx") {
            return array("name" => "$file.xlsx", "type" => Excel::TYPES["xlsx"], "content" => $this->workbook(null, $store));
        }
        return array("name" => "$file.csv", "type" => DataFile::TYPES["csv"], "content" => DataFile::csvText($this->dataStore($store)->data(), $this->exportColumns($store)));
    }

    /**
     * An export of the type csv or json: the rows of its data store
     */
    protected function dataFile($name, $export)
    {
        $store = $this->dataStore($export["data"]);
        $columns = Exports::columns($export);
        $known = Utility::get($store->meta(), "columns", array());
        $unknown = $columns === null || !$known ? array() : array_diff(array_keys($columns), array_keys($known));
        if ($unknown) {
            throw new SpecException("The export \"$name\": the data \"" . $export["data"] . "\" has no column \"" . reset($unknown) . "\"; it has: " . implode(", ", array_keys($known)));
        }
        $columns = $columns === null ? $this->exportColumns($export["data"]) : $columns;
        return $export["type"] === "json" ? DataFile::jsonText($store->data(), $columns)
            : DataFile::csvText($store->data(), $columns, isset($export["delimiter"]) ? $export["delimiter"] : ",", !isset($export["header"]) || $export["header"]);
    }

    /**
     * An Excel workbook: an export (see Excel), or a data store
     */
    protected function workbook($name, $store = null)
    {
        if (!class_exists("koolreport\\excel\\ExportHandler")) {
            throw new SpecException("Export to Excel needs KoolReport Pro (package koolreport/excel): https://www.koolreport.com/pro");
        }
        if ($store === null) {
            $shown = array_filter(Excel::book($this->spec, $name), function ($sheet) {
                return (bool)array_filter(array_column($sheet["layout"], "node"), array($this, "visible"));
            });
            if (!$shown) {
                throw new SpecException("Export to Excel: " . (isset(Exports::get($this->spec, $name)["sheets"]) ? "no sheet of \"$name\" has anything to show" : "no table, chart or card shows data"));
            }
            $this->excelBlocks = array();
            $this->excelName = $name;
        }
        $viewDir = $this->viewDir;
        try {
            return Excel::write($this->dataStores, function () use ($store) {
                $handler = new \koolreport\excel\ExportHandler($this, $this->dataStores);
                if ($store !== null) {
                    return $handler->exportToExcel(array("dataStores" => array($store => array("columns" => $this->sheetColumns($store)))));
                }
                $this->excelExportHandler = $handler;
                return $handler->exportToExcel("SpecExcel", array("viewDir" => __DIR__));
            }, $name === null ? "xlsx" : Exports::get($this->spec, $name)["type"]);
        } finally {
            $this->excelExportHandler = null;
            $this->viewDir = $viewDir;
        }
    }

    /**
     * The columns of exportColumns() with the formats they are shown with
     */
    protected function sheetColumns($store)
    {
        $columns = static::exportColumnsOf(Registry::layoutNodes(Utility::get($this->spec, "layout", array())), $store, true);
        if ($columns !== null) {
            return $columns;
        }
        return array_map(function ($label) {
            return array("label" => $label);
        }, $this->exportColumns($store));
    }

    /**
     * A title as a file name: letters and digits joined by dashes ("report" when none is left)
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function fileName($title)
    {
        $name = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', "-", $title), "-"));
        return $name === "" ? "report" : substr($name, 0, 80);
    }

    /**
     * The report as a whole HTML page to print: every row, no paging, form or links, on the paper of an export
     *
     * @param string|null $name  The export; null: one that follows the page, on A4
     * @param string     $engine The PDF engine it is for (what it cannot draw is left out); "chrome" draws everything
     * @param array|null $assets Where the page's scripts are put for it: array("path", "url"); null: as on the screen
     * @param array      $boxes  See PrintMode::css()
     *
     * @return string HTML
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function printHtml($name = null, $engine = "chrome", $assets = null, $boxes = array())
    {
        $settings = $this->reportSettings;
        $viewDir = $this->viewDir;
        $this->printing = array("name" => $name, "engine" => $engine, "boxes" => $boxes);
        $this->viewDir = __DIR__;
        if ($assets !== null) {
            $this->reportSettings["assets"] = $assets;
        }
        try {
            return parent::render("SpecPrint", true);
        } finally {
            $this->reportSettings = $settings;
            $this->viewDir = $viewDir;
            $this->printing = null;
        }
    }

    protected function printCss()
    {
        return PrintMode::css(PrintMode::paper(Exports::get($this->spec, $this->printing["name"])), $this->printing["boxes"], $this->printing["engine"]);
    }

    /**
     * Whether a layout node is on the printed page: shown, not a form or links, and drawn by the engine
     */
    protected function prints($node)
    {
        return $this->visible($node) && PrintMode::onPaper($node, $this->printing["engine"]);
    }

    /**
     * The columns of an export, key => label: those of the widget shown with the export node (see
     * exportColumnsOf()), else every column of the store
     */
    protected function exportColumns($store)
    {
        $columns = static::exportColumnsOf(Registry::layoutNodes(Utility::get($this->spec, "layout", array())), $store);
        if ($columns !== null) {
            return $columns;
        }
        $columns = array();
        foreach (array_keys(Utility::get($this->dataStore($store)->meta(), "columns", array())) as $key) {
            $columns[$key] = $key;
        }
        return $columns;
    }

    /**
     * The "about" block as HTML: what the report is for, its terms and assumptions, folded so it does not push the
     * data down (the page shows it, and an ejected report's view)
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function aboutHtml($about)
    {
        $out = "<details class=\"koolreport-spec-about\"><summary>About this report</summary>\n";
        if (isset($about["purpose"])) {
            $out .= "<p>" . htmlspecialchars($about["purpose"]) . "</p>\n";
        }
        if (isset($about["request"])) {
            $out .= "<p><i>Requested: " . htmlspecialchars($about["request"]) . "</i></p>\n";
        }
        if (!empty($about["definitions"])) {
            $out .= "<dl>";
            foreach ($about["definitions"] as $term => $meaning) {
                $out .= "<dt>" . htmlspecialchars($term) . "</dt><dd>" . htmlspecialchars($meaning) . "</dd>";
            }
            $out .= "</dl>\n";
        }
        if (!empty($about["assumptions"])) {
            $out .= "<ul>";
            foreach ($about["assumptions"] as $assumption) {
                $out .= "<li>" . htmlspecialchars($assumption) . "</li>";
            }
            $out .= "</ul>\n";
        }
        return $out . "</details>\n";
    }

    /**
     * The columns a store is exported with, key => label, or null: those of the widget shown with the first export
     * node that offers the store (the first widget of the store with the same "when"), else those of the first
     * widget of the store. Static, so the ejected report exports the same columns.
     *
     * @param array  $layout  Registry::layoutNodes()
     * @param string $store   The data store
     * @param bool   $formats Key => settings of an Excel column (label, type, decimals...) instead of key => label
     *
     * @return array|null
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function exportColumnsOf($layout, $store, $formats = false)
    {
        $with = false;
        foreach ($layout as $node) {
            if (isset($node["export"], $node["data"]) && in_array($store, (array)$node["data"], true)) {
                $with = isset($node["when"]) ? $node["when"] : null;
                break;
            }
        }
        $first = null;
        foreach ($layout as $node) {
            if (!isset($node["widget"], $node["data"], $node["columns"]) || $node["data"] !== $store || !is_array($node["columns"])) {
                continue;
            }
            $columns = array();
            foreach ($node["columns"] as $key => $settings) {
                if (is_int($key)) {
                    $key = $settings;
                    $settings = array();
                }
                $columns[$key] = is_array($settings) && isset($settings["label"]) ? $settings["label"] : $key;
            }
            if ($formats) {
                $sheet = (array)Excel::columns($node);
                foreach ($columns as $key => $label) {   // no footer: these are the rows of one store, to work on
                    $columns[$key] = array("label" => $label) + array_diff_key(isset($sheet[$key]) ? $sheet[$key] : array(), array("footer" => 1, "footerText" => 1));
                }
            }
            if ((isset($node["when"]) ? $node["when"] : null) === $with) {
                return $columns;
            }
            $first = $first === null ? $columns : $first;
        }
        return $first;
    }

    /**
     * An export node: a download link per format and data store, or per export it names, with the current inputs
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function exportHtml($node)
    {
        $query = (array)$this->requestValues();
        $links = array();
        unset($query["__export"], $query["__export_data"]);
        foreach (isset($node["data"]) ? (array)$node["data"] : array(null) as $store) {
            foreach ((array)$node["export"] as $format) {
                $q = array_merge($query, array("__export" => $format), $store === null ? array() : array("__export_data" => $store));
                $text = Exports::text($this->spec, $node, $format, $store);
                $links[] = "<a class=\"koolreport-spec-export\" href=\"?" . htmlspecialchars(http_build_query($q)) . "\">" . htmlspecialchars($text) . "</a>";
            }
        }
        return "<p class=\"koolreport-spec-exports\">" . implode(" ", $links) . "</p>\n";
    }

    /**
     * The HTML of an input form
     *
     * @param array|null $names  The params to show; null: every param with a label
     * @param string     $submit The button text
     *
     * @return string
     *
     * @internal Not part of the stable API: it may change in a 1.x release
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
        return Form::render($this, $names, $submit, $this->requestValues());
    }

    /**
     * What the developer registered in PHP (option "extensions"): name => class or callable
     *
     * @param string $kind "steps", "functions" or "layout"
     *
     * @return array
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function extensions($kind)
    {
        $ext = isset($this->specOptions["extensions"][$kind]) && is_array($this->specOptions["extensions"][$kind]) ? $this->specOptions["extensions"][$kind] : array();
        return $ext;
    }

    protected function extension($kind, $name)
    {
        $ext = $this->extensions($kind);
        return $name !== null && isset($ext[$name]) ? $ext[$name] : null;
    }

    /**
     * A layout node {"extension": name, ...}: the function the developer registered, given the
     * report and the node; what it returns (if a string) or prints goes into the page
     *
     * @param array $node The layout node
     *
     * @return string HTML
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function extensionHtml($node)
    {
        $callable = $this->extension("layout", $node["extension"]);
        ob_start();
        $returned = call_user_func($callable, $this, $node);
        return ob_get_clean() . (is_string($returned) ? $returned : "");
    }

    /**
     * Whether a layout node is shown: its "when" holds (every param condition)
     *
     * @param array $node The layout node
     *
     * @return bool
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function visible($node)
    {
        if (!isset($node["when"]) || !is_array($node["when"])) {
            return true;
        }
        $values = $this->specParams->values();
        foreach ($node["when"] as $name => $condition) {
            $value = isset($values[$name]) ? $values[$name] : null;
            if ($condition === "set" || $condition === "unset") {
                if ($this->specParams->isUnset($name) === ($condition === "set")) {
                    return false;
                }
                continue;
            }
            $allowed = array_map("strval", is_array($condition) ? $condition : array($condition));
            $actual = array_map("strval", is_array($value) ? $value : array($value));
            if (!array_intersect($actual, $allowed)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The script drill uses, once per page: go to the same URL with params set and others cleared
     */
    /**
     * The URL values the page was asked with: the "request" option, else "query" (its name before 1.0), else $_GET
     *
     * @return array
     */
    protected function requestValues()
    {
        if (isset($this->specOptions["request"])) {
            return (array)$this->specOptions["request"];
        }
        return isset($this->specOptions["query"]) ? (array)$this->specOptions["query"] : $_GET;
    }

    /**
     * What a dataset's "columns" setting adds after its query: hidden columns removed (a spec can neither show nor
     * use them), then labels and types. Static, so the ejected report does the same.
     *
     * @param array $ds A dataset: array("source", "query", "params", "defaults", "label", "description", "columns"
     *                  => name => array("label", "type", "hidden"))
     *
     * @return array list of array(process class, its settings)
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function datasetProcesses($ds)
    {
        $hidden = array();
        $meta = array();
        foreach (isset($ds["columns"]) && is_array($ds["columns"]) ? $ds["columns"] : array() as $name => $c) {
            if (!is_array($c)) {
                continue;
            }
            if (!empty($c["hidden"])) {
                $hidden[] = (string)$name;
                continue;
            }
            $m = array_intersect_key($c, array("label" => 1, "type" => 1));
            if ($m) {
                $meta[$name] = $m;
            }
        }
        $out = array();
        if ($hidden) {
            $out[] = array("\\koolreport\\processes\\RemoveColumn", $hidden);
        }
        if ($meta) {
            $out[] = array("\\koolreport\\processes\\ColumnMeta", $meta);
        }
        return $out;
    }

    /**
     * The style of row nodes: a 12-column grid, its cells stacked on narrow screens. Static, so the ejected view
     * prints the same.
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function rowStyle()
    {
        return "<style>.koolreport-spec-row{display:grid;grid-template-columns:repeat(12,minmax(0,1fr));gap:16px;margin:0 0 16px}"
            . ".koolreport-spec-row>div{min-width:0}"
            . "@media (max-width:768px){.koolreport-spec-row{grid-template-columns:minmax(0,1fr)}.koolreport-spec-row>div{grid-column:auto!important}}</style>\n";
    }

    /**
     * The opening tag of a row's cell
     *
     * @param int         $span Its width in twelfths
     * @param string|null $id   The id of the node in it
     *
     * @return string
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function cellTag($span, $id = null)
    {
        return "<div style=\"grid-column:span " . (int)$span . "\"" . (is_string($id) ? " data-spec-id=\"" . htmlspecialchars($id, ENT_QUOTES) . "\"" : "") . ">";
    }

    /**
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function drillScript()
    {
        return "<script>\nfunction koolreportSpecDrill(set, clear) {\n"
            . "    var q = new URLSearchParams(window.location.search);\n"
            . "    var drop = function (name) { Array.from(q.keys()).forEach(function (k) { if (k === name || k.indexOf(name + \"[\") === 0) { q.delete(k); } }); };\n"
            . "    Object.keys(set).forEach(function (k) { drop(k); q.set(k, set[k]); });\n"
            . "    (clear || []).forEach(drop);\n"
            . "    window.location.search = q.toString();\n}\n</script>\n";
    }

    /**
     * The click handler of a widget with "drill": the values to set for each row of its data, read
     * by the clicked row's index (the widget shows its rows in data order)
     *
     * @param array $drill The node's "drill"
     * @param array $rows  The rows of the node's data store
     * @param string $event The widget's click event
     *
     * @return string JavaScript
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function drillHandler($drill, $rows, $event)
    {
        $values = array();
        foreach ($rows as $row) {
            $set = array();
            foreach ($drill["set"] as $param => $column) {
                $set[$param] = isset($row[$column]) ? $row[$column] : null;
            }
            $values[] = $set;
        }
        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $clear = json_encode(isset($drill["clear"]) ? array_values($drill["clear"]) : array(), $flags);
        $index = $event === "rowClick" ? "params.rowIndex" : "params.selectedRowIndex";
        return "function (params) { if (" . $index . " == null) { return; } koolreportSpecDrill(" . json_encode($values, $flags) . "[" . $index . "], $clear); }";
    }

    /**
     * A breadcrumb node: a link to the top (every listed param cleared), then each set param as a
     * link that keeps it and clears the deeper ones; the deepest set one is plain text
     *
     * @param array $node The node
     *
     * @return string HTML
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function breadcrumbHtml($node)
    {
        $query = $this->requestValues();
        $names = (array)$node["breadcrumb"];
        $explainer = new Explainer($this->spec);
        $link = function ($keep) use ($query, $names) {
            $q = (array)$query;
            foreach (array_slice($names, $keep) as $name) {
                unset($q[$name]);
            }
            return "?" . http_build_query($q);
        };
        $set = array();
        foreach ($names as $name) {
            if ($this->specParams->isUnset($name)) {
                break;
            }
            $set[] = $name;
        }
        $root = isset($node["root"]) ? $node["root"] : "All";
        $parts = array($set ? "<a href=\"" . htmlspecialchars($link(0)) . "\">" . htmlspecialchars($root) . "</a>" : "<span>" . htmlspecialchars($root) . "</span>");
        foreach ($set as $i => $name) {
            $text = htmlspecialchars($explainer->inputName($name) . ": " . $this->specParams->display($name));
            $parts[] = $i === count($set) - 1 ? "<span>$text</span>" : "<a href=\"" . htmlspecialchars($link($i + 1)) . "\">$text</a>";
        }
        return "<nav class=\"koolreport-spec-breadcrumb\">" . implode(" › ", $parts) . "</nav>\n";
    }

    /**
     * The params to create a layout widget with
     *
     * @param array $node A layout node with "widget"
     *
     * @return array
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function widgetParams($node)
    {
        $params = $node;
        foreach (Vocabulary::WIDGET_NODE_KEYS as $key) {   // the spec's own keys; the rest are the widget's settings
            unset($params[$key]);
        }
        if (isset($params["title"]) && is_string($params["title"])) {
            // {param} in a widget title, as in headings; escaped where the widget prints its title as HTML
            $html = Registry::titleIsHtml(Registry::widgetClass($node["widget"]));
            $title = $this->specParams->interpolate($params["title"], $html);
            // a chart writes "function(){...}" and "js:..." in its settings as code: a chosen value is a text
            $params["title"] = $html || $title === $params["title"] ? $title : Names::safeName($title, !empty($this->specOptions["strict"]));
        }
        if (isset($node["drill"], $node["data"])) {
            $event = Registry::drillEvent(Registry::widgetClass($node["widget"]));
            $params["clientEvents"][$event] = static::drillHandler($node["drill"], $this->dataStore($node["data"])->data(), $event);
        }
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
        if (Registry::widgetClass($node["widget"]) === Names::TABLES[0] && !isset($params["emptyValue"])) {
            $params["emptyValue"] = "";   // what the database does not know is no 0
        }
        if (Registry::widgetClass($node["widget"]) === "koolreport\\widgets\\koolphp\\Card") {
            if (isset($node["baseValue"]) && !isset($params["cssStyle"])) {
                $params["cssStyle"] = array("indicator" => "color:#666");   // whether more is good or bad, nobody said
            }
            unset($params["dataSource"], $params["dataStore"]);
        }
        $strict = !empty($this->specOptions["strict"]);
        if ($strict) {
            $class = Registry::widgetClass($node["widget"]);
            if (in_array($class, Names::TABLES, true)) {
                // data values are shown as text, whatever the store holds
                $params["escapeHtml"] = true;
            }
            if (isset($params["dataSource"]) && $class !== Names::TABLES[0]) {   // all but Table have the rows in a script too
                $params["dataSource"] = $params["dataStore"] = Names::textOnly($params["dataSource"], strpos($class, "koolreport\\pivot\\") === 0, $class !== Names::TABLES[1]);
                foreach (array("value", "baseValue") as $key) {
                    if (isset($params[$key])) {
                        $params[$key] = Names::plain($params[$key]);
                    }
                }
            }
        }
        if (isset($params["columns"]) && is_array($params["columns"])) {
            foreach ($params["columns"] as $column => $settings) {
                if (is_array($settings) && isset($settings["format"]) && is_string($settings["format"])) {
                    $format = Expression::compile($settings["format"], $this->specParams, $this->extensions("functions"));
                    $params["columns"][$column]["formatValue"] = function ($value, $row = null) use ($format, $strict) {
                        $text = $format(array_merge(is_array($row) ? $row : array(), array("value" => $value)));
                        // Tables print a formatValue result as HTML; in strict mode it is text
                        return $strict ? htmlspecialchars((string)$text, ENT_QUOTES, "UTF-8") : $text;
                    };
                    unset($params["columns"][$column]["format"]);
                }
            }
        }
        return $params;
    }
}
