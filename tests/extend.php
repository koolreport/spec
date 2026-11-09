<?php
/**
 * Tests for full features: the reviewed process steps, more join types, and extensions
 * registered in PHP. Included by tests/run.php (check(), errorsFor(), hasError(), mutate()).
 */

use koolreport\spec\Explainer;
use koolreport\spec\Expression;
use koolreport\spec\SpecException;
use koolreport\spec\SpecReport;
use koolreport\spec\Validator;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

$people = array(
    array("name" => "  ann ", "joined" => "2024-03-05", "amount" => 120),
    array("name" => "bob", "joined" => "2024-11-20", "amount" => 340),
    array("name" => "cy  ", "joined" => "2025-01-02", "amount" => 75),
);
$runRows = function ($steps, $options = array(), $layout = null) use ($people) {
    $spec = array("data" => array("t" => array("rows" => $people, "steps" => $steps)),
        "layout" => $layout ?: array(array("widget" => "Table", "data" => "t")));
    $report = new SpecReport($spec, $options);
    $report->run();
    return $report->dataStore("t")->data();
};

// Each reviewed step on real rows
$rows = $runRows(array(array("trim" => array("name")), array("textCase" => array("first-cap" => array("name")))));
check("trim + textCase", array_column($rows, "name") === array("Ann", "Bob", "Cy"), json_encode(array_column($rows, "name")));
$rows = $runRows(array(array("copy" => array("original" => "amount")), array("rowNumber" => array("rank" => 1))));
check("copy + rowNumber", array_column($rows, "original") === array(120, 340, 75) && array_column($rows, "rank") === array(1, 2, 3), json_encode($rows));
$rows = $runRows(array(array("dateFormat" => array("joined" => array("from" => "Y-m-d", "to" => "d/m/Y")))));
check("dateFormat", array_column($rows, "joined") === array("05/03/2024", "20/11/2024", "02/01/2025"), json_encode(array_column($rows, "joined")));
$rows = $runRows(array(array("numberBucket" => array("amount" => array("step" => 100)))));
check("numberBucket", array_column($rows, "amount") === array("100 - 200", "300 - 400", "0 - 100"), json_encode(array_column($rows, "amount")));
$rows = $runRows(array(array("aggregate" => array("total" => array("sum", "amount"), "most" => array("max", "amount")))));
check("aggregate", array_column($rows, "total") === array(535, 535, 535) && $rows[0]["most"] == 340, json_encode($rows[0]));
$rows = $runRows(array(array("appendRows" => array(array("name" => "Total", "amount" => 535)))));
check("appendRows", count($rows) === 4 && $rows[3]["name"] === "Total", json_encode($rows));

// Join types (keys chosen so the left/full results do not depend on the core join fix of 2026-11-04)
$joinSpec = function ($type) {
    return array("data" => array(
        "l" => array("rows" => array(array("k" => "A", "x" => 1), array("k" => "B", "x" => 2))),
        "r" => array("rows" => array(array("k" => "B", "y" => 10), array("k" => "C", "y" => 20), array("k" => "C", "y" => 21))),
        "j" => array("join" => array("left" => "l", "right" => "r", "on" => array("k" => "k"), "type" => $type))),
        "layout" => array(array("widget" => "Table", "data" => "j")));
};
foreach (array("inner" => 1, "left" => 2, "right" => 3, "full" => 4) as $type => $expected) {
    $report = new SpecReport($joinSpec($type));
    $report->run();
    check("join $type: $expected rows", $report->dataStore("j")->count() === $expected, $report->dataStore("j")->count());
}
check("join: unknown type rejected", hasError(errorsFor(mutate($joinSpec("inner"), "data.j.join.type", "cross")), "data.j.join.type", "must be one of"));

// Extensions registered in PHP
$ext = array("extensions" => array(
    "steps" => array(
        "duplicate" => "koolreport\\processes\\CopyColumn",
        "over" => function ($settings, $report) {
            return new \koolreport\processes\Filter(array(array("amount", ">", $settings["amount"])));
        },
    ),
    "functions" => array("vat" => function ($amount) { return $amount * 0.1; }),
    "layout" => array("banner" => function ($report, $node) { return "<div class='banner'>" . htmlspecialchars($node["text"]) . " (" . $report->dataStore("t")->count() . ")</div>"; }),
));
$rows = $runRows(array(array("duplicate" => array("copy" => "amount")), array("over" => array("amount" => 100)), array("calculate" => array("tax" => "vat(amount)"))), $ext);
check("extension step (class) + (function) + function in calculate", array_column($rows, "copy") === array(120, 340) && array_column($rows, "tax") == array(12, 34), json_encode($rows));
$spec = array("data" => array("t" => array("rows" => $people)), "layout" => array(
    array("extension" => "banner", "text" => "<Team>"),
    array("widget" => "Table", "data" => "t", "columns" => array("name" => array(), "amount" => array("format" => "number(vat(value), 1)")))));
$report = new SpecReport($spec, $ext);
ob_start(); $report->run()->render(); $html = ob_get_clean();
check("extension layout: its HTML in the page", strpos($html, "<div class='banner'>&lt;Team&gt; (3)</div>") !== false);
check("extension function in a column format", strpos($html, ">12.0<") !== false || strpos($html, " 12.0 ") !== false || preg_match('/>\s*12\.0\s*</', $html), substr($html, strpos($html, "<tbody"), 300));
try {
    $runRows(array(array("bad" => array())), array("extensions" => array("steps" => array("bad" => function () { return "not a process"; }))));
    check("extension step must return a Process", false);
} catch (SpecException $e) {
    check("extension step must return a Process", strpos($e->getMessage(), "must return a koolreport") !== false);
}
$report = new SpecReport(array("data" => array("t" => array("rows" => $people, "steps" => array(array("over" => array("amount" => 100))))),
    "layout" => array(array("widget" => "Table", "data" => "t"))), $ext + array("explain" => true));
$report->run();
check("lineage counts extension steps", $report->lineage()["t"]["steps"][0]["rows"] === 2);

// Validation: names a spec may use, and what registrations may not do
$base = array("data" => array("t" => array("rows" => $people)), "layout" => array(array("widget" => "Table", "data" => "t")));
$withStep = mutate($base, "data.t.steps", array(array("over" => array("amount" => 1))));
check("unregistered step: says it can be registered", hasError(errorsFor($withStep), "data.t.steps[0].over", "registered in PHP"));
check("registered step: valid", errorsFor($withStep, $ext) === array(), implode(" | ", errorsFor($withStep, $ext)));
check("registered step: valid in strict mode too", !hasError(errorsFor(mutate($withStep, "data.t", array("rows" => $people, "steps" => array(array("over" => array("amount" => 1))))), $ext + array("strict" => true)), "data.t.steps", ""));
$withFn = mutate($base, "data.t.steps", array(array("calculate" => array("tax" => "vat(amount)"))));
check("unregistered function rejected", hasError(errorsFor($withFn), "data.t.steps[0].calculate.tax", "unknown function"));
check("registered function: valid", errorsFor($withFn, $ext) === array());
$php = mutate($base, "data.t.steps", array(array("calculate" => array("x" => "system('id')"))));
check("a PHP function name is not callable from a spec", hasError(errorsFor($php, $ext), "data.t.steps[0].calculate.x", "unknown function"));
check("an unbound registered name evaluates to nothing", Expression::evaluate(Expression::parse("system('id')", array("system")), array()) === null);
foreach (array(
    array("a step may not reuse a built-in name", array("steps" => array("filter" => "koolreport\\processes\\Filter")), "options.extensions.steps.filter", "built in"),
    array("a function may not reuse a built-in name", array("functions" => array("Round" => "round")), "options.extensions.functions.Round", "built in"),
    array("a step class must be a Process", array("steps" => array("x" => "koolreport\\core\\Utility")), "options.extensions.steps.x", "Process"),
    array("a function must be callable", array("functions" => array("f" => "no_such_function_here")), "options.extensions.functions.f", "function"),
    array("a name must be writable in a spec", array("layout" => array("my-box" => function () {})), "options.extensions.layout.my-box", "letters"),
) as $c) {
    check("rejects: " . $c[0], hasError(errorsFor($base, array("extensions" => $c[1])), $c[2], $c[3]), implode(" | ", errorsFor($base, array("extensions" => $c[1]))));
}
check("layout extension must be registered", hasError(errorsFor(mutate($base, "layout.0", array("extension" => "banner"))), "layout[0].extension", "registered"));

// Shapes of the reviewed steps
foreach (array(
    array("copy", array("a" => 1), "column name"), array("rowNumber", array("rank" => "one"), "first number"),
    array("textCase", array("shout" => "name"), "one of"), array("trim", "name", "list of column"),
    array("dateFormat", array("d" => array("from" => "Y-m-d")), "date format"), array("numberBucket", array("amount" => array("size" => 10)), "step"),
    array("aggregate", array("t" => array("median", "amount")), "[aggregate, column]"), array("appendRows", array("x"), "object"),
) as $c) {
    $errors = errorsFor(mutate($base, "data.t.steps", array(array($c[0] => $c[1]))));
    check("rejects bad $c[0]", hasError($errors, "data.t.steps[0]." . $c[0], $c[2]), implode(" | ", $errors));
}

// The explanation names the new steps and the extensions
$e = new Explainer(array());
foreach (array(
    array("copy", array("original" => "amount"), "adds original as a copy of amount"),
    array("rowNumber", array("rank" => 1), "adds rank = the row number, starting at 1"),
    array("textCase", array("upper" => array("code")), "writes code in upper case"),
    array("trim", array("name"), "removes spaces around the values of name"),
    array("dateFormat", array("joined" => "d/m/Y"), "shows dates: joined as d/m/Y"),
    array("numberBucket", array("amount" => array("step" => 100)), "amount is put into steps of 100"),
    array("aggregate", array("total" => array("sum", "amount")), "adds total = the total of amount over all rows"),
    array("appendRows", array(array("a" => 1)), "adds 1 row(s) written in the spec"),
    array("over", array("amount" => 100), "over, a step defined by the developer in PHP, with {\"amount\":100}"),
) as $c) {
    $text = $e->describeStep($c[0], $c[1]);
    check("explain $c[0]", $text === $c[2], $text);
}
check("explain layout extension", $e->describeNode(array("extension" => "banner")) === "the section banner, defined by the developer in PHP");

// Data sources added by the report's settings or traits (as koolreport\laravel\Friendship adds the app's connections)
trait AddsAppConnection
{
    public function __constructAddsAppConnection()
    {
        $this->reportSettings["dataSources"]["app_db"] = array("class" => "\\koolreport\\datasources\\ArrayDataSource", "dataFormat" => "associate",
            "data" => array(array("city" => "Paris", "n" => 2), array("city" => "Lyon", "n" => 1)));
    }
}
class AppSpecReport extends SpecReport
{
    use AddsAppConnection;
}
$appSpec = array(
    "params" => array("city" => array("type" => "string", "label" => "City", "options" => array("data" => "cities", "value" => "city"), "allowAll" => true, "default" => "all")),
    "data" => array("cities" => array("source" => "app_db"), "all" => array("source" => "app_db", "steps" => array(array("filter" => array(array("city", "=", "@city")))))),
    "layout" => array(array("widget" => "Table", "data" => "all")),
);
$report = new AppSpecReport($appSpec, array("params" => array("city" => "Lyon")));
$report->run();
check("trait sources: a spec uses a source the report's trait added", $report->dataStore("all")->count() === 1 && $report->getSpecParams()->values()["city"] === "Lyon");
check("trait sources: choices from it (computed by a sub-report of the same class)", count($report->getSpecParams()->choices("city")) === 2);
try {
    new AppSpecReport(mutate($appSpec, "data.all.source", "nope"));
    check("trait sources: an unknown source is still an error", false);
} catch (\koolreport\spec\SpecException $e) {
    check("trait sources: an unknown source is still an error", strpos($e->getMessage(), "data.all.source: unknown data source \"nope\"; configured: app_db") !== false, $e->getMessage());
}
try {
    new SpecReport($appSpec);
    check("trait sources: without the trait the source is unknown", false);
} catch (\koolreport\spec\SpecException $e) {
    check("trait sources: without the trait the source is unknown", strpos($e->getMessage(), "unknown data source \"app_db\"") !== false);
}
