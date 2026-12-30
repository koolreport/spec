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
 * The report class ends with a comment block holding the spec it was made from, so that
 * Ejector::import() (the editor's Import, "koolreport-spec import") opens it again as a spec;
 * "embedSpec" => false leaves it out. Edits to the PHP are not read back: import says which file changed.
 *
 *   $back = \koolreport\spec\Ejector::import($files);   // array("spec" => ..., "edited" => file names)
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
        $given = $spec;
        $written = SpecReport::read($spec);   // x- keys kept for the spec block, so an import gives the editor all of it
        $spec = Registry::withoutEditorKeys($written);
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
        $exports = array();   // name in code => the view an export is made from
        foreach (Exports::codeNames($spec) as $name => $code) {
            if (!Exports::isData($spec["exports"][$name])) {
                $exports[$code] = Exports::onPaper($spec["exports"][$name]) ? $e->printView($name) : $e->excelView($name);
            }
        }
        $report = $e->report();
        if (!isset($options["embedSpec"]) || $options["embedSpec"]) {
            $report .= static::specBlock(static::writtenJson($given, $written), $report, $view, $exports);
        }
        if ($e->framework === "laravel") {
            $kebab = strtolower(preg_replace('/(?<!^)[A-Z]/', '-$0', $class));
            $dir = str_replace("\\", "/", preg_replace('/^App(\\\\|$)/', "app$1", $e->namespace));
            $files = array("$dir/$class.php" => $report, "$dir/$class.view.php" => $view);
            foreach ($exports as $code => $source) {
                $files["$dir/$class$code.view.php"] = $source;
            }
            return $files + array(
                "app/Http/Controllers/{$class}Controller.php" => $e->laravelController($kebab),
                "resources/views/reports/$kebab.blade.php" => $e->laravelBlade(),
                "routes" => "Route::get('/reports/$kebab', \\App\\Http\\Controllers\\{$class}Controller::class);",
            );
        }
        $files = array("$class.php" => $report, "$class.view.php" => $view);
        foreach ($exports as $code => $source) {
            $files["$class$code.view.php"] = $source;
        }
        return $files + array("index.php" => $e->index());
    }

    /** Opens and closes the spec block at the end of an ejected report class */
    const SPEC_BLOCK_START = "/* koolreport-spec:";
    const SPEC_BLOCK_END = "koolreport-spec-end";

    /**
     * The comment block that carries the spec, as written ("x-" keys included), in the report class. json_encode writes "/" as "\/", so the
     * spec cannot end the comment; JSON has no raw newline in a string, so the end line cannot occur inside it.
     */
    protected static function specBlock($json, $report, $view, $exports)
    {
        $marks = "";
        foreach ($exports as $code => $source) {
            $marks .= " $code:" . static::fingerprint($source);
        }
        return "\n" . static::SPEC_BLOCK_START . " the spec this report was made from, opened again as a spec by\n"
            . "   Ejector::import(), \"koolreport-spec import\" or the editor's Import. Changes to the code above are not\n"
            . "   read back. Delete this block if you no longer need it.\n"
            . $json . "\n"
            . static::SPEC_BLOCK_END . " class:" . static::fingerprint($report) . " view:" . static::fingerprint($view) . $marks . " */\n";
    }

    /**
     * The spec as JSON for the block. Given as JSON text (or a .json file), it is decoded to objects and written
     * again, so {} stays {} (a PHP array cannot tell {} from []); given as an array, it is encoded as it is.
     */
    protected static function writtenJson($given, $written)
    {
        if (is_string($given)) {
            $text = strlen($given) < 4096 && strpos($given, "{") === false && is_file($given) ? file_get_contents($given) : $given;
            $decoded = json_decode($text);
            if (is_object($decoded)) {
                return json_encode($decoded, JSON_PRETTY_PRINT);
            }
        }
        return json_encode($written, JSON_PRETTY_PRINT);
    }

    protected static function fingerprint($code)
    {
        return substr(hash("sha256", str_replace("\r\n", "\n", $code)), 0, 16);
    }

    /**
     * Read back the spec of an ejected report
     *
     * @param array|string $files The ejected files, file name => code (the report class, and the view if at hand), or
     *                            the report class code alone
     *
     * @return array array("spec" => the spec, "json" => the spec as the JSON text of the block (where {} is
     *               still {}, for an editor), "edited" => names of the given files changed since ejection,
     *               "file" => the file that held the spec)
     * @throws SpecException When no file holds a spec block, or the block is damaged
     */
    public static function import($files)
    {
        if (!is_array($files)) {
            $files = array("report.php" => (string)$files);
        }
        foreach ($files as $name => $code) {
            $code = str_replace("\r\n", "\n", (string)$code);
            $start = strpos($code, "\n" . static::SPEC_BLOCK_START);
            if ($start === false) {
                continue;
            }
            $body = substr($code, $start + 1);
            $end = strrpos($body, "\n" . static::SPEC_BLOCK_END . " ");
            $open = strpos($body, "\n{");
            if ($end === false || $open === false || $open > $end) {
                throw new SpecException("The koolreport-spec block in $name is damaged: it needs the spec as JSON and its end line");
            }
            $json = substr($body, $open + 1, $end - $open);
            $spec = json_decode($json, true);
            if (!is_array($spec)) {
                throw new SpecException("The koolreport-spec block in $name does not hold a JSON spec (" . json_last_error_msg() . ")");
            }
            $marks = array();
            preg_match_all('/(\w+):([0-9a-f]{16})/', substr($body, $end), $m, PREG_SET_ORDER);
            foreach ($m as $mark) {
                $marks[$mark[1]] = $mark[2];
            }
            $edited = array();
            if (isset($marks["class"]) && static::fingerprint(substr($code, 0, $start)) !== $marks["class"]) {
                $edited[] = $name;
            }
            foreach ($files as $other => $otherCode) {
                // the exports' views are named after the class: SalesReport.php, SalesReportPdf1.view.php
                $report = basename($name, ".php");
                $code = strpos(basename($other), $report) === 0 ? substr(basename($other, ".view.php"), strlen($report)) : "";
                $mark = isset($marks[$code]) ? $code : "view";
                if ($other !== $name && substr($other, -9) === ".view.php" && isset($marks[$mark])
                    && static::fingerprint((string)$otherCode) !== $marks[$mark]) {
                    $edited[] = $other;
                }
            }
            return array("spec" => $spec, "json" => $json, "edited" => $edited, "file" => $name);
        }
        throw new SpecException("No koolreport-spec block found: only reports ejected from a spec (koolreport/spec 1.0 or later, "
            . "or the editor's Export) can be imported. Choose the report class file (ReportName.php).");
    }

    /**
     * The export nodes' offers: format => array(store => columns (key => label), or null for all)
     */
    protected function exports()
    {
        $offers = array();
        foreach ($this->layout() as $node) {
            if (!isset($node["export"], $node["data"])) {
                continue;
            }
            foreach ((array)$node["export"] as $format) {
                foreach ((array)$node["data"] as $store) {
                    $offers[$format][$store] = SpecReport::exportColumnsOf($this->layout(), $store);
                }
            }
        }
        return $offers;
    }

    /** Whether the report makes a workbook: an export, or a data store's */
    protected function makesExcel()
    {
        return isset($this->exports()["xlsx"]) || (bool)array_filter(Exports::all($this->spec), array("koolreport\\spec\\Exports", "isBook"));
    }

    /** The engine that makes a PDF or picture */
    protected function engineOf($type)
    {
        return Pdf::options($type === "pdf" ? $this->ejectable("pdf") : $this->ejectable("image") + $this->ejectable("pdf"), $type)["engine"];
    }

    // The engine's name is all eject needs: its path and token are read on the server that runs the report
    protected function ejectable($key)
    {
        return isset($this->options["export"][$key]["engine"]) ? array("export" => array($key => array("engine" => $this->options["export"][$key]["engine"], "binary" => "-", "token" => "-"))) : array();
    }

    /**
     * The downloads the page links to, as code: name => array(method, content type, file name)
     */
    protected function linkedCode($indent)
    {
        $title = isset($this->spec["title"]) ? preg_replace('/\{[^}]*\}/', "", $this->spec["title"]) : $this->class;
        $names = Exports::codeNames($this->spec);
        $files = array();
        foreach (Exports::linked($this->layout()) as $name) {
            $export = Exports::get($this->spec, $name);
            $files[$name] = array("make" . $names[$name], Exports::mediaType($export["type"]), Exports::fileName($export, $title) . "-@@.{$export["type"]}");
        }
        return $files ? str_replace("-@@.", "-\" . date(\"Y-m-d\") . \".", $this->export($files, $indent)) : null;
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
        $files = $this->linkedCode(2);
        if ($files !== null) {
            $out .= "\n        // Files of the report (?__export=pdf-1): only what the page offers\n"
                . "        \$files = $files;\n"
                . "        \$file = request()->query(\"__export\");\n"
                . "        if (is_string(\$file) && isset(\$files[\$file]) && request()->query(\"__export_data\") === null) {\n"
                . "            list(\$make, \$type, \$name) = \$files[\$file];\n"
                . "            return response(\$report->\$make(), 200, array(\n"
                . "                \"Content-Type\" => \$type,\n"
                . "                \"Content-Disposition\" => \"attachment; filename=\\\"\$name\\\"\",\n            ));\n        }\n";
        }
        $exports = $this->exports();
        if ($exports) {
            $offers = array_map("array_keys", $exports);
            $out .= "\n        // Download links (?__export=csv&__export_data=store): only what the page offers\n"
                . "        \$offers = " . $this->export($offers, 2) . ";\n"
                . "        \$format = request()->query(\"__export\");\n"
                . "        \$store = request()->query(\"__export_data\");\n"
                . "        if (is_string(\$format) && isset(\$offers[\$format]) && in_array(\$store, \$offers[\$format], true)) {\n"
                . "            \$name = \$store . \"-\" . date(\"Y-m-d\");\n";
            if (isset($exports["xlsx"])) {
                $out .= "            if (\$format === \"xlsx\") {\n"
                    . "                return response(\$report->excel(\$store), 200, array(\n"
                    . "                    \"Content-Type\" => \"application/vnd.openxmlformats-officedocument.spreadsheetml.sheet\",\n"
                    . "                    \"Content-Disposition\" => \"attachment; filename=\\\"\$name.xlsx\\\"\",\n                ));\n            }\n";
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
        $title = isset($this->spec["title"]) ? $this->explainer->placeholders($this->spec["title"]) : $this->class;
        return "<!DOCTYPE html>\n<html lang=\"{{ str_replace('_', '-', app()->getLocale()) }}\">\n<head>\n    <meta charset=\"utf-8\">\n"
            . "    <meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n    <title>" . htmlspecialchars($title) . "</title>\n</head>\n<body>\n"
            . "{!! \$report->render(true) !!}\n</body>\n</html>\n";
    }

    protected function index()
    {
        $class = $this->class;
        $out = "<?php\n// Runs $class. Composer's autoloader loads KoolReport.\nrequire_once __DIR__ . \"/vendor/autoload.php\";\nrequire_once __DIR__ . \"/$class.php\";\n\n"
            . "\$report = new $class();\n\$report->run();\n";
        $files = $this->linkedCode(0);
        if ($files !== null) {
            $out .= "\n// Files of the report (?__export=pdf-1): only what the page offers\n"
                . "\$files = $files;\n"
                . "\$file = isset(\$_GET[\"__export\"]) ? \$_GET[\"__export\"] : null;\n"
                . "if (is_string(\$file) && isset(\$files[\$file]) && !isset(\$_GET[\"__export_data\"])) {\n"
                . "    list(\$make, \$type, \$name) = \$files[\$file];\n"
                . "    \$content = \$report->\$make();\n"
                . "    header(\"Content-Type: \$type\");\n"
                . "    header(\"Content-Disposition: attachment; filename=\\\"\$name\\\"\");\n"
                . "    echo \$content;\n    exit;\n}\n";
        }
        $exports = $this->exports();
        if ($exports) {
            $offers = array_map("array_keys", $exports);
            $out .= "\n// Download links (?__export=csv&__export_data=store): only what the page offers\n"
                . "\$offers = " . $this->export($offers) . ";\n"
                . "\$format = isset(\$_GET[\"__export\"]) ? \$_GET[\"__export\"] : null;\n"
                . "\$store = isset(\$_GET[\"__export_data\"]) ? \$_GET[\"__export_data\"] : null;\n"
                . "if (is_string(\$format) && isset(\$offers[\$format]) && in_array(\$store, \$offers[\$format], true)) {\n";
            if (isset($exports["xlsx"])) {
                $out .= "    if (\$format === \"xlsx\") {\n"
                    . "        \$xlsx = \$report->excel(\$store);\n"
                    . "        header(\"Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet\");\n"
                    . "        header(\"Content-Disposition: attachment; filename=\\\"\" . \$store . \"-\" . date(\"Y-m-d\") . \".xlsx\\\"\");\n"
                    . "        echo \$xlsx;\n        exit;\n    }\n";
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
        $doc = array((isset($spec["title"]) ? $this->explainer->placeholders($spec["title"]) : $this->class) . ".");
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
        if ($this->makesExcel()) {
            $out .= "    // Excel downloads (koolreport/excel)\n    use \\koolreport\\excel\\ExcelExportable;\n\n";
        }
        $uses = array("phantomjs" => "export\\Exportable", "cloud" => "cloudexport\\Exportable");
        $engines = array();
        foreach (Exports::all($spec) as $export) {
            if (Exports::onPaper($export)) {
                $engines[$this->engineOf($export["type"])] = true;
            }
        }
        foreach (array_intersect_key($uses, $engines) as $trait) {
            $out .= "    // PDF and picture downloads\n    use \\koolreport\\$trait;\n\n";
        }
        if ($this->defs) {
            $out .= "    // The inputs come from the URL (GET) and fill the form in the view (koolreport/inputs).\n"
                . "    use \\koolreport\\inputs\\Bindable;\n    use \\koolreport\\inputs\\GETBinding;\n\n";
            $out .= $this->defaultParamValues() . "\n" . $this->bindParamsToInputs() . "\n";
        }
        $out .= $this->settings() . "\n" . $this->setup();
        $types = array_column(array_values(Exports::all($spec)), "type");
        if (isset($this->exports()["csv"])) {
            $this->methods[] = $this->csvMethod();
        }
        if (isset($this->exports()["csv"]) || in_array("csv", $types, true)) {
            $this->methods[] = static::sourceOf(__NAMESPACE__ . "\\DataFile", "csvText");
        }
        if (in_array("json", $types, true)) {
            $this->methods[] = static::sourceOf(__NAMESPACE__ . "\\DataFile", "jsonText");
        }
        foreach (Exports::codeNames($spec) as $name => $code) {
            $type = $spec["exports"][$name]["type"];
            if (Exports::isData($spec["exports"][$name])) {
                $this->methods[] = $this->dataFileMethod($name, $code);
                continue;
            }
            $this->methods[] = $type === "pdf" ? $this->pdfMethod($name, $code) : (Exports::onPaper($spec["exports"][$name]) ? $this->imageMethod($name, $code)
                : "    /**\n     * The Excel workbook \"$name\" (its bytes), from {$this->class}$code.view.php\n     */\n    public function make$code()\n    {\n        return \$this->workbook(\"{$this->class}$code\"" . ($type === "xlsx" ? "" : ", \"$type\"") . ");\n    }\n");
        }
        if ($this->makesExcel()) {
            $this->methods[] = $this->excelMethod();
        }
        if (array_intersect(array("ods", "xls"), $types)) {
            $this->methods[] = static::sourceOf(__NAMESPACE__ . "\\ExcelAs", "workbookAs");
            $this->methods[] = static::sourceOf(__NAMESPACE__ . "\\ExcelAs", "odsFormat");
        }
        foreach ($this->methods as $method) {
            $out .= "\n" . $method;
        }
        return $out . "}\n";
    }

    /**
     * A method of this package that needs nothing else of it, as a method of the ejected report
     */
    protected static function sourceOf($class, $method)
    {
        $m = new \ReflectionMethod($class, $method);
        $lines = array_slice(file($m->getFileName()), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1);
        return "    " . $m->getDocComment() . "\n" . str_replace("public static function", "protected static function", implode("", $lines));
    }

    /**
     * The method of an export of the type csv or json
     */
    protected function dataFileMethod($name, $code)
    {
        $export = $this->spec["exports"][$name];
        $columns = Exports::columns($export);
        $columns = $columns === null ? SpecReport::exportColumnsOf($this->layout(), $export["data"]) : $columns;
        $header = !isset($export["header"]) || $export["header"];
        $out = "    /**\n     * The file \"$name\" (its bytes): the rows of " . $export["data"] . " as " . Vocabulary::EXPORT_TYPES[$export["type"]] . "\n     */\n"
            . "    public function make$code()\n    {\n        \$store = \$this->dataStore(" . $this->export($export["data"]) . ");\n";
        if ($columns === null) {
            $out .= "        \$columns = array_keys(\$store->meta()[\"columns\"]);\n        \$columns = array_combine(\$columns, \$columns);\n";
        } else {
            $out .= "        \$columns = " . $this->export($columns, 2) . ";\n";
        }
        return $out . "        return static::{$export["type"]}Text(\$store->data(), \$columns"
            . ($export["type"] === "csv" && (isset($export["delimiter"]) || !$header) ? ", " . (isset($export["delimiter"]) && $export["delimiter"] === "\t" ? "\"\\t\"" : $this->export(isset($export["delimiter"]) ? $export["delimiter"] : ",")) . ($header ? "" : ", false") : "") . ");\n    }\n";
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
            . "        return static::csvText(\$this->dataStore(\$store)->data(), \$columns);\n    }\n";
    }

    protected function defaultParamValues()
    {
        $lines = array();
        foreach ($this->defs as $name => $def) {
            $type = Params::typeOf($def);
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
            if (is_string($default) && in_array($type, array("date", "dateRange"), true) && !RelativeDate::isDate($default) && strpos($default, "..") === false
                && !$this->params->isAll($name)) {
                $comment = " // \"" . static::comment($default) . "\" in the spec, as of " . date("Y-m-d");
            }
            if (isset($def["note"])) {
                $comment .= ($comment === "" ? " // " : "; ") . static::comment($def["note"]);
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
        $joined = array();   // stores other stores read (a join's sides, a "from"): kept in a variable
        foreach ($this->stores() as $def) {
            foreach (Registry::storeInputs($def) as $input) {
                $joined[$input] = true;
            }
        }
        foreach ($this->orderedStores() as $store) {
            $def = $this->stores()[$store];
            $comment = "        // $store: " . static::comment($this->explainer->describeSource($def));
            $body[] = rtrim(preg_replace('/\*\*(.+?)\*\*/', '$1', $comment), ":");
            if (isset($def["note"])) {
                $body[] = "        // " . static::comment($def["note"]);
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
        $type = Params::typeOf($def);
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
            $range = "array(substr((string)" . $v . "[0], 0, 10), substr((string)" . $v . "[1], 0, 10))";
            // All (or nothing chosen) is an empty array, so the filters on it are left out
            return !empty($def["allowAll"]) ? "is_array($v) && count($v) === 2 ? $range : array()" : $range;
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
        $type = Params::typeOf($def);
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
        if (isset($def["from"])) {
            return "\$" . $this->varName("node_" . $def["from"]);
        }
        if (isset($def["rows"])) {
            return "\$this->src(" . $this->export("{$store}_rows") . ")";
        }
        $source = isset($def["source"]) ? $def["source"] : null;
        $query = isset($def["query"]) ? $def["query"] : null;
        $bindings = isset($def["params"]) && is_array($def["params"]) ? $def["params"] : array();
        $after = "";
        if (isset($def["dataset"])) {
            $ds = $this->options["datasets"][$def["dataset"]];
            foreach (SpecReport::datasetProcesses($ds) as $process) {
                $after .= "\n            ->pipe(new " . $process[0] . "(" . $this->export($process[1]) . "))";
            }
            $source = $ds["source"];
            $query = $ds["query"];
            $bindings = array_merge(isset($ds["defaults"]) ? $ds["defaults"] : array(), $bindings,
                isset($ds["params"]) ? $ds["params"] : array());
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
        return $code . $after;
    }

    /**
     * One step as "->pipe(new Process(...))"; lines it needs first go to $pre
     */
    protected function stepCode($step, &$pre)
    {
        $name = Registry::stepName($step);
        $p = $step[$name];
        $note = isset($step["note"]) ? " // " . static::comment($step["note"]) : "";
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
        $class = "\\" . Registry::stepClass($name, $p);
        switch ($name) {
        case "filter":
            $fixed = array();
            $optional = array();
            foreach ($p as $c) {
                // a condition on an input set to All or left empty is left out
                $tests = array();
                $range = null;
                $refs = 0;
                foreach (array(2, 3) as $at) {
                    $ref = isset($c[$at]) ? Params::reference($c[$at]) : null;
                    if ($ref === null) {
                        continue;
                    }
                    $refs++;
                    $def = $this->defs[$ref[0]];
                    $type = Params::typeOf($def);
                    $var = "\$" . $this->varName($ref[0]);
                    if ($type === "list" || ($type === "dateRange" && !empty($def["allowAll"]))) {
                        $tests[] = $var;
                    } elseif ($type !== "dateRange") {
                        $tests[] = "$var !== \"\" && $var !== null";
                    }
                    if ($ref[1] === null && $type === "dateRange") {
                        $range = $var;
                    }
                }
                if ($refs === 0) {
                    $fixed[] = $this->export($c);
                    continue;
                }
                if ($range !== null) {
                    $cond = "array(" . $this->export($c[0]) . ", \"" . ($c[1] === "notBetween" ? "notBetweenInclusive" : "betweenInclusive") . "\", {$range}[0], {$range}[1] . \" 23:59:59\")";
                } else {
                    $cond = "array(" . $this->export($c[0]) . ", " . $this->export($c[1]) . ", " . $this->refCode($c[2], false)
                        . (isset($c[3]) ? ", " . $this->refCode($c[3], false) : "") . ")";
                }
                $optional[] = array($tests ? implode(" && ", $tests) : "true", $cond);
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
            $functions = isset($this->options["extensions"]["functions"]) ? array_keys($this->options["extensions"]["functions"]) : array();
            foreach ($p as $column => $expression) {
                $code = $this->closureFor($expression, "row");
                if (Expression::resultType(Expression::bindParams(Expression::parse($expression, $functions), $this->params)) === "string") {
                    $code = "array(\"exp\" => $code, \"type\" => \"string\")";
                }
                $lines[] = "                " . $this->export($column) . " => $code, // " . static::comment($expression);
            }
            return "\n            ->pipe(new $class(array(\n" . implode("\n", $lines) . "\n            )))$note";
        }
        // group, only and remove fit on one line
        $level = in_array($name, array("group", "only", "remove"), true) ? 0 : 3;
        $code = "\n            ->pipe(new $class(" . $this->export(Registry::stepSettings($name, $p), $level) . "))$note";
        if ($name === "group") {   // only the grouped and aggregated columns, as the spec report does
            $code .= "\n            ->pipe(new \\koolreport\\processes\\OnlyColumn(" . $this->export(Registry::groupColumns($p), $level) . "))";
        }
        return $code;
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
            case "today":
                return isset($this->options["today"]) ? $this->export($this->params->today()->format("Y-m-d")) : "date(\"Y-m-d\")";
            case "daysBetween":
                return "(function (\$a, \$b) { \$a = (string)\$a === \"\" ? false : strtotime((string)\$a); \$b = (string)\$b === \"\" ? false : strtotime((string)\$b);"
                    . " return \$a === false || \$b === false ? null : (int)round((strtotime(date(\"Y-m-d\", \$b) . \" UTC\") - strtotime(date(\"Y-m-d\", \$a) . \" UTC\")) / 86400); })({$args[0]}, {$args[1]})";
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

    // ---------------------------------------------------------------- the PDF

    /**
     * A header or footer line as PHP code giving the engine's text; null when there is none
     */
    protected function printLine($name, $key, $page, $pages, $escape)
    {
        $paper = PrintMode::paper(Exports::get($this->spec, $name));
        if ($paper[$key] === null) {
            return null;
        }
        $code = array();
        foreach (preg_split('/(\{(?:' . implode("|", PrintMode::TOKENS) . ')\})/', $paper[$key], -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $piece) {
            if ($i % 2) {
                $values = array("page" => $this->export($page), "pages" => $this->export($pages), "date" => $escape . "(date(\"Y-m-d\"))");
                $code[] = $values[substr($piece, 1, -1)];
            } elseif ($piece !== "") {
                $code[] = $escape . "(" . $this->textCode($piece) . ")";
            }
        }
        return implode(" . ", $code);
    }

    /**
     * The method that makes a PDF of an ejected report: its view through the engine chosen when ejecting
     */
    protected function pdfMethod($name, $code)
    {
        $engine = $this->engineOf("pdf");
        $paper = PrintMode::paper(Exports::get($this->spec, $name));
        $view = $this->export($this->class . $code);
        $landscape = $paper["orientation"] === "landscape";
        $margin = $paper["margin"];
        $div = "<div style=\"width:100%%;text-align:center;font-family:Helvetica,Arial,sans-serif;font-size:%s;color:#555\">";
        $line = function ($key, $page, $pages, $size) use ($div, $name) {
            $code = $this->printLine($name, $key, $page, $pages, "htmlspecialchars");
            return $code === null ? null : $this->export(sprintf($div, $size)) . " . " . $code . " . \"</div>\"";
        };
        $body = array();
        if ($engine === "phantomjs") {
            $body[] = "\$file = \$this->export($view)->settings(array(\"useLocalTempFolder\" => \$dir, \"reportUrl\" => \"file://\$path/page.html\"))->pdf(array(";
            $body[] = "    \"format\" => " . $this->export($paper["paper"]) . ",";
            $body[] = "    \"orientation\" => " . $this->export($paper["orientation"]) . ",";
            $body[] = "    \"margin\" => " . $this->export(($margin / 10) . "cm") . ",";
            $body[] = "    \"zoom\" => 0.5,";
            foreach (array("header", "footer") as $key) {
                $text = $line($key, "{pageNum}", "{numPages}", "6pt");
                if ($text !== null) {
                    $body[] = "    \"$key\" => array(\"height\" => \"0.6cm\", \"contents\" => $text),";
                }
            }
            $body[] = "));";
            $body[] = "return base64_decode(\$file->toBase64());";
            $body = $this->inFolder($body);
        } elseif ($engine === "mpdf") {
            $lines = array("header" => $line("header", "{PAGENO}", "{nbpg}", "9pt"), "footer" => $line("footer", "{PAGENO}", "{nbpg}", "9pt"));
            $body[] = "// Scripts do not run in mPDF, and a PivotTable's hidden chart row would take it 220 MB";
            $body[] = "\$html = preg_replace(array('~<script\\b.*?</script>~is', '~<tr class=.pivot-chart.*?</tr>~is'), \"\", \$this->render($view, true));";
            $body[] = "\$mpdf = new \\Mpdf\\Mpdf(array(";
            $body[] = "    \"format\" => " . $this->export($paper["paper"] . ($landscape ? "-L" : "")) . ",";
            $body[] = "    \"margin_left\" => $margin,";
            $body[] = "    \"margin_right\" => $margin,";
            $body[] = "    \"margin_top\" => " . ($margin + ($lines["header"] === null ? 0 : 6)) . ",";
            $body[] = "    \"margin_bottom\" => " . ($margin + ($lines["footer"] === null ? 0 : 6)) . ",";
            $body[] = "    \"margin_header\" => " . $margin / 2 . ",";
            $body[] = "    \"margin_footer\" => " . $margin / 2 . ",";
            $body[] = "    \"autoScriptToLang\" => true,";
            $body[] = "    \"autoLangToFont\" => true,";
            $body[] = "));";
            foreach (array("header" => "SetHTMLHeader", "footer" => "SetHTMLFooter") as $key => $call) {
                if ($lines[$key] !== null) {
                    $body[] = "\$mpdf->$call(" . $lines[$key] . ");";
                }
            }
            $body[] = "\$mpdf->WriteHTML(\$html);";
            $body[] = "return \$mpdf->Output(\"\", \"S\");";
        } elseif ($engine === "cloud") {
            $body[] = "\$file = \$this->cloudExport($view)->chromeHeadlessio(getenv(\"CHROMEHEADLESS_TOKEN\"))->settings(array(\"pageWaiting\" => \"networkidle0\"))->pdf(array(";
            $body[] = "    \"format\" => " . $this->export($paper["paper"]) . ",";
            $body[] = "    \"landscape\" => " . ($landscape ? "true" : "false") . ",";
            $body[] = "    \"margin\" => " . $this->export(array_fill_keys(array("top", "right", "bottom", "left"), $margin . "mm"), 3) . ",";
            $body[] = "    \"displayHeaderFooter\" => " . ($paper["header"] !== null || $paper["footer"] !== null ? "true" : "false") . ",";
            foreach (array("header", "footer") as $key) {
                $text = $line($key, "<span class=\"pageNumber\"></span>", "<span class=\"totalPages\"></span>", "9pt");
                $body[] = "    \"{$key}Template\" => " . ($text === null ? "\"<span></span>\"" : $text) . ",";
            }
            $body[] = "));";
            $body[] = "return base64_decode(\$file->toBase64());";
        } else {
            $width = (int)round(($paper["width"] - 2 * $margin) / 25.4 * 96);
            $body = $this->inFolder(array(
                "\$chrome = getenv(\"CHROME_PATH\") ?: \"/usr/bin/google-chrome\";",
                "file_put_contents(\"\$dir/page.html\", \$this->render($view, true));",
                "\$args = array(\$chrome, \"--headless\", \"--disable-gpu\", \"--no-first-run\", \"--hide-scrollbars\", \"--no-pdf-header-footer\",",
                "    \"--run-all-compositor-stages-before-draw\", \"--virtual-time-budget=10000\", \"--window-size=$width,1000\",",
                "    \"--user-data-dir=\$dir/profile\", \"--print-to-pdf=\$dir/out.pdf\", \"file://\$path/page.html\");",
                "exec(implode(\" \", array_map(\"escapeshellarg\", \$args)) . \" 2>&1\", \$log, \$code);",
                "if (!is_file(\"\$dir/out.pdf\")) {",
                "    throw new \\Exception(\"Chrome made no PDF (exit code \$code): set CHROME_PATH to Chrome or Chromium on this server\");",
                "}",
                "return file_get_contents(\"\$dir/out.pdf\");",
            ));
        }
        return "    /**\n     * The PDF \"$name\" (its bytes): {$this->class}$code.view.php printed with " . static::engineNeeds($engine) . "\n     */\n"
            . "    public function make$code()\n    {\n        " . implode("\n        ", $body) . "\n    }\n";
    }

    /**
     * The method that makes a picture of an ejected report: its view as one long page
     */
    protected function imageMethod($name, $code)
    {
        $export = Exports::get($this->spec, $name);
        $type = $export["type"];
        $engine = $this->engineOf($type);
        $paper = PrintMode::paper($export);
        $view = $this->export($this->class . $code);
        list($width) = PrintMode::imageSize($paper, $engine);
        $head = "<style>" . PrintMode::imageCss($paper, $engine) . "</style>";
        $page = array("// The view, as wide as the paper", "\$html = str_replace(\"</head>\", " . $this->export($head . ($engine === "chrome" ? PrintMode::HEIGHT_SCRIPT : "") . "</head>") . ", \$this->render($view, true));");
        if ($engine === "chrome") {
            $body = $this->inFolder(array_merge(array("\$chrome = getenv(\"CHROME_PATH\") ?: \"/usr/bin/google-chrome\";"), $page, array(
                "file_put_contents(\"\$dir/page.html\", \$html);",
                "\$run = function (\$height, \$args) use (\$chrome, \$dir, \$path) {",
                "    \$args = array_merge(array(\$chrome, \"--headless\", \"--disable-gpu\", \"--no-first-run\", \"--hide-scrollbars\", \"--run-all-compositor-stages-before-draw\",",
                "        \"--virtual-time-budget=10000\", \"--window-size=$width,\$height\", \"--user-data-dir=\$dir/profile\"), \$args, array(\"file://\$path/page.html\"));",
                "    exec(implode(\" \", array_map(\"escapeshellarg\", \$args)) . \" 2>&1\", \$log);",
                "    return implode(\"\\n\", \$log);",
                "};",
                "// Chrome pictures its window: a first run says how tall the page is",
                "if (!preg_match('/<html[^>]* data-height=\"(\\d+)\"/', \$run(1000, array(\"--dump-dom\")), \$m)) {",
                "    throw new \\Exception(\"Chrome did not lay out the page: set CHROME_PATH to Chrome or Chromium on this server\");",
                "}",
                "if (\$m[1] > " . Pdf::TALLEST . ") {",
                "    throw new \\Exception(\"The report is too long for a picture ({\$m[1]} pixels tall): download it as a PDF, or show fewer rows\");",
                "}",
                "\$run(\$m[1], array(\"--force-device-scale-factor=\" . (2 * \$m[1] > " . Pdf::TALLEST . " ? 1 : 2), \"--screenshot=\$dir/out.$type\"));",
                "\$image = is_file(\"\$dir/out.$type\") ? file_get_contents(\"\$dir/out.$type\") : \"\";",
                "if (\$image === \"\") {",
                "    throw new \\Exception(\"Chrome made no picture\");",
                "}",
            ), $type !== "jpg" ? array() : array(
                "if (strpos(\$image, \"\\x89PNG\") === 0) { // an older Chrome writes a PNG whatever the file's name",
                "    ob_start();",
                "    imagejpeg(imagecreatefromstring(\$image), null, 90);",
                "    \$image = ob_get_clean();",
                "}",
            ), array("return \$image;")));
        } elseif ($engine === "cloud") {
            $body = array_merge($page, array(
                "\$hub = new \\koolreport\\cloudexport\\ServiceHub(\$html);",
                "\$file = \$hub->chromeHeadlessio(getenv(\"CHROMEHEADLESS_TOKEN\"))->settings(array(\"pageWaiting\" => \"networkidle0\"))->exportTo(\"$type\", array(\"fullPage\" => true));",
                "return base64_decode(\$file->toBase64());",
            ));
        } else {
            $body = $this->inFolder(array(
                "\$file = \$this->export($view)->settings(array(\"useLocalTempFolder\" => \$dir, \"reportUrl\" => \"file://\$path/page.html\",",
                "    // as wide as the paper",
                "    \"viewMap\" => array(\"</head>\" => " . $this->export("$head</head>") . ")))->$type(array(\"width\" => $width));",
                "return base64_decode(\$file->toBase64());",
            ));
        }
        return "    /**\n     * The picture \"$name\" (its bytes): {$this->class}$code.view.php as one long page, made with " . static::engineNeeds($engine) . "\n     */\n"
            . "    public function make$code()\n    {\n        " . implode("\n        ", $body) . "\n    }\n";
    }

    protected static function engineNeeds($engine)
    {
        $needs = array("phantomjs" => "PhantomJS (koolreport/export and its phantomjs binary)", "mpdf" => "mPDF (koolreport/printpdf)",
            "cloud" => "chromeheadless.io (koolreport/cloudexport; the token in CHROMEHEADLESS_TOKEN)", "chrome" => "Chrome or Chromium on this server (its path in CHROME_PATH)");
        return $needs[$engine];
    }

    /**
     * PHP lines run with $dir, a temporary folder that also holds the page's scripts, by a method that removes it after them
     */
    protected function inFolder($lines)
    {
        $this->methods["inFolder"] = <<<'PHP'
    /**
     * Run a function with a folder for the page and its scripts: the engine reads them from disk, not from this web server
     */
    protected function inFolder($make)
    {
        $dir = str_replace("\\", "/", realpath(sys_get_temp_dir())) . "/report-" . bin2hex(random_bytes(8));
        $path = ($dir[0] === "/" ? "" : "/") . $dir;
        mkdir("$dir/assets", 0700, true);
        $settings = $this->reportSettings;
        $this->reportSettings["assets"] = array("path" => "$dir/assets", "url" => "$path/assets");
        try {
            return $make($dir, $path);
        } finally {
            $this->reportSettings = $settings;
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($dir);
        }
    }

PHP;
        return array_merge(array("return \$this->inFolder(function (\$dir, \$path) {"), array_map(function ($line) {
            return "    " . $line;
        }, $lines), array("});"));
    }

    /**
     * The view of a PDF or picture: a whole HTML page with every row, without the form and links
     */
    protected function printView($name)
    {
        $spec = $this->spec;
        $export = Exports::get($spec, $name);
        $engine = $this->engineOf($export["type"]);
        $boxes = array();
        $code = array();
        foreach ($engine === "chrome" && $export["type"] === "pdf" ? array("header", "footer") : array() as $key) {
            $line = $this->printLine($name, $key, " counter(page) ", " counter(pages) ", "\$cssText");
            if ($line !== null) {
                $boxes[$key] = "@@$key@@";
                $code["@@$key@@"] = "<?php echo $line; ?>";
            }
        }
        $css = strtr(PrintMode::css(PrintMode::paper($export), $boxes, $engine), $code);
        $out = "<?php\n/**\n * What the " . ($export["type"] === "pdf" ? "PDF" : "picture") . " \"$name\" of {$this->class} shows. Yours to change: styles, a cover page, other items.\n */\n"
            . ($boxes ? "// Text as a CSS string: every character that is not a letter, digit or space as its code\n"
                . "\$cssText = function (\$text) {\n    return \"\\\"\" . preg_replace_callback(\"/[^A-Za-z0-9 ]/u\", function (\$m) {\n"
                . "        \$code = unpack(\"N\", mb_convert_encoding(\$m[0], \"UTF-32BE\", \"UTF-8\"));\n        return \"\\\\\" . dechex(\$code[1]) . \" \";\n"
                . "    }, mb_convert_encoding(\$text, \"UTF-8\", \"UTF-8\")) . \"\\\"\";\n};\n" : "")
            . "?>\n<!DOCTYPE html>\n<html>\n<head>\n<meta charset=\"utf-8\">\n<style>\n$css</style>\n</head>\n<body>\n";
        if (isset($spec["title"])) {
            $out .= "<h1><?php echo htmlspecialchars(" . $this->textCode($spec["title"]) . "); ?></h1>\n";
        }
        foreach (PrintMode::layout($spec, $name) as $node) {
            if (!PrintMode::onPaper($node, $engine)) {
                continue;
            }
            $break = !empty($node["pageBreak"]) ? " print-page" : "";
            if (!isset($node["row"])) {
                $out .= $this->printNodeCode($node, "", "");
                continue;
            }
            $cells = PrintMode::cells($node["row"], function ($child) use ($engine) {
                return PrintMode::onPaper($child, $engine);
            });
            if (!$cells) {
                continue;
            }
            $out .= $this->noteAndWhen($node, "<table class=\"print-row$break\"><tr class=\"print-row-line\">\n");
            foreach ($cells as $cell) {
                $out .= $this->printNodeCode($cell[1], PrintMode::cellTag($cell) . "\n", "</td>\n");
            }
            $out .= "</tr></table>\n" . (isset($node["when"]) ? "<?php endif; ?>\n" : "");
        }
        return $out . "</body>\n</html>\n";
    }

    protected function printNodeCode($node, $open, $close)
    {
        $class = isset($node["widget"]) ? Registry::widgetClass($node["widget"]) : null;
        $tag = "<div class=\"" . PrintMode::itemClass($node) . "\">\n";
        if ($class !== null) {
            unset($node["drill"]);
            $node = PrintMode::settings($class, $node);
        }
        return $this->layoutNodeCode($node, $open . $tag, "</div>\n" . $close);
    }

    // ---------------------------------------------------------------- the workbook

    /**
     * What makes the workbooks of an ejected report, the data stores' too: see Excel::write()
     */
    protected function excelMethod()
    {
        $exports = $this->exports();
        $stores = isset($exports["xlsx"]) ? $exports["xlsx"] : array();
        $columns = array();
        foreach (array_keys($stores) as $store) {
            $shown = SpecReport::exportColumnsOf($this->layout(), $store, true);
            if ($shown) {
                $columns[$store] = $shown;
            }
        }
        $code = <<<'PHP'
foreach ($this->dataStores as $data) {
    $rows = $data->data();
    foreach ($rows as $i => $row) {
        $rows[$i] = array_map(array($this, "excelText"), $row);
    }
    $data->data($rows);
    $meta = $data->meta();
    foreach (isset($meta["columns"]) ? $meta["columns"] : array() as $key => $column) {
        if (isset($column["type"]) && $column["type"] === "date" && !isset($column["format"])) {
            $meta["columns"][$key]["format"] = "!Y-m-d"; // a day, without the time of now
        }
    }
    $data->meta($meta);
}
// A text stays a text: "=1+1" in the data is no formula, "1e5" and "+84912345678" are no numbers
$binder = \PhpOffice\PhpSpreadsheet\Cell\Cell::getValueBinder();
\PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new class extends \PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder {
    public function bindValue(\PhpOffice\PhpSpreadsheet\Cell\Cell $cell, $value): bool
    {
        if (is_string($value) && !preg_match('/^-?(0|[1-9]\d{0,14})(\.\d+)?$/D', $value)) {
            $cell->setValueExplicit($value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            return true;
        }
        return parent::bindValue($cell, $value);
    }
});
$level = error_reporting(error_reporting() & ~E_DEPRECATED);
$path = tempnam(sys_get_temp_dir(), "report");
try {
    $this->exportToExcel($content)->saveAs($path);
@@AS    return file_get_contents($path);
} finally {
    unlink($path);
    error_reporting($level);
    \PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder($binder);
}
PHP;
        $as = array_intersect(array("ods", "xls"), array_column(array_values(Exports::all($this->spec)), "type"));
        $code = str_replace("@@AS", $as ? "    if (\$type !== \"xlsx\") {\n        static::workbookAs(\$path, \$type);\n    }\n" : "", $code);
        $code = implode("\n", array_map(function ($line) {
            return $line === "" ? "" : "        " . $line;
        }, explode("\n", $code)));
        return ($stores ? "    /**\n     * A data store as an Excel workbook (its bytes), with the columns and formats it is shown with\n     */\n"
            . "    public function excel(\$store)\n    {\n        \$columns = " . $this->export($columns, 2) . ";\n"
            . "        return \$this->workbook(array(\"dataStores\" => array(\$store => isset(\$columns[\$store]) ? array(\"columns\" => \$columns[\$store]) : array())));\n    }\n\n" : "")
            . "    /**\n     * An Excel workbook (its bytes) of a view, or of data stores\n     */\n"
            . "    protected function workbook(\$content" . ($as ? ", \$type = \"xlsx\"" : "") . ")\n    {\n$code\n    }\n\n"
            . "    /**\n     * koolreport/excel runs a value such as {\"excelWidget\": true, \"type\": \"image\", ...}: from the data, it is a text\n     */\n"
            . "    protected function excelText(\$value)\n    {\n"
            . "        \$run = is_string(\$value) && strpos(ltrim(\$value), \"{\") === 0 && isset(((array)json_decode(\$value, true))[\"excelWidget\"]);\n"
            . "        return \$run ? \"'\" . \$value : \$value;\n    }\n";
    }

    /**
     * The workbook as a view of koolreport/excel: a <div sheet-name> per sheet, a <div> per block. See Excel::plan()
     */
    protected function excelView($name)
    {
        $title = isset($this->spec["title"]) ? $this->textCode($this->spec["title"]) : "\"\"";
        $out = "<?php\n/**\n * The Excel workbook \"$name\" of {$this->class}: a top-level <div sheet-name> per sheet, a <div> per block in it.\n"
            . " * Yours to change: other sheets, columns, styles (\"excelStyle\") or charts.\n */\n?>\n"
            . "<html>\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"title\" content=\"<?php echo htmlspecialchars($title); ?>\">\n</head>\n<body>\n";
        foreach (Excel::book($this->spec, $name) as $sheet) {
            $out .= $sheet["layout"] ? $this->sheetCode($sheet) : "";
        }
        return $out . "</body>\n</html>\n";
    }

    protected function excelFormatMethod()
    {
        return "    /**\n     * A column's number format in Excel, from the settings of the data and those it is shown with\n     */\n"
            . "    protected function excelFormat(\$store, \$column, \$settings = array())\n    {\n"
            . "        \$columns = \$this->dataStore(\$store)->meta()[\"columns\"];\n"
            . "        \$f = \$settings + (isset(\$columns[\$column]) ? \$columns[\$column] : array()) + array(\"prefix\" => \"\", \"suffix\" => \"\", \"decimals\" => 0);\n"
            . "        if (isset(\$f[\"excelFormatCode\"])) {\n            return \$f[\"excelFormatCode\"];\n        }\n"
            . "        \$decimals = \$f[\"decimals\"] > 0 ? \".\" . str_repeat(\"0\", \$f[\"decimals\"]) : \"\";\n"
            . "        return '\"' . \$f[\"prefix\"] . '\"#,##0' . \$decimals . '\"' . \$f[\"suffix\"] . '\"';\n    }\n";
    }

    /**
     * The size of a block, array(columns, rows), as numbers, or as PHP code when it depends on the data
     */
    protected function blockSize($block)
    {
        $node = $block["node"];
        $store = isset($block["store"]) ? "\$this->dataStore(" . $this->export($block["store"]) . ")" : null;
        switch ($block["kind"]) {
        case "text":
            return array(isset($node["width"]) ? $node["width"] : Excel::TEXT_WIDTH, 1);
        case "inputs":
            return array(2, count($node["inputs"]));
        case "chart":
            return array(isset($node["width"]) ? $node["width"] : Excel::CHART_WIDTH, isset($node["height"]) ? $node["height"] : Excel::CHART_HEIGHT);
        case "figures":
            $whens = array_filter(array_column($node["figures"], "when"));
            return array(array_filter(array_column($node["figures"], "baseValue"), "is_scalar") ? 4 : 2, $whens ? "count(\$figures) + 1" : count($node["figures"]) + 1);
        case "table":
            $more = empty($node["showFooter"]) ? 1 : 2;
            return array($block["columns"] !== null ? count($block["columns"]) : "count({$store}->meta()[\"columns\"])",
                (isset($node["limit"]) ? "min({$node["limit"]}, {$store}->count())" : "{$store}->count()") . " + $more");
        }
        return array("\$size[0]", "\$size[1]");
    }

    /**
     * The cells of each block of a sheet, as text when they are the same whatever the data; else null: the page works
     * them out with excelAt()
     */
    protected function fixedCells($blocks)
    {
        $placer = new ExcelPlacer();
        $cells = array();
        $open = false;   // a block whose size is only known with the data has been placed
        foreach ($blocks as $j => $block) {
            if (count($blocks) > 1 && (isset($block["node"]["when"]) || (isset($block["node"]["figures"]) && !array_filter($block["node"]["figures"], function ($f) { return !isset($f["when"]); })))) {
                return null;
            }
            list($columns, $rows) = $this->blockSize($block);
            $last = isset($blocks[$j - 1]) ? $this->blockSize($blocks[$j - 1]) : null;
            if ($last !== null && !($block["place"] === "right" ? is_int($last[0]) : ($block["place"] === "under" ? is_int($last[1]) : !$open))) {
                return null;
            }
            $open = $open || !is_int($rows);
            $cells[] = $placer->at($block["place"], is_int($columns) ? $columns : 1, is_int($rows) ? $rows : 1, in_array($block["kind"], array("text", "chart"), true));
        }
        return $cells;
    }

    protected function sheetCode($sheet)
    {
        $blocks = $sheet["layout"];
        $cells = $this->fixedCells($blocks);
        if ($cells === null) {
            $this->methods["excelPlace"] = "    protected \$excelLast;\n    protected \$excelBottom;\n\n" . ExcelPlacer::source(array("excelSheet", "excelAt", "excelLetters"));
        }
        $sized = Excel::sizesColumns($blocks);
        $whens = array();
        $body = "";
        foreach ($blocks as $j => $block) {
            $node = $block["node"];
            $when = isset($node["when"]) ? $this->whenCode($node["when"]) : null;
            if ($block["kind"] === "figures" && !array_filter($node["figures"], function ($f) { return !isset($f["when"]); })) {
                $any = "(" . implode(") || (", array_unique(array_map(function ($f) { return $this->whenCode($f["when"]); }, $node["figures"]))) . ")";
                $when = $when === null ? substr_count($any, ") || (") ? $any : substr($any, 1, -1) : "$when && ($any)";
            }
            $whens[] = $when;
            $range = in_array($block["kind"], array("text", "chart"), true);
            if ($cells !== null) {
                $at = $cells[$j];
            } else {
                list($columns, $rows) = $this->blockSize($block);
                $at = "<?php echo \$this->excelAt(" . $this->export($block["place"]) . ", $columns, $rows" . ($range ? ", true" : "") . "); ?>";
            }
            $code = $this->blockCode($block, $at, $cells === null, $sized);
            $body .= $when === null || count($blocks) === 1 ? $code : "<?php if ($when): ?>\n$code<?php endif; ?>\n";
        }
        $wide = false;
        foreach ($blocks as $block) {
            $wide = $wide || ($sized && isset($block["settings"]["columns"]) && array_filter(array_column($block["settings"]["columns"], "width")));
        }
        if ($sized) {
            $body .= $this->widthsCode($wide);
        }
        $guard = in_array(null, $whens, true) ? null : array_values(array_unique($whens));
        $guard = $guard === null ? null : (count($guard) > 1 ? "(" . implode(") || (", $guard) . ")" : $guard[0]);
        return ($guard === null ? "" : "<?php if ($guard): ?>\n") . "<div sheet-name=\"" . htmlspecialchars($sheet["name"]) . "\">\n"
            . ($cells === null ? "<?php \$this->excelSheet(); // the cells below follow from the rows there are ?>\n" : "")
            . ($wide ? "<?php \$widths = array(); // column => its width ?>\n" : "") . $body . "</div>\n" . ($guard === null ? "" : "<?php endif; ?>\n");
    }

    /**
     * One block: its <div> at $at with the widget in it
     */
    protected function blockCode($block, $at, $placed, $sized)
    {
        $node = $block["node"];
        $widget = "\\koolreport\\excel\\";
        if ($block["kind"] === "text") {
            $style = Excel::style($node);
            return "<div range=\"$at\"><?php {$widget}Text::create(array(\"text\" => " . $this->textCode($node["text"])
                . ($style === null ? "" : ", \"excelStyle\" => " . $this->export($style)) . ")); ?></div>\n";
        }
        if ($block["kind"] === "inputs") {
            return $this->inputsCode($node, $at, $placed);
        }
        if ($block["kind"] === "figures") {
            return $this->figuresCode($node, $at, $sized);
        }
        $store = "\$this->dataStore(" . $this->export($block["store"]) . ")";
        if ($block["kind"] === "chart") {
            $lines = array($block["own"] !== null ? "    \"excelDataSource\" => \"{$block["own"]}\", // the cells of the table on this sheet" : "    \"dataSource\" => $store,");
            if ($block["own"] === null && $block["columns"] !== null) {
                $lines[] = "    \"columns\" => " . $this->export($block["columns"], 1) . ",";
            }
            $lines[] = "    \"title\" => " . (isset($node["title"]) ? $this->textCode($node["title"]) : "\"\"") . ",";
            foreach (Excel::chartSettings($block) as $key => $value) {
                $lines[] = "    " . $this->export($key) . " => " . $this->export($value) . "," . ($key === "yAxis" ? " // the first bar on top" : "");
            }
            $code = "{$widget}{$block["type"]}::create(array(\n" . implode("\n", $lines) . "\n));";
            if (!$placed) {
                return "<?php if ({$store}->count()): ?>\n<div range=\"$at\">\n<?php\n$code\n?>\n</div>\n<?php endif; ?>\n";
            }
            // its place is kept when there is nothing to draw
            $call = str_replace(array("<?php echo ", "; ?>"), "", $at);
            return "<?php \$range = $call; ?>\n<?php if ({$store}->count()): ?>\n<div range=\"<?php echo \$range; ?>\">\n<?php\n$code\n?>\n</div>\n<?php endif; ?>\n";
        }
        $pivot = $block["kind"] === "pivot";
        $lines = $pivot ? array() : array("    \"name\" => \"{$block["name"]}\",");
        $lines[] = isset($block["settings"]["sorting"]) ? "    \"dataSource\" => clone $store, // sorted here only: the charts keep the order of the data" : "    \"dataSource\" => $store,";
        foreach ($block["settings"] as $key => $value) {
            if ($key !== "columns") {
                $lines[] = "    " . $this->export($key) . " => " . $this->export($value, 1) . "," . ($key === "paging" ? " // the first rows only" : "");
                continue;
            }
            $cols = array();
            foreach ($value as $column => $set) {
                if ($sized) {
                    unset($set["width"]);   // widthsCode()
                }
                if (isset($block["footers"][$column])) {
                    unset($set["footer"]);
                    $cols[] = "        " . $this->export($column) . " => " . $this->openArray($set, 2) . "\"footer\" => function (\$store) {\n"
                        . "            return \$store->{$block["footers"][$column][0]}(" . $this->export($column) . ") ?: \"0.0\"; // an empty footer is left out\n        }),";
                } else {
                    $cols[] = "        " . $this->export($column) . " => " . $this->export($set, 2) . ",";
                }
            }
            $lines[] = "    \"columns\" => array(\n" . implode("\n", $cols) . "\n    ),";
        }
        $styles = array();
        if (!$pivot && $block["footers"]) {
            $this->methods["excelFormat"] = $this->excelFormatMethod();
            $styles[] = "\"footer\" => function (\$column) {\n        \$footers = " . $this->export(array_map(function ($f) { return $f[1]; }, $block["footers"]), 2) . ";\n"
                . "        return isset(\$footers[\$column]) ? array(\"formatCode\" => \$this->excelFormat(" . $this->export($block["store"]) . ", \$column, \$footers[\$column])) : array();\n    }";
        }
        if (isset($node["header"]) && ($style = Excel::style($node["header"])) !== null) {
            $styles[] = "\"header\" => function () {\n        return " . $this->export($style, 2) . ";\n    }";
        }
        if ($pivot) {
            $this->methods["excelFormat"] = $this->excelFormatMethod();
            $lines[] = "    // numbers, not their texts, in the format of their measure\n    \"map\" => array(\"dataCell\" => function (\$value) {\n        return \$value;\n    }),";
            $styles[] = "\"dataCell\" => function (\$value, \$cell) {\n"
                . "        return array(\"formatCode\" => \$this->excelFormat(" . $this->export($block["store"]) . ", \$cell[\"fieldName\"]));\n    }";
        }
        if ($styles) {
            $lines[] = "    \"excelStyle\" => array(" . implode(", ", $styles) . "),";
        }
        if ($sized) {
            $lines[] = "    \"columnAutoSize\" => false, // done for the whole sheet, below";
        }
        $size = "";
        if ($pivot && $placed) {
            $this->methods["excelPivotSize"] = ExcelPlacer::source(array("excelPivotSize"));
            $size = "<?php \$size = \$this->excelPivotSize($store, " . $this->export($block["settings"]) . ($node["widget"] === "PivotMatrix" ? ", true" : "") . "); ?>\n";
        }
        $widths = "";
        foreach ($sized && isset($block["settings"]["columns"]) ? array_values($block["settings"]["columns"]) : array() as $i => $set) {
            if (isset($set["width"])) {
                $widths .= "\$widths[" . ($placed ? "\$this->excelLast[0] + " . ($i - 1) : ExcelPlacer::split($at)[0] - 1 + $i) . "] = array(\"width\" => " . $this->export($set["width"]) . ");\n";
            }
        }
        return "$size<div cell=\"$at\">\n<?php\n$widget{$node["widget"]}::create(array(\n" . implode("\n", $lines) . "\n));\n$widths?>\n</div>\n";
    }

    protected function inputsCode($node, $at, $placed)
    {
        $out = $placed ? "<?php " . str_replace(array("<?php echo ", "; ?>"), "", $at) . "; list(\$column, \$row) = \$this->excelLast; ?>\n" : "";
        $placer = new ExcelPlacer();
        foreach ($node["inputs"] as $i => $name) {
            $def = $this->defs[$name];
            foreach (array(isset($def["label"]) ? $this->export($def["label"]) : $this->export($name), $this->displayCode($name, $def)) as $k => $text) {
                $cell = $placed ? "<?php echo \$this->excelLetters(\$column" . ($k ? " + 1" : "") . ") . " . ($i ? "(\$row + $i)" : "\$row") . "; ?>"
                    : $placer->beside($at, $k, $i);
                $out .= "<div cell=\"$cell\"><?php \\koolreport\\excel\\Text::create(array(\"text\" => $text)); ?></div>\n";
            }
        }
        return $out;
    }

    protected function figuresCode($node, $at, $sized)
    {
        $code = "\$figures = array();\n";
        $based = (bool)array_filter(array_column($node["figures"], "baseValue"), "is_scalar");
        foreach ($node["figures"] as $figure) {
            $read = array();
            foreach (array("value", "baseValue") as $key) {
                $value = isset($figure[$key]) ? $figure[$key] : null;
                $read[$key] = isset($figure["data"]) && is_string($value) && !is_numeric($value)
                    ? "\$this->dataStore(" . $this->export($figure["data"]) . ")->get(0, " . $this->export($value) . ")" : $this->export($value);
            }
            $name = isset($figure["title"]) ? $figure["title"] : (string)$figure["value"];
            $row = "\$figures[] = array(\"title\" => " . (strpos($name, "{") === false ? $this->export($name) : "\$this->excelText(" . $this->textCode($name) . ")")
                . ", \"value\" => {$read["value"]}, \"base\" => {$read["baseValue"]}, \"format\" => " . $this->export(Excel::numberCode(isset($figure["format"]) ? $figure["format"] : array())) . ");";
            $code .= isset($figure["when"]) ? "if (" . $this->whenCode($figure["when"]) . ") {\n    $row\n}\n" : "$row\n";
        }
        if ($based) {
            $code .= "foreach (\$figures as \$i => \$figure) {\n    \$both = is_numeric(\$figure[\"value\"]) && is_numeric(\$figure[\"base\"]) && \$figure[\"base\"] != 0;\n"
                . "    \$figures[\$i][\"change\"] = \$both ? (\$figure[\"value\"] - \$figure[\"base\"]) / \$figure[\"base\"] : null;\n}\n";
        }
        $columns = "        \"title\" => array(\"label\" => \"Figure\", \"type\" => \"unknown\"),\n        \"value\" => array(\"label\" => \"Value\", \"type\" => \"unknown\"),\n"
            . ($based ? "        \"base\" => array(\"label\" => \"Compared to\", \"type\" => \"unknown\"),\n        \"change\" => array(\"label\" => \"Change\", \"type\" => \"unknown\"),\n" : "");
        return "<?php\n$code?>\n<?php if (\$figures): ?>\n<div cell=\"$at\">\n<?php\n\\koolreport\\excel\\Table::create(array(\n    \"dataSource\" => \$figures,\n"
            . "    \"columns\" => array(\n$columns    ),\n    \"excelStyle\" => array(\"cell\" => function (\$column, \$value, \$figure) {\n"
            . "        if (\$column === \"title\" || !is_numeric(\$value)) {\n            return array();\n        }\n"
            . "        return array(\"formatCode\" => " . ($based ? "\$column === \"change\" ? \"0.00%\" : " : "") . "\$figure[\"format\"]);\n    }),\n"
            . ($sized ? "    \"columnAutoSize\" => false, // done for the whole sheet, below\n" : "") . "));\n?>\n</div>\n<?php endif; ?>\n";
    }

    /**
     * The table of no rows that sizes the columns of a sheet: see Excel::sizesColumns()
     */
    protected function widthsCode($wide)
    {
        if (!$wide) {
            return "<div><?php // columns as wide as what is in them: a table of no rows does it for the whole sheet\n"
                . "\\koolreport\\excel\\Table::create(array(\"dataSource\" => array(), \"showHeader\" => false, \"columns\" => array_fill(0, 50, array()))); ?></div>\n";
        }
        return "<div><?php // the columns' widths, for the whole sheet: a table of no rows does it\n\\koolreport\\excel\\Table::create(array(\"dataSource\" => array(), \"showHeader\" => false, "
            . "\"columns\" => array_replace(array_fill(0, 50, array()), \$widths))); ?></div>\n";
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
            $out .= SpecReport::aboutHtml($spec["about"]);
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
        $layout = isset($spec["layout"]) && is_array($spec["layout"]) ? $spec["layout"] : array();
        foreach ($layout as $node) {
            if (isset($node["row"])) {
                $out .= SpecReport::rowStyle();
                break;
            }
        }
        foreach ($layout as $node) {
            if (isset($node["only"]) && $node["only"] === "print") {
                continue;
            }
            if (!isset($node["row"])) {
                $out .= $this->layoutNodeCode($node);
                continue;
            }
            $out .= $this->noteAndWhen($node, "<div class=\"koolreport-spec-row\">\n");
            $spans = Registry::rowSpans($node["row"]);
            foreach ($node["row"] as $j => $child) {
                if (isset($child["only"]) && $child["only"] === "print") {
                    continue;
                }
                $out .= $this->layoutNodeCode($child, SpecReport::cellTag($spans[$j]) . "\n", "</div>\n");
            }
            $out .= "</div>\n" . (isset($node["when"]) ? "<?php endif; ?>\n" : "");
        }
        return $out;
    }

    // A node of the layout (or of a row, wrapped in its cell), under its note and its "when"
    protected function layoutNodeCode($node, $open = "", $close = "")
    {
        return $this->noteAndWhen($node, $open) . $this->nodeCode($node) . $close . (isset($node["when"]) ? "<?php endif; ?>\n" : "");
    }

    protected function noteAndWhen($node, $open)
    {
        $out = "";
        if (isset($node["note"])) {
            $out .= "<?php // " . static::comment($node["note"]) . " ?>\n";
        }
        if (isset($node["when"])) {
            $out .= "<?php if (" . $this->whenCode($node["when"]) . "): ?>\n";
        }
        return $out . $open;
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
            $this->methods[$method] = "    /**\n     * The layout section \"{$node["extension"]}\", registered in PHP with SpecReport" . $this->sourceNote($impl) . "\n     */\n"
                . "    public function $method(\$node)\n    {\n        \$section = " . $this->closureSource($impl, 8) . ";\n        ob_start();\n"
                . "        \$returned = \$section(\$this, \$node);\n        return ob_get_clean() . (is_string(\$returned) ? \$returned : \"\");\n    }\n";
            $out .= "<?php echo \$this->$method(" . $this->export($node, 1) . "); ?>\n";
        } elseif (isset($node["export"])) {
            $links = array();
            foreach (isset($node["data"]) ? (array)$node["data"] : array(null) as $store) {
                foreach ((array)$node["export"] as $format) {
                    $text = Exports::text($this->spec, $node, $format, $store);
                    $links[] = "<a href=\"?<?php echo htmlspecialchars(http_build_query(array_merge(\$_GET, " . $this->export(array("__export" => $format) + ($store === null ? array() : array("__export_data" => $store))) . "))); ?>\">"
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

    /** The method safeName() in the report's class: a name or a chosen value as a text no page would run */
    protected function useSafeName()
    {
        $this->methods["safeName"] = str_replace("Validator::SCRIPT", $this->export(Validator::SCRIPT), static::sourceOf(__NAMESPACE__ . "\\Names", "safeName"));
    }

    protected function widgetCode($node)
    {
        $class = "\\" . Registry::widgetClass($node["widget"]);
        $settings = $node;
        foreach (Vocabulary::WIDGET_NODE_KEYS as $key) {   // the spec's own keys; the rest are the widget's settings
            unset($settings[$key]);
        }
        $lines = array();
        $isCard = Registry::widgetClass($node["widget"]) === "koolreport\\widgets\\koolphp\\Card";
        if (isset($node["data"]) && !$isCard) {
            $source = "\$this->dataStore(" . $this->export($node["data"]) . ")";
            $names = !isset($node["columns"]) || strpos($class, "\\koolreport\\pivot\\") === 0;   // names of columns that come from the data
            if (!empty($this->options["strict"]) && ($names || ltrim($class, "\\") !== Names::TABLES[0])) {
                $this->methods["textOnly"] = static::sourceOf(__NAMESPACE__ . "\\Names", "textOnly");
                $this->useSafeName();
                $tags = !in_array(ltrim($class, "\\"), Names::TABLES, true);
                $source = "\$this->textOnly($source" . ($names || !$tags ? ", " . ($names ? "true" : "false") : "") . ($tags ? "" : ", false") . ")";
            }
            $lines[] = "    \"dataSource\" => $source,";
        }
        if (ltrim($class, "\\") === Names::TABLES[0] && !isset($node["emptyValue"])) {
            $lines[] = "    \"emptyValue\" => \"\",   // what the database does not know is no 0";
        }
        if (Registry::widgetClass($node["widget"]) === "koolreport\\widgets\\koolphp\\Card" && isset($node["baseValue"]) && !isset($node["cssStyle"])) {
            $lines[] = "    \"cssStyle\" => array(\"indicator\" => \"color:#666\"),   // the change: whether more is good or bad, nobody said";
        }
        if (!empty($this->options["strict"]) && in_array(Registry::widgetClass($node["widget"]), Names::TABLES, true)) {
            $lines[] = "    \"escapeHtml\" => true,   // names and texts of the data may have HTML in them: shown as text";
        }
        foreach ($settings as $key => $value) {
            if ($isCard && in_array($key, array("value", "baseValue"), true) && isset($node["data"]) && is_string($value) && !is_numeric($value)) {
                $lines[] = "    " . $this->export($key) . " => \$this->dataStore(" . $this->export($node["data"]) . ")->get(0, " . $this->export($value) . "),";
            } elseif ($key === "title" && is_string($value) && preg_match('/\{[A-Za-z_][A-Za-z0-9_]*\}/', $value)) {
                $html = Registry::titleIsHtml(Registry::widgetClass($node["widget"]));
                $code = $this->textCode($value, $html);
                if (!$html && preg_match_all('/\{(\w+)\}/', $value, $m) && array_intersect($m[1], array_keys($this->defs))) {
                    // a chart writes "function(){...}" in its settings as code: a chosen value is a text
                    $this->useSafeName();
                    $code = "\$this->safeName($code" . (empty($this->options["strict"]) ? ", false" : "") . ")";
                }
                $lines[] = "    \"title\" => $code,";
            } elseif ($key === "columns" && is_array($value)) {
                $cols = array();
                foreach ($value as $col => $colSettings) {
                    if (is_array($colSettings) && isset($colSettings["format"]) && is_string($colSettings["format"])) {
                        $format = $colSettings["format"];
                        unset($colSettings["format"]);
                        $code = $this->openArray($colSettings, 2) . "\"formatValue\" => " . $this->formatClosure($format) . ")";
                        $cols[] = "        " . $this->export($col) . " => $code, // " . static::comment($format);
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
        $closure = str_replace("{ return ", "{ \$row[\"value\"] = \$value; return ", $closure);
        if (empty($this->options["strict"])) {
            return $closure;
        }
        // strict mode: a table prints what a formatValue gives as HTML, and a value of the data is only text
        return preg_replace('/(.*)\breturn (.*); \}$/s', '$1return htmlspecialchars((string) ($2), ENT_QUOTES, "UTF-8"); }', $closure);
    }

    protected function formCode($names, $submit)
    {
        if (!$names) {
            return "";
        }
        $out = "<form method=\"get\">\n";
        foreach ($names as $name) {
            $def = $this->defs[$name];
            $type = Params::typeOf($def);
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
            if ($widget === "Select2") {
                $settings["attributes"] = array("style" => "min-width:200px");   // else as narrow as its first choice
            }
            $isParent = false;
            foreach ($this->defs as $other) {
                if (isset($other["dependsOn"]) && in_array($name, (array)$other["dependsOn"], true)) {
                    $isParent = true;
                }
            }
            $code = substr($this->export($settings, 1), 0, -1);
            if ($data !== null) {
                if (!empty($this->options["strict"])) {
                    $settings["escapeHtml"] = true;
                }
                $code = $this->openArray($settings, 1) . "\"dataStore\" => $data";
            }
            if ($isParent) {
                $code = ($data !== null ? "$code, " : $this->openArray($settings, 1)) . "\"clientEvents\" => array(\"change\" => \"function () { this.form.submit(); }\")";
            }
            $out .= "<label>" . htmlspecialchars($label) . "</label>\n<?php \\koolreport\\inputs\\$widget::create($code)); ?>\n";
        }
        return $out . "<button type=\"submit\">" . htmlspecialchars($submit) . "</button>\n</form>\n";
    }

    /**
     * A title or text with {param} as a PHP string expression of the param's value
     */
    protected function textCode($text, $html = false)
    {
        $parts = preg_split('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        $code = array();
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                if ($part !== "") {
                    $code[] = $this->export($part);
                }
            } elseif (isset($this->defs[$part])) {
                $display = $this->displayCode($part, $this->defs[$part]);
                $code[] = $html ? "htmlspecialchars(" . (strpos($display, "(string)") === 0 ? "" : "(string)") . "$display, ENT_QUOTES, \"UTF-8\")" : $display;
            } else {
                $code[] = $this->export("{" . $part . "}");
            }
        }
        return $code ? implode(" . ", $code) : "\"\"";
    }

    protected function displayCode($name, $def)
    {
        $v = "\$this->params[" . $this->export($name) . "]";
        $type = Params::typeOf($def);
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
        // the nodes of rows in their place, with the row's "when" (Registry::layoutNodes)
        return Registry::layoutNodes(isset($this->spec["layout"]) && is_array($this->spec["layout"]) ? $this->spec["layout"] : array());
    }

    /**
     * Stores in an order where the stores a store reads (a join's sides, a "from") come before it
     */
    protected function orderedStores()
    {
        $stores = $this->stores();
        list($order) = Registry::dependencyOrder(array_keys($stores), function ($store) use ($stores) {
            return Registry::storeInputs($stores[$store]);
        });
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

    /** The spec's words in a "//" comment: a line break or "?>" would end it, and what follows would be code */
    protected static function comment($text)
    {
        return str_replace("?>", "? >", preg_replace('/[\r\n]+/', " ", (string) $text));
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
     * An array as PHP code left open for more items: "array(", or its items and the comma after the last one. Written
     * over several lines, export() has put that comma already.
     */
    protected function openArray($value, $level)
    {
        $code = $value ? rtrim(substr($this->export($value, $level), 0, -1)) : "array(";
        return $code . (!$value ? "" : (substr($code, -1) === "," ? " " : ", "));
    }

    /**
     * A PHP literal: array(...) on one line when short, one entry per line otherwise
     *
     * @internal Not part of the stable API: it may change in a 1.x release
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
