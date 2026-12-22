<?php
/**
 * Tests for koolreport/spec that need no database: expressions, params, the input form and validation.
 *
 *   php tests/run.php [path/to/vendor/autoload.php]
 *
 * The autoloader must provide koolreport/core (and, for the widget checks, the packages used).
 */

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

$autoload = isset($argv[1]) ? $argv[1] : __DIR__ . "/../vendor/autoload.php";
require $autoload;
require_once __DIR__ . "/../autoload-dev.php";

use koolreport\spec\Expression;
use koolreport\spec\SpecException;
use koolreport\spec\Validator;

$failed = 0;
function check($label, $ok, $detail = "")
{
    global $failed;
    if (!$ok) {
        $failed++;
    }
    printf("%-4s %s%s\n", $ok ? "ok" : "FAIL", $label, $ok || $detail === "" ? "" : "  -> $detail");
}
function errorsFor($spec, $options = array())
{
    $paths = array();
    foreach (Validator::validate($spec, $options) as $e) {
        $paths[] = $e["path"] . ": " . $e["message"];
    }
    return $paths;
}
function hasError($errors, $pathPrefix, $words)
{
    foreach ($errors as $e) {
        if (strpos($e, $pathPrefix) === 0 && stripos($e, $words) !== false) {
            return true;
        }
    }
    return false;
}

$options = array(
    "dataSources" => array("shop" => array(), "csv" => array()),
    "datasets" => array("sales_by_line" => array("source" => "shop", "query" => "SELECT 1", "defaults" => array(":year" => 2004))),
);
$valid = array(
    "version" => 0,
    "params" => array("year" => array("type" => "integer", "default" => 2004)),
    "data" => array(
        "sales" => array("source" => "shop", "query" => "SELECT line, amount FROM sales WHERE year = :year", "params" => array(":year" => "@year"),
            "steps" => array(array("group" => array("by" => "line", "sum" => array("amount"))), array("sort" => array("amount" => "desc")), array("limit" => 5))),
        "lines" => array("dataset" => "sales_by_line", "params" => array(":year" => "@year")),
        "targets" => array("rows" => array(array("line" => "A", "target" => 10))),
        "both" => array("join" => array("left" => "targets", "right" => "sales", "on" => array("line" => "line"))),
    ),
    "layout" => array(
        array("heading" => "Sales"),
        array("widget" => "google.ColumnChart", "data" => "sales", "columns" => array("line" => array(), "amount" => array("type" => "number", "format" => "'$' & number(value, 2)"))),
        array("widget" => "Table", "data" => "both"),
        array("widget" => "Card", "data" => "sales", "title" => "Top", "value" => "amount"),
    ),
);
check("a valid spec has no errors", errorsFor($valid, $options) === array(), implode(" | ", errorsFor($valid, $options)));

// Each mistake is reported at its path, with what to do instead.
// mutate() sets one value at a dotted path (numeric parts are list indexes).
function mutate($spec, $path, $value)
{
    $ref = &$spec;
    foreach (explode(".", $path) as $key) {
        $ref = &$ref[$key];
    }
    $ref = $value;
    return $spec;
}
$noLayoutKey = $valid;
$noLayoutKey["widgets"] = array();
$cases = array(
    array("unknown top-level key", $noLayoutKey, "widgets", "unknown key"),
    array("unknown data source", mutate($valid, "data.sales.source", "nope"), "data.sales.source", "unknown data source"),
    array("unknown dataset", mutate($valid, "data.lines.dataset", "nope"), "data.lines.dataset", "unknown dataset"),
    array("undeclared @param", mutate($valid, "data.sales.params.:year", "@yr"), "data.sales.params.:year", "not declared"),
    array("unknown step", mutate($valid, "data.sales.steps", array(array("cast" => array()))), "data.sales.steps[0].cast", "unknown step"),
    array("group without aggregate", mutate($valid, "data.sales.steps", array(array("group" => array("by" => "line")))), "data.sales.steps[0].group", "aggregate"),
    array("bad filter operator", mutate($valid, "data.sales.steps", array(array("filter" => array(array("a", "~", 1))))), "data.sales.steps[0].filter[0]", "operators"),
    array("between with the ends as one list", mutate($valid, "data.sales.steps", array(array("filter" => array(array("d", "between", array("2004-01-01", "2004-12-31")))))), "data.sales.steps[0].filter[0]", "two ends"),
    array("between with one end", mutate($valid, "data.sales.steps", array(array("filter" => array(array("amount", "notBetween", 10))))), "data.sales.steps[0].filter[0]", "two ends"),
    array("between with a param that is not a range", mutate($valid, "data.sales.steps", array(array("filter" => array(array("amount", "between", "@year"))))), "data.sales.steps[0].filter[0]", "two ends"),
    array("numberRange with operators", mutate($valid, "data.sales.steps", array(array("numberRange" => array("amount" => array("low" => array("<", 50)))))), "data.sales.steps[0].numberRange.amount.low", "[from, to]"),
    array("bad expression", mutate($valid, "data.sales.steps", array(array("calculate" => array("x" => "price *")))), "data.sales.steps[0].calculate.x", "unexpected end"),
    array("expression calling PHP", mutate($valid, "data.sales.steps", array(array("calculate" => array("x" => "system('id')")))), "data.sales.steps[0].calculate.x", "unknown function"),
    array("join to a missing store", mutate($valid, "data.both.join.right", "nope"), "data.both.join.right", "another data store"),
    array("invented widget namespace", mutate($valid, "layout.1.widget", "googlecharts.PieChart"), "layout[1].widget", "unknown widget"),
    array("widget not installed", mutate($valid, "layout.1.widget", "google.PieChartz"), "layout[1].widget", "not an installed"),
    array("widget on a missing store", mutate($valid, "layout.2.data", "nope"), "layout[2].data", "must name a data store"),
    array("formatValue string", mutate($valid, "layout.1.columns.amount.formatValue", "@value*2"), "layout[1].columns.amount.formatValue", "not allowed"),
);
foreach ($cases as $c) {
    $errors = errorsFor($c[1], $options);
    check("rejects: " . $c[0], hasError($errors, $c[2], $c[3]), implode(" | ", $errors));
}

// Join cycles.
$cyclic = $valid;
$cyclic["data"]["a"] = array("join" => array("left" => "b", "right" => "sales", "on" => array("x" => "x")));
$cyclic["data"]["b"] = array("join" => array("left" => "a", "right" => "sales", "on" => array("x" => "x")));
check("rejects: join cycle", hasError(errorsFor($cyclic, $options), "data.", "cycle"));

// Strict mode: datasets, rows and joins only; no JavaScript anywhere.
$strict = $options + array("strict" => true);
$errors = errorsFor($valid, $strict);
check("strict: rejects a direct source/query", hasError($errors, "data.sales.source", "strict mode"), implode(" | ", $errors));
check("strict: allows datasets, rows and joins", !hasError($errors, "data.lines", "") && !hasError($errors, "data.targets", "") && !hasError($errors, "data.both", ""), implode(" | ", $errors));
$js = $valid;
unset($js["data"]["sales"], $js["data"]["both"]);
$js["layout"] = array(array("widget" => "google.ColumnChart", "data" => "lines", "options" => array("tooltip" => array("formatter" => "function(){ fetch('//x') }"))));
check("strict: rejects JavaScript in options", hasError(errorsFor($js, $strict), "layout[0].options.tooltip.formatter", "JavaScript"));
$js["layout"][0]["options"] = array();
$js["layout"][0]["clientEvents"] = array("itemSelect" => "x");
check("strict: rejects clientEvents", hasError(errorsFor($js, $strict), "layout[0].clientEvents", "strict"));

// Not JSON at all.
try {
    \koolreport\spec\SpecReport::load("{not json");
    check("load: rejects invalid JSON", false);
} catch (SpecException $e) {
    check("load: rejects invalid JSON", strpos($e->getMessage(), "not valid JSON") !== false);
}

// Params: relative dates, request values, references.
require __DIR__ . "/params.php";

// The input form and options from data.
require __DIR__ . "/form.php";

// Notes, about.request, the explanation and the "how was this computed" panel.
require __DIR__ . "/explain.php";

// Reviewed process steps, join types and extensions registered in PHP.
require __DIR__ . "/extend.php";

// Ejecting a spec to KoolReport PHP, round-trip checked.
require __DIR__ . "/eject.php";

// Ejector::import: the spec block of an ejected report read back
require __DIR__ . "/import.php";

// Conditional layout, drill-down and breadcrumbs.
require __DIR__ . "/drill.php";

// Export: links, CSV, Excel, only what the page offers, ejected.
require __DIR__ . "/export.php";
require __DIR__ . "/print.php";
require __DIR__ . "/excel.php";
require __DIR__ . "/files.php";

// The inputs as JSON Schema, for assistants.
require __DIR__ . "/inputs.php";

// Bugs found in the 2026-11-06 review.
require __DIR__ . "/fixes.php";

// The boundary for specs from untrusted authors: fixed dataset values, strict mode.
require __DIR__ . "/strict.php";

// The catalog for editors and assistants: datasets, their columns, the columns after each step.
require __DIR__ . "/catalog.php";

// Data for editors: "x-" keys, ignored by the runtime.
require __DIR__ . "/editor.php";

// The 1.0 additions for the playground's samples: new steps, cube without row or column, strict widget settings.
require __DIR__ . "/additions.php";

// What the business dashboards needed: titles with {param}, daysBetween/today, text columns, headerMap.
require __DIR__ . "/gaps.php";

// A store that takes its rows from another store.
require __DIR__ . "/from.php";

// The columns of each store step by step, and the mistakes they show.
require __DIR__ . "/columns.php";
require __DIR__ . "/limits.php";

// The JSON Schema lists the same names as the code.
require __DIR__ . "/schema.php";

// Converting a report written in PHP into a spec (needs nikic/php-parser).
require __DIR__ . "/convert.php";

// Test scripts never run on a web request; Packagist downloads leave tests/ out.
require __DIR__ . "/web.php";

echo $failed ? "\n$failed FAILED\n" : "\nall passed\n";
exit($failed ? 1 : 0);
