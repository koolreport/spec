<?php
/**
 * Turns a spec into an ordinary KoolReport report: a report class (settings, setup) and its view,
 * written as a developer would write them, with no dependency on koolreport/spec. A developer
 * who outgrows the spec, or needs a feature it lacks, keeps working in plain KoolReport.
 *
 *   $files = \koolreport\spec\Ejector::eject($spec, "SalesReport", $options);
 *   // array("SalesReport.php" => ..., "SalesReport.view.php" => ..., "index.php" => ...)
 *
 * $options are the SpecReport options: data sources (credentials are not copied: they are left
 * empty to fill in), datasets and extensions (closures are copied from their source file).
 *
 * What changes in the PHP: relative date defaults ("last 12 months") are fixed to the dates they
 * meant on the day of ejection; request values are cast to their types but no longer checked
 * against their choices; arithmetic on a missing value follows PHP (null counts as 0).
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 */

namespace koolreport\spec;

class Ejector
{
    protected $spec;
    protected $class;
    protected $options;
    protected $params;
    protected $defs;
    protected $explainer;
    /** null (plain PHP) or "laravel" */
    protected $framework;
    protected $namespace;
    /** Expression functions registered in PHP that the generated code uses: name => PHP source */
    protected $functionSources = array();
    /** Methods added to the class for extensions: PHP source */
    protected $methods = array();

    /**
     * Eject a spec
     *
     * @param array|string $spec    The spec
     * @param string       $class   The report class name
     * @param array        $options SpecReport options (dataSources, datasets, extensions)
     *
     * @return array file name => contents
     * @throws SpecException When the spec is not valid
     */
    public static function eject($spec, $class, $options = array())
    {
        $spec = SpecReport::load($spec);
        $options = (array)$options;
        Validator::assertValid($spec, $options);
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $class)) {
            throw new SpecException("The class name must be letters, digits and _");
        }
        $e = new static();
        $e->spec = $spec;
        $e->class = $class;
        $e->options = $options;
        $e->defs = isset($spec["params"]) && is_array($spec["params"]) ? $spec["params"] : array();
        $e->params = new Params($e->defs, array(), $options);
        $e->explainer = new Explainer($spec);
        $e->framework = isset($options["framework"]) ? $options["framework"] : null;
        if ($e->framework !== null && $e->framework !== "laravel") {
            throw new SpecException("Eject knows the framework \"laravel\" (others come later)");
        }
        $e->namespace = isset($options["namespace"]) ? trim($options["namespace"], "\\") : "App\\Reports";
        $view = $e->view();
        $report = $e->report();
        if ($e->framework === "laravel") {
            $kebab = strtolower(preg_replace('/(?<!^)[A-Z]/', '-$0', $class));
            $dir = str_replace("\\", "/", preg_replace('/^App(\\\\|$)/', "app$1", $e->namespace));
            return array(
                "$dir/$class.php" => $report,
                "$dir/$class.view.php" => $view,
                "app/Http/Controllers/{$class}Controller.php" => $e->laravelController($kebab),
                "resources/views/reports/$kebab.blade.php" => $e->laravelBlade(),
                "routes" => "Route::get('/reports/$kebab', \\App\\Http\\Controllers\\{$class}Controller::class);",
            );
        }
        return array(
            "$class.php" => $report,
            "$class.view.php" => $view,
            "index.php" => $e->index(),
        );
    }

    /**
     * The export nodes' offers: format => array(store => columns (key => label), or null for all)
     */
    protected function exports()
    {
        $offers = array();
        foreach ($this->layout() as $node) {
            if (!isset($node["export"])) {
                continue;
            }
            foreach ((array)$node["export"] as $format) {
                foreach ((array)$node["data"] as $store) {
                    $offers[$format][$store] = $this->exportColumns($store);
                }
            }
        }
        return $offers;
    }

    protected function exportColumns($store)
    {
        foreach ($this->layout() as $node) {
            if (isset($node["widget"], $node["data"], $node["columns"]) && $node["data"] === $store && is_array($node["columns"])) {
                $columns = array();
                foreach ($node["columns"] as $key => $settings) {
                    if (is_int($key)) {
                        $key = $settings;
                        $settings = array();
                    }
                    $columns[$key] = is_array($settings) && isset($settings["label"]) ? $settings["label"] : $key;
                }
                return $columns;
            }
        }
        return null;
    }

    /**
     * Laravel: the controller (the report, downloads as responses) and its Blade view
     */
    protected function laravelController($kebab)
    {
        $class = $this->class;
        $out = "<?php\n\nnamespace App\\Http\\Controllers;\n\nuse {$this->namespace}\\$class;\n\n"
            . "/**\n * Shows $class. Route: Route::get('/reports/$kebab', \\App\\Http\\Controllers\\{$class}Controller::class);\n */\n"
            . "class {$class}Controller extends Controller\n{\n    public function __invoke()\n    {\n"
            . "        \$report = new $class();\n        \$report->run();\n";
        $exports = $this->exports();
        if ($exports) {
            $offers = array();
            foreach ($exports as $format => $stores) {
                $offers[$format] = array_keys($stores);
            }
            $out .= "\n        // Download links (?__export=csv&__export_data=store): only what the page offers\n"
                . "        \$offers = " . $this->export($offers, 2) . ";\n"
                . "        \$format = request()->query(\"__export\");\n"
                . "        \$store = request()->query(\"__export_data\");\n"
                . "        if (is_string(\$format) && isset(\$offers[\$format]) && in_array(\$store, \$offers[\$format], true)) {\n"
                . "            \$name = \$store . \"-\" . date(\"Y-m-d\");\n";
            if (isset($exports["xlsx"])) {
                $columns = array();
                foreach ($exports["xlsx"] as $store => $cols) {
                    if ($cols !== null) {
                        foreach ($cols as $key => $label) {
                            $columns[$store][$key] = array("label" => $label);
                        }
                    }
                }
                $out .= "            if (\$format === \"xlsx\") {\n"
                    . "                \$columns = " . $this->export($columns, 4) . ";\n"
                    . "                \$path = sys_get_temp_dir() . \"/\" . uniqid(\"report\", true) . \".xlsx\";\n"
                    . "                \$report->exportToExcel(array(\"dataStores\" => array(\$store => isset(\$columns[\$store]) ? array(\"columns\" => \$columns[\$store]) : array())))->saveAs(\$path);\n"
                    . "                return response()->download(\$path, \"\$name.xlsx\")->deleteFileAfterSend();\n            }\n";
            }
            if (isset($exports["csv"])) {
                $out .= "            return response(\$report->csv(\$store), 200, array(\n"
                    . "                \"Content-Type\" => \"text/csv; charset=utf-8\",\n"
                    . "                \"Content-Disposition\" => \"attachment; filename=\\\"\$name.csv\\\"\",\n            ));\n";
            }
            $out .= "        }\n";
        }
        return $out . "\n        return view(\"reports.$kebab\", array(\"report\" => \$report));\n    }\n}\n";
    }

    protected function laravelBlade()
    {
        $title = isset($this->spec["title"]) ? $this->plainTitle($this->spec["title"]) : $this->class;
        return "<!DOCTYPE html>\n<html lang=\"{{ str_replace('_', '-', app()->getLocale()) }}\">\n<head>\n    <meta charset=\"utf-8\">\n"
            . "    <meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n    <title>" . htmlspecialchars($title) . "</title>\n</head>\n<body>\n"
            . "{!! \$report->render(true) !!}\n</body>\n</html>\n";
    }

    protected function index()
    {
        $class = $this->class;
        $out = "<?php\n// Runs $class. Composer's autoloader loads KoolReport.\nrequire_once __DIR__ . \"/vendor/autoload.php\";\nrequire_once __DIR__ . \"/$class.php\";\n\n"
            . "\$report = new $class();\n\$report->run();\n";
        $exports = $this->exports();
        if ($exports) {
            $offers = array();
            foreach ($exports as $format => $stores) {
                $offers[$format] = array_keys($stores);
            }
            $out .= "\n// Download links (?__export=csv&__export_data=store): only what the page offers\n"
                . "\$offers = " . $this->export($offers) . ";\n"
                . "\$format = isset(\$_GET[\"__export\"]) ? \$_GET[\"__export\"] : null;\n"
                . "\$store = isset(\$_GET[\"__export_data\"]) ? \$_GET[\"__export_data\"] : null;\n"
                . "if (is_string(\$format) && isset(\$offers[\$format]) && in_array(\$store, \$offers[\$format], true)) {\n";
            if (isset($exports["xlsx"])) {
                $columns = array();
                foreach ($exports["xlsx"] as $store => $cols) {
                    if ($cols !== null) {
                        foreach ($cols as $key => $label) {
                            $columns[$store][$key] = array("label" => $label);
                        }
                    }
                }
                $out .= "    if (\$format === \"xlsx\") {\n"
                    . "        \$columns = " . $this->export($columns, 2) . ";\n"
                    . "        \$settings = isset(\$columns[\$store]) ? array(\"columns\" => \$columns[\$store]) : array();\n"
                    . "        \$report->exportToExcel(array(\"dataStores\" => array(\$store => \$settings)))->toBrowser(\$store . \"-\" . date(\"Y-m-d\") . \".xlsx\");\n"
                    . "        exit;\n    }\n";
            }
            if (isset($exports["csv"])) {
                $out .= "    header(\"Content-Type: text/csv; charset=utf-8\");\n"
                    . "    header(\"Content-Disposition: attachment; filename=\\\"\" . \$store . \"-\" . date(\"Y-m-d\") . \".csv\\\"\");\n"
                    . "    echo \$report->csv(\$store);\n    exit;\n";
            }
            $out .= "}\n";
        }
        return $out . "\$report->render();\n";
    }

    // ---------------------------------------------------------------- the report class

    protected function report()
    {
        $spec = $this->spec;
        $about = isset($spec["about"]) && is_array($spec["about"]) ? $spec["about"] : array();
        $doc = array((isset($spec["title"]) ? $this->plainTitle($spec["title"]) : $this->class) . ".");
        foreach (array("purpose" => "Purpose", "request" => "Requested") as $key => $label) {
            if (isset($about[$key])) {
                $doc[] = "$label: " . $about[$key];
            }
        }
        $doc[] = "Ejected from a koolreport/spec report spec on " . date("Y-m-d") . ".";
        $out = "<?php\n" . ($this->framework === "laravel" ? "\nnamespace {$this->namespace};\n\n" : "")
            . "/**\n" . $this->docLines($doc) . " */\n" . ($this->framework === "laravel" ? "" : "\n") . "class {$this->class} extends \\koolreport\\KoolReport\n{\n";
        if ($this->framework === "laravel") {
            $out .= "    // The app's database connections (config/database.php) as data sources, assets under public/\n"
                . "    use \\koolreport\\laravel\\Friendship;\n\n";
        }
        if (isset($this->exports()["xlsx"])) {
            $out .= "    // Excel downloads (koolreport/excel)\n    use \\koolreport\\excel\\ExcelExportable;\n\n";
        }
        if ($this->defs) {
            $out .= "    // The inputs come from the URL (GET) and fill the form in the view (koolreport/inputs).\n"
                . "    use \\koolreport\\inputs\\Bindable;\n    use \\koolreport\\inputs\\GETBinding;\n\n";
            $out .= $this->defaultParamValues() . "\n" . $this->bindParamsToInputs() . "\n";
        }
        $out .= $this->settings() . "\n" . $this->setup();
        if (isset($this->exports()["csv"])) {
            $this->methods[] = $this->csvMethod();
        }
        foreach ($this->methods as $method) {
            $out .= "\n" . $method;
        }
        return $out . "}\n";
    }

    /**
     * The CSV method of an ejected report: the columns and labels shown, a byte order mark, and
     * texts that a spreadsheet would run as formulas written as text
     */
    protected function csvMethod()
    {
        $columns = array();
        foreach ($this->exports()["csv"] as $store => $cols) {
            $columns[$store] = $cols;
        }
        return "    /**\n     * A data store as CSV, with the columns and labels it is shown with\n     */\n"
            . "    public function csv(\$store)\n    {\n"
            . "        \$shown = " . $this->export($columns, 2) . ";\n"
            . "        \$columns = isset(\$shown[\$store]) ? \$shown[\$store] : null;\n"
            . "        if (\$columns === null) {\n            \$columns = array();\n"
            . "            foreach (array_keys(\$this->dataStore(\$store)->meta()[\"columns\"]) as \$key) {\n                \$columns[\$key] = \$key;\n            }\n        }\n"
            . "        \$out = fopen(\"php://temp\", \"w+\");\n"
            . "        fwrite(\$out, \"\\xEF\\xBB\\xBF\");\n"
            . "        fputcsv(\$out, array_values(\$columns), \",\", \"\\\"\", \"\\\\\");\n"
            . "        foreach (\$this->dataStore(\$store)->data() as \$row) {\n"
            . "            \$line = array();\n"
            . "            foreach (array_keys(\$columns) as \$key) {\n"
            . "                \$value = isset(\$row[\$key]) ? \$row[\$key] : \"\";\n"
            . "                // a text a spreadsheet would run as a formula is written as text\n"
            . "                if (is_string(\$value) && \$value !== \"\" && strpos(\"=+-@\\t\\r\", \$value[0]) !== false) {\n"
            . "                    \$value = \"'\" . \$value;\n                }\n"
            . "                \$line[] = is_array(\$value) ? implode(\", \", \$value) : \$value;\n            }\n"
            . "            fputcsv(\$out, \$line, \",\", \"\\\"\", \"\\\\\");\n        }\n"
            . "        rewind(\$out);\n        \$content = stream_get_contents(\$out);\n        fclose(\$out);\n        return \$content;\n    }\n";
    }

    protected function defaultParamValues()
    {
        $lines = array();
        foreach ($this->defs as $name => $def) {
            $type = isset($def["type"]) ? $def["type"] : "string";
            $value = $this->params->values();
            $value = $value[$name];
            $comment = "";
            if ($this->params->isAll($name)) {
                $value = $type === "list" ? array() : "";
                $comment = " // All";
            } elseif ($type === "dateRange") {
                $value = array($value["start"], $value["end"]);
            }
            $default = isset($def["default"]) ? $def["default"] : null;
            if (is_string($default) && in_array($type, array("date", "dateRange"), true) && !RelativeDate::isDate($default) && strpos($default, "..") === false) {
                $comment = " // \"$default\" in the spec, as of " . date("Y-m-d");
            }
            if (isset($def["note"])) {
                $comment .= ($comment === "" ? " // " : "; ") . $def["note"];
            }
            $lines[] = "            " . $this->export($name) . " => " . $this->export($value) . ",$comment";
        }
        return "    protected function defaultParamValues()\n    {\n        return array(\n" . implode("\n", $lines) . "\n        );\n    }\n";
    }

    protected function bindParamsToInputs()
    {
        $lines = array();
        foreach (array_keys($this->defs) as $name) {
            $lines[] = "            " . $this->export($name) . " => " . $this->export($name) . ",";
        }
        return "    protected function bindParamsToInputs()\n    {\n        return array(\n" . implode("\n", $lines) . "\n        );\n    }\n";
    }

    protected function settings()
    {
        $sources = array();
        $configured = isset($this->options["dataSources"]) && is_array($this->options["dataSources"]) ? $this->options["dataSources"] : array();
        foreach ($this->usedSources() as $name) {
            // Laravel: database connections come from config/database.php (Friendship); a source given
            // with its own class (CSV, arrays, ...) is still written here
            if ($this->framework === "laravel" && !isset($configured[$name]["class"])) {
                continue;
            }
            $config = isset($configured[$name]) && is_array($configured[$name]) ? $configured[$name] : array("connectionString" => "", "username" => "", "password" => "");
            $lines = array();
            foreach ($config as $key => $value) {
                if (in_array(strtolower($key), array("username", "user", "password", "pass", "pwd"), true)) {
                    $lines[] = "                    " . $this->export($key) . " => \"\", // fill in: credentials are not copied";
                } else {
                    $lines[] = "                    " . $this->export($key) . " => " . $this->export($value) . ",";
                }
            }
            $sources[] = "                " . $this->export($name) . " => array(\n" . implode("\n", $lines) . "\n                ),";
        }
        foreach ($this->stores() as $store => $def) {
            if (isset($def["rows"])) {
                $sources[] = "                " . $this->export("{$store}_rows") . " => array(\n"
                    . "                    \"class\" => \"\\\\koolreport\\\\datasources\\\\ArrayDataSource\",\n"
                    . "                    \"dataFormat\" => \"associate\",\n"
                    . "                    \"data\" => " . $this->export($def["rows"], 5) . ",\n                ),";
            }
        }
        return "    protected function settings()\n    {\n        return array(\n            \"dataSources\" => array(\n"
            . implode("\n", $sources) . "\n            ),\n        );\n    }\n";
    }

    protected function setup()
    {
        $body = array();
        if ($this->defs) {
            $body[] = "        // The inputs, as the spec declared them";
            foreach ($this->defs as $name => $def) {
                $all = !empty($def["allowAll"]) ? " // empty: All" : "";
                $body[] = "        \$" . $this->varName($name) . " = " . $this->typedParam($name, $def) . ";$all";
            }
            $body[] = "";
        }
        foreach ($this->functionNamesUsed() as $fn) {
            $body[] = "        \$" . $this->varName("fn_$fn") . " = \$this->" . $this->varName("function_$fn") . "();";
        }
        if ($this->functionNamesUsed()) {
            $body[] = "";
        }
        $joined = array();
        foreach ($this->stores() as $def) {
            if (isset($def["join"]["left"], $def["join"]["right"])) {
                $joined[$def["join"]["left"]] = true;
                $joined[$def["join"]["right"]] = true;
            }
        }
        foreach ($this->orderedStores() as $store) {
            $def = $this->stores()[$store];
            $comment = "        // $store: " . $this->explainer->describeSource($def);
            $body[] = rtrim(preg_replace('/\*\*(.+?)\*\*/', '$1', $comment), ":");
            if (isset($def["note"])) {
                $body[] = "        // " . $def["note"];
            }
            $pre = array();
            $chain = $this->sourceCode($store, $def, $pre);
            foreach (isset($def["steps"]) && is_array($def["steps"]) ? $def["steps"] : array() as $step) {
                $chain .= $this->stepCode($step, $pre);
            }
            foreach ($pre as $line) {
                $body[] = $line;
            }
            if (isset($joined[$store])) {
                $body[] = "        \$" . $this->varName("node_$store") . " = $chain;";
                $body[] = "        \$" . $this->varName("node_$store") . "->pipe(\$this->dataStore(" . $this->export($store) . "));";
            } else {
                $body[] = "        $chain\n            ->pipe(\$this->dataStore(" . $this->export($store) . "));";
            }
            $body[] = "";
        }
        return "    protected function setup()\n    {\n" . rtrim(implode("\n", $body)) . "\n    }\n";
    }

    /**
     * The PHP that casts one request value to its declared type
     */
    protected function typedParam($name, $def)
    {
        $type = isset($def["type"]) ? $def["type"] : "string";
        $v = "\$this->params[" . $this->export($name) . "]";
        switch ($type) {
        case "integer":
            return !empty($def["allowAll"]) ? "($v === \"\" || $v === \"all\" || $v === null) ? \"\" : (int)$v" : "(int)$v";
        case "number":
            return !empty($def["allowAll"]) ? "($v === \"\" || $v === \"all\" || $v === null) ? \"\" : $v + 0" : "$v + 0";
        case "boolean":
            // a checkbox list sends a list; a URL may send 1/true/yes/on
            return "count(array_intersect(array_map(\"strtolower\", array_map(\"strval\", (array)$v)), array(\"1\", \"true\", \"yes\", \"on\"))) > 0";
        case "list":
            return "array_values(array_filter((array)$v, \"strlen\"))";
        case "date":
            return "substr((string)$v, 0, 10)";
        case "dateRange":
            return "array(substr((string)" . $v . "[0], 0, 10), substr((string)" . $v . "[1], 0, 10))";
        }
        return !empty($def["allowAll"]) ? "($v === \"all\") ? \"\" : (string)$v" : "(string)$v";
    }

    /**
     * A "@param" reference as PHP, in SQL bindings or step settings
     */
    protected function refCode($value, $forSql)
    {
        $ref = Params::reference($value);
        if ($ref === null) {
            return $this->export($value);
        }
        $def = $this->defs[$ref[0]];
        $var = "\$" . $this->varName($ref[0]);
        $type = isset($def["type"]) ? $def["type"] : "string";
        switch ($ref[1]) {
        case "start":
            return "{$var}[0]";
        case "end":
            return $forSql ? "{$var}[1] . \" 23:59:59\"" : "{$var}[1]";
        case "all":
            return $type === "list" ? "($var ? 0 : 1)" : "($var === \"\" ? 1 : 0)";
        }
        if ($forSql && $type === "list") {
            return "($var ? $var : array(\"\"))";
        }
        return $var;
    }

    protected function sourceCode($store, $def, &$pre)
    {
        if (isset($def["join"])) {
            $j = $def["join"];
            $class = Registry::$joins[isset($j["type"]) ? $j["type"] : "inner"];
            return "(new \\$class(\$" . $this->varName("node_" . $j["left"]) . ", \$" . $this->varName("node_" . $j["right"]) . ", " . $this->export($j["on"]) . "))";
        }
        if (isset($def["rows"])) {
            return "\$this->src(" . $this->export("{$store}_rows") . ")";
        }
        $source = isset($def["source"]) ? $def["source"] : null;
        $query = isset($def["query"]) ? $def["query"] : null;
        $bindings = isset($def["params"]) && is_array($def["params"]) ? $def["params"] : array();
        if (isset($def["dataset"])) {
            $ds = $this->options["datasets"][$def["dataset"]];
            $source = $ds["source"];
            $query = $ds["query"];
            $bindings = array_merge(isset($ds["params"]) ? $ds["params"] : array(), $bindings);
        }
        $code = "\$this->src(" . $this->export($source) . ")";
        if ($query !== null) {
            $code .= "\n            ->query(" . $this->export(Explainer::formatSql($query)) . ")";
            if ($bindings) {
                $parts = array();
                foreach ($bindings as $key => $value) {
                    $key = $key[0] === ":" ? $key : ":" . $key;
                    $parts[] = "                " . $this->export($key) . " => " . $this->refCode($value, true) . ",";
                }
                $code .= "\n            ->params(array(\n" . implode("\n", $parts) . "\n            ))";
            }
        }
        return $code;
    }

    /**
     * One step as "->pipe(new Process(...))"; lines it needs first go to $pre
     */
    protected function stepCode($step, &$pre)
    {
        $name = Registry::stepName($step);
        $p = $step[$name];
        $note = isset($step["note"]) ? " // " . $step["note"] : "";
        $extensions = isset($this->options["extensions"]["steps"]) ? $this->options["extensions"]["steps"] : array();
        if (isset($extensions[$name])) {
            $impl = $extensions[$name];
            if (is_string($impl)) {
                return "\n            ->pipe(new \\" . ltrim($impl, "\\") . "(" . $this->export($p, 3) . "))$note";
            }
            $method = $this->varName("step_$name");
            $this->methods[] = "    /**\n     * The step \"$name\", registered in PHP with SpecReport" . $this->sourceNote($impl) . "\n     */\n"
                . "    protected function $method(\$settings)\n    {\n        \$step = " . $this->closureSource($impl, 8) . ";\n        return \$step(\$settings, \$this);\n    }\n";
            return "\n            ->pipe(\$this->$method(" . $this->export($p, 3) . "))$note";
        }
        $class = "\\" . Registry::$steps[$name];
        switch ($name) {
        case "filter":
            $fixed = array();
            $optional = array();
            foreach ($p as $c) {
                $ref = isset($c[2]) ? Params::reference($c[2]) : null;
                if ($ref === null) {
                    $fixed[] = $this->export($c);
                    continue;
                }
                $type = isset($this->defs[$ref[0]]["type"]) ? $this->defs[$ref[0]]["type"] : "string";
                $var = "\$" . $this->varName($ref[0]);
                if ($ref[1] === null && $type === "dateRange") {
                    $cond = "array(" . $this->export($c[0]) . ", \"" . ($c[1] === "notBetween" ? "notBetweenInclusive" : "betweenInclusive") . "\", {$var}[0], {$var}[1] . \" 23:59:59\")";
                } else {
                    $cond = "array(" . $this->export($c[0]) . ", " . $this->export($c[1]) . ", " . $this->refCode($c[2], false)
                        . (isset($c[3]) ? ", " . $this->refCode($c[3], false) : "") . ")";
                }
                // a condition on an input set to All or left empty is left out
                $empty = $type === "list" ? "$var" : ($type === "dateRange" ? "true" : "$var !== \"\" && $var !== null");
                $optional[] = array($empty, $cond);
            }
            if (!$optional) {
                return "\n            ->pipe(new $class(array(" . implode(", ", $fixed) . ")))$note";
            }
            $var = "\$" . $this->varName("conditions_" . count($pre));
            $pre[] = "        $var = array(" . implode(", ", $fixed) . ");";
            foreach ($optional as $o) {
                $pre[] = $o[0] === "true" ? "        {$var}[] = {$o[1]};" : "        if ({$o[0]}) {\n            {$var}[] = {$o[1]};\n        }";
            }
            return "\n            ->pipe(new $class($var))$note";
        case "limit":
            $value = Params::reference($p) !== null ? "array(" . $this->refCode($p, false) . ")" : $this->export(is_array($p) ? $p : array($p));
            return "\n            ->pipe(new $class($value))$note";
        case "calculate":
            $lines = array();
            foreach ($p as $column => $expression) {
                $lines[] = "                " . $this->export($column) . " => " . $this->closureFor($expression, "row") . ", // $expression";
            }
            return "\n            ->pipe(new $class(array(\n" . implode("\n", $lines) . "\n            )))$note";
        case "group":
            $settings = array();
            foreach ($p as $key => $columns) {
                $settings[$key] = is_array($columns) ? implode(",", $columns) : $columns;
            }
            return "\n            ->pipe(new $class(" . $this->export($settings) . "))$note";
        case "only":
        case "remove":
            return "\n            ->pipe(new $class(" . $this->export(array_values($p)) . "))$note";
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
            return "\n            ->pipe(new $class(" . $this->export(array("dimensions" => $dimensions, "aggregates" => $aggregates), 3) . "))$note";
        }
        return "\n            ->pipe(new $class(" . $this->export($p, 3) . "))$note";
    }

    // ---------------------------------------------------------------- expressions

    /**
     * A spec expression as a PHP closure of a row
     *
     * @param string $expression The expression
     * @param string $arg        The closure's argument name
     *
     * @return string PHP
     */
    protected function closureFor($expression, $arg)
    {
        $functions = isset($this->options["extensions"]["functions"]) ? array_keys($this->options["extensions"]["functions"]) : array();
        $ast = Expression::parse($expression, $functions);
        $uses = array();
        $code = $this->expr($ast, $arg, $uses);
        $uses = array_unique($uses);
        return "function (\$$arg)" . ($uses ? " use (" . implode(", ", $uses) . ")" : "") . " { return $code; }";
    }

    protected function expr($ast, $arg, &$uses)
    {
        $e = function ($node) use ($arg, &$uses) {
            return $this->expr($node, $arg, $uses);
        };
        switch ($ast[0]) {
        case "lit":
            return $this->export($ast[1]);
        case "col":
            return "\$" . $arg . "[" . $this->export($ast[1]) . "]";
        case "neg":
            return "-" . $e($ast[1]);
        case "not":
            return "!" . $e($ast[1]);
        case "and":
            return "(" . $e($ast[1]) . " && " . $e($ast[2]) . ")";
        case "or":
            return "(" . $e($ast[1]) . " || " . $e($ast[2]) . ")";
        case "if":
            return "(" . $e($ast[1]) . " ? " . $e($ast[2]) . " : " . $e($ast[3]) . ")";
        case "cmp":
            return "(" . $e($ast[2]) . " {$ast[1]} " . $e($ast[3]) . ")";
        case "bin":
            $a = $e($ast[2]);
            $b = $e($ast[3]);
            switch ($ast[1]) {
            case "&":
                return "($a . $b)";
            case "/":
                return "($b == 0 ? null : $a / $b)";
            case "%":
                return "($b == 0 ? null : fmod($a, $b))";
            }
            return "($a {$ast[1]} $b)";
        case "param":
            $parts = explode(".", $ast[1]);
            $var = "\$" . $this->varName($parts[0]);
            $uses[] = $var;
            return isset($parts[1]) ? $var . "[" . ($parts[1] === "start" ? 0 : 1) . "]" : $var;
        case "ext":
            $var = "\$" . $this->varName("fn_" . $ast[1]);
            $uses[] = $var;
            $this->addFunction($ast[1]);
            return $var . "(" . implode(", ", array_map($e, $ast[2])) . ")";
        case "call":
            $args = array_map($e, $ast[2]);
            switch ($ast[1]) {
            case "if":
                return "({$args[0]} ? {$args[1]} : {$args[2]})";
            case "coalesce":
                return "(" . implode(" ?? ", $args) . ")";
            case "concat":
                return "(" . implode(" . ", $args) . ")";
            case "upper":
                return "strtoupper({$args[0]})";
            case "lower":
                return "strtolower({$args[0]})";
            case "length":
                return "strlen((string){$args[0]})";
            case "year":
            case "month":
            case "day":
                $f = array("year" => "Y", "month" => "n", "day" => "j");
                return "(int)date(\"{$f[$ast[1]]}\", strtotime({$args[0]}))";
            case "date":
                return "date({$args[1]}, strtotime({$args[0]}))";
            case "number":
                return "number_format({$args[0]}" . (isset($args[1]) ? ", {$args[1]}" : "") . ")";
            }
            return $ast[1] . "(" . implode(", ", $args) . ")";
        }
        return "null";
    }

    protected function addFunction($name)
    {
        if (isset($this->functionSources[$name])) {
            return;
        }
        $impl = $this->options["extensions"]["functions"][$name];
        $method = $this->varName("function_$name");
        $this->functionSources[$name] = true;
        $this->methods[] = "    /**\n     * The function \"$name\", registered in PHP with SpecReport" . $this->sourceNote($impl) . "\n     */\n"
            . "    protected function $method()\n    {\n        return " . $this->closureSource($impl, 8) . ";\n    }\n";
    }

    /**
     * Names of the registered functions the spec's expressions call
     */
    protected function functionNamesUsed()
    {
        $functions = isset($this->options["extensions"]["functions"]) ? array_keys($this->options["extensions"]["functions"]) : array();
        if (!$functions) {
            return array();
        }
        $names = array();
        $add = function ($expression) use (&$names, $functions) {
            if (is_string($expression)) {
                $names = array_merge($names, Expression::extensions(Expression::parse($expression, $functions)));
            }
        };
        foreach ($this->stores() as $def) {
            foreach (isset($def["steps"]) && is_array($def["steps"]) ? $def["steps"] : array() as $step) {
                if (Registry::stepName($step) === "calculate") {
                    array_map($add, $step["calculate"]);
                }
            }
        }
        foreach ($this->layout() as $node) {
            foreach (isset($node["columns"]) && is_array($node["columns"]) ? $node["columns"] : array() as $settings) {
                if (is_array($settings) && isset($settings["format"])) {
                    $add($settings["format"]);
                }
            }
        }
        return array_values(array_unique($names));
    }

    // ---------------------------------------------------------------- the view

    protected function view()
    {
        $spec = $this->spec;
        $out = "<?php\n/**\n * View of {$this->class}.\n */\n?>\n";
        if (isset($spec["title"])) {
            $out .= "<h1><?php echo htmlspecialchars(" . $this->textCode($spec["title"]) . "); ?></h1>\n";
        }
        if (isset($spec["about"]) && is_array($spec["about"])) {
            $out .= $this->aboutHtml($spec["about"]);
        }
        $placed = false;
        foreach ($this->layout() as $node) {
            $placed = $placed || array_key_exists("form", $node);
        }
        if (!$placed) {
            $labelled = array();
            foreach ($this->defs as $name => $def) {
                if (isset($def["label"])) {
                    $labelled[] = $name;
                }
            }
            $out .= $this->formCode($labelled, "Apply");
        }
        foreach ($this->layout() as $node) {
            if (isset($node["drill"])) {
                $out .= SpecReport::drillScript();
                break;
            }
        }
        foreach ($this->layout() as $node) {
            if (isset($node["note"])) {
                $out .= "<?php // " . str_replace("?>", "? >", $node["note"]) . " ?>\n";
            }
            if (isset($node["when"])) {
                $out .= "<?php if (" . $this->whenCode($node["when"]) . "): ?>\n";
            }
            $out .= $this->nodeCode($node);
            if (isset($node["when"])) {
                $out .= "<?php endif; ?>\n";
            }
        }
        return $out;
    }

    /**
     * The PHP condition of a "when"
     */
    protected function whenCode($when)
    {
        $parts = array();
        foreach ($when as $name => $condition) {
            $p = "\$this->params[" . $this->export($name) . "]";
            if ($condition === "set" || $condition === "unset") {
                $set = "($p !== \"\" && $p !== \"all\" && $p !== null && $p !== array())";
                $parts[] = $condition === "set" ? $set : "!$set";
            } else {
                $parts[] = "array_intersect(array_map(\"strval\", (array)$p), " . $this->export(array_map("strval", (array)$condition)) . ")";
            }
        }
        return implode(" && ", $parts);
    }

    protected function nodeCode($node)
    {
        $out = "";
        if (isset($node["extension"])) {
            $method = $this->varName("layout_" . $node["extension"]);
            $impl = $this->options["extensions"]["layout"][$node["extension"]];
            $this->methods[] = "    /**\n     * The layout section \"{$node["extension"]}\", registered in PHP with SpecReport" . $this->sourceNote($impl) . "\n     */\n"
                . "    public function $method(\$node)\n    {\n        \$section = " . $this->closureSource($impl, 8) . ";\n        ob_start();\n"
                . "        \$returned = \$section(\$this, \$node);\n        return ob_get_clean() . (is_string(\$returned) ? \$returned : \"\");\n    }\n";
            $out .= "<?php echo \$this->$method(" . $this->export($node, 1) . "); ?>\n";
        } elseif (isset($node["export"])) {
            $names = array("csv" => "CSV", "xlsx" => "Excel");
            $links = array();
            $stores = (array)$node["data"];
            foreach ($stores as $store) {
                foreach ((array)$node["export"] as $format) {
                    $text = isset($node["label"]) ? $node["label"] . " (" . $names[$format] . ")" : "Download " . (count($stores) > 1 ? "$store " : "") . "(" . $names[$format] . ")";
                    $links[] = "<a href=\"?<?php echo htmlspecialchars(http_build_query(array_merge(\$_GET, " . $this->export(array("__export" => $format, "__export_data" => $store)) . "))); ?>\">"
                        . htmlspecialchars($text) . "</a>";
                }
            }
            $out .= "<p>" . implode(" ", $links) . "</p>\n";
        } elseif (isset($node["breadcrumb"])) {
            $out .= $this->breadcrumbCode($node);
        } elseif (array_key_exists("form", $node)) {
            $out .= $this->formCode((array)$node["form"], isset($node["submit"]) ? $node["submit"] : "Apply");
        } elseif (isset($node["heading"])) {
            $out .= "<h2><?php echo htmlspecialchars(" . $this->textCode($node["heading"]) . "); ?></h2>\n";
        } elseif (isset($node["text"])) {
            $out .= "<p><?php echo htmlspecialchars(" . $this->textCode($node["text"]) . "); ?></p>\n";
        } elseif (isset($node["widget"])) {
            $out .= $this->widgetCode($node);
        }
        return $out;
    }

    protected function breadcrumbCode($node)
    {
        $names = array_values((array)$node["breadcrumb"]);
        $labels = array();
        foreach ($names as $name) {
            $labels[$name] = $this->explainer->inputName($name);
        }
        $root = isset($node["root"]) ? $node["root"] : "All";
        return "<?php\n// Breadcrumb: the top link clears every level, each level link clears the deeper ones\n"
            . "\$crumbs = " . $this->export($labels) . ";\n"
            . "\$names = array_keys(\$crumbs);\n"
            . "\$set = array();\nforeach (\$names as \$name) {\n"
            . "    \$v = isset(\$this->params[\$name]) ? \$this->params[\$name] : null;\n"
            . "    if (\$v === \"\" || \$v === \"all\" || \$v === null || \$v === array()) {\n        break;\n    }\n    \$set[] = \$name;\n}\n"
            . "\$link = function (\$keep) use (\$names) {\n    \$q = \$_GET;\n    foreach (array_slice(\$names, \$keep) as \$name) {\n        unset(\$q[\$name]);\n    }\n    return \"?\" . http_build_query(\$q);\n};\n"
            . "\$parts = array(\$set ? \"<a href=\\\"\" . htmlspecialchars(\$link(0)) . \"\\\">\" . htmlspecialchars(" . $this->export($root) . ") . \"</a>\" : \"<span>\" . htmlspecialchars(" . $this->export($root) . ") . \"</span>\");\n"
            . "foreach (\$set as \$i => \$name) {\n"
            . "    \$text = htmlspecialchars(\$crumbs[\$name] . \": \" . implode(\", \", (array)\$this->params[\$name]));\n"
            . "    \$parts[] = \$i === count(\$set) - 1 ? \"<span>\$text</span>\" : \"<a href=\\\"\" . htmlspecialchars(\$link(\$i + 1)) . \"\\\">\$text</a>\";\n}\n"
            . "echo \"<nav class=\\\"koolreport-spec-breadcrumb\\\">\" . implode(\" › \", \$parts) . \"</nav>\\n\";\n?>\n";
    }

    protected function widgetCode($node)
    {
        $class = "\\" . Registry::widgetClass($node["widget"]);
        $settings = $node;
        unset($settings["widget"], $settings["data"], $settings["note"], $settings["when"], $settings["drill"]);
        $lines = array();
        $isCard = Registry::widgetClass($node["widget"]) === "koolreport\\widgets\\koolphp\\Card";
        if (isset($node["data"]) && !$isCard) {
            $lines[] = "    \"dataSource\" => \$this->dataStore(" . $this->export($node["data"]) . "),";
        }
        foreach ($settings as $key => $value) {
            if ($isCard && in_array($key, array("value", "baseValue"), true) && isset($node["data"]) && is_string($value) && !is_numeric($value)) {
                $lines[] = "    " . $this->export($key) . " => \$this->dataStore(" . $this->export($node["data"]) . ")->get(0, " . $this->export($value) . "),";
            } elseif ($key === "columns" && is_array($value)) {
                $cols = array();
                foreach ($value as $col => $colSettings) {
                    if (is_array($colSettings) && isset($colSettings["format"]) && is_string($colSettings["format"])) {
                        $format = $colSettings["format"];
                        unset($colSettings["format"]);
                        $code = substr($this->export($colSettings, 2), 0, -1);
                        $code = ($code === "array(" ? "array(" : $code . ($colSettings ? ", " : "")) . "\"formatValue\" => " . $this->formatClosure($format) . ")";
                        $cols[] = "        " . $this->export($col) . " => $code, // $format";
                    } else {
                        $cols[] = "        " . $this->export($col) . " => " . $this->export($colSettings, 2) . ",";
                    }
                }
                $lines[] = "    \"columns\" => array(\n" . implode("\n", $cols) . "\n    ),";
            } else {
                $lines[] = "    " . $this->export($key) . " => " . $this->export($value, 1) . ",";
            }
        }
        $pre = "";
        if (isset($node["drill"], $node["data"])) {
            // drill: the values a click sets, per row of the data (the widget shows them in data order)
            $event = Registry::drillEvent(Registry::widgetClass($node["widget"]));
            $sets = array();
            foreach ($node["drill"]["set"] as $param => $column) {
                $sets[] = $this->export($param) . " => isset(\$row[" . $this->export($column) . "]) ? \$row[" . $this->export($column) . "] : null";
            }
            $flags = "JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT";
            $pre = "\$drillValues = array_map(function (\$row) { return array(" . implode(", ", $sets) . "); }, \$this->dataStore(" . $this->export($node["data"]) . ")->data());\n";
            $index = $event === "rowClick" ? "params.rowIndex" : "params.selectedRowIndex";
            $clear = json_encode(isset($node["drill"]["clear"]) ? array_values($node["drill"]["clear"]) : array());
            $lines[] = "    \"clientEvents\" => array(" . $this->export($event) . " => \"function (params) { if ($index == null) { return; } koolreportSpecDrill(\" . json_encode(\$drillValues, $flags) . \"[$index], \" . "
                . $this->export($clear) . " . \"); }\"),";
        }
        return "<?php\n$pre$class::create(array(\n" . implode("\n", $lines) . "\n));\n?>\n";
    }

    /**
     * A column format expression ("value" is the cell) as a formatValue closure
     */
    protected function formatClosure($format)
    {
        $closure = $this->closureFor($format, "row");
        // formatValue gets ($value, $row): put the cell in the row as "value", as the spec does
        $closure = preg_replace('/^function \(\$row\)/', 'function ($value, $row)', $closure);
        return str_replace("{ return ", "{ \$row[\"value\"] = \$value; return ", $closure);
    }

    protected function formCode($names, $submit)
    {
        if (!$names) {
            return "";
        }
        $out = "<form method=\"get\">\n";
        foreach ($names as $name) {
            $def = $this->defs[$name];
            $type = isset($def["type"]) ? $def["type"] : "string";
            $label = isset($def["label"]) ? $def["label"] : $name;
            $settings = array("name" => $name);
            $data = null;
            if (isset($def["options"]["data"])) {
                $data = "\$this->dataStore(" . $this->export($def["options"]["data"]) . ")";
                $settings["dataBind"] = isset($def["options"]["label"])
                    ? array("text" => $def["options"]["label"], "value" => $def["options"]["value"])
                    : $def["options"]["value"];
            } elseif (isset($def["options"]) && is_array($def["options"])) {
                $settings["data"] = array();
                foreach ($def["options"] as $option) {
                    $value = is_array($option) ? $option["value"] : $option;
                    $settings["data"][is_array($option) && isset($option["label"]) ? $option["label"] : (string)$value] = $value;
                }
            }
            $widget = "TextBox";
            if ($type === "dateRange") {
                $widget = "DateRangePicker";
            } elseif ($type === "date") {
                $widget = "DateTimePicker";
                $settings["format"] = "YYYY-MM-DD";
            } elseif ($type === "boolean") {
                $widget = "CheckBoxList";
                $settings["data"] = array($label => "1");
            } elseif ($type === "list") {
                $widget = "Select2";
                $settings["multiple"] = true;
            } elseif (isset($def["options"])) {
                $widget = "Select2";
                if (!empty($def["allowAll"])) {
                    $settings["defaultOption"] = array("All" => "");
                }
            } elseif ($type === "number" || $type === "integer") {
                $settings["type"] = "number";
            }
            $isParent = false;
            foreach ($this->defs as $other) {
                if (isset($other["dependsOn"]) && in_array($name, (array)$other["dependsOn"], true)) {
                    $isParent = true;
                }
            }
            $code = substr($this->export($settings, 1), 0, -1);
            if ($data !== null) {
                $code .= ", \"dataStore\" => $data";
            }
            if ($isParent) {
                $code .= ", \"clientEvents\" => array(\"change\" => \"function () { this.form.submit(); }\")";
            }
            $out .= "<label>" . htmlspecialchars($label) . "</label>\n<?php \\koolreport\\inputs\\$widget::create($code)); ?>\n";
        }
        return $out . "<button type=\"submit\">" . htmlspecialchars($submit) . "</button>\n</form>\n";
    }

    protected function aboutHtml($about)
    {
        $out = "<details><summary>About this report</summary>\n";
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
            foreach ($about["assumptions"] as $a) {
                $out .= "<li>" . htmlspecialchars($a) . "</li>";
            }
            $out .= "</ul>\n";
        }
        return $out . "</details>\n";
    }

    /**
     * A title or text with {param} as a PHP string expression of the param's value
     */
    protected function textCode($text)
    {
        $parts = preg_split('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        $code = array();
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                if ($part !== "") {
                    $code[] = $this->export($part);
                }
            } elseif (isset($this->defs[$part])) {
                $code[] = $this->displayCode($part, $this->defs[$part]);
            } else {
                $code[] = $this->export("{" . $part . "}");
            }
        }
        return $code ? implode(" . ", $code) : "\"\"";
    }

    protected function displayCode($name, $def)
    {
        $v = "\$this->params[" . $this->export($name) . "]";
        $type = isset($def["type"]) ? $def["type"] : "string";
        if ($type === "dateRange") {
            return "(substr(" . $v . "[0], 0, 10) . \" – \" . substr(" . $v . "[1], 0, 10))";
        }
        if ($type === "list") {
            return "($v ? implode(\", \", (array)$v) : \"All\")";
        }
        if (!empty($def["allowAll"])) {
            return "($v === \"\" || $v === \"all\" ? \"All\" : $v)";
        }
        return "(string)$v";
    }

    // ---------------------------------------------------------------- helpers

    protected function stores()
    {
        return isset($this->spec["data"]) && is_array($this->spec["data"]) ? $this->spec["data"] : array();
    }

    protected function layout()
    {
        return isset($this->spec["layout"]) && is_array($this->spec["layout"]) ? $this->spec["layout"] : array();
    }

    /**
     * Stores in an order where the sides of a join come before the join
     */
    protected function orderedStores()
    {
        $order = array();
        $stores = $this->stores();
        $visit = function ($store) use (&$visit, &$order, $stores) {
            if (in_array($store, $order, true) || !isset($stores[$store])) {
                return;
            }
            if (isset($stores[$store]["join"])) {
                $visit($stores[$store]["join"]["left"]);
                $visit($stores[$store]["join"]["right"]);
            }
            $order[] = $store;
        };
        foreach (array_keys($stores) as $store) {
            $visit($store);
        }
        return $order;
    }

    protected function usedSources()
    {
        $names = array();
        foreach ($this->stores() as $def) {
            if (isset($def["source"])) {
                $names[] = $def["source"];
            } elseif (isset($def["dataset"]) && isset($this->options["datasets"][$def["dataset"]]["source"])) {
                $names[] = $this->options["datasets"][$def["dataset"]]["source"];
            }
        }
        return array_values(array_unique($names));
    }

    protected function varName($name)
    {
        $name = preg_replace('/[^A-Za-z0-9_]/', "_", $name);
        return preg_match('/^[0-9]/', $name) ? "_$name" : $name;
    }

    protected function plainTitle($title)
    {
        return preg_replace_callback('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', function ($m) {
            return isset($this->defs[$m[1]]) ? "[" . $this->explainer->inputName($m[1]) . "]" : $m[0];
        }, $title);
    }

    protected function docLines($lines)
    {
        $out = "";
        foreach ($lines as $line) {
            foreach (explode("\n", wordwrap($line, 100)) as $l) {
                $out .= " * " . str_replace("*/", "* /", $l) . "\n";
            }
        }
        return $out;
    }

    /**
     * The PHP source of a closure, from the file it was written in; a string callable as is
     */
    protected function closureSource($callable, $indent)
    {
        if (is_string($callable) && !preg_match('/::/', $callable)) {
            return $this->export($callable);
        }
        if (!$callable instanceof \Closure) {
            return "function () { throw new \\Exception(\"Not ejected: copy this code from where it was registered\"); }";
        }
        $rf = new \ReflectionFunction($callable);
        $file = $rf->getFileName();
        if (!$file || !is_file($file)) {
            return "function () { throw new \\Exception(\"Not ejected: its source file is not available\"); }";
        }
        $lines = array_slice(file($file), $rf->getStartLine() - 1, $rf->getEndLine() - $rf->getStartLine() + 1);
        $text = implode("", $lines);
        // the "function (" keyword, not a word containing it (such as a "functions" key on the same line)
        $start = preg_match('/\bfunction\s*\(/', $text, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : false;
        $end = strrpos($text, "}");
        if ($start === false || $end === false) {
            return "function () { throw new \\Exception(\"Not ejected: its source could not be read\"); }";
        }
        $code = substr($text, $start, $end - $start + 1);
        // re-indent the copied lines under the method
        $codeLines = explode("\n", $code);
        $first = array_shift($codeLines);
        $min = null;
        foreach ($codeLines as $l) {
            if (trim($l) !== "") {
                $min = $min === null ? strlen($l) - strlen(ltrim($l)) : min($min, strlen($l) - strlen(ltrim($l)));
            }
        }
        foreach ($codeLines as $i => $l) {
            $codeLines[$i] = str_repeat(" ", $indent) . substr($l, (int)$min);
        }
        return $first . ($codeLines ? "\n" . implode("\n", $codeLines) : "");
    }

    protected function sourceNote($callable)
    {
        if ($callable instanceof \Closure) {
            $rf = new \ReflectionFunction($callable);
            if ($rf->getFileName()) {
                return "\n     * (copied from " . basename($rf->getFileName()) . ", line " . $rf->getStartLine() . ")";
            }
        }
        return "";
    }

    /**
     * A PHP literal: array(...) on one line when short, one entry per line otherwise
     */
    public function export($value, $level = 0)
    {
        if (is_array($value)) {
            if (!$value) {
                return "array()";
            }
            $isList = array_keys($value) === range(0, count($value) - 1);
            $items = array();
            foreach ($value as $k => $v) {
                $items[] = ($isList ? "" : $this->export($k) . " => ") . $this->export($v, $level + 1);
            }
            $inline = "array(" . implode(", ", $items) . ")";
            if (strlen($inline) <= 90 && strpos($inline, "\n") === false) {
                return $inline;
            }
            $pad = str_repeat("    ", $level + 1);
            return "array(\n$pad" . implode(",\n$pad", $items) . ",\n" . str_repeat("    ", $level) . ")";
        }
        if (is_string($value)) {
            if (strpos($value, "\n") !== false) {
                return "\"" . addcslashes($value, "\\\"\$") . "\"";
            }
            return "\"" . addcslashes($value, "\\\"\$") . "\"";
        }
        if ($value === null) {
            return "null";
        }
        if (is_bool($value)) {
            return $value ? "true" : "false";
        }
        return var_export($value, true);
    }
}
