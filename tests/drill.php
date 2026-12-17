<?php
/**
 * Tests for conditional layout ("when"), drill-down and breadcrumbs. Included by tests/run.php
 * after eject.php (check(), errorsFor(), hasError(), mutate(), roundTrip()).
 */

use koolreport\spec\Explainer;
use koolreport\spec\SpecReport;
use koolreport\spec\Validator;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

$orders = array(
    array("id" => 1, "year" => 2003, "month" => 1, "amount" => 100), array("id" => 2, "year" => 2003, "month" => 2, "amount" => 50),
    array("id" => 3, "year" => 2004, "month" => 1, "amount" => 70), array("id" => 4, "year" => 2004, "month" => 3, "amount" => 30),
    array("id" => 5, "year" => 2004, "month" => 3, "amount" => 20), array("id" => 6, "year" => 2005, "month" => 2, "amount" => 90),
);
$drillSpec = array(
    "title" => "Sales",
    "params" => array(
        "year" => array("type" => "integer", "allowAll" => true, "default" => "all"),
        "month" => array("type" => "integer", "allowAll" => true, "default" => "all"),
    ),
    "data" => array(
        "byYear" => array("rows" => $orders, "steps" => array(array("group" => array("by" => "year", "sum" => array("amount"))), array("sort" => array("year" => "asc")))),
        "byMonth" => array("rows" => $orders, "steps" => array(array("filter" => array(array("year", "=", "@year"))),
            array("group" => array("by" => "month", "sum" => array("amount"))), array("sort" => array("month" => "asc")))),
        "list" => array("rows" => $orders, "steps" => array(array("filter" => array(array("year", "=", "@year"), array("month", "=", "@month"))))),
    ),
    "layout" => array(
        array("breadcrumb" => array("year", "month"), "root" => "All years"),
        array("widget" => "Table", "data" => "byYear", "when" => array("year" => "unset"), "drill" => array("set" => array("year" => "year"), "clear" => array("month"))),
        array("widget" => "google.ColumnChart", "data" => "byMonth", "when" => array("year" => "set", "month" => "unset"), "drill" => array("set" => array("month" => "month")),
            "columns" => array("month" => array("type" => "string"), "amount" => array("type" => "number"))),
        array("widget" => "Table", "data" => "list", "when" => array("month" => "set")),
        array("text" => "Big year", "when" => array("year" => array(2004, 2005))),
    ),
);
check("drill spec: valid", Validator::check($drillSpec) === array("errors" => array(), "warnings" => array()), json_encode(Validator::check($drillSpec)));
$page = function ($query) use ($drillSpec) {
    $report = new SpecReport($drillSpec, array("params" => $query, "request" => $query));
    ob_start();
    $report->run()->render();
    return ob_get_clean();
};

$html = $page(array());
check("level 1: the year table, no month chart, no order list", strpos($html, "koolreport/widgets/koolphp/Table") !== false && strpos($html, "google/ColumnChart") === false
    && strpos($html, "Big year") === false);
check("level 1: drill script and a rowClick handler with each row's year, in data order", strpos($html, "function koolreportSpecDrill(set, clear)") !== false
    && strpos($html, '.on("rowClick",function (params) { if (params.rowIndex == null) { return; } koolreportSpecDrill([{"year":2003},{"year":2004},{"year":2005}][params.rowIndex], ["month"]); })') !== false,
    substr($html, strpos($html, "rowClick") - 20, 260));
check("level 1: breadcrumb is the root only", strpos($html, "<nav class=\"koolreport-spec-breadcrumb\"><span>All years</span></nav>") !== false);

$html = $page(array("year" => "2004"));
check("level 2: the month chart for 2004 with a select handler", strpos($html, "google/ColumnChart") !== false && strpos($html, "koolreport/widgets/koolphp/Table") === false
    && strpos($html, '[{"month":1},{"month":3}][params.selectedRowIndex], []') !== false);
check("level 2: breadcrumb links back to the top", strpos($html, "<a href=\"?\">All years</a> › <span>year: 2004</span>") !== false, substr($html, strpos($html, "<nav"), 200));
check("when: a value in a list", strpos($html, "<p>Big year</p>") !== false);

$html = $page(array("year" => "2004", "month" => "3"));
check("level 3: the orders of March 2004 only", strpos($html, "google/ColumnChart") === false && preg_match_all('/<tr ri=/', $html) === 2, substr_count($html, "<tr ri="));
check("level 3: breadcrumb keeps the year, clears the month", strpos($html, "<a href=\"?\">All years</a> › <a href=\"?year=2004\">year: 2004</a> › <span>month: 3</span>") !== false,
    substr($html, strpos($html, "<nav"), 260));

// Data in the handler cannot end the script
$xss = mutate($drillSpec, "data.byYear", array("rows" => array(array("year" => "</script><script>alert(1)</script>", "amount" => 1))));
$xss = mutate($xss, "params.year.type", "string");
$html = (function () use ($xss) { $r = new SpecReport($xss); ob_start(); $r->run()->render(); return ob_get_clean(); })();
// (the Table cell itself shows data as HTML unless "escapeHtml" is set; this checks the click handler)
$handler = substr($html, strpos($html, ".on(\"rowClick\""));
$handler = substr($handler, 0, strpos($handler, "});") + 3);
check("drill: values are escaped inside the script", strpos($handler, "</script>") === false && strpos($handler, "\\u003C\\/script\\u003E") !== false, $handler);

// Validation
foreach (array(
    array("drill on a widget without click support", "layout.1.widget", "chartjs.BarChart", "layout[1].drill", "Table and google"),
    array("drill sets an undeclared param", "layout.1.drill.set", array("yr" => "year"), "layout[1].drill.set.yr", "declared"),
    array("drill clears an undeclared param", "layout.1.drill.clear", array("mon"), "layout[1].drill.clear[0]", "declared"),
    array("drill with the Table's own sorting", "layout.1.sorting", array("year" => "desc"), "layout[1].sorting", "sort"),
    array("drill and its event set by hand", "layout.1.clientEvents", array("rowClick" => "function(){}"), "layout[1].clientEvents.rowClick", "drill uses"),
    array("when on an undeclared param", "layout.3.when", array("day" => "set"), "layout[3].when.day", "declared"),
    array("when not an object", "layout.3.when", "set", "layout[3].when", "must be an object"),
    array("breadcrumb on an undeclared param", "layout.0.breadcrumb", array("year", "day"), "layout[0].breadcrumb[1]", "declared"),
) as $c) {
    $errors = errorsFor(mutate($drillSpec, $c[1], $c[2]));
    check("rejects: " . $c[0], hasError($errors, $c[3], $c[4]), implode(" | ", $errors));
}

// The explanation
$md = Explainer::explain($drillSpec);
foreach (array(
    "a breadcrumb back up through year, month",
    "a Table of byYear; clicking an item sets year to its year and clears month (shown when year is not chosen)",
    "a ColumnChart (google) of byMonth: month, amount; clicking an item sets month to its month (shown when year is chosen and month is not chosen)",
    "the text \u{201C}Big year\u{201D} (shown when year is one of 2004, 2005)",
) as $expected) {
    check("explain: " . substr($expected, 0, 50), strpos($md, $expected) !== false, $md);
}

// Ejected: same data at every level, and the view keeps the conditions and the drill
if (!trait_exists("koolreport\\inputs\\Bindable")) {
    echo "     (KoolReport Pro inputs not installed: the ejected-drill round trip is skipped)\n";
} else {
    $files = roundTrip("drill", $drillSpec, array(), array(array(), array("year" => "2004"), array("year" => "2004", "month" => "3")));
    $view = $files[array_keys($files)[1]];
    check("eject drill: conditions, drill script, handler and breadcrumb in the view", strpos($view, "<?php if (") !== false && strpos($view, "function koolreportSpecDrill") !== false
        && strpos($view, "koolreportSpecDrill(\" . json_encode(\$drillValues") !== false && strpos($view, "koolreport-spec-breadcrumb") !== false);
}

// "All matches nothing" is not warned for a store shown only when its param is set (a drill level)
$guard = array("params" => array("year" => array("type" => "integer", "allowAll" => true, "default" => "all")),
    "data" => array("m" => array("source" => "db", "query" => "SELECT * FROM t WHERE y = :year", "params" => array(":year" => "@year"))),
    "layout" => array(array("widget" => "Table", "data" => "m", "when" => array("year" => "set"))));
check("warnings: a drill level is not warned", Validator::check($guard)["warnings"] === array());
check("warnings: the same store shown under All is warned", count(Validator::check(mutate($guard, "layout.0.when", array("year" => array(2004))))["warnings"]) === 1);
$guard["params"]["pick"] = array("type" => "string", "options" => array("data" => "m", "value" => "y"));
check("warnings: a store that also lists choices is warned", strpos(json_encode(Validator::check($guard)["warnings"]), "data.m.params.:year") !== false);
