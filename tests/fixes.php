<?php
/**
 * Tests for bugs found in the 2026-11-06 review. Included by tests/run.php after export.php (check(),
 * errorsFor(), hasError(), roundTrip()).
 */

use koolreport\spec\Ejector;
use koolreport\spec\Explainer;
use koolreport\spec\Form;
use koolreport\spec\SpecReport;
use koolreport\spec\Validator;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

$rowsOf = function ($spec, $params = array(), $store = "t") {
    $report = new SpecReport($spec, array("params" => $params));
    $report->run();
    return array_column($report->dataStore($store)->data(), "a");
};

// A param only as the upper bound of a filter is filled in, at runtime and in ejected code
$upper = array(
    "params" => array("max" => array("type" => "integer", "allowAll" => true, "default" => 15)),
    "data" => array("t" => array("rows" => array(array("a" => 5), array("a" => 10), array("a" => 20)),
        "steps" => array(array("filter" => array(array("a", "between", 0, "@max")))))),
    "layout" => array(array("widget" => "Table", "data" => "t")),
);
check("filter: a param only as the upper bound is used", $rowsOf($upper) === array(5, 10), json_encode($rowsOf($upper)));
check("filter: that condition is left out when the param is All", $rowsOf($upper, array("max" => "all")) === array(5, 10, 20), json_encode($rowsOf($upper, array("max" => "all"))));
roundTrip("upper bound param", $upper, array(), array(array(), array("max" => "7"), array("max" => "all")));
check("explain: a condition with a param only as its upper bound is left out on All",
    strpos(Explainer::explain($upper), "left out when max is All or empty") !== false, Explainer::explain($upper));

// A date range that allows All: the filter is left out on All, also in ejected code
$range = array(
    "params" => array("p" => array("type" => "dateRange", "allowAll" => true, "default" => "all")),
    "data" => array("t" => array("rows" => array(array("a" => 1, "d" => "2024-01-01"), array("a" => 2, "d" => "2024-06-01")),
        "steps" => array(array("filter" => array(array("d", "between", "@p")))))),
    "layout" => array(array("widget" => "Table", "data" => "t")),
);
check("dateRange with All: no filter at runtime", $rowsOf($range) === array(1, 2), json_encode($rowsOf($range)));
$files = roundTrip("dateRange with All", $range, array(), array(array(), array("p" => array("2024-05-01", "2024-12-31")), array("p" => "all")));
check("eject: the default All is written as All, not as a relative date", strpos($files["Ejected" . $GLOBALS["ejected"] . ".php"], "\"all\" in the spec, as of") === false);
check("explain: a dateRange filter that allows All says it is left out on All",
    strpos(Explainer::explain($range), "left out when p is All or empty") !== false, Explainer::explain($range));

// notBetween on a date range is explained as outside
$outside = $range;
$outside["params"]["p"] = array("type" => "dateRange", "default" => "2024-01-01..2024-03-31");
$outside["data"]["t"]["steps"][0]["filter"][0][1] = "notBetween";
check("explain: notBetween is outside the range", strpos(Explainer::explain($outside), "d is outside p") !== false, Explainer::explain($outside));

// An empty binding key is a validation error, not a PHP warning
$warnings = array();
set_error_handler(function ($no, $message) use (&$warnings) {
    $warnings[] = $message;
    return true;
});
$errors = errorsFor(array("params" => array("y" => array("type" => "integer", "default" => 1)),
    "data" => array("t" => array("source" => "db", "query" => "SELECT 1", "params" => array("" => "@y"))),
    "layout" => array(array("widget" => "Table", "data" => "t"))));
restore_error_handler();
check("bindings: an empty key is an error", hasError($errors, "data.t.params", "name"), json_encode($errors));
check("bindings: and no PHP warning", $warnings === array(), json_encode($warnings));

// The date picker's limits follow weekStart, as the report's own check does
$week = array(
    "params" => array("d" => array("type" => "date", "label" => "Day", "min" => "start of current week", "default" => "today")),
    "data" => array("t" => array("rows" => array(array("a" => 1)))),
    "layout" => array(array("form" => array("d")), array("widget" => "Table", "data" => "t")),
);
Form::$proInputs = false;
foreach (array("monday" => "2024-05-13", "sunday" => "2024-05-12") as $start => $day) {
    $report = new SpecReport($week, array("today" => "2024-05-15", "weekStart" => $start));
    ob_start();
    $report->run()->render();
    $html = ob_get_clean();
    check("form: the picker's min follows weekStart $start", strpos($html, "min=\"$day\"") !== false);
}

// Export columns: those of the widget shown with the export node (same "when"), else of the first widget of the
// store; the same at runtime and when ejected
$export = array(
    "params" => array("level" => array("type" => "string", "allowAll" => true, "default" => "all")),
    "data" => array("t" => array("rows" => array(array("a" => 1, "b" => 2)))),
    "layout" => array(
        array("widget" => "Table", "data" => "t", "when" => array("level" => "set"), "columns" => array("a" => array("label" => "First"))),
        array("widget" => "Table", "data" => "t", "columns" => array("b" => array("label" => "Second"))),
        array("export" => array("csv"), "data" => "t"),
    ),
);
$report = new SpecReport($export);
$report->run();
$csv = $report->exportFile("csv", "t");
check("export: the columns of the widget shown with the export node", strpos($csv["content"], "Second") !== false && strpos($csv["content"], "First") === false, $csv["content"]);
$_GET = array("level" => "x");
$report = new SpecReport($export, array("params" => array("level" => "x")));
$report->run();
$csv = $report->exportFile("csv", "t");
check("export: the same columns when another widget of the store is shown too", strpos($csv["content"], "Second") !== false, $csv["content"]);
$_GET = array();
preg_match('/\$shown = .*;/', implode("", Ejector::eject($export, "ExportCols")), $shown);
check("eject: the same columns", isset($shown[0]) && strpos($shown[0], "\"Second\"") !== false && strpos($shown[0], "\"First\"") === false, isset($shown[0]) ? $shown[0] : "");
