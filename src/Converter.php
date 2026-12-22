<?php
/**
 * Turns an ordinary KoolReport report (a report class and its view, as PHP) into a spec: the inverse of Ejector.
 * The PHP is parsed, never run. What has no spec form (PHP functions, loops, unknown processes or widgets) is left
 * out and listed in "skipped", with its file, line and code, for a person or an AI to translate.
 *
 *   $r = \koolreport\spec\Converter::convert(array("SalesReport.php" => $php, "SalesReport.view.php" => $view));
 *   // array("spec" => ..., "sources" => data source settings (PHP options), "skipped" => [...], "class" => ...)
 *
 * Other views given become the spec's "exports", one each: a view with koolreport/excel's sheets is a workbook, another one
 * (named in ->export(), ->cloudExport() or ->printpdf(), or called ...Pdf) a PDF. The scripts that export (export.php)
 * give the paper, pictures, ODS, CSV and JSON files too, and the page gets the download links.
 *
 * Needs nikic/php-parser 5 (PHP 7.4+); running specs does not.
 *
 * What it reads: settings() data sources; defaultParamValues() as params; in setup(), chains of src()->query()->
 * params()->pipe(new Process(...))->pipe($this->dataStore(...)), with saveTo() branches; in the view, Widget::create()
 * calls in order, <h1> (the title) to <h4> as headings, <p> as text, and Bootstrap row/col as rows with spans.
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 */

namespace koolreport\spec;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard as Printer;

/**
 * A piece of PHP with no spec form
 */
class ConverterSkip extends \Exception
{
}

/**
 * A calculated column given as a PHP function, already turned into a spec expression
 */
class CalcFunction
{
    public $expression;

    public function __construct($expression)
    {
        $this->expression = $expression;
    }
}

class Converter
{
    protected $skipped = array();
    protected $file = "";

    /** The store of one row holding the numbers cards show as written ("value" => 2000), once one is met */
    protected $cardStore = null;

    /** The code of the file being read (blocks are listed as written) */
    protected $text = "";
    protected $sources = array();
    protected $stores = array();
    protected $params = array();
    protected $autoNames = array();
    protected $viewVars = array();   // view variable => array("store" => name) | array("rows" => rows) | array("pipeline" => p)
    protected $broken = array();     // variables whose value was not converted
    protected $printer;
    protected $dataSkipped = false;
    protected $bindings = array();   // input name => param (bindParamsToInputs)
    protected $form = null;          // the params the view's input widgets set, in order, and the submit text
    protected $pendingLabel = null;  // the text of a <label> not yet used by an input widget
    protected $sortedStores = array();   // store => the ->sort() call that sorted it in place
    protected $excelNames = array();   // the Excel view's tables by name, for the charts on their cells
    protected $paramRefs = array();   // params read as $this->params["x"]: name => type guessed

    /**
     * @param array $files File name => PHP code: the report class, its views (*.view.php), and the script that exports it
     *
     * @return array {spec, sources, skipped: [{file, line, code, reason}], class}
     */
    public static function convert($files)
    {
        if (!class_exists("PhpParser\\ParserFactory")) {
            throw new SpecException(array(array("path" => "", "message" => "converting PHP needs nikic/php-parser 5: composer require nikic/php-parser")));
        }
        $c = new static();
        return $c->run($files);
    }

    protected function run($files)
    {
        $this->printer = new Printer();
        $classFile = null;
        $views = array();
        $scripts = array();
        foreach ($files as $name => $code) {
            if (preg_match('/\.view\.php$/i', $name)) {
                $views[] = $name;
            } elseif (!preg_match('/extends\s+\\\\?([\w\\\\]*\\\\)?KoolReport\b/', $code)) {
                $scripts[] = $name;
            } elseif (preg_match('/extends\s+\\\\?([\w\\\\]*\\\\)?KoolReport\b/', $code)) {
                $classFile = $name;
            }
        }
        $spec = array("version" => 1);
        $class = null;
        if ($classFile !== null) {
            $this->file = $classFile;
            $class = $this->readClass($this->parse($files[$classFile]), $spec);
        } else {
            $this->skip(null, "", "no report class (a class that extends KoolReport) was found");
        }
        $exports = $this->readExports($scripts, $files);
        list($viewFile, $exports) = $this->viewRoles($views, $files, $classFile, $exports);
        $layout = array();
        if ($viewFile !== null) {
            $this->file = $viewFile;
            $layout = $this->readView($this->parse($files[$viewFile]), $spec);
        } elseif ($classFile !== null) {
            $this->skip(null, "", "no view (" . preg_replace('/\.php$/i', '.view.php', basename($classFile)) . ") was given: the layout is empty");
        }
        $files = $this->madeExports($exports, $files, $spec, $layout, $classFile);
        if ($layout && $files) {
            array_unshift($layout, array("export" => array_keys($files)));
        }
        foreach ($this->paramRefs as $name => $type) {
            if (!isset($this->params[$name])) {
                // read but given no default (a drill-down or the URL sets it)
                $this->params[$name] = $type === "dateRange" ? array("type" => "dateRange") : array("type" => "string", "default" => "");
                $this->skip(null, "\$this->params[\"$name\"]", "the param \"$name\" is read but has no default value: declared as " . ($type === "dateRange" ? "a date range" : "text") . "; check its type", "context");
            }
        }
        $this->sharedBranches();
        // in the order a person writes a spec
        $spec = array_merge(array("version" => 1), isset($spec["title"]) ? array("title" => $spec["title"]) : array(),
            $this->params ? array("params" => $this->params) : array(),
            array("data" => $this->stores ? $this->stores : (object) array(), "layout" => $layout), $files ? array("exports" => $files) : array());
        return array("spec" => $spec, "sources" => $this->sources, "skipped" => $this->skipped, "class" => $class);
    }

    /**
     * What the scripts beside the report export, a call each
     *
     * @return array list of array("type", "view" => the view named, in lower case (null: the page; false: not known), "called" =>
     *               that name as written, "paper" => its settings, "sheets" => of a workbook of data stores, "data" => of a data file)
     */
    protected function readExports($scripts, $files)
    {
        $out = array();
        $finder = new \PhpParser\NodeFinder();
        $books = array("exporttoexcel" => "xlsx", "exporttoxlsx" => "xlsx", "exporttoods" => "ods");
        $texts = array("exporttocsv" => "csv", "exporttojson" => "json");
        foreach ($scripts as $name) {
            $this->file = $name;
            $ast = $this->parse($files[$name]);
            $vars = array();
            foreach ($finder->findInstanceOf($ast, Expr\Assign::class) as $set) {
                if ($set->var instanceof Expr\Variable && is_string($set->var->name)) $vars[$set->var->name] = $set->expr;
            }
            foreach ($finder->findInstanceOf($ast, Expr\MethodCall::class) as $call) {
                $method = $call->name instanceof Node\Identifier ? strtolower($call->name->toString()) : "";
                $arg = isset($call->args[0]) && $call->args[0] instanceof Node\Arg ? $call->args[0]->value : null;
                if (isset($texts[$method])) {
                    foreach ($this->exportedFiles($texts[$method], $arg, isset($call->args[1]) && $call->args[1] instanceof Node\Arg ? $call->args[1]->value : null) as $file) $out[] = $file;
                } elseif (isset($books[$method]) || $method === "exporttobigcsv") {
                    $view = $this->viewNamed($arg);
                    $sheets = $arg instanceof Expr\Array_ && $method !== "exporttobigcsv" ? $this->exportedStores($arg) : array();
                    $out[] = array("type" => isset($books[$method]) ? $books[$method] : "csv", "view" => $arg instanceof Expr\Array_ ? null : $view[0], "called" => $view[1]) + ($sheets ? array("sheets" => $sheets) : array());
                } elseif (in_array($method, array("pdf", "png", "jpg"), true) && ($view = $this->exportsView($call->var, $vars)) !== null) {
                    $out[] = array("type" => $method, "view" => $view[0], "called" => $view[1], "paper" => $this->paperOf($arg));
                }
            }
        }
        return $out;
    }

    /** The view an argument names: array(its name in lower case, as written); null for none (the page), false when it is not written there */
    protected function viewNamed($arg)
    {
        if ($arg === null || ($arg instanceof Expr\ConstFetch && strtolower($arg->name->toString()) === "null")) return array(null, null);
        return $arg instanceof Node\Scalar\String_ ? array(strtolower(basename($arg->value)), $arg->value) : array(false, null);
    }

    /** The view (see viewNamed) a chain of calls with ->export("View"), cloudExport or printpdf exports, or a variable holding one; null for another chain */
    protected function exportsView($e, $vars, $depth = 0)
    {
        while ($e instanceof Expr\MethodCall) {
            if ($e->name instanceof Node\Identifier && in_array(strtolower($e->name->toString()), array("export", "cloudexport", "printpdf"), true)) {
                return $this->viewNamed(isset($e->args[0]) && $e->args[0] instanceof Node\Arg ? $e->args[0]->value : null);
            }
            $e = $e->var;
        }
        if (!$e instanceof Expr\Variable) return null;
        $known = is_string($e->name) && isset($vars[$e->name]) && $depth < 5 ? $this->exportsView($vars[$e->name], $vars, $depth + 1) : null;
        return $known === null ? array(false, null) : $known;
    }

    /**
     * ->exportToCSV("orders", array(...)), ->exportToCSV(array("dataStores" => array("orders" => array("columns" => ...)))) or
     * exportToJSON: a file for each data store
     */
    protected function exportedFiles($type, $arg, $second)
    {
        $items = array();   // settings for all of them
        $stores = array();   // name => its own settings
        if ($arg instanceof Node\Scalar\String_) {
            $stores[$arg->value] = $second instanceof Expr\Array_ ? $second->items : array();
        } else {
            $items = $arg instanceof Expr\Array_ ? array_filter($arg->items) : array();
            $given = null;
            foreach ($items as $i => $item) {
                if ($item->key instanceof Node\Scalar\String_ && $item->key->value === "dataStores") {
                    $given = $item->value;
                    unset($items[$i]);
                }
            }
            if ($given instanceof Node\Scalar\String_) {
                $stores = array_fill_keys(array_map("trim", explode(",", $given->value)), array());
            } elseif ($given instanceof Expr\Array_) {
                foreach (array_filter($given->items) as $item) {
                    if ($item->key instanceof Node\Scalar\String_) $stores[$item->key->value] = $item->value instanceof Expr\Array_ ? $item->value->items : array();
                    elseif ($item->value instanceof Node\Scalar\String_) $stores[$item->value->value] = array();
                }
            } elseif ($given === null) {
                $stores = array_fill_keys(array_keys($this->stores), array());
            } else {
                $this->skip($given, "", "the data stores of this " . strtoupper($type) . " file are not written in the script");
            }
        }
        $out = array();
        foreach ($stores as $store => $own) {
            if (!isset($this->stores[$store])) {
                $this->skip(null, "\"$store\"", "a " . strtoupper($type) . " file of the data store \"$store\", which was not converted: left out");
                continue;
            }
            $file = array("data" => $store);
            $quoting = false;
            foreach (array_merge($items, array_filter($own)) as $item) {
                if ($item->key instanceof Node\Scalar\String_ && preg_match('/enclosures?$|escape$|^nullString$/i', $item->key->value) && strpos($item->key->value, "use") !== 0) {
                    if (!$quoting && $type === "csv") $this->skip($item, "", "how values are quoted: the file quotes the ones that need it", "context");
                    $quoting = true;
                    continue;
                }
                if ($item->key instanceof Node\Scalar\String_) $this->fileSetting($file, $type, $item);
            }
            $out[] = array("type" => $type, "view" => null, "called" => $store, "data" => $file);
        }
        return $out;
    }

    /** A setting of exportToCSV() or exportToJSON() as one of a data file */
    protected function fileSetting(&$file, $type, $item)
    {
        $key = $item->key->value;
        if (in_array($key, array("useLocalTempFolder", "autoDeleteTempFile", "BOM", "buffer", "eol", "useColumnFormat", "useEnclosureEscape", "useTypeEnclosure", "useCustomColumnEnclosure",
            "useCustomColumnNullString", "useCustomColumnEnclosureEscape"), true) || ($type === "json" && $key !== "columns")) return;
        try {
            if (in_array($key, array("separator", "fieldSeparator", "delimiter", "fieldDelimiter"), true)) {
                $v = $this->value($item->value);
                if (!in_array($v, Vocabulary::DELIMITERS, true)) throw new ConverterSkip("a separator the spec does not have");
                if ($v === ",") unset($file["delimiter"]); else $file["delimiter"] = $v;
            } elseif ($key === "showHeader") {
                if (!$this->value($item->value)) $file["header"] = false;
            } elseif ($key === "columns" && $item->value instanceof Expr\Array_) {
                $names = array();
                $labels = array();
                foreach (array_filter($item->value->items) as $column) {
                    $of = $column->key instanceof Node\Scalar\String_ ? $column->key : $column->value;
                    if (!$of instanceof Node\Scalar\String_) throw new ConverterSkip("columns by their number");
                    $names[] = $of->value;
                    foreach ($column->value instanceof Expr\Array_ ? array_filter($column->value->items) : array() as $set) {
                        $what = $set->key instanceof Node\Scalar\String_ ? $set->key->value : "";
                        if ($what === "label" && $set->value instanceof Node\Scalar\String_) $labels[$of->value] = array("label" => $set->value->value);
                        elseif ($what === "footer" || $what === "footerText") $this->skip($set, "", "a data file has rows only: no \"$what\"");
                    }
                }
                if ($names) $file["columns"] = $labels && $type === "csv" ? array_map(function ($c) { return $c ? $c : (object) array(); }, array_merge(array_fill_keys($names, array()), $labels)) : $names;
            } elseif ($key === "aggregates") {
                throw new ConverterSkip("a data file has rows only");
            } else {
                throw new ConverterSkip("no spec form in a data file");
            }
        } catch (ConverterSkip $e) {
            $this->skip($item, "", strtoupper($type) . " \"$key\": " . $e->getMessage());
        }
    }

    /** ->pdf(array("format" => "A4", "orientation" => ..., "margin" => ..., "header" => array("contents" => ...))) as an export's paper */
    protected function paperOf($arg)
    {
        $print = array();
        $size = array();
        foreach ($arg instanceof Expr\Array_ ? $arg->items : array() as $item) {
            if (!$item || !$item->key instanceof Node\Scalar\String_) continue;
            $key = $item->key->value;
            try {
                if ($key === "width" || $key === "height") {
                    $size[$key] = array($item, $this->value($item->value));
                } elseif (in_array($key, array("format", "orientation", "landscape", "margin", "header", "footer"), true)) {
                    $v = $this->value($item->value);
                    if ($key === "format") {
                        $paper = array_values(array_filter(Vocabulary::PAPERS, function ($p) use ($v) { return is_string($v) && strcasecmp($p, $v) === 0; }));
                        if (!$paper) throw new ConverterSkip("a paper the spec does not have; it takes " . implode(", ", Vocabulary::PAPERS));
                        if ($paper[0] !== "A4") $print["paper"] = $paper[0];
                    } elseif ($key === "orientation" || $key === "landscape") {
                        if ($v === true || $v === "landscape") $print["orientation"] = "landscape";
                    } elseif ($key === "margin") {
                        $print += $this->marginOf(is_array($v) ? array_values($v) : preg_split('/\s+/', trim((string)$v)));
                    } else {
                        $line = $this->paperLine(is_array($v) && isset($v["contents"]) ? $v["contents"] : $v);
                        if ($line !== "") $print[$key] = $line;
                    }
                } elseif (in_array($key, array("headerTemplate", "footerTemplate"), true)) {
                    $line = $this->paperLine($this->value($item->value));
                    if ($line !== "") $print[substr($key, 0, 6)] = $line;
                } elseif (!in_array($key, array("displayHeaderFooter", "zoom", "printBackground", "scale"), true)) {
                    throw new ConverterSkip("a PDF setting with no spec form");
                }
            } catch (ConverterSkip $e) {
                $this->skip($item, "", "PDF \"$key\": " . $e->getMessage());
            }
        }
        if (count($size) === 2) {
            // a paper given by its size: one of the spec's, when it is about that big
            $mm = array();
            foreach ($size as $key => $s) {
                $mm[$key] = preg_match('/^\s*(\d+(?:\.\d+)?)\s*(cm|mm|in|px)\s*$/', (string) (is_scalar($s[1]) ? $s[1] : ""), $m) ? $m[1] * array("cm" => 10, "mm" => 1, "in" => 25.4, "px" => 25.4 / 96)[$m[2]] : 0;
            }
            foreach (Vocabulary::PAPERS as $name) {
                $paper = PrintMode::paper(array("paper" => $name));
                if (abs(min($mm) - $paper["width"]) <= 10 && abs(max($mm) - $paper["height"]) <= 10) {
                    if ($name !== "A4") $print["paper"] = $name;
                    if ($mm["width"] > $mm["height"]) $print["orientation"] = "landscape";
                    return $print;
                }
            }
        }
        foreach ($size as $key => $s) $this->skip($s[0], "", "PDF \"$key\": a paper of its own size; the spec takes " . implode(", ", Vocabulary::PAPERS));
        return $print;
    }

    /** One margin from CSS's one to four: the first; nothing when it has no unit the spec takes */
    protected function marginOf($sides)
    {
        $sides = array_values(array_filter($sides, function ($s) { return is_string($s) && $s !== ""; }));
        if (!$sides) return array();
        $first = $sides[0];
        if (preg_match('/^(\d+(?:\.\d+)?)px$/', $first, $m)) $first = round($m[1] / 96 * 2.54, 2) . "cm";
        if (!preg_match('/' . Vocabulary::MARGIN_PATTERN . '/', $first)) return array();
        if (count(array_unique($sides)) > 1) {
            $this->skip(null, "margin: " . implode(" ", $sides), "a margin for each side: the spec has one for all four, taken from the first ($first)", "context");
        }
        return array("margin" => $first);
    }

    /** A header or footer's HTML as a line of text with {page}, {pages} and {date} */
    protected function paperLine($html)
    {
        if (!is_string($html)) return "";
        $html = preg_replace(array('/<(\w+)[^>]*class\s*=\s*["\'](?:pageNumber)["\'][^>]*>\s*<\/\1>/i', '/<(\w+)[^>]*class\s*=\s*["\'](?:totalPages)["\'][^>]*>\s*<\/\1>/i', '/<(\w+)[^>]*class\s*=\s*["\'](?:date)["\'][^>]*>\s*<\/\1>/i'), array("{page}", "{pages}", "{date}"), $html);
        $html = preg_replace(array('/\{(?:pageNum|pageNumber|PAGENO)\}/', '/\{(?:numPages|pageTotal|totalPages|nbpg|nb)\}/', '/\{DATE[^}]*\}/'), array("{page}", "{pages}", "{date}"), $html);
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>|<\/(?:td|div|p)>/i', ' ', $html)), ENT_QUOTES | ENT_HTML5, "UTF-8")));
        if (preg_match_all('/\{(\w+)\}/', $text, $m)) {
            foreach (array_diff($m[1], array("page", "pages", "date"), array_keys($this->params)) as $unknown) $text = str_replace("{" . $unknown . "}", "", $text);
        }
        return strpos($text, "\x02") === false ? trim(preg_replace('/\s+/u', ' ', $text)) : "";
    }

    /** ->exportToExcel(array("dataStores" => array("orders" => array("columns" => ...)))): a sheet for each */
    protected function exportedStores($arg)
    {
        $sheets = array();
        foreach ($arg instanceof Expr\Array_ ? $arg->items : array() as $item) {
            if (!$item || !$item->key instanceof Node\Scalar\String_ || $item->key->value !== "dataStores" || !$item->value instanceof Expr\Array_) continue;
            foreach ($item->value->items as $store) {
                if (!$store) continue;
                $named = $store->key instanceof Node\Scalar\String_ ? $store->key->value : ($store->value instanceof Node\Scalar\String_ ? $store->value->value : null);
                if ($named === null) continue;
                $settings = $store->value instanceof Expr\Array_ ? $store->value->items : array();
                $pivot = isset($this->stores[$named]) && in_array("pivot", array_map(function ($s) { return key((array) $s); }, isset($this->stores[$named]["steps"]) ? $this->stores[$named]["steps"] : array()), true);
                $block = $this->excelTable($pivot ? "PivotTable" : "Table", array_filter($settings), $named);
                if ($block !== null) $sheets[] = array("name" => $this->sheetName($named, $sheets), "blocks" => array($block));
            }
        }
        return $sheets;
    }

    /**
     * Which view is the page, and which one each export shows
     *
     * @return array array(the page's file name or null, the exports: "view" is a file name now, null for one that follows the page)
     */
    protected function viewRoles($views, $files, $classFile, $exports)
    {
        $page = null;
        $own = $classFile === null ? null : preg_replace('/\.php$/i', '.view.php', basename($classFile));
        $named = array_filter(array_column($exports, "view"), "is_string");
        $rest = array("book" => array(), "paper" => array(), "other" => array());
        $byName = array();
        foreach ($views as $name) {
            $base = strtolower(preg_replace('/\.view\.php$/i', '', basename($name)));
            $byName[$base] = $name;
            $isExcel = preg_match('/\bsheet-name\s*=/i', $files[$name]) || preg_match('/koolreport\\\\excel\\\\/i', $files[$name]);
            if ($own !== null && strcasecmp(basename($name), $own) === 0 && !$isExcel) {
                $page = $name;   // a page printed as it is ("->export('SalesReport')") is the page: the PDF follows it
            } else {
                $rest[$isExcel ? "book" : (in_array($base, $named, true) || preg_match('/pdf|print|image|png|jpg/i', $base) ? "paper" : "other")][] = $name;
            }
        }
        // a report with one view is that page, whatever its name
        if ($page === null && $rest["other"]) $page = array_shift($rest["other"]);
        if ($page === null && $rest["paper"]) $page = array_shift($rest["paper"]);
        $used = array();
        $told = array();
        foreach ($exports as $i => $x) {
            if (!is_string($x["view"])) continue;
            $exports[$i]["view"] = isset($byName[$x["view"]]) && $byName[$x["view"]] !== $page ? $byName[$x["view"]] : null;
            if ($exports[$i]["view"] !== null) {
                $used[] = $exports[$i]["view"];
            } elseif (!isset($byName[$x["view"]])) {
                // another report's, when this one has views of its own for that
                $others = $rest[isset($x["paper"]) ? "paper" : "book"];
                if ($others) unset($exports[$i]);
                if (!isset($told[$x["view"]])) {
                    $this->skip(null, "\"" . $x["called"] . "\"", "the view \"" . $x["called"] . "\" was not chosen with the report: " . ($others ? "its export was left out" : "what exports it follows the page"));
                }
                $told[$x["view"]] = true;
            }
        }
        // a call whose view is not written there has one that no other call names, when there is one
        foreach ($exports as $i => $x) {
            if ($x["view"] !== false) continue;
            $of = $rest[isset($x["paper"]) ? "paper" : "book"];
            $free = array_values(array_diff($of, $used));
            $exports[$i]["view"] = $free ? $free[0] : ($of ? $of[0] : null);
        }
        // and a view no script exports is an export all the same
        foreach (array("paper" => "pdf", "book" => "xlsx") as $kind => $type) {
            foreach (array_diff($rest[$kind], array_column($exports, "view")) as $name) {
                $exports[] = array("type" => $kind === "paper" && preg_match('/(png)|jpe?g|image/i', basename($name), $m) ? (empty($m[1]) ? "jpg" : "png") : $type, "view" => $name, "called" => null) + ($kind === "paper" ? array("paper" => array()) : array());
            }
        }
        foreach ($rest["other"] as $name) {
            $this->file = $name;
            $this->skip(null, "", "a report has one page; this other view, which no script given exports, was left out");
        }
        return array($page, $exports);
    }

    /**
     * The spec's "exports", by name, of what is exported
     */
    protected function madeExports($exports, $files, &$spec, $page, $classFile)
    {
        // a PDF's settings are those of a picture of the same view that has none
        foreach ($exports as $i => $x) {
            if (!in_array($x["type"], array("png", "jpg"), true) || $x["paper"]) continue;
            foreach ($exports as $pdf) {
                if ($pdf["type"] === "pdf" && $pdf["view"] === $x["view"]) {
                    $exports[$i]["paper"] = $pdf["paper"];
                    break;
                }
            }
        }
        $read = array();   // what each view shows, read once
        $made = array();
        foreach ($exports as $x) {
            $view = $x["view"];
            $export = array("type" => $x["type"]);
            if (isset($x["paper"])) {
                if ($view !== null && !isset($read["paper"][$view])) {
                    $given = array_intersect_key(array("header" => 1, "footer" => 1, "margin" => 1), $x["paper"]);   // what every script sets is not looked for in the view
                    foreach ($exports as $other) {
                        if ($other["view"] === $view && isset($other["paper"])) $given = array_intersect_key($given, $other["paper"]);
                    }
                    $paper = array();
                    $shows = $this->readPdfView($view, $files[$view], $spec, $page, $paper, $given);
                    $read["paper"][$view] = array($shows, $paper);
                }
                $of = $view === null ? array(null, array()) : $read["paper"][$view];
                $export += array_diff_key($x["paper"] + $of[1], $x["type"] === "pdf" ? array() : array("header" => 1, "footer" => 1)) + ($of[0] === null ? array() : $of[0]);
            } elseif (isset($x["data"])) {
                $export += $x["data"];
            } else {
                if ($view !== null && !isset($read["book"][$view])) $read["book"][$view] = array($this->readExcelView($view, $files[$view]));
                $sheets = $view === null ? (isset($x["sheets"]) ? array("sheets" => $x["sheets"]) : null) : $read["book"][$view][0];
                if ($x["type"] === "csv") {
                    // a CSV of a workbook's view: its one table
                    $tables = array();
                    foreach ($sheets === null ? array() : $sheets["sheets"] as $sheet) {
                        foreach ($sheet["blocks"] as $block) {
                            if (isset($block["widget"]) && $block["widget"] === "Table") $tables[] = $block;
                        }
                    }
                    if (count($tables) !== 1) {
                        $this->skip(null, "exportToBigCSV" . ($x["called"] === null ? "" : "(\"" . $x["called"] . "\")"), "a CSV file is the rows of one data store; this view has " . count($tables) . " tables");
                        continue;
                    }
                    $export["data"] = $tables[0]["data"];
                    if (isset($tables[0]["columns"])) {
                        $columns = array();
                        foreach ($tables[0]["columns"] as $k => $c) {
                            if (is_string($c)) $columns[$c] = (object) array();
                            else $columns[$k] = isset($c["label"]) && is_string($c["label"]) ? array("label" => $c["label"]) : (object) array();
                        }
                        $export["columns"] = array_filter($columns, "is_array") ? $columns : array_map("strval", array_keys($columns));
                    }
                } elseif ($sheets !== null) {
                    $export += $sheets;
                }
            }
            foreach ($made as $m) {
                if (json_encode($m[0]) === json_encode($export)) continue 2;   // the same file from two scripts
            }
            $made[] = array($export, isset($x["data"]) ? $x["called"] : ($view === null ? null : $this->viewTitle($view, $classFile)));
        }
        $out = array();
        foreach (array("pdf", "xlsx", "ods", "png", "jpg", "csv", "json") as $type) {
            $same = array_values(array_filter($made, function ($m) use ($type) { return $m[0]["type"] === $type; }));
            $titles = array_count_values(array_filter(array_column($same, 1), "is_string"));
            foreach ($same as $i => $m) {
                // more than one of a type: a link says which
                $title = count($same) > 1 && $m[1] !== null && $titles[$m[1]] === 1 ? array("title" => $m[1]) : array();
                $out[($type === "xlsx" ? "excel" : $type) . "-" . ($i + 1)] = array("type" => $type) + $title + $m[0];
            }
        }
        return $out;
    }

    /** What a view's file name says beside the report's name and the kind of file ("SalesReportByRegionPdf.view.php": "By region"), or null */
    protected function viewTitle($view, $classFile)
    {
        $name = preg_replace('/\.view\.php$/i', '', basename($view));
        $class = $classFile === null ? "" : preg_replace('/\.php$/i', '', basename($classFile));
        if ($class !== "" && stripos($name, $class) === 0) $name = substr($name, strlen($class));
        $words = preg_split('/[\s_-]+|(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', $name, -1, PREG_SPLIT_NO_EMPTY);
        $words = array_filter($words, function ($w) { return !preg_match('/^(pdf|print|excel|xlsx?|ods|spreadsheet|png|jpe?g|image|view|export)\d*$/i', $w); });
        $title = ucfirst(implode(" ", array_map(function ($w) { return preg_match('/^[A-Z][a-z]/', $w) ? strtolower($w) : $w; }, $words)));
        return $title === "" || preg_match('/^\d+$/', $title) ? null : substr($title, 0, 100);
    }

    /** Names set in one view are not known in the next */
    protected function newView($name)
    {
        $this->file = $name;
        $this->viewVars = array();
        $this->broken = array();
        $this->sortedStores = array();
        $this->pendingLabel = null;
    }

    /**
     * A PDF's or picture's view as a layout of its own, or null when it shows what the page on paper does
     *
     * @param array $paper The header, footer and margin written in the view are added to it
     * @param array $given Which of these (as keys) need not be read
     */
    protected function readPdfView($name, $code, &$spec, $page, &$paper, $given)
    {
        $this->newView($name);
        $form = $this->form;
        $before = $this->stores;
        // the page's own name for this view is the spec's title; another <h1> is a heading of the PDF
        $title = array("title" => isset($spec["title"]) ? $spec["title"] : "\x02");
        $layout = $this->readView($this->parse($code), $title, true);
        $this->form = $form;
        $layout = $this->sameStores($layout, $before);
        $html = preg_replace('/<\?(?:php|=).*?(?:\?>|$)/s', "\x02", $code);
        foreach (array("header", "footer") as $key) {
            if (isset($given[$key])) continue;
            // page-header: koolreport/export's; <header>: koolreport/cloudexport's; <defheader>: koolreport/printpdf's
            if (preg_match('/(<div\b[^>]*\bclass\s*=\s*["\'][^"\']*\bpage-' . $key . '\b[^>]*>)((?:(?!<\/?div\b).|(<div\b[^>]*>(?:(?!<\/?div\b).|(?3))*<\/div>))*)<\/div>/is', $html, $m)
                || preg_match('/<def' . $key . '\b([^>]*)>(.*?)<\/def' . $key . '>/is', $html, $m) || preg_match('/<' . $key . '\b([^>\/]*)>(.*?)<\/' . $key . '>/is', $html, $m)
            ) {
                $line = $this->paperLine($m[2]);
                if ($line !== "") {
                    $paper[$key] = $line;
                } else {
                    $this->skip(null, trim(str_replace("\x02", "<?php ... ?>", $m[0])), "the PDF's $key has no plain text to print (an image, or PHP values)");
                }
                if (preg_match('/<img\b/i', $m[2]) && $line !== "") $this->skip(null, "", "the PDF's $key: its image was left out (a $key is a line of text)");
            }
        }
        if (!isset($given["margin"]) && preg_match('/<body\b[^>]*style\s*=\s*["\'][^"\']*\bmargin\s*:\s*([^;"\']+)/i', $html, $m)) {
            $paper += $this->marginOf(preg_split('/\s+/', trim($m[1])));
        }
        if (!$layout) {
            $this->skip(null, "", "nothing in the PDF's view could be converted: the PDF follows the page");
            return null;
        }
        return json_encode($layout) === json_encode(PrintMode::draft(array("layout" => json_decode(json_encode($page), true)))["layout"]) ? null : array("layout" => $layout);
    }

    /**
     * Stores made while reading another view that are the same as one there was: that one is used
     *
     * @param array $nodes  What that view shows
     * @param array $before The stores there were
     */
    protected function sameStores($nodes, $before)
    {
        $same = array();
        foreach (array_diff_key($this->stores, $before) as $name => $def) {
            $was = array_search(json_encode($def), array_map("json_encode", $before), true);
            if ($was !== false) $same[$name] = $was;
        }
        if (!$same) return $nodes;
        $this->stores = array_diff_key($this->stores, $same);
        array_walk_recursive($nodes, function (&$v, $k) use ($same) {
            if ($k === "data" && is_string($v) && isset($same[$v])) $v = $same[$v];
        });
        return $nodes;
    }

    // ------------------------------------------------------------------ the Excel view

    /**
     * An Excel view: a <div sheet-name="..."> per sheet, a <div> per block in it, placed by "cell" or "range"
     *
     * @return array|null array("sheets" => ...)
     */
    protected function readExcelView($name, $code)
    {
        $this->newView($name);
        $this->excelNames = array();
        $before = $this->stores;
        // the view's HTML with a mark where each widget is, and the PHP values it prints put in
        $html = "";
        $calls = array();
        $walk = function ($stmts) use (&$walk, &$html, &$calls) {
            foreach ($stmts as $stmt) {
                $e = $stmt instanceof Stmt\Expression ? $stmt->expr : null;
                if ($e instanceof Expr\Assign && $e->expr instanceof Expr\StaticCall) $e = $e->expr;
                if ($stmt instanceof Stmt\InlineHTML) {
                    $html .= $stmt->value;
                } elseif ($e instanceof Expr\StaticCall) {
                    $html .= "\x01" . count($calls) . "\x01";
                    $calls[] = $e;
                } elseif ($e instanceof Expr\Assign && $e->var instanceof Expr\Variable && is_string($e->var->name)) {
                    $this->viewAssign($e->var->name, $e->expr, $stmt);
                } elseif ($stmt instanceof Stmt\Echo_) {
                    foreach ($stmt->exprs as $x) {
                        try {
                            $html .= $this->printed($x);
                        } catch (ConverterSkip $skip) {
                            $html .= "\x02";
                            $this->skip($stmt, "", "printed PHP values in the workbook");
                        }
                    }
                } elseif (($inner = $this->innerStatements($stmt)) !== null) {
                    $this->skip($stmt, $this->block($stmt), $stmt instanceof Stmt\If_ || $stmt instanceof Stmt\Switch_
                        ? "a PHP condition in the view: what it shows or hides is converted as always shown" : "a PHP loop in the view: what it repeats is converted once", "content", 4000);
                    $walk($inner);
                } elseif (!$stmt instanceof Stmt\Use_ && !$stmt instanceof Stmt\GroupUse && !$stmt instanceof Stmt\Nop && !$stmt instanceof Stmt\Declare_) {
                    if ($e !== null) $this->viewChanged($e);
                    $this->skip($stmt, "", "PHP code in the view (" . $this->kind($stmt) . ")", $e !== null || $stmt instanceof Stmt\Function_ || $stmt instanceof Stmt\Class_ ? "context" : "content");
                }
            }
        };
        $walk($this->parse($code));
        $sheets = array();
        $cells = false;
        foreach ($this->divs($html) as $i => $sheet) {
            $blocks = array();
            foreach ($this->divs($sheet["html"]) as $div) {
                $at = $this->cellOf($div["attrs"]);
                foreach ($this->blocksIn($div, $calls, $at) as $block) $blocks[] = array($at, $block);
            }
            if (!$blocks) continue;
            $cells = $cells || array_filter(array_column($blocks, 0));
            $sheets[] = array("name" => $this->sheetName(isset($sheet["attrs"]["sheet-name"]) ? $sheet["attrs"]["sheet-name"] : "Sheet" . ($i + 1), $sheets), "blocks" => $this->placed($blocks));
        }
        if ($cells) {
            $this->skip(null, "", "blocks at fixed cells (\"cell\", \"range\"): the spec places each one beside or below the one before it, so none covers another when there are more rows", "context");
        }
        if (!$sheets) {
            $this->skip(null, "", "nothing in the Excel view could be converted: the workbook follows the page");
            return null;
        }
        return array("sheets" => $this->sameStores($sheets, $before));
    }

    /** What an echo prints, when it is written in the code: a value, a param as {name}, json_encode() of a value (in a workbook's styles; on a page it is a script's) */
    protected function printed($e, $json = true)
    {
        if ($e instanceof Expr\FuncCall && $e->name instanceof Node\Name && isset($e->args[0]) && $e->args[0] instanceof Node\Arg) {
            $f = strtolower($e->name->toString());
            if ($f === "json_encode" && $json) return json_encode($this->value($e->args[0]->value));
            if (in_array($f, array("htmlspecialchars", "htmlentities"), true)) return htmlspecialchars($this->printed($e->args[0]->value, $json));
        }
        if ($e instanceof Expr\BinaryOp\Concat) return $this->printed($e->left, $json) . $this->printed($e->right, $json);
        $v = $this->value($e);
        if (is_string($v) && $this->paramReference($e) !== null) {
            if (strpos($v, ".") !== false) throw new ConverterSkip("one end of a date range");
            return "{" . substr($v, 1) . "}";
        }
        if (!is_scalar($v) && $v !== null) throw new ConverterSkip("an array");
        return (string) $v;
    }

    /** The outermost <div>s of some HTML: [attrs (names in lower case), html inside] */
    protected function divs($html)
    {
        $out = array();
        $depth = 0;
        $html = preg_replace('/<!--.*?-->/s', "", $html);
        preg_match_all('/<(\/?)div\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/is', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($tags as $tag) {
            if ($tag[1][0] === "") {
                if ($depth++ === 0) {
                    $attrs = array();
                    preg_match_all('/([\w-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/', $tag[2][0], $m, PREG_SET_ORDER);
                    foreach ($m as $a) $attrs[strtolower($a[1])] = html_entity_decode(isset($a[3]) ? $a[3] : $a[2], ENT_QUOTES | ENT_HTML5, "UTF-8");
                    $from = $tag[0][1] + strlen($tag[0][0]);
                }
            } elseif ($depth > 0 && --$depth === 0) {
                $out[] = array("attrs" => $attrs, "html" => substr($html, $from, $tag[0][1] - $from));
            }
        }
        return $out;
    }

    /** Where a block's div puts it: [column, row, columns or null, rows or null], or null */
    protected function cellOf($attrs)
    {
        $range = isset($attrs["range"]) ? $attrs["range"] : (isset($attrs["cell"]) ? $attrs["cell"] : "");
        if (!preg_match('/^\s*\$?([A-Z]{1,3})\$?(\d+)\s*(?::\s*\$?([A-Z]{1,3})\$?(\d+)\s*)?$/i', $range, $m)) return null;
        $number = function ($letters) {
            return array_reduce(str_split(strtoupper($letters)), function ($n, $c) { return $n * 26 + ord($c) - 64; }, 0);
        };
        $at = array($number($m[1]), (int) $m[2], null, null);
        return isset($m[3]) ? array($at[0], $at[1], $number($m[3]) - $at[0] + 1, (int) $m[4] - $at[1] + 1) : $at;
    }

    /** The blocks in a block's div: its widgets, else its text */
    protected function blocksIn($div, $calls, $at)
    {
        $blocks = array();
        if (preg_match_all('/\x01(\d+)\x01/', $div["html"], $m)) {
            foreach ($m[1] as $i) {
                $block = $this->excelBlock($calls[(int) $i], $at);
                if ($block !== null) $blocks[] = $block;
            }
            return $blocks;
        }
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($div["html"]), ENT_QUOTES | ENT_HTML5, "UTF-8")));
        if ($text === "" || strpos($text, "\x02") !== false) return array();
        $style = isset($div["attrs"]["excelstyle"]) ? json_decode($div["attrs"]["excelstyle"], true) : null;
        return array($this->excelText($text, $style, $at));
    }

    protected function excelText($text, $style, $at)
    {
        $block = array("text" => $text);
        $font = is_array($style) && isset($style["font"]) && is_array($style["font"]) ? $style["font"] : array();
        if (!empty($font["bold"])) $block["bold"] = true;
        if (isset($font["size"]) && is_numeric($font["size"]) && $font["size"] >= 6 && $font["size"] <= 72) $block["size"] = (int) $font["size"];
        $color = $this->excelColor(isset($font["color"]) ? $font["color"] : null);
        if ($color !== null && $color !== "#000000") $block["color"] = $color;
        if ($at !== null && $at[2] !== null && $at[2] !== 8 && $at[2] > 1 && $at[2] <= 50) $block["width"] = $at[2];
        return $block;
    }

    /** {"rgb": "1F4E79"} or {"argb": "FF1F4E79"} -> "#1F4E79" */
    protected function excelColor($color)
    {
        foreach (array("rgb", "argb") as $k) {
            if (isset($color[$k]) && is_string($color[$k]) && preg_match('/^(?:[0-9A-F]{2})?([0-9A-F]{6})$/i', $color[$k], $m)) return "#" . strtoupper($m[1]);
        }
        return null;
    }

    /** A block from \koolreport\excel\Widget::create(array(...)), or null (skipped) */
    protected function excelBlock($call, $at)
    {
        $class = $call->class instanceof Node\Name ? ltrim($call->class->toString(), "\\") : "";
        $args = isset($call->args[0]) && $call->args[0] instanceof Node\Arg ? $call->args[0]->value : null;
        if (!$call->name instanceof Node\Identifier || strtolower($call->name->toString()) !== "create" || stripos($class, "koolreport\\excel\\") !== 0 || !$args instanceof Expr\Array_) {
            $this->skip($call, "", "a static call in the Excel view with no spec form");
            return null;
        }
        $widget = substr($class, strlen("koolreport\\excel\\"));
        $items = array_filter($args->items);
        if ($widget === "Text") {
            $given = array();
            foreach ($items as $item) {
                try {
                    $given[(string) $this->value($item->key)] = $item->key instanceof Node\Scalar\String_ && $item->key->value === "text" ? $this->printed($item->value) : $this->value($item->value);
                } catch (ConverterSkip $e) {
                    $this->skip($item, "", "Text: " . $e->getMessage());
                }
            }
            return isset($given["text"]) && trim($given["text"]) !== "" ? $this->excelText($given["text"], isset($given["excelStyle"]) ? $given["excelStyle"] : null, $at) : null;
        }
        if ($widget === "Table" || $widget === "PivotTable" || $widget === "PivotMatrix") {
            return $this->excelTable($widget, $items);
        }
        $charts = array("BarChart" => "ColumnChart", "LineChart" => "LineChart", "AreaChart" => "AreaChart", "PieChart" => "PieChart", "DonutChart" => "DonutChart", "DoughnutChart" => "DonutChart", "RadarChart" => "RadarChart");
        $flat = preg_replace('/3D$/', "", $widget);
        if (!isset($charts[$flat])) {
            $this->skip($call, "", "$widget has no spec form in a workbook (" . implode(", ", array_unique($charts)) . ", Table, PivotTable, PivotMatrix and Text do)");
            return null;
        }
        if ($flat !== $widget) $this->skip($call, "", "$widget is converted as a flat chart");
        $block = $this->excelTable($charts[$flat], $items);
        if ($block !== null && $at !== null && $at[2] !== null) {
            $block += array("width" => min(50, max(2, $at[2])), "height" => min(100, max(5, $at[3])));
        }
        return $block;
    }

    /** A block that shows a store: its settings the spec has; $store is set when the caller knows it */
    protected function excelTable($widget, $items, $store = null)
    {
        $chart = !in_array($widget, array("Table", "PivotTable", "PivotMatrix"), true);
        $allowed = $chart ? array("title", "xAxisTitle", "yAxisTitle", "stacked") : ($widget === "Table" ? array("showFooter", "sorting")
            : array("rowDimension", "columnDimension", "measures", "rowSort", "columnSort", "headerMap", "totalName", "grandTotalName", "showDataHeaders",
                "hideGrandTotalRow", "hideGrandTotalColumn", "hideSubTotalRows", "hideSubTotalColumns"));
        $block = array("widget" => $widget, "data" => $store);
        $name = null;
        $copied = null;
        foreach ($items as $item) {
            if (!$item->key instanceof Node\Scalar\String_) continue;
            $key = $item->key->value;
            try {
                if ($key === "name") {
                    $name = $this->value($item->value);
                } elseif ($key === "dataSource" || $key === "dataStore") {
                    // koolreport/excel also takes a store's name
                    $v = $item->value;
                    if ($v instanceof Expr\Variable && is_string($v->name) && isset($this->viewVars[$v->name]["value"]) && is_string($this->viewVars[$v->name]["value"])) $v = new Node\Scalar\String_($this->viewVars[$v->name]["value"]);
                    $block["data"] = $v instanceof Node\Scalar\String_ ? $v->value : $this->widgetData($v, $widget);
                } elseif ($key === "excelDataSource") {
                    // a chart on a table's cells: the same store and columns
                    $from = $this->value($item->value);
                    if (!is_string($from) || !isset($this->excelNames[$from])) throw new ConverterSkip("a table that is not in this view before it");
                    $copied = $this->excelNames[$from];
                } elseif ($key === "columns") {
                    $block["columns"] = $this->excelColumns($item->value);
                } elseif ($key === "direction" && $chart) {
                    if ($widget === "ColumnChart" && $this->value($item->value) === "horizontal") $block["widget"] = "BarChart";
                } elseif ($key === "paging" && $widget === "Table") {
                    $v = $this->value($item->value);
                    if (!is_array($v) || !isset($v[0]) || !is_int($v[0]) || (isset($v[1]) && $v[1] !== 1)) throw new ConverterSkip("a page of the rows other than the first");
                    $block["limit"] = $v[0];
                } elseif ($key === "excelStyle" && $widget === "Table") {
                    $v = $this->value($item->value);
                    $header = array();
                    if (!empty($v["header"]["font"]["bold"])) $header["bold"] = true;
                    if (isset($v["header"]["font"]["color"]) && ($c = $this->excelColor($v["header"]["font"]["color"])) !== null) $header["color"] = $c;
                    foreach (array("startColor", "color") as $k) {
                        if (!isset($header["background"]) && isset($v["header"]["fill"][$k]) && ($c = $this->excelColor($v["header"]["fill"][$k])) !== null) $header["background"] = $c;
                    }
                    if ($header) $block["header"] = $header;
                    if (!is_array($v) || array_diff(array_keys($v), array("header"))) throw new ConverterSkip("only the header's bold, color and background have a spec form");
                } elseif (in_array($key, $allowed, true)) {
                    $v = $this->value($item->value);
                    if ($v !== null && $v !== "") $block[$key] = $v;
                } else {
                    throw new ConverterSkip("no spec form in a workbook");
                }
            } catch (ConverterSkip $e) {
                $this->skip($item, "", "$widget \"$key\": " . $e->getMessage());
            }
        }
        if ($copied !== null && $block["data"] === null) {
            $block["data"] = $copied["data"];
            if (!isset($block["columns"]) && isset($copied["columns"])) $block["columns"] = isset($copied["columns"][0]) ? $copied["columns"] : array_map("strval", array_keys($copied["columns"]));
        }
        if ($block["data"] === null) {
            $this->skip(null, "", "a $widget in the workbook was left out: its data was not converted");
            return null;
        }
        if (is_string($name)) $this->excelNames[$name] = $block;
        return $block;
    }

    /** A block's columns: a list of names, or name => settings when one has settings the spec has */
    protected function excelColumns($e)
    {
        $keys = array("label", "type", "decimals", "prefix", "suffix", "thousandSep", "displayFormat", "excelFormatCode", "footer", "footerText", "width");
        $columns = array();
        foreach ($this->columns($e) as $name => $settings) {
            $settings = (array) $settings;
            if (isset($settings["thousandSeparator"])) $settings["thousandSep"] = $settings["thousandSeparator"];
            foreach (array_diff(array_keys($settings), $keys, array("thousandSeparator", "format", "cssStyle", "decimalPoint", "dec_point")) as $lost) {
                $this->skip(null, "\"$lost\"", "column \"$name\": \"$lost\" has no spec form in a workbook");
            }
            $columns[$name] = array_intersect_key($settings, array_flip($keys));
        }
        if (!array_filter($columns)) return array_map("strval", array_keys($columns));
        return array_map(function ($s) { return $s ? $s : (object) array(); }, $columns);
    }

    /** Blocks with their cells -> blocks with a "place": in reading order, beside or under the one before, else below everything */
    protected function placed($blocks)
    {
        // those with a cell in the order of their cells; one without goes after what was written before it
        $cell = array(1, 0);
        $order = array();
        foreach ($blocks as $i => $b) {
            if ($b[0] !== null) $cell = $b[0];
            $order[] = array($cell[1], $cell[0], $i);
        }
        sort($order);
        $out = array();
        $last = null;
        foreach ($order as $o) {
            list($at, $block) = $blocks[$o[2]];
            $place = null;
            if ($at !== null && $last !== null && $at[0] > 1) {
                if ($at[0] > $last[0]) $place = "right"; elseif ($at[0] === $last[0]) $place = "under";
            }
            $last = $at === null ? array(1, $o[0]) : $at;
            $out[] = $place === null ? $block : $block + array("place" => $place);
        }
        return $out;
    }

    /** A sheet's tab: what Excel allows, at most 31 characters, not used yet */
    protected function sheetName($name, $sheets)
    {
        $name = trim(preg_replace('/[\\\\\/?*:\[\]\x00-\x1F]+/', " ", strpos($name, "\x02") === false ? $name : ""));
        $name = $name === "" ? "Sheet" . (count($sheets) + 1) : $name;
        $cut = function ($s, $n) { return preg_match('/^.{0,' . $n . '}/us', $s, $m) ? trim($m[0]) : substr($s, 0, $n); };
        $used = array_map("strtolower", array_column($sheets, "name"));
        $new = $cut($name, 31);
        for ($n = 2; in_array(strtolower($new), $used, true); $n++) $new = $cut($name, 28) . " $n";
        return $new;
    }

    protected function parse($code)
    {
        $this->text = (string) $code;
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        try {
            $ast = $parser->parse($code);
        } catch (\PhpParser\Error $e) {
            $this->skip(null, "", "the PHP does not parse: " . $e->getMessage());
            return array();
        }
        $t = new NodeTraverser();
        $t->addVisitor(new NameResolver());
        return $t->traverse($ast);
    }

    /**
     * Records a piece with no spec form
     */
    /**
     * Records a piece with no spec form. $kind: "content" (the page or the data lose it), "context" (PHP that
     * prints nothing itself: a variable, a function; what uses it is listed as content), "source" (a data source
     * setting written as PHP: the spec names the source, its settings stay PHP options)
     */
    protected function skip($node, $code, $reason, $kind = "content", $max = 600)
    {
        if ($node instanceof Node && $code === "") {
            $code = $this->code($node);
        }
        $this->skipped[] = array("file" => $this->file, "line" => $node instanceof Node ? $node->getStartLine() : null,
            "code" => strlen($code) > $max ? substr($code, 0, $max) . " ..." : $code, "reason" => $reason, "kind" => $kind);
    }

    /**
     * An if, loop or switch as written in the file, HTML inside it included (for whoever translates it by hand or
     * with an AI); its first line when the text is not at hand
     */
    protected function block($stmt)
    {
        $start = $stmt->getStartFilePos();
        $end = $stmt->getEndFilePos();
        if ($start >= 0 && $end >= $start && $end < strlen($this->text)) {
            return substr($this->text, $start, $end - $start + 1);
        }
        return $this->header($stmt);
    }

    protected function code($node)
    {
        try {
            return $node instanceof Expr ? $this->printer->prettyPrintExpr($node) : $this->printer->prettyPrint(array($node));
        } catch (\Exception $e) {
            return "";
        }
    }

    // ------------------------------------------------------------------ the class

    protected function readClass($ast, &$spec)
    {
        $class = $this->findClass($ast);
        if (!$class) {
            $this->skip(null, "", "no report class was found");
            return null;
        }
        $methods = array();
        foreach ($class->getMethods() as $m) {
            $methods[strtolower($m->name->toString())] = $m;
        }
        if (isset($methods["settings"])) {
            $settings = $this->returned($methods["settings"]);
            if ($settings instanceof Expr\Array_) {
                foreach ($settings->items as $item) {
                    if ($item && $item->key instanceof Node\Scalar\String_ && $item->key->value === "dataSources") {
                        $this->readSources($item->value);
                    } elseif ($item) {
                        $this->skip($item, "", "a setting other than dataSources");
                    }
                }
            } elseif ($settings !== null) {
                $this->skip($methods["settings"], "", "settings() does not return an array as written");
            }
        }
        if (isset($methods["defaultparamvalues"])) {
            $defaults = $this->returned($methods["defaultparamvalues"]);
            if ($defaults instanceof Expr\Array_) {
                foreach ($defaults->items as $item) {
                    if (!$item) continue;
                    try {
                        $name = (string) $this->value($item->key);
                        $this->params[$name] = $this->paramDefault($item->value);
                    } catch (ConverterSkip $e) {
                        $this->skip($item, "", "defaultParamValues(): " . $e->getMessage());
                    }
                }
            } elseif ($defaults !== null) {
                $this->skip($methods["defaultparamvalues"], "", "defaultParamValues() does not return an array as written");
            }
        }
        if (isset($methods["bindparamstoinputs"])) {
            // param => input name (a name alone: the same for both)
            try {
                foreach ((array) $this->value($this->returned($methods["bindparamstoinputs"])) as $param => $input) {
                    if (is_string($input)) $this->bindings[$input] = is_int($param) ? $input : (string) $param;
                }
            } catch (ConverterSkip $e) {
                $this->skip($methods["bindparamstoinputs"], "", "bindParamsToInputs(): " . $e->getMessage());
            }
        }
        foreach ($methods as $name => $m) {
            if (!in_array($name, array("settings", "setup", "defaultparamvalues", "bindparamstoinputs"), true)) {
                $this->skip($m, "", "a method of the report class (" . $m->name->toString() . ")");
            }
        }
        foreach ($class->stmts as $stmt) {
            if ($stmt instanceof Stmt\TraitUse) {
                // the friendly traits (DefaultParamValues, Inputs...) need nothing in a spec
                continue;
            }
            if (!$stmt instanceof Stmt\ClassMethod) {
                $this->skip($stmt, "", "a property or constant of the report class");
            }
        }
        if (isset($methods["setup"])) {
            $vars = array();
            foreach ((array) $methods["setup"]->stmts as $stmt) {
                $this->setupStatement($stmt, $vars);
            }
        }
        return $class->namespacedName ? $class->namespacedName->toString() : $class->name->toString();
    }

    protected function findClass($ast)
    {
        foreach ($ast as $node) {
            if ($node instanceof Stmt\Namespace_) {
                $found = $this->findClass($node->stmts);
                if ($found) return $found;
            } elseif ($node instanceof Stmt\Class_ && $node->extends) {
                return $node;
            }
        }
        return null;
    }

    /** The expression a method returns (its only return statement), or null */
    protected function returned($method)
    {
        foreach ((array) $method->stmts as $stmt) {
            if ($stmt instanceof Stmt\Return_) {
                return $stmt->expr;
            }
        }
        return null;
    }

    protected function readSources($expr)
    {
        if (!$expr instanceof Expr\Array_) {
            $this->skip($expr, "", "the data sources are not written as an array", "source");
            return;
        }
        foreach ($expr->items as $item) {
            if (!$item) continue;
            try {
                $name = $this->value($item->key);
            } catch (ConverterSkip $e) {
                $this->skip($item, "", "data source name: " . $e->getMessage());
                continue;
            }
            if (!$item->value instanceof Expr\Array_) {
                $this->skip($item, "", "data source \"$name\": its settings are not written as an array", "source");
                $this->sources[$name] = array();
                continue;
            }
            // each setting that is a value written in the code; the others are listed (a path from __DIR__, a config value...)
            $settings = array();
            foreach ($item->value->items as $s) {
                if (!$s) continue;
                try {
                    $settings[$this->value($s->key)] = $this->value($s->value);
                } catch (ConverterSkip $e) {
                    $path = $this->relativePath($s->value);
                    if ($path !== null && $s->key !== null) {
                        $settings[$this->value($s->key)] = $path;
                    }
                    $this->skip($s, "", "data source \"$name\": " . $e->getMessage(), "source");
                }
            }
            $this->sources[$name] = $settings;
        }
    }

    /**
     * A param from its default as written: a value, or dates written with date()/strtotime() that mean a relative
     * day ("today", "30 days ago", "start of current month"), or two of them for a range
     */
    protected function paramDefault($e)
    {
        try {
            return $this->paramOf($this->value($e));
        } catch (ConverterSkip $first) {
        }
        $day = $this->relativeDay($e);
        if ($day !== null) return array("type" => "date", "default" => $day);
        if ($e instanceof Expr\Array_ && count($e->items) === 2 && $e->items[0] && $e->items[1] && !$e->items[0]->key && !$e->items[1]->key) {
            $ends = array();
            foreach ($e->items as $item) {
                $day = $this->relativeDay($item->value);
                if ($day === null) {
                    $v = $this->value($item->value);
                    if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}/', $v)) throw new ConverterSkip("a range whose ends are not dates");
                    $day = substr($v, 0, 10);
                }
                $ends[] = $day;
            }
            return array("type" => "dateRange", "default" => array("start" => $ends[0], "end" => $ends[1]));
        }
        throw $first;
    }

    /** A relative day for date("Y-m-d"[, strtotime("...")]) and the like, or null */
    protected function relativeDay($e)
    {
        if (!$e instanceof Expr\FuncCall || !$e->name instanceof Node\Name || strtolower(ltrim($e->name->toString(), "\\")) !== "date" || !isset($e->args[0])) return null;
        $format = $e->args[0]->value instanceof Node\Scalar\String_ ? $e->args[0]->value->value : null;
        if ($format === null) return null;
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $format) && !isset($e->args[1])) return $format;   // date("2004-01-01"): no format letters
        $format = preg_replace('/[ T](H:i(:s)?|00:00(:00)?|23:59(:59)?)$/', '', $format);
        $fixed = array("Y-m-d" => null, "Y-01-01" => "start of current year", "Y-12-31" => "end of current year", "Y-m-01" => "start of current month", "Y-m-t" => "end of current month");
        if (!array_key_exists($format, $fixed)) return null;
        if (!isset($e->args[1])) return $fixed[$format] === null ? "today" : $fixed[$format];
        if ($fixed[$format] !== null) return null;
        // date("Y-m-d", strtotime("..."))
        $t = $e->args[1]->value;
        if (!$t instanceof Expr\FuncCall || !$t->name instanceof Node\Name || strtolower(ltrim($t->name->toString(), "\\")) !== "strtotime" || count($t->args) !== 1
            || !$t->args[0]->value instanceof Node\Scalar\String_
        ) {
            return null;
        }
        $phrase = strtolower(trim(preg_replace('/\s+/', " ", $t->args[0]->value->value)));
        $phrase = preg_replace('/^(now|today) /', '', $phrase);
        if (in_array($phrase, array("now", "today", "yesterday", "tomorrow"), true)) return $phrase === "now" ? "today" : $phrase;
        if (preg_match('/^([+-])\s*(\d+) (day|week|month|year)s?( ago)?$/', $phrase, $m) && !isset($m[4])) {
            return $m[1] === "-" ? "$m[2] $m[3]s ago" : "in $m[2] $m[3]s";
        }
        if (preg_match('/^(\d+) (day|week|month|year)s? ago$/', $phrase, $m)) return "$m[1] $m[2]s ago";
        $periods = array("first day of this month" => "start of current month", "last day of this month" => "end of current month",
            "first day of last month" => "start of last month", "last day of last month" => "end of last month",
            "first day of next month" => "start of next month", "last day of next month" => "end of next month",
            "first day of january this year" => "start of current year", "last day of december this year" => "end of current year",
            "first day of january last year" => "start of last year", "last day of december last year" => "end of last year");
        return isset($periods[$phrase]) ? $periods[$phrase] : null;
    }

    /** A spec param from a default value: its type from the value */
    protected function paramOf($default)
    {
        $date = '/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/';
        if (is_bool($default)) return array("type" => "boolean", "default" => $default);
        if (is_int($default)) return array("type" => "integer", "default" => $default);
        if (is_float($default)) return array("type" => "number", "default" => $default);
        if (is_array($default)) {
            $list = array_values($default);
            if (count($list) === 2 && is_string($list[0]) && is_string($list[1]) && preg_match($date, $list[0]) && preg_match($date, $list[1])) {
                return array("type" => "dateRange", "default" => array("start" => substr($list[0], 0, 10), "end" => substr($list[1], 0, 10)));
            }
            return array("type" => "list", "default" => $list);
        }
        if (is_string($default) && preg_match($date, $default)) return array("type" => "date", "default" => substr($default, 0, 10));
        return array("type" => "string", "default" => $default === null ? "" : (string) $default);
    }

    // ------------------------------------------------------------------ setup(): pipelines

    protected function setupStatement($stmt, &$vars)
    {
        if ($stmt instanceof Stmt\Expression) {
            $e = $stmt->expr;
            try {
                if ($e instanceof Expr\Assign && $e->var instanceof Expr\Variable && is_string($e->var->name)) {
                    unset($vars[$e->var->name]);
                    $this->broken[$e->var->name] = true;
                    $vars[$e->var->name] = $this->branchPoint($this->pipeline($e->expr, $vars), $e->var->name);
                    unset($this->broken[$e->var->name]);
                } else {
                    $this->pipeline($e, $vars);
                }
            } catch (ConverterSkip $ex) {
                $this->skip($stmt, "", $ex->getMessage());
                // what it would have set holds nothing now: a later use is skipped, not read from an older value
                foreach ($this->setVariables($stmt) as $name) {
                    unset($vars[$name]);
                    $this->broken[$name] = true;
                }
            }
            return;
        }
        if ($stmt instanceof Stmt\Nop) return;
        $inner = $this->innerStatements($stmt);
        if ($inner !== null) {
            $this->skip($stmt, $this->block($stmt), $stmt instanceof Stmt\If_ || $stmt instanceof Stmt\Switch_
                ? "a PHP condition in setup(): the pipelines in it are converted as always run"
                : "a PHP loop in setup(): the pipelines in it are converted as run once", "content", 4000);
            foreach ($inner as $s) {
                $this->setupStatement($s, $vars);
            }
            return;
        }
        $this->skip($stmt, "", "PHP code in setup() other than pipelines (" . $this->kind($stmt) . ")");
    }

    /** The variables a statement sets: assigned, or given to saveTo() */
    protected function setVariables($stmt)
    {
        $names = array();
        $finder = new \PhpParser\NodeFinder();
        foreach ($finder->find($stmt, function ($n) {
            return $n instanceof Expr\Assign || ($n instanceof Expr\MethodCall && $n->name instanceof Node\Identifier && $n->name->toString() === "saveTo");
        }) as $n) {
            $var = $n instanceof Expr\Assign ? $n->var : (isset($n->args[0]) ? $n->args[0]->value : null);
            if ($var instanceof Expr\Variable && is_string($var->name)) $names[] = $var->name;
        }
        return $names;
    }

    /**
     * Follows a chain of calls: returns the pipeline it builds {source?, query?, params?, rows?, steps}; a
     * ->pipe($this->dataStore("name")) on the way saves a copy as that store
     */
    protected function pipeline($e, &$vars)
    {
        if ($e instanceof Expr\Variable && is_string($e->name)) {
            if (!isset($vars[$e->name])) {
                throw new ConverterSkip(isset($this->broken[$e->name]) ? $this->brokenUse($e->name) : "a variable that holds no pipeline (\$" . $e->name . ")");
            }
            return $vars[$e->name];
        }
        if (!$e instanceof Expr\MethodCall || !$e->name instanceof Node\Identifier) {
            throw new ConverterSkip("PHP code that is not a pipeline");
        }
        $method = $e->name->toString();
        $args = $e->args;
        if ($this->isThis($e->var)) {
            if ($method === "src") {
                $name = isset($args[0]) ? $this->value($args[0]->value) : (count($this->sources) ? key($this->sources) : null);
                if (!is_string($name)) throw new ConverterSkip("src() without a data source name");
                return $this->sourcePipeline($name);
            }
            throw new ConverterSkip("\$this->$method() in a pipeline");
        }
        $p = $this->pipeline($e->var, $vars);
        switch ($method) {
        case "query":
            $p["query"] = $this->value($args[0]->value);
            if (!is_string($p["query"])) throw new ConverterSkip("a query that is not text");
            return $p;
        case "params":
            $p["params"] = $this->value($args[0]->value);
            return $p;
        case "saveTo":
            if (isset($args[0]) && $args[0]->value instanceof Expr\Variable && is_string($args[0]->value->name)) {
                $vars[$args[0]->value->name] = $this->branchPoint($p, $args[0]->value->name);
                return $p;
            }
            throw new ConverterSkip("saveTo() without a variable");
        case "pipe":
            $arg = isset($args[0]) ? $args[0]->value : null;
            $store = $this->dataStoreName($arg);
            if ($store !== null) {
                $this->stores[$store] = $this->storeOf($p);
                // what is piped on from the data store reads its rows
                return array("from" => $store, "steps" => array());
            }
            if ($arg instanceof Expr\New_) {
                foreach ($this->steps($arg) as $step) {
                    $p["steps"][] = $step;
                }
                return $p;
            }
            throw new ConverterSkip("pipe() into something other than a process or a data store");
        }
        throw new ConverterSkip("->$method() in a pipeline");
    }

    protected function sourcePipeline($name)
    {
        $p = array("source" => $name, "steps" => array());
        // An ArrayDataSource with its rows written out: the spec holds the rows
        $s = isset($this->sources[$name]) ? $this->sources[$name] : null;
        if (is_array($s) && isset($s["class"]) && preg_match('/ArrayDataSource$/', ltrim($s["class"], "\\")) && isset($s["data"]) && is_array($s["data"])) {
            try {
                $p = array("rows" => $this->rows($s["data"]), "steps" => array());
            } catch (ConverterSkip $e) {
                // kept as the source
            }
        }
        return $p;
    }

    protected function storeOf($p)
    {
        $s = array();
        foreach (array("rows", "source", "query", "params", "from") as $k) {
            if (array_key_exists($k, $p)) $s[$k] = $p[$k];
        }
        if (!empty($p["steps"])) $s["steps"] = $p["steps"];
        if (isset($p["_branch"])) $s["_branch"] = $p["_branch"];   // read by sharedBranches()
        return $s;
    }

    /**
     * A pipeline kept in a variable ($node = ...; ->saveTo($node)) is where stores may branch: marked with the variable
     * and its steps so far, unless it is a data store's rows already
     */
    protected function branchPoint($p, $var)
    {
        if (isset($p["from"]) && empty($p["steps"])) return $p;
        $p["_branch"] = array("var" => $var, "at" => count($p["steps"]), "base" => $this->storeOf(array_diff_key($p, array("_branch" => 1))));
        $p["_branch"]["base"]["steps"] = array_slice($p["steps"], 0, $p["_branch"]["at"]);
        if (!$p["_branch"]["base"]["steps"]) unset($p["_branch"]["base"]["steps"]);
        return $p;
    }

    /**
     * Stores that branch from the same variable become stores "from" a store holding what they share (named after
     * the variable), so its source is read once, as in the PHP; a branch used by one store stays as it is
     */
    protected function sharedBranches()
    {
        $groups = array();
        foreach ($this->stores as $name => $def) {
            if (isset($def["_branch"])) {
                $groups[$def["_branch"]["var"] . "#" . $def["_branch"]["at"] . "#" . json_encode($def["_branch"]["base"])][] = $name;
            }
        }
        foreach ($groups as $names) {
            if (count($names) < 2) continue;
            $branch = $this->stores[$names[0]]["_branch"];
            // a store that holds just the shared part is the one the others read; else a new store holds it
            $shared = null;
            foreach ($names as $name) {
                if (count(isset($this->stores[$name]["steps"]) ? $this->stores[$name]["steps"] : array()) === $branch["at"]) {
                    $shared = $name;
                    break;
                }
            }
            if ($shared === null) {
                $shared = $this->autoName(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $branch["var"]) ? $branch["var"] : "shared", true);
                $this->stores[$shared] = $branch["base"];
            }
            foreach ($names as $name) {
                if ($name === $shared) continue;
                $def = $this->stores[$name];
                $rest = array_slice(isset($def["steps"]) ? $def["steps"] : array(), $branch["at"]);
                $this->stores[$name] = array("from" => $shared) + ($rest ? array("steps" => $rest) : array());
            }
            // the shared store first, as a person would write it
            $ordered = array();
            foreach ($this->stores as $name => $def) {
                if ($name === $names[0]) $ordered[$shared] = $this->stores[$shared];
                if ($name !== $shared) $ordered[$name] = $def;
            }
            $this->stores = $ordered;
        }
        foreach ($this->stores as $name => $def) {
            unset($this->stores[$name]["_branch"]);
        }
    }

    protected function dataStoreName($e)
    {
        if ($e instanceof Expr\MethodCall && $this->isThis($e->var) && $e->name instanceof Node\Identifier
            && $e->name->toString() === "dataStore" && isset($e->args[0])
        ) {
            $name = $this->value($e->args[0]->value);
            return is_string($name) ? $name : null;
        }
        return null;
    }

    protected function isThis($e)
    {
        return $e instanceof Expr\Variable && $e->name === "this";
    }

    /** The spec steps of a "new Process(...)" (usually one) */
    protected function steps($new)
    {
        $class = $new->class instanceof Node\Name ? ltrim($new->class->toString(), "\\") : null;
        if ($class === null) throw new ConverterSkip("a process whose class is not written out");
        if ($class === "koolreport\\processes\\Transpose2") return array(array("transpose" => "firstColumn"));
        $name = array_search($class, Vocabulary::STEPS, true);
        if ($name === false) throw new ConverterSkip("a process with no spec step (" . $class . ")");
        if ($name === "calculate" && isset($new->args[0]) && $new->args[0]->value instanceof Expr\Array_) {
            // a column may be a function of the row: function ($row) { return $row["a"] * $row["b"]; }
            $p = array();
            foreach ($new->args[0]->value->items as $item) {
                if (!$item) continue;
                $v = $item->value;
                $p[$this->value($item->key)] = $v instanceof Expr\Closure || $v instanceof Expr\ArrowFunction
                    ? new CalcFunction($this->closureExpression($v, array("row"))) : $this->value($v);
            }
        } else {
            $p = isset($new->args[0]) ? $this->value($new->args[0]->value) : array();
        }
        if ($name === "rowNumber") {
            // RowNumColumn("col") or (array("a", "b"), first): names numbered from the second argument (0 by default)
            $first = isset($new->args[1]) ? $this->value($new->args[1]->value) : 0;
            $out = array();
            foreach ((array) $p as $k => $v) {
                if (is_int($k)) $out[(string) $v] = $first; else $out[$k] = is_array($v) && isset($v["start"]) ? $v["start"] : $v;
            }
            return array(array("rowNumber" => $out));
        }
        if ($name === "calculate") {
            // "{#}" is CalculatedColumn's row number (from 0): a rowNumber step
            $numbers = array();
            foreach ((array) $p as $column => $exp) {
                if ($exp === "{#}") {
                    $numbers[$column] = 0;
                    unset($p[$column]);
                } elseif (is_string($exp) && strpos($exp, "{#}") !== false) {
                    throw new ConverterSkip("the row number {#} inside the expression \"$exp\" has no spec form");
                }
            }
            $steps = $numbers ? array(array("rowNumber" => $numbers)) : array();
            if ($p) $steps[] = array("calculate" => $this->stepSettings($name, $p, $new));
            return $steps;
        }
        return array(array($name => $this->stepSettings($name, $p, $new)));
    }

    /** Inverse of Registry::stepSettings: a process's settings as the spec writes them */
    protected function stepSettings($name, $p, $node)
    {
        $list = function ($v) {
            return is_string($v) ? array_values(array_filter(array_map("trim", explode(",", $v)), "strlen")) : array_values((array) $v);
        };
        switch ($name) {
        case "group":
            $out = array();
            foreach ((array) $p as $k => $v) {
                if (in_array($k, array("by", "sum", "count", "avg", "min", "max"), true)) {
                    $out[$k] = $list($v);
                } else {
                    throw new ConverterSkip("Group setting \"$k\" has no spec form");
                }
            }
            if (isset($out["by"]) && count($out["by"]) === 1) $out["by"] = $out["by"][0];
            return $out;
        case "only":
        case "remove":
            return $list($p);
        case "trim":
        case "textCase":
            if ($name === "trim") {
                foreach (array_keys((array) $p) as $k) {
                    if (!is_int($k)) throw new ConverterSkip("StringTrim setting \"$k\" has no spec form");
                }
                return $list($p);
            }
            return $p;
        case "limit":
            $p = array_values((array) $p);
            return count($p) === 1 ? $p[0] : $p;
        case "shuffle":
        case "typeAssure":
            return true;
        case "transpose":
            return true;
        case "columnsSort":
            if (is_array($p) && array_keys($p) === array("{name}") && in_array($p["{name}"], array("asc", "desc"), true)) return $p["{name}"];
            throw new ConverterSkip("a ColumnsSort other than by name, asc or desc");
        case "pivot":
            foreach (array_keys((array) $p) as $k) {
                if (!in_array($k, array("dimensions", "aggregates"), true)) throw new ConverterSkip("Pivot setting \"$k\" has no spec form");
            }
            foreach (array_keys(isset($p["dimensions"]) ? (array) $p["dimensions"] : array()) as $k) {
                if (!in_array($k, array("row", "column"), true)) throw new ConverterSkip("Pivot dimension \"$k\" has no spec form");
            }
            $out = array();
            foreach (array("row" => "rows", "column" => "columns") as $from => $to) {
                if (isset($p["dimensions"][$from])) $out[$to] = $list($p["dimensions"][$from]);
            }
            $out["aggregates"] = array();
            foreach ((array) (isset($p["aggregates"]) ? $p["aggregates"] : array()) as $op => $cols) {
                $out["aggregates"][$op] = $list($cols);
            }
            return $out;
        case "filter":
            $aliases = array("==" => "=", "equal" => "=", "<>" => "!=", "notEqual" => "!=", "gt" => ">", "lt" => "<",
                "contains" => "contain", "notContains" => "notContain", "startsWith" => "startWith", "notStartsWith" => "notStartWith",
                "endsWith" => "endWith", "notEndsWith" => "notEndWith");
            $out = array();
            foreach ((array) $p as $cond) {
                if (!is_array($cond)) throw new ConverterSkip("a Filter with \"or\" has no spec form (a spec filter keeps rows that meet every condition)");
                $cond = array_values($cond);
                if (isset($cond[1]) && is_string($cond[1]) && isset($aliases[$cond[1]])) $cond[1] = $aliases[$cond[1]];
                if (!isset($cond[1]) || !in_array($cond[1], Vocabulary::FILTER_OPERATORS, true)) {
                    throw new ConverterSkip("the Filter operator \"" . (isset($cond[1]) ? json_encode($cond[1]) : "") . "\" has no spec form");
                }
                $out[] = $cond;
            }
            return $out;
        case "calculate":
            $out = array();
            foreach ((array) $p as $column => $exp) {
                if (is_array($exp) && isset($exp["exp"])) $exp = $exp["exp"];
                if ($exp instanceof CalcFunction) {
                    $out[$column] = $exp->expression;
                    continue;
                }
                if (!is_string($exp)) throw new ConverterSkip("a calculated column \"$column\" that is not an expression");
                $out[$column] = $this->expression($exp);
            }
            return $out;
        }
        return $p;
    }

    /** A CalculatedColumn expression ("{amount}*{qty}") in the spec's form ("[amount]*[qty]") */
    protected function expression($exp)
    {
        // CalculatedColumn evaluates the text as PHP, each {column} read as a value (core ExpressionTemplate):
        // rewrite it the same way, parse it, and translate the PHP expression
        $markers = array();
        $marked = preg_replace_callback('/\{([^{}]+)\}/', function ($m) use (&$markers) {
            $marker = "__KR_COLUMN_" . count($markers) . "__";
            $markers[$marker] = $m[1];
            return $marker;
        }, $exp);
        $code = "";
        $tokens = token_get_all("<?php " . $marked);
        array_shift($tokens);
        foreach ($tokens as $token) {
            $id = is_array($token) ? $token[0] : null;
            $text = is_array($token) ? $token[1] : $token;
            if (strpos($text, "__KR_COLUMN_") === false) {
                $code .= $text;
                continue;
            }
            $format = $id === T_CONSTANT_ENCAPSED_STRING && $text[0] === "'" ? "'.%s.'" : ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE ? "{%s}" : "%s");
            foreach ($markers as $marker => $column) {
                $text = str_replace($marker, sprintf($format, '$__row[' . var_export($column, true) . ']'), $text);
            }
            $code .= $format === "'.%s.'" ? "($text)" : $text;
        }
        try {
            $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse("<?php return " . $code . ";");
        } catch (\PhpParser\Error $e) {
            throw new ConverterSkip("the expression \"$exp\" is not PHP (" . $e->getMessage() . ")");
        }
        if (count($ast) !== 1 || !$ast[0] instanceof Stmt\Return_) throw new ConverterSkip("the expression \"$exp\" is more than one PHP expression");
        try {
            $spec = $this->phpExpression($ast[0]->expr, array("__row" => "row"));
            Expression::parse($spec);
        } catch (\Exception $e) {
            throw new ConverterSkip("the expression \"$exp\" has no spec form (" . $e->getMessage() . ")");
        }
        return $spec;
    }

    // ------------------------------------------------------------------ PHP functions that are expressions

    /**
     * A spec expression for a PHP function whose body is one return of an expression the spec has: $roles names its
     * parameters in order, "value" (the cell, written value) or "row" (columns, written [name])
     */
    protected function closureExpression($fn, $roles)
    {
        if ($fn instanceof Expr\ArrowFunction) {
            $body = $fn->expr;
        } elseif ($fn instanceof Expr\Closure && !$fn->uses) {
            $stmts = array_values(array_filter($fn->stmts, function ($s) {
                return !$s instanceof Stmt\Nop;
            }));
            if (count($stmts) !== 1 || !$stmts[0] instanceof Stmt\Return_ || $stmts[0]->expr === null) throw new ConverterSkip("a PHP function that does more than return a value");
            $body = $stmts[0]->expr;
        } else {
            throw new ConverterSkip("a PHP function");
        }
        $vars = array();
        foreach ($fn->params as $i => $p) {
            if (isset($roles[$i]) && $p->var instanceof Expr\Variable && is_string($p->var->name)) $vars[$p->var->name] = $roles[$i];
        }
        $exp = $this->phpExpression($body, $vars);
        try {
            Expression::parse($exp);
        } catch (\Exception $e) {
            throw new ConverterSkip("a PHP function that has no spec expression (" . $e->getMessage() . ")");
        }
        return $exp;
    }

    /** The spec expression of a PHP expression, or ConverterSkip */
    protected function phpExpression($e, $vars)
    {
        $x = function ($n) use ($vars) {
            return $this->phpExpression($n, $vars);
        };
        if ($e instanceof Expr\Variable && is_string($e->name) && isset($vars[$e->name]) && $vars[$e->name] === "value") return "value";
        if ($e instanceof Expr\ArrayDimFetch && $e->var instanceof Expr\Variable && is_string($e->var->name) && isset($vars[$e->var->name])
            && $vars[$e->var->name] === "row" && $e->dim instanceof Node\Scalar\String_ && strpos($e->dim->value, "]") === false
        ) {
            return "[" . $e->dim->value . "]";
        }
        if ($e instanceof Node\Scalar\String_) {
            if (strpos($e->value, "<") !== false) throw new ConverterSkip("a PHP function that returns HTML");
            return "'" . str_replace(array("\\", "'"), array("\\\\", "\\'"), $e->value) . "'";
        }
        if ($e instanceof Node\Scalar\Int_ || $e instanceof Node\Scalar\Float_) return (string) $e->value;
        if ($e instanceof Expr\UnaryMinus) return "-" . $x($e->expr);
        if ($e instanceof Expr\BooleanNot) return "not " . $x($e->expr);
        if ($e instanceof Expr\Cast\String_) return $x($e->expr);
        if ($e instanceof Node\Scalar\InterpolatedString) {
            // "Total {$row['amount']}": its parts joined with &
            $parts = array();
            foreach ($e->parts as $part) {
                $parts[] = $part instanceof Node\InterpolatedStringPart ? $x(new Node\Scalar\String_($part->value)) : $x($part);
            }
            return "(" . implode(" & ", $parts) . ")";
        }
        $ops = array("Concat" => "&", "Plus" => "+", "Minus" => "-", "Mul" => "*", "Div" => "/", "Mod" => "%",
            "Smaller" => "<", "SmallerOrEqual" => "<=", "Greater" => ">", "GreaterOrEqual" => ">=",
            "Equal" => "==", "Identical" => "==", "NotEqual" => "!=", "NotIdentical" => "!=",
            "BooleanAnd" => "and", "LogicalAnd" => "and", "BooleanOr" => "or", "LogicalOr" => "or");
        if ($e instanceof Expr\BinaryOp) {
            $op = substr(get_class($e), strrpos(get_class($e), "\\") + 1);
            if ($op === "Coalesce") return "coalesce(" . $x($e->left) . ", " . $x($e->right) . ")";
            if ($op === "Concat" && $e->left instanceof Node\Scalar\String_ && $e->left->value === "") return $x($e->right);
            if ($op === "Concat" && $e->right instanceof Node\Scalar\String_ && $e->right->value === "") return $x($e->left);
            if (!isset($ops[$op])) throw new ConverterSkip("PHP operator " . $e->getOperatorSigil() . " has no spec form");
            return "(" . $x($e->left) . " " . $ops[$op] . " " . $x($e->right) . ")";
        }
        if ($e instanceof Expr\Ternary && $e->if !== null) return "(" . $x($e->cond) . " ? " . $x($e->if) . " : " . $x($e->else) . ")";
        if ($e instanceof Expr\FuncCall && $e->name instanceof Node\Name) {
            $f = strtolower(ltrim($e->name->toString(), "\\"));
            $args = array();
            foreach ($e->args as $a) {
                if (!$a instanceof Node\Arg || $a->unpack || $a->name) throw new ConverterSkip("PHP function arguments with no spec form");
                $args[] = $a->value;
            }
            $map = array("number_format" => array("number", 1, 2), "round" => array("round", 1, 2), "floor" => array("floor", 1, 1), "ceil" => array("ceil", 1, 1),
                "abs" => array("abs", 1, 1), "min" => array("min", 2, 9), "max" => array("max", 2, 9), "strtoupper" => array("upper", 1, 1),
                "strtolower" => array("lower", 1, 1), "trim" => array("trim", 1, 1), "strlen" => array("length", 1, 1), "substr" => array("substr", 2, 3));
            if (isset($map[$f]) && count($args) >= $map[$f][1] && count($args) <= $map[$f][2]) {
                return $map[$f][0] . "(" . implode(", ", array_map($x, $args)) . ")";
            }
            // date("d/m/Y", strtotime($value))
            if ($f === "date" && count($args) === 2 && $args[0] instanceof Node\Scalar\String_ && $args[1] instanceof Expr\FuncCall
                && $args[1]->name instanceof Node\Name && strtolower(ltrim($args[1]->name->toString(), "\\")) === "strtotime" && count($args[1]->args) === 1
            ) {
                return "date(" . $x($args[1]->args[0]->value) . ", " . $x($args[0]) . ")";
            }
            throw new ConverterSkip("the PHP function $f() has no spec form");
        }
        throw new ConverterSkip("PHP code (" . $this->kind($e) . ") with no spec expression");
    }

    // ------------------------------------------------------------------ values

    /**
     * dirname(__FILE__) . "/x.csv" or __DIR__ . "/x.csv" as a path from the report's folder ("x.csv"), or null: lets
     * a tool find the file a data source reads (a relative path like "../data/x.csv" is already a value)
     */
    protected function relativePath($e)
    {
        if (!$e instanceof Expr\BinaryOp\Concat) return null;
        $here = $e->left instanceof Node\Scalar\MagicConst\Dir
            || ($e->left instanceof Expr\FuncCall && $e->left->name instanceof Node\Name && strtolower($e->left->name->toString()) === "dirname"
                && count($e->left->args) === 1 && $e->left->args[0]->value instanceof Node\Scalar\MagicConst\File);
        try {
            $rest = $here ? $this->value($e->right) : null;
        } catch (ConverterSkip $x) {
            return null;
        }
        return is_string($rest) && $rest !== "" ? ltrim($rest, "/\\") : null;
    }

    /**
     * A PHP value written in the code (scalars, arrays, X::class); $this->params["x"] becomes "@x" (["x"][0] and [1]:
     * "@x.start" / "@x.end"). Anything else has no spec form.
     */
    protected function value($e)
    {
        if ($e === null) return null;
        if ($e instanceof Node\Scalar\String_) return $e->value;
        if ($e instanceof Node\Scalar\Int_ || $e instanceof Node\Scalar\Float_) return $e->value;
        if ($e instanceof Node\Scalar\InterpolatedString) throw new ConverterSkip("text with PHP variables in it");
        if ($e instanceof Expr\ConstFetch) {
            $n = strtolower($e->name->toString());
            if ($n === "true") return true;
            if ($n === "false") return false;
            if ($n === "null") return null;
            throw new ConverterSkip("a PHP constant (" . $e->name->toString() . ")");
        }
        if ($e instanceof Expr\UnaryMinus) {
            $v = $this->value($e->expr);
            if (is_int($v) || is_float($v)) return -$v;
        }
        if ($e instanceof Expr\Cast\Object_) {
            return (object) $this->value($e->expr);
        }
        if ($e instanceof Expr\ClassConstFetch && $e->name instanceof Node\Identifier && strtolower($e->name->toString()) === "class" && $e->class instanceof Node\Name) {
            return ltrim($e->class->toString(), "\\");
        }
        if ($e instanceof Expr\BinaryOp\Concat) {
            $a = $this->value($e->left);
            $b = $this->value($e->right);
            if (is_scalar($a) && is_scalar($b)) return $a . $b;
            throw new ConverterSkip("text joined from PHP values");
        }
        if ($e instanceof Expr\Array_) {
            $out = array();
            foreach ($e->items as $item) {
                if (!$item) continue;
                if ($item->unpack) throw new ConverterSkip("an array spread (...)");
                $v = $this->value($item->value);
                if ($item->key === null) $out[] = $v; else $out[$this->value($item->key)] = $v;
            }
            return $out;
        }
        if ($e instanceof Expr\Variable && is_string($e->name)) {
            if (isset($this->viewVars[$e->name]) && array_key_exists("value", $this->viewVars[$e->name])) return $this->viewVars[$e->name]["value"];
            throw new ConverterSkip(isset($this->broken[$e->name]) ? $this->brokenUse($e->name) : "a PHP variable (\$" . $e->name . ")");
        }
        $param = $this->paramReference($e);
        if ($param !== null) return $param;
        if ($e instanceof Expr\Closure || $e instanceof Expr\ArrowFunction) throw new ConverterSkip("a PHP function");
        throw new ConverterSkip("PHP code (" . $this->kind($e) . ")");
    }

    /** $this->params["x"] -> "@x"; $this->params["x"][0] / [1] -> "@x.start" / "@x.end" */
    protected function paramReference($e)
    {
        $part = null;
        if ($e instanceof Expr\ArrayDimFetch && $e->var instanceof Expr\ArrayDimFetch && $e->dim instanceof Node\Scalar\Int_ && in_array($e->dim->value, array(0, 1), true)) {
            $part = $e->dim->value === 0 ? "start" : "end";
            $e = $e->var;
        }
        if ($e instanceof Expr\ArrayDimFetch && $e->var instanceof Expr\PropertyFetch && $this->isThis($e->var->var)
            && $e->var->name instanceof Node\Identifier && $e->var->name->toString() === "params" && $e->dim instanceof Node\Scalar\String_
        ) {
            if (!preg_match('/^[A-Za-z_]\w*$/', $e->dim->value)) throw new ConverterSkip("the param name \"" . $e->dim->value . "\" (spec param names are letters, digits and _)");
            $this->paramRefs[$e->dim->value] = $part ? "dateRange" : (isset($this->paramRefs[$e->dim->value]) ? $this->paramRefs[$e->dim->value] : "string");
            return "@" . $e->dim->value . ($part ? ".$part" : "");
        }
        return null;
    }

    protected function kind($node)
    {
        $c = get_class($node);
        return strtolower(preg_replace('/_$/', '', substr($c, strrpos($c, "\\") + 1)));
    }

    // ------------------------------------------------------------------ the view

    /** @param bool $paper The view is the PDF's: page breaks count, inputs do not, its header and footer are not content */
    protected function readView($ast, &$spec, $paper = false)
    {
        $html = new ConverterHtml($paper);
        $items = array();   // [node, rowId|null, span|null]
        $place = function ($node) use (&$items, $html, $paper) {
            if ($node !== null && !($paper && isset($node["form"]))) {
                list($row, $span) = $html->place();
                $items[] = array($node, $row, $span, $html->broke());
            }
        };
        $walk = function ($stmts) use (&$walk, &$items, $html, &$spec, $place) {
            foreach ($stmts as $stmt) {
                if ($stmt instanceof Stmt\InlineHTML) {
                    foreach ($html->feed($stmt->value) as $block) {
                        $this->addBlock($block, $items, $spec, $html);
                    }
                    continue;
                }
                if ($stmt instanceof Stmt\Use_ || $stmt instanceof Stmt\GroupUse || $stmt instanceof Stmt\Nop || $stmt instanceof Stmt\Declare_) continue;
                if ($stmt instanceof Stmt\Echo_) {
                    try {
                        $text = "";
                        foreach ($stmt->exprs as $e) $text .= $this->printed($e, false);
                        foreach ($html->feed($text) as $block) $this->addBlock($block, $items, $spec, $html);
                    } catch (ConverterSkip $e) {
                        $html->dynamic();
                        $this->skip($stmt, "", "printed PHP values in the page");
                    }
                    continue;
                }
                if ($stmt instanceof Stmt\Expression && $stmt->expr instanceof Expr\Assign && $stmt->expr->expr instanceof Expr\StaticCall) {
                    // $w = Table::create(...) prints the widget too
                    $place($this->widget($stmt->expr->expr, $stmt));
                    continue;
                }
                if ($stmt instanceof Stmt\Expression && $stmt->expr instanceof Expr\Assign && $stmt->expr->var instanceof Expr\Variable && is_string($stmt->expr->var->name)) {
                    $this->viewAssign($stmt->expr->var->name, $stmt->expr->expr, $stmt);
                    continue;
                }
                if ($stmt instanceof Stmt\Expression && $stmt->expr instanceof Expr\StaticCall) {
                    $place($this->widget($stmt->expr, $stmt));
                    continue;
                }
                $inner = $this->innerStatements($stmt);
                if ($inner !== null) {
                    // keep what is inside; the condition or loop itself is listed
                    $this->skip($stmt, $this->block($stmt), $stmt instanceof Stmt\If_ || $stmt instanceof Stmt\Switch_
                        ? "a PHP condition in the view: what it shows or hides is converted as always shown"
                        : "a PHP loop in the view: what it repeats is converted once", "content", 4000);
                    $walk($inner);
                    continue;
                }
                if ($stmt instanceof Stmt\Expression) {
                    // a variable changed after it was set ($cols[] = ..., array_push($cols, ...)): its first value is not its value
                    $this->viewChanged($stmt->expr);
                }
                if ($stmt instanceof Stmt\Function_ || $stmt instanceof Stmt\Class_ || $stmt instanceof Stmt\Expression) {
                    // prints nothing itself (a definition, a call, a change to a variable): what uses it is listed
                    $this->skip($stmt, "", "PHP code in the view (" . $this->kind($stmt) . ")", "context");
                    continue;
                }
                $this->skip($stmt, "", "PHP code in the view (" . $this->kind($stmt) . ")");
            }
        };
        $walk($ast);
        foreach ($html->feed("") as $block) $this->addBlock($block, $items, $spec, $html);
        foreach ($items as $i => $it) {
            if (isset($it[0]["form"]) && $it[0]["form"] === true) {
                // the form: full width where the first input widget was
                $items[$i] = array(array("form" => $this->form["params"]) + ($this->form["submit"] !== null ? array("submit" => $this->form["submit"]) : array()), null, null);
            }
        }
        return $this->layoutOf($items);
    }

    /** The statements inside an if, loop, switch or try block, in order; null for other statements */
    protected function innerStatements($stmt)
    {
        if ($stmt instanceof Stmt\If_) {
            $all = $stmt->stmts;
            foreach ($stmt->elseifs as $e) $all = array_merge($all, $e->stmts);
            if ($stmt->else) $all = array_merge($all, $stmt->else->stmts);
            return $all;
        }
        if ($stmt instanceof Stmt\Foreach_ || $stmt instanceof Stmt\For_ || $stmt instanceof Stmt\While_ || $stmt instanceof Stmt\Do_ || $stmt instanceof Stmt\Block) {
            return $stmt->stmts;
        }
        if ($stmt instanceof Stmt\TryCatch) {
            return $stmt->stmts;
        }
        if ($stmt instanceof Stmt\Switch_) {
            $all = array();
            foreach ($stmt->cases as $c) $all = array_merge($all, $c->stmts);
            return $all;
        }
        return null;
    }

    /** "if ($x)", "foreach ($rows as $row)": a block's first line, for the skipped list */
    protected function header($stmt)
    {
        $p = $this->printer;
        try {
            if ($stmt instanceof Stmt\If_) return "if (" . $p->prettyPrintExpr($stmt->cond) . ") { ... }";
            if ($stmt instanceof Stmt\While_) return "while (" . $p->prettyPrintExpr($stmt->cond) . ") { ... }";
            if ($stmt instanceof Stmt\Do_) return "do { ... } while (" . $p->prettyPrintExpr($stmt->cond) . ")";
            if ($stmt instanceof Stmt\Switch_) return "switch (" . $p->prettyPrintExpr($stmt->cond) . ") { ... }";
            if ($stmt instanceof Stmt\Foreach_) {
                return "foreach (" . $p->prettyPrintExpr($stmt->expr) . " as " . ($stmt->keyVar ? $p->prettyPrintExpr($stmt->keyVar) . " => " : "") . $p->prettyPrintExpr($stmt->valueVar) . ") { ... }";
            }
            if ($stmt instanceof Stmt\For_) {
                $part = function ($list) use ($p) {
                    return implode(", ", array_map(array($p, "prettyPrintExpr"), $list));
                };
                return "for (" . $part($stmt->init) . "; " . $part($stmt->cond) . "; " . $part($stmt->loop) . ") { ... }";
            }
        } catch (\Exception $e) {
        }
        return $this->kind($stmt) . " { ... }";
    }

    protected function addBlock($block, &$items, &$spec, $html)
    {
        list($kind, $text, $row, $span) = $block;
        if ($kind === "label") {
            $this->pendingLabel = $text;   // for the input widget after it
            return;
        }
        if ($kind === "button") {
            if ($this->form !== null && $this->form["submit"] === null) $this->form["submit"] = $text;
            return;
        }
        $this->pendingLabel = null;
        if ($kind === "h1" && !isset($spec["title"]) && $row === null) {
            $spec["title"] = $text;
            return;
        }
        if ($kind === "h1" && $html->paper && $spec["title"] === $text) {
            return;   // the PDF prints the report's title itself
        }
        $items[] = array($kind === "p" ? array("text" => $text) : array("heading" => $text), $row, $span, !empty($block[4]));
    }

    /** Consecutive items in one Bootstrap row become a row node, each with its column's span */
    protected function layoutOf($items)
    {
        $layout = array();
        $current = null;
        $used = 0;
        foreach ($items as $it) {
            list($node, $row, $span) = $it;
            $break = empty($it[3]) ? array() : array("pageBreak" => true);
            if ($row === null) {
                $current = null;
                $layout[] = $node + $break;
                continue;
            }
            if ($span !== null && $span < 12) $node["span"] = $span;
            $width = $span !== null && $span < 12 ? $span : 12;
            if ($current !== $row || $used + $width > 12 || $break) {
                // a new Bootstrap row, or columns that wrap onto the next line
                $layout[] = array("row" => array()) + $break;
                $current = $row;
                $used = 0;
            }
            $used += $width;
            $layout[count($layout) - 1]["row"][] = $node;
        }
        // a row with one item is that item
        foreach ($layout as $i => $n) {
            if (isset($n["row"]) && count($n["row"]) === 1) {
                unset($n["row"][0]["span"]);
                $layout[$i] = $n["row"][0] + array_diff_key($n, array("row" => 1));
            }
        }
        return $layout;
    }

    /** A layout node from Widget::create(array(...)), or null (skipped) */
    protected function widget($call, $stmt)
    {
        if (!$call->name instanceof Node\Identifier || strtolower($call->name->toString()) !== "create" || !$call->class instanceof Node\Name) {
            $this->skip($stmt, "", "a static call in the view");
            return null;
        }
        $class = ltrim($call->class->toString(), "\\");
        $name = $this->widgetName($class);
        if (stripos($class, "koolreport\\inputs\\") === 0) {
            return $this->input($class, isset($call->args[0]) ? $call->args[0]->value : null, $stmt);
        }
        $this->pendingLabel = null;
        $node = array("widget" => $name);
        $this->dataSkipped = false;
        $args = isset($call->args[0]) ? $call->args[0]->value : null;
        if (!$args instanceof Expr\Array_) {
            if ($args !== null) $this->skip($stmt, "", "widget settings not written as an array");
            return $node;
        }
        foreach ($args->items as $item) {
            if (!$item || !$item->key instanceof Node\Scalar\String_) {
                if ($item) $this->skip($item, "", "a widget setting without a name");
                continue;
            }
            $key = $item->key->value;
            try {
                if ($key === "dataSource" || $key === "dataStore") {
                    $node["data"] = $this->widgetData($item->value, $name);
                } elseif ($key === "columns") {
                    $node["columns"] = $this->columns($item->value);
                } elseif ($key === "name") {
                    continue;   // the widget's HTML name: the spec gives ids instead
                } else {
                    $node[$key] = $this->value($item->value);
                }
            } catch (ConverterSkip $e) {
                $this->skip($item, "", "$name \"$key\": " . $e->getMessage());
                if ($key === "dataSource" || $key === "dataStore") $this->dataSkipped = true;
            }
        }
        if (!isset($node["data"]) && !$this->dataSkipped && $this->cardNumbers($node)) {
            // done: the card shows a column of the "cards" store
        } elseif (!isset($node["data"]) && !$this->dataSkipped) {
            $this->skip($stmt, "", "$name has no dataSource: a spec widget shows a data store (data given in options or settings has no spec form)");
        }
        // keep data first, as a person writes it
        if (isset($node["data"])) {
            $node = array("widget" => $node["widget"], "data" => $node["data"]) + $node;
        }
        return $node;
    }

    /**
     * A card given its numbers as written ("value" => 2000, "baseValue" => 1800): they become columns of one row of a
     * "cards" store all such cards share, and the card shows them by name. False when the node is no such card.
     */
    protected function cardNumbers(&$node)
    {
        if (!preg_match('/(^|\.)\w*Card$/', $node["widget"]) || !isset($node["value"]) || !is_int($node["value"]) && !is_float($node["value"])) {
            return false;
        }
        if (isset($node["baseValue"]) && !is_int($node["baseValue"]) && !is_float($node["baseValue"])) {
            return false;
        }
        if ($this->cardStore === null) {
            $this->cardStore = $this->autoName("cards", true);
            $this->stores[$this->cardStore] = array("rows" => array(array()));
        }
        $row = &$this->stores[$this->cardStore]["rows"][0];
        $base = isset($node["title"]) && is_string($node["title"]) ? lcfirst(str_replace(" ", "", ucwords(strtolower(preg_replace('/[^A-Za-z0-9]+/', " ", $node["title"]))))) : "";
        $base = $base === "" || is_numeric($base[0]) ? "card" : $base;
        // the same number on the PDF's view is the same column
        $same = function ($col) use ($row, $node) {
            return $row[$col] === $node["value"] && (isset($node["baseValue"]) ? isset($row[$col . "Base"]) && $row[$col . "Base"] === $node["baseValue"] : !isset($row[$col . "Base"]));
        };
        for ($col = $base, $n = 2; array_key_exists($col, $row) && !$same($col); $n++) {
            $col = $base . $n;
        }
        $row[$col] = $node["value"];
        $node["value"] = $col;
        if (isset($node["baseValue"])) {
            $row[$col . "Base"] = $node["baseValue"];
            $node["baseValue"] = $col . "Base";
        }
        $node = array("widget" => $node["widget"], "data" => $this->cardStore) + $node;
        return true;
    }

    /**
     * An input widget sets a param: the param gets a label, a control and its choices, and goes in the form, which
     * stands where the first input widget was. Returns the form's place holder (the first time), else null.
     */
    protected function input($class, $args, $stmt)
    {
        $choicesFrom = null;
        $short = substr($class, strrpos($class, "\\") + 1);
        $kinds = array("DateRangePicker" => "dateRange", "DateTimePicker" => "date", "DatePicker" => "date", "TextBox" => "text",
            "Select" => "select", "Select2" => "select", "BSelect" => "select", "MultiSelect" => "multi",
            "RadioList" => "radio", "CheckBoxList" => "checkboxes");
        $label = $this->pendingLabel;
        $this->pendingLabel = null;
        if (!isset($kinds[$short])) {
            $this->skip($stmt, "", "an input widget with no spec control ($class)");
            return null;
        }
        $settings = array();
        $choices = null;
        if ($args instanceof Expr\Array_) {
            foreach ($args->items as $item) {
                if (!$item || !$item->key instanceof Node\Scalar\String_) continue;
                $key = $item->key->value;
                if ($key === "dataStore" || $key === "dataSource") {
                    $choicesFrom = $item;   // read once the param's name is known
                    continue;
                }
                try {
                    $settings[$key] = $this->value($item->value);
                } catch (ConverterSkip $e) {
                    $this->skip($item, "", "$short \"$key\": " . $e->getMessage());
                }
            }
        }
        if (!isset($settings["name"]) || !is_string($settings["name"])) {
            $this->skip($stmt, "", "an input widget without a name ($class)");
            return null;
        }
        $param = isset($this->bindings[$settings["name"]]) ? $this->bindings[$settings["name"]] : $settings["name"];
        if ($choicesFrom !== null) {
            // a store of the report, or a pipeline or rows written in the view (a store of its own)
            try {
                $choices = $this->widgetData($choicesFrom->value, $short, $param . "Choices");
            } catch (ConverterSkip $e) {
                $this->skip($choicesFrom, "", "$short choices: " . $e->getMessage());
            }
        }
        $kind = $kinds[$short];
        if (!empty($settings["multiple"]) && $kind === "select") $kind = "multi";
        $p = isset($this->params[$param]) ? $this->params[$param] : array();
        unset($p["label"]);
        $p = array_merge(array("type" => "string", "label" => $label !== null ? $label : $this->humanize($param)), $p);
        if ($kind === "dateRange") $p["type"] = "dateRange";
        if ($kind === "date") $p["type"] = "date";
        if ($kind === "multi" || $kind === "checkboxes") {
            $p["type"] = "list";
            if (!isset($p["default"]) || !is_array($p["default"])) $p["default"] = isset($p["default"]) && $p["default"] !== "" && $p["default"] !== null ? array($p["default"]) : array();
        }
        if (in_array($kind, array("select", "multi", "radio", "checkboxes"), true)) {
            if ($choices !== null) {
                $bind = isset($settings["dataBind"]) ? $settings["dataBind"] : null;
                if (is_string($bind)) {
                    $p["options"] = array("data" => $choices, "value" => $bind);
                } elseif (is_array($bind) && isset($bind["value"])) {
                    $p["options"] = array("data" => $choices, "value" => $bind["value"]) + (isset($bind["text"]) && $bind["text"] !== $bind["value"] ? array("label" => $bind["text"]) : array());
                } else {
                    $this->skip($stmt, "", "$short: choices from \"$choices\" without dataBind (KoolReport uses its first column): set options.value");
                }
            } elseif (isset($settings["data"]) && is_array($settings["data"])) {
                // a list of values, or text => value
                $options = array();
                $isList = array_keys($settings["data"]) === range(0, count($settings["data"]) - 1);
                foreach ($settings["data"] as $text => $value) {
                    $options[] = $isList || (string) $text === (string) $value ? $value : array("value" => $value, "label" => (string) $text);
                }
                $p["options"] = $options;
            }
            if (isset($settings["defaultOption"]) && is_array($settings["defaultOption"])) {
                // "-- All --" => "": the empty choice means no restriction
                $value = reset($settings["defaultOption"]);
                if ($value === "" || $value === null || $value === "all") {
                    $p["allowAll"] = true;
                    if (!isset($p["default"]) || $p["default"] === "" || $p["default"] === null || $p["default"] === array()) $p["default"] = "all";
                } else {
                    $this->skip($stmt, "", "$short \"defaultOption\" with a value: add it to the choices");
                }
            }
            if (isset($p["options"])) {
                $p["control"] = array("select" => "select", "multi" => "select", "radio" => "radio", "checkboxes" => "checkboxes")[$kind];
                // a list of choices preselects the first when no default is given
                if (isset($p["options"][0]) && empty($p["allowAll"]) && $p["type"] !== "list" && (!isset($p["default"]) || $p["default"] === "" || $p["default"] === null)) {
                    $p["default"] = is_array($p["options"][0]) ? $p["options"][0]["value"] : $p["options"][0];
                }
            }
        }
        if (!array_key_exists("default", $p) && $p["type"] !== "dateRange" && $p["type"] !== "date") $p["default"] = $p["type"] === "list" ? array() : "";
        if (isset($p["options"]["data"]) && empty($p["allowAll"]) && in_array($p["default"], array(0, "", null), true)) {
            $this->skip($stmt, "", "$short: the default " . json_encode($p["default"]) . " is not one of the choices from \"{$p["options"]["data"]}\", so the report showed nothing until one was chosen; a spec shows the first choice instead");
        }
        $this->params[$param] = $p;
        $first = $this->form === null;
        if ($first) $this->form = array("params" => array(), "submit" => null);
        if (!in_array($param, $this->form["params"], true)) $this->form["params"][] = $param;
        return $first ? array("form" => true) : null;
    }

    /** "dateRange" -> "Date range", "order_status" -> "Order status" */
    protected function humanize($name)
    {
        $words = strtolower(trim(preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', str_replace(array("_", "-"), " ", $name))));
        return ucfirst($words);
    }

    /** The spec's name of a widget class: a bare name, prefix.Name, or the class itself */
    protected function widgetName($class)
    {
        $bare = array_search($class, Vocabulary::WIDGET_NAMES, true);
        if ($bare !== false) return $bare;
        foreach (Vocabulary::WIDGET_PREFIXES as $prefix => $ns) {
            if (stripos($class, $ns) === 0 && strpos(substr($class, strlen($ns)), "\\") === false) {
                return $prefix . "." . substr($class, strlen($ns));
            }
        }
        return $class;
    }

    /** Why a variable that was not converted cannot be used */
    protected function brokenUse($name)
    {
        return "uses \$$name, " . (is_string($this->broken[$name]) ? "which " . $this->broken[$name] : "which was not converted");
    }

    /**
     * A view variable that PHP code changes in place after it was set (an item added or set, array_push() and the like,
     * .= or +=): what it holds is no longer known, so what uses it is listed instead of taking its first value
     */
    protected function viewChanged($e)
    {
        $root = function ($v) {
            while ($v instanceof Expr\ArrayDimFetch || $v instanceof Expr\PropertyFetch) $v = $v->var;
            return $v instanceof Expr\Variable && is_string($v->name) ? $v->name : null;
        };
        $names = array();
        if (($e instanceof Expr\Assign || $e instanceof Expr\AssignRef) && !($e->var instanceof Expr\Variable)) {
            $names[] = $root($e->var);
        } elseif ($e instanceof Expr\AssignOp || $e instanceof Expr\PreInc || $e instanceof Expr\PostInc || $e instanceof Expr\PreDec || $e instanceof Expr\PostDec) {
            $names[] = $root($e->var);
        } elseif ($e instanceof Expr\FuncCall && $e->name instanceof Node\Name && isset($e->args[0]) && $e->args[0] instanceof Node\Arg
            && in_array(strtolower($e->name->toString()), array("array_push", "array_unshift", "array_splice", "array_pop", "array_shift", "sort", "rsort", "usort", "uasort", "uksort", "ksort", "krsort", "asort", "arsort", "shuffle", "array_walk"), true)) {
            $names[] = $root($e->args[0]->value);
        }
        foreach (array_filter($names) as $name) {
            // (an empty start is left: "the data starts empty and PHP code fills it later" says more)
            if (isset($this->viewVars[$name]) && array_key_exists("value", $this->viewVars[$name]) && $this->viewVars[$name]["value"] !== array()) {
                unset($this->viewVars[$name]);
                $this->broken[$name] = "PHP code changes after it is set";
            }
        }
    }

    /** $name = ... in the view: rows written out, a data store, or a pipeline; anything else is skipped */
    protected function viewAssign($name, $e, $stmt)
    {
        unset($this->viewVars[$name]);
        $store = $this->dataStoreName($e);
        try {
            if ($store !== null) {
                $this->viewVars[$name] = array("store" => $store);
            } elseif ($e instanceof Expr\MethodCall && ($derived = $this->derivedStore($e)) !== null) {
                $this->viewVars[$name] = array("store" => $derived);
            } elseif ($e instanceof Expr\MethodCall) {
                $vars = array();
                $this->viewVars[$name] = array("pipeline" => $this->pipeline($e, $vars));
            } else {
                // a value written out: rows for a widget, or a setting
                $this->viewVars[$name] = array("value" => $this->value($e));
            }
            unset($this->broken[$name]);
        } catch (ConverterSkip $ex) {
            $this->broken[$name] = true;
            $this->skip($stmt, "", "\$$name in the view: " . $ex->getMessage(), "context");
        }
    }

    /** Rows written in PHP as a list of objects: a list of column => value, or a table (column names in the first row) */
    protected function rows($v)
    {
        if (!is_array($v)) throw new ConverterSkip("rows that are not a list");
        if (!$v) throw new ConverterSkip("no rows: the data starts empty and PHP code fills it later");
        $v = array_values($v);
        $isList = function ($a) {
            return is_array($a) && array_keys($a) === range(0, count($a) - 1);
        };
        if ($v && $isList($v[0]) && count(array_filter($v[0], "is_string")) === count($v[0])) {
            $head = $v[0];
            $rows = array();
            foreach (array_slice($v, 1) as $r) {
                if (!$isList($r)) throw new ConverterSkip("a table whose rows are not lists");
                $rows[] = array_combine($head, array_slice(array_pad($r, count($head), null), 0, count($head)));
            }
            if (!$rows) throw new ConverterSkip("no rows: the data starts with its header row only and PHP code fills it later");
            return $rows;
        }
        foreach ($v as $r) {
            if (!is_array($r) || ($r && $isList($r))) throw new ConverterSkip("rows that are neither column => value nor a table with a header row");
        }
        return $v;
    }

    /** A widget's data: a store's name; a pipeline or rows written in the view become a store of their own */
    protected function widgetData($e, $widget, $storeName = null)
    {
        $store = $this->dataStoreName($e);
        if ($store !== null) {
            if (isset($this->sortedStores[$store])) {
                $this->skip($this->sortedStores[$store], "", "DataStore->sort() sorts \"$store\" itself, so the widgets after it on \"$store\" were sorted too; in the spec only the copy it made is sorted");
                unset($this->sortedStores[$store]);
            }
            return $store;
        }
        $derived = $this->derivedStore($e);
        if ($derived !== null) return $derived;
        if ($e instanceof Expr\Variable && is_string($e->name)) {
            $var = $e->name;
            if (!isset($this->viewVars[$var])) {
                throw new ConverterSkip(isset($this->broken[$var]) ? $this->brokenUse($var) : "a variable set outside the view (\$$var)");
            }
            $held = $this->viewVars[$var];
            if (isset($held["store"])) return $held["store"];
            $name = $this->autoName($var, true);
            $this->stores[$name] = isset($held["pipeline"]) ? $this->storeOf($held["pipeline"]) : array("rows" => $this->rows($held["value"]));
            $this->viewVars[$var] = array("store" => $name);   // the next widget on it shares the store
            return $name;
        }
        if ($e instanceof Expr\Closure || $e instanceof Expr\ArrowFunction) {
            $body = $e instanceof Expr\ArrowFunction ? array(new Stmt\Return_($e->expr)) : array_values(array_filter($e->stmts, function ($s) {
                return !$s instanceof Stmt\Nop;
            }));
            if (count($body) !== 1 || !$body[0] instanceof Stmt\Return_) throw new ConverterSkip("a PHP function that does more than return a pipeline");
            $e = $body[0]->expr;
        }
        $name = $storeName !== null ? $this->autoName($storeName, true) : $this->autoName(strtolower(preg_replace('/^.*[.\\\\]/', '', $widget)));
        if ($e instanceof Expr\Array_) {
            $this->stores[$name] = array("rows" => $this->rows($this->value($e)));
            return $name;
        }
        $vars = array();
        $p = $this->pipeline($e, $vars);
        $this->stores[$name] = $this->storeOf($p);
        return $name;
    }

    /**
     * $this->dataStore("x")->filter(...)->sort(...)->top(n) in the view: a store with x's definition and those steps
     * (->data() and ->toArray() are x itself); null when $e does not start at a data store
     */
    protected function derivedStore($e)
    {
        $calls = array();
        while ($e instanceof Expr\MethodCall && $e->name instanceof Node\Identifier && $this->dataStoreName($e) === null) {
            array_unshift($calls, $e);
            $e = $e->var;
        }
        $base = $this->dataStoreName($e);
        if ($base === null || !$calls) return null;
        $steps = array();
        $aliases = array("==" => "=", "equal" => "=", "<>" => "!=", "notEqual" => "!=", "gt" => ">", "lt" => "<", "contains" => "contain",
            "notContains" => "notContain", "startsWith" => "startWith", "endsWith" => "endWith");
        foreach ($calls as $call) {
            $method = $call->name->toString();
            $args = array();
            foreach ($call->args as $a) {
                if ($a->value instanceof Expr\Closure || $a->value instanceof Expr\ArrowFunction) throw new ConverterSkip("DataStore->$method() with a PHP function");
                $args[] = $this->value($a->value);
            }
            switch ($method) {
            case "data":
            case "toArray":
                if (!$args) break;
                throw new ConverterSkip("DataStore->$method() with arguments");
            case "top":
            case "take":
                if (!isset($args[0]) || !is_int($args[0]) || $args[0] <= 0) throw new ConverterSkip("DataStore->$method() without a number of rows");
                $steps[] = array("limit" => isset($args[1]) && $args[1] ? array($args[0], $args[1]) : $args[0]);
                break;
            case "filter":
                $op = isset($args[1]) && is_string($args[1]) && isset($aliases[$args[1]]) ? $aliases[$args[1]] : (isset($args[1]) ? $args[1] : null);
                if (!in_array($op, Vocabulary::FILTER_OPERATORS, true) || count($args) < 3) throw new ConverterSkip("DataStore->filter() with no spec form");
                $steps[] = array("filter" => array(array_merge(array($args[0], $op), array_slice($args, 2))));
                break;
            case "where":
                $steps[] = array("filter" => array(array($args[0], "=", $args[1])));
                break;
            case "whereIn":
            case "whereNotIn":
                $steps[] = array("filter" => array(array($args[0], $method === "whereIn" ? "in" : "notIn", array_values((array) $args[1]))));
                break;
            case "only":
            case "except":
                $columns = count($args) === 1 && is_array($args[0]) ? array_values($args[0]) : $args;
                $steps[] = array($method === "only" ? "only" : "remove" => array_map("strval", $columns));
                break;
            case "sort":
                if (!is_array($args[0])) throw new ConverterSkip("DataStore->sort() with no spec form");
                $steps[] = array("sort" => $args[0]);
                $sorted = $call;
                break;
            default:
                throw new ConverterSkip("DataStore->$method() has no spec form");
            }
        }
        if (!$steps) return $base;
        if (!isset($this->stores[$base])) throw new ConverterSkip("DataStore->" . $calls[0]->name->toString() . "() on \"$base\", which was not converted");
        if (isset($sorted)) {
            $this->sortedStores[$base] = $sorted;   // listed if a later widget shows $base
        }
        $name = $this->autoName($base, false);
        $this->stores[$name] = array("from" => $base, "steps" => $steps);
        return $name;
    }

    protected function autoName($base, $plain = false)
    {
        if ($plain && !isset($this->stores[$base])) return $base;
        $n = isset($this->autoNames[$base]) ? $this->autoNames[$base] + 1 : 1;
        while (isset($this->stores["$base$n"])) $n++;
        $this->autoNames[$base] = $n;
        return "$base$n";
    }

    /** Widget columns as the spec writes them: name => settings (a list entry "a" is "a" => {}) */
    protected function columns($e)
    {
        if (!$e instanceof Expr\Array_) {
            // columns held in a view variable
            $v = $this->value($e);
            if (!is_array($v)) throw new ConverterSkip("columns that are not a list or an object");
            $out = array();
            foreach ($v as $k => $settings) {
                if (is_int($k)) $out[(string) $settings] = (object) array(); else $out[$k] = $settings ? $settings : (object) array();
            }
            return $out;
        }
        $out = array();
        foreach ($e->items as $item) {
            if (!$item) continue;
            if ($item->key === null) {
                $out[(string) $this->value($item->value)] = (object) array();
                continue;
            }
            $col = (string) $this->value($item->key);
            $settings = array();
            if ($item->value instanceof Expr\Array_) {
                foreach ($item->value->items as $s) {
                    if (!$s) continue;
                    try {
                        $key = $this->value($s->key);
                        if ($key === "formatValue" && ($s->value instanceof Expr\Closure || $s->value instanceof Expr\ArrowFunction)) {
                            // function ($value, $row) { return ...; } -> format, where value is the cell
                            $settings["format"] = $this->closureExpression($s->value, array("value", "row"));
                            continue;
                        }
                        $value = $this->value($s->value);
                        if ($key === "format" && !is_string($value)) {
                            throw new ConverterSkip("\"format\" is not a spec expression");
                        }
                        if ($key === "format" && is_string($value)) {
                            // a spec column's "format" is an expression; a widget's own format (JavaScript, a pattern) is not
                            try {
                                Expression::parse($value);
                            } catch (\Exception $ex) {
                                throw new ConverterSkip("\"format\" is not a spec expression (" . $ex->getMessage() . ")");
                            }
                        }
                        $settings[$key] = $value;
                    } catch (ConverterSkip $ex) {
                        $this->skip($s, "", "column \"$col\": " . $ex->getMessage());
                    }
                }
            } else {
                $this->skip($item, "", "column \"$col\": settings not written as an array");
            }
            // A date column's "format" is the pattern its values are written in, not an expression; "displayFormat"
            // is how it shows: date(value, '...')
            if (isset($settings["type"]) && in_array($settings["type"], array("datetime", "date", "time"), true)) {
                $show = isset($settings["displayFormat"]) && is_string($settings["displayFormat"]) ? $settings["displayFormat"] : null;
                if (isset($settings["format"]) && !isset($settings["formatValue"]) && $show === null) {
                    unset($settings["format"]);
                }
                if ($show !== null) {
                    $settings["format"] = "date(value, '" . str_replace("'", "''", $show) . "')";
                    unset($settings["displayFormat"]);
                }
            }
            $out[$col] = $settings ? $settings : (object) array();
        }
        return $out;
    }
}

/**
 * Reads a view's HTML in pieces (between PHP blocks): headings and paragraphs as text blocks, and where a widget
 * sits (the Bootstrap row and column it is in)
 */
class ConverterHtml
{
    protected $stack = array();   // [tag, classes, id]
    protected $ids = 0;
    protected $capture = null;    // [tag, text, row, span, dynamic]
    protected $blocks = array();
    protected $skipDepth = 0;     // inside <script>, <style>, <form>...
    protected $break = false;     // on paper: a page break since the last thing placed

    /** The view is the PDF's */
    public $paper;

    public function __construct($paper = false)
    {
        $this->paper = $paper;
    }

    /** Whether what is placed now starts a new page (asked once) */
    public function broke()
    {
        $break = $this->break;
        $this->break = false;
        return $break;
    }

    /** Feeds HTML; returns the finished blocks: [kind, text, row, span] */
    public function feed($html)
    {
        $this->blocks = array();
        $pos = 0;
        while (preg_match('/<(\/?)([a-zA-Z][a-zA-Z0-9]*)([^>]*)>|<!--.*?-->/s', $html, $m, PREG_OFFSET_CAPTURE, $pos)) {
            $this->text(substr($html, $pos, $m[0][1] - $pos));
            $pos = $m[0][1] + strlen($m[0][0]);
            if (!isset($m[2])) continue;   // a comment
            $this->tag($m[1][0] === "/", strtolower($m[2][0]), $m[3][0]);
        }
        $this->text(substr($html, $pos));
        return $this->blocks;
    }

    /** PHP printed something into the current heading or paragraph: it is not plain text */
    public function dynamic()
    {
        if ($this->capture) $this->capture[4] = true;
    }

    /** The row and the column span where something placed now sits: [row id or null, span or null] */
    public function place()
    {
        $span = null;
        for ($i = count($this->stack) - 1; $i >= 0; $i--) {
            list($tag, $classes, $id) = $this->stack[$i];
            if ($span === null && preg_match('/(?:^|\s)col(?:-(?:xs|sm|md|lg|xl|xxl))?(?:-(\d+))?(?:\s|$)/', $classes, $m)) {
                $span = isset($m[1]) && $m[1] !== "" ? (int) $m[1] : 0;
            }
            if (preg_match('/(?:^|\s)row(?:\s|$)/', $classes)) {
                return array($id, $span ? $span : null);
            }
        }
        return array(null, null);
    }

    protected function text($t)
    {
        if ($this->capture && $t !== "") $this->capture[1] .= $t;
    }

    protected function tag($closing, $tag, $attrs)
    {
        $void = in_array($tag, array("br", "hr", "img", "input", "meta", "link", "col", "source", "wbr"), true);
        $skipped = in_array($tag, array("script", "style", "select", "textarea", "head", "title"), true)
            || $this->paper && in_array($tag, array("header", "footer", "defheader", "deffooter"), true) && substr(rtrim($attrs), -1) !== "/";
        if ($this->paper && !$closing) {
            if (preg_match('/class\s*=\s*["\'][^"\']*\b(?:page-break|break-before|break-after|pagebreak)\b|(?:page-)?break-(?:before|after)\s*:\s*(?:always|page)/i', $attrs) || $tag === "pagebreak") $this->break = true;
            if ($tag === "div" && preg_match('/class\s*=\s*["\'][^"\']*\bpage-(?:header|footer)\b/i', $attrs)) {
                $this->skipDepth++;
                $this->stack[] = array($tag, "", ++$this->ids, true);
                return;
            }
        }
        if (!$closing) {
            if ($skipped && !$void) $this->skipDepth++;
            if ($tag === "br" && $this->capture) $this->capture[1] .= " ";
            if ($tag === "input" && preg_match('/type\s*=\s*["\']?submit/i', $attrs) && preg_match('/value\s*=\s*["\']([^"\']*)["\']/i', $attrs, $m)) {
                $this->blocks[] = array("button", trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, "UTF-8")), null, null);
            }
            if (!$this->capture && !$this->skipDepth && preg_match('/^(h[1-4]|p|label|button)$/', $tag)) {
                list($row, $span) = $this->place();
                $this->capture = array($tag, "", $row, $span, false);
            }
            if (!$void) {
                $classes = preg_match('/class\s*=\s*["\']([^"\']*)["\']/i', $attrs, $m) ? $m[1] : "";
                $this->stack[] = array($tag, $classes, ++$this->ids);
            }
            return;
        }
        if ($skipped && $this->skipDepth > 0) $this->skipDepth--;
        if ($this->capture && $this->capture[0] === $tag) {
            $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($this->capture[1]), ENT_QUOTES | ENT_HTML5, "UTF-8")));
            if ($text !== "" && !$this->capture[4]) {
                $this->blocks[] = array($tag, $text, $this->capture[2], $this->capture[3], $this->broke());
            }
            $this->capture = null;
        }
        // close up to the matching open tag (tolerates unclosed ones)
        for ($i = count($this->stack) - 1; $i >= 0; $i--) {
            if ($this->stack[$i][0] === $tag) {
                if (isset($this->stack[$i][3])) $this->skipDepth--;   // the PDF's header or footer
                array_splice($this->stack, $i);
                break;
            }
        }
    }
}
