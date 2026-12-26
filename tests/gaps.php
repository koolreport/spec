<?php
/**
 * What the business dashboards needed (1.1): {param} in widget titles, the expression functions daysBetween() and
 * today(), calculated text columns typed as text, PivotTable headerMap in strict mode, and (koolreport/core) the
 * minus sign before a number's prefix. Included by tests/run.php (after eject.php, for roundTrip()).
 */
use koolreport\spec\Expression;
use koolreport\spec\SpecReport;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

$orders = array(
    array("customer" => "Atelier", "ordered" => "2026-12-01", "shipped" => "2026-12-11", "amount" => 1200, "cost" => 1500),
    array("customer" => "Baane", "ordered" => "2026-11-30 18:00:00", "shipped" => "2026-12-01 08:00:00", "amount" => 900, "cost" => 400),
    array("customer" => "Corrida", "ordered" => "2026-12-20", "shipped" => null, "amount" => 300, "cost" => 100),
);

// ---------------------------------------------------------------- S1 {param} in widget titles

$titled = function ($title, $value) use ($orders) {
    $spec = array("version" => 1,
        "params" => array("who" => array("type" => "string", "default" => "")),
        "data" => array("d" => array("rows" => $orders)),
        "layout" => array(
            array("widget" => "google.ColumnChart", "data" => "d", "title" => $title, "columns" => array("customer", "amount")),
            array("widget" => "Card", "data" => "d", "value" => "amount", "title" => $title),
        ));
    $report = new SpecReport($spec, array("params" => array("who" => $value)));
    $report->run();
    return $report->render(true);
};
$html = $titled("Sales for {who}", "Atelier");
check("title: a chart title gets the param's value", strpos($html, '"title":"Sales for Atelier"') !== false);
check("title: a Card title gets the param's value", preg_match('/card-title[^>]*>\s*Sales for Atelier/', $html) === 1);
$html = $titled("Sales for {who}", "<b>x</b>");
check("title: a param value in a Card title is HTML-escaped", strpos($html, "Sales for &lt;b&gt;x&lt;/b&gt;") !== false && strpos($html, "<b>x</b>") === false);
check("title: a param value in a chart title stays text", strpos($html, '"title":"Sales for <b>x<\/b>"') !== false
    || strpos($html, '"title":"Sales for <b>x<\/b>"') !== false);
check("title: an unknown {name} is left as written", strpos($titled("Sales {nope}", "A"), '"title":"Sales {nope}"') !== false);
$titledFiles = \koolreport\spec\Ejector::eject(array("version" => 1,
    "params" => array("who" => array("type" => "string", "default" => "Baane")),
    "data" => array("d" => array("rows" => $orders)),
    "layout" => array(array("widget" => "Card", "data" => "d", "value" => "amount", "title" => "For {who}"))), "TitledReport");
check("title: eject writes the param into the title, escaped for a Card",
    strpos($titledFiles["TitledReport.view.php"], "\"title\" => \"For \" . htmlspecialchars((string)\$this->params[\"who\"], ENT_QUOTES, \"UTF-8\"),") !== false,
    $titledFiles["TitledReport.view.php"]);

// ---------------------------------------------------------------- S2 daysBetween() and today()

$f = Expression::compile("daysBetween(ordered, shipped)");
check("daysBetween: whole days", $f($orders[0]) === 10);
check("daysBetween: times of day are ignored", $f($orders[1]) === 1);
check("daysBetween: null when a date is missing", $f($orders[2]) === null);
check("daysBetween: negative when to is earlier", Expression::daysBetween("2026-03-30", "2026-03-01") === -29);
check("daysBetween: across a daylight saving change", Expression::daysBetween("2026-03-01", "2026-04-01") === 31);
check("daysBetween: two arguments", (function () {
    try {
        Expression::parse("daysBetween(ordered)");
        return false;
    } catch (\koolreport\spec\SpecException $e) {
        return true;
    }
})());
$aged = array("version" => 1, "data" => array("d" => array("rows" => $orders, "steps" => array(
    array("calculate" => array("age" => "daysBetween(ordered, today())", "late" => "daysBetween(ordered, coalesce(shipped, today())) > 7"))))),
    "layout" => array(array("widget" => "Table", "data" => "d")));
$report = new SpecReport($aged, array("today" => "2026-12-31"));
$report->run();
$rows = $report->dataStore("d")->data();
check("today: the report's today option", $rows[0]["age"] === 30 && $rows[2]["age"] === 11, json_encode($rows));
check("today: with coalesce for open orders", $rows[2]["late"] === true && $rows[1]["late"] === false);
check("today: without a report, the date today", Expression::compile("today()")(array()) === date("Y-m-d"));
roundTrip("daysBetween and today", $aged, array("today" => "2026-12-31"), array(array()));
$code = \koolreport\spec\Ejector::eject($aged, "AgedReport", array("today" => "2026-12-31"));
check("today: eject writes the fixed today", strpos($code["AgedReport.php"], '"2026-12-31"') !== false);

// ---------------------------------------------------------------- S3 calculated text columns

$typed = array("version" => 1, "data" => array("d" => array("rows" => $orders, "steps" => array(
    array("calculate" => array(
        "label" => "customer & ' (' & ordered & ')'", "band" => "if(amount > 1000, 'Large', 'Small')",
        "month" => "date(ordered, 'Y-m')", "margin" => "amount - cost", "loud" => "upper(customer)",
        "first" => "coalesce(shipped, 'open')", "copy" => "customer"))))),
    "layout" => array(array("widget" => "Table", "data" => "d")));
$report = new SpecReport($typed);
$report->run();
$meta = $report->dataStore("d")->meta();
$types = array();
foreach (array("label", "band", "month", "margin", "loud", "first", "copy") as $c) {
    $types[$c] = $meta["columns"][$c]["type"];
}
check("calculate: text expressions give text columns", $types === array("label" => "string", "band" => "string", "month" => "string",
    "margin" => "number", "loud" => "string", "first" => "string", "copy" => "number"), json_encode($types));
$html = $report->render(true);
check("calculate: a text column is not formatted as a number", strpos($html, "Large") !== false && strpos($html, "Atelier (2026-12-01)") !== false);
roundTrip("calculated text columns", $typed, array(), array(array()));
$code = \koolreport\spec\Ejector::eject($typed, "TypedReport");
check("calculate: eject types a text column", strpos($code["TypedReport.php"], "\"band\" => array(\"exp\" => function") !== false
    && strpos($code["TypedReport.php"], "\"type\" => \"string\")") !== false);
check("resultType: a registered function or a column is unknown", Expression::resultType(Expression::parse("x")) === null
    && Expression::resultType(Expression::parse("round(x)")) === "number");

// ---------------------------------------------------------------- S5 PivotTable headerMap in strict mode

$pivot = function ($headerMap) use ($orders) {
    return array("version" => 1, "data" => array("p" => array("rows" => $orders, "steps" => array(
        array("pivot" => array("rows" => array("customer"), "aggregates" => array("sum" => array("amount"))))))),
        "layout" => array(array("widget" => "PivotTable", "data" => "p", "headerMap" => $headerMap)));
};
$errors = errorsFor($pivot(array("amount - sum" => "Revenue")), array("strict" => true));
check("headerMap: an object of text is allowed in strict mode", !$errors, implode("; ", $errors));
check("headerMap: HTML is refused", hasError(errorsFor($pivot(array("amount - sum" => "<b>Revenue</b>")), array("strict" => true)), "layout[0].headerMap", "HTML"));
check("headerMap: a list is refused", hasError(errorsFor($pivot(array("Revenue")), array("strict" => true)), "layout[0].headerMap", "object of text"));
check("headerMap: code is refused", hasError(errorsFor($pivot(array("amount - sum" => "function(v){return v}")), array("strict" => true)), "layout[0].headerMap", "JavaScript"));
$report = new SpecReport($pivot(array("amount - sum" => "Revenue")), array("strict" => true));
$report->run();
$html = $report->render(true);
check("headerMap: the pivot header reads as mapped", preg_match("/pivot-data-field-content'>\\s*Revenue\\s*</", $html) === 1);

// ---------------------------------------------------------------- a PivotTable's measures and dimensions are those of its step

$shown = function ($settings, $aggregates = array("sum" => array("amount"), "count" => "amount, customer")) use ($orders) {
    return array("version" => 1, "params" => array("dim" => array("type" => "string", "default" => "customer")),
        "data" => array("p" => array("rows" => $orders, "steps" => array(array("pivot" => array("rows" => array("customer"), "aggregates" => $aggregates))))),
        "layout" => array(array("row" => array(array("widget" => "PivotTable", "data" => "p") + $settings))));
};
foreach (array("amount - sum", "amount - count", "customer - count") as $name) {
    $errors = errorsFor($shown(array("measures" => array($name), "rowDimension" => "row", "columnDimension" => "column")), array("strict" => true));
    check("pivot: the measure $name is there", !$errors, implode("; ", $errors));
}
foreach (array("@dim", "amuont - sum", "amount", "customer - sum") as $name) {
    check("pivot: no measure $name", hasError(errorsFor($shown(array("measures" => array("amount - sum", $name)))), "layout[0].row[0].measures[1]",
        "there is no measure \"$name\"; the pivot step of \"p\" makes: amount - sum, amount - count, customer - count"));
}
check("pivot: a measure with settings is found by its name", !errorsFor($shown(array("measures" => array("amount - sum" => array("prefix" => "$"))))));
check("pivot: and refused by its name", hasError(errorsFor($shown(array("measures" => array("x - sum" => array("prefix" => "$"))))), "layout[0].row[0].measures.x - sum", "there is no measure"));
foreach (array("rowDimension", "columnDimension") as $key) {
    foreach (array("@dim", "customer") as $name) {
        check("pivot: $key is no column ($name)", hasError(errorsFor($shown(array($key => $name))), "layout[0].row[0].$key", "must be \"row\" or \"column\""));
    }
}
$sheet = $shown(array());
$sheet["exports"] = array("x" => array("type" => "xlsx", "sheets" => array(array("name" => "A", "layout" => array(array("widget" => "PivotTable", "data" => "p", "measures" => array("@dim")))))));
check("pivot: the same on an Excel sheet", hasError(errorsFor($sheet), "exports.x.sheets[0].layout[0].measures[0]", "there is no measure"));

// ---------------------------------------------------------------- S4 (core) the minus sign before the prefix

$money = array("type" => "number", "prefix" => "$", "decimals" => 0);
// koolreport/core 6.8.2 writes the minus sign first; spec still runs on 6.8.1 (KoolReport Pro 6.8.2 pins it)
$minusFirst = \koolreport\core\Utility::format(-1, $money) === "-$1";
if ($minusFirst) {
    check("format: -\$1,234", \koolreport\core\Utility::format(-1234, $money) === "-$1,234");
} else {
    echo "     (koolreport/core before 6.8.2: the minus-sign-first checks are skipped)\n";
}
check("format: a negative that rounds to zero has no sign", \koolreport\core\Utility::format(-0.4, $money) === "$0");
check("format: positives unchanged", \koolreport\core\Utility::format(1234.5, $money) === "$1,235");
$report = new SpecReport(array("version" => 1, "data" => array("d" => array("rows" => $orders, "steps" => array(
    array("calculate" => array("margin" => "amount - cost"))))),
    "layout" => array(array("widget" => "Table", "data" => "d", "columns" => array("customer", "margin" => array("prefix" => "$"))))));
$report->run();
if ($minusFirst) check("format: a Table shows -\$300", strpos($report->render(true), "-$300") !== false);
