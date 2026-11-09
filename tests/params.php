<?php
/**
 * Tests for params: relative dates, request values, references and their validation.
 * Included by tests/run.php, which provides check(), errorsFor() and hasError().
 */

use koolreport\spec\Expression;
use koolreport\spec\Params;
use koolreport\spec\RelativeDate;
use koolreport\spec\Validator;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

// Relative dates, on a fixed Wednesday 2024-05-15 (and the edges of months and years).
$today = RelativeDate::today(array("today" => "2024-05-15"));
$range = function ($phrase, $weekStart = "monday", $on = null) use ($today) {
    $r = RelativeDate::range($phrase, $on === null ? $today : RelativeDate::today(array("today" => $on)), $weekStart);
    return $r === null ? null : $r["start"] . ".." . $r["end"];
};
$day = function ($phrase, $on = null) use ($today) {
    return RelativeDate::day($phrase, $on === null ? $today : RelativeDate::today(array("today" => $on)));
};
$expected = array(
    array("today", "2024-05-15..2024-05-15"),
    array("yesterday", "2024-05-14..2024-05-14"),
    array("current week", "2024-05-13..2024-05-19"),
    array("last week", "2024-05-06..2024-05-12"),
    array("current month", "2024-05-01..2024-05-31"),
    array("This Month", "2024-05-01..2024-05-31"),
    array("last month", "2024-04-01..2024-04-30"),
    array("previous month", "2024-04-01..2024-04-30"),
    array("next month", "2024-06-01..2024-06-30"),
    array("current quarter", "2024-04-01..2024-06-30"),
    array("last quarter", "2024-01-01..2024-03-31"),
    array("current year", "2024-01-01..2024-12-31"),
    array("last year", "2023-01-01..2023-12-31"),
    array("last 7 days", "2024-05-09..2024-05-15"),
    array("past 2 weeks", "2024-05-02..2024-05-15"),
    array("last 12 months", "2023-05-16..2024-05-15"),
    array("last 1 quarter", "2024-02-16..2024-05-15"),
    array("next 3 days", "2024-05-15..2024-05-17"),
    array("year to date", "2024-01-01..2024-05-15"),
    array("quarter to date", "2024-04-01..2024-05-15"),
    array("month to date", "2024-05-01..2024-05-15"),
    array("week to date", "2024-05-13..2024-05-15"),
    array("2024-01-01..2024-03-31", "2024-01-01..2024-03-31"),
    array(array("2024-01-01", "2024-03-31"), "2024-01-01..2024-03-31"),
    array(array("start" => "2024-01-01", "end" => "today"), "2024-01-01..2024-05-15"),
    array("start of current year..today", "2024-01-01..2024-05-15"),
);
foreach ($expected as $e) {
    $got = $range($e[0]);
    check("range: " . json_encode($e[0]), $got === $e[1], var_export($got, true));
}
check("range: week starting sunday", $range("current week", "sunday") === "2024-05-12..2024-05-18", $range("current week", "sunday"));
check("range: week on a sunday (monday start)", $range("current week", "monday", "2024-05-19") === "2024-05-13..2024-05-19", $range("current week", "monday", "2024-05-19"));
check("range: week on a sunday (sunday start)", $range("current week", "sunday", "2024-05-19") === "2024-05-19..2024-05-25", $range("current week", "sunday", "2024-05-19"));
check("range: last month from March 31", $range("last month", "monday", "2024-03-31") === "2024-02-01..2024-02-29", $range("last month", "monday", "2024-03-31"));
check("range: last quarter in January", $range("last quarter", "monday", "2025-01-10") === "2024-10-01..2024-12-31", $range("last quarter", "monday", "2025-01-10"));
check("range: last 1 month from March 31", $range("last 1 month", "monday", "2024-03-31") === "2024-03-01..2024-03-31", $range("last 1 month", "monday", "2024-03-31"));
foreach (array("last 0 days", "last fortnight", "2024-02-30", "2024-03-31..2024-01-01", "sometime", "", 2024) as $bad) {
    check("range: rejects " . json_encode($bad), $range($bad) === null, var_export($range($bad), true));
}
check("day: 3 days ago", $day("3 days ago") === "2024-05-12");
check("day: 1 month ago from March 31", $day("1 month ago", "2024-03-31") === "2024-02-29");
check("day: in 2 weeks", $day("in 2 weeks") === "2024-05-29");
check("day: start of last quarter", $day("start of last quarter") === "2024-01-01");
check("day: end of current month", $day("end of current month") === "2024-05-31");
check("day: rejects a range phrase", $day("last month") === null);

// Request values: typed, checked, and the default with a notice when not valid.
$defs = array(
    "period" => array("type" => "dateRange", "label" => "Period", "default" => "last 12 months", "min" => "2020-01-01"),
    "day" => array("type" => "date", "default" => "yesterday"),
    "status" => array("type" => "list", "options" => array("Shipped", "On Hold", "Cancelled"), "default" => array("Shipped")),
    "country" => array("type" => "string", "default" => "all", "allowAll" => true),
    "lines" => array("type" => "list", "allowAll" => true, "default" => "all"),
    "top" => array("type" => "integer", "options" => array(5, 10, 20), "default" => 10),
    "minimum" => array("type" => "number", "default" => 0, "min" => 0),
    "grade" => array("type" => "string", "options" => array(array("value" => "A", "label" => "Excellent"), array("value" => "B", "label" => "Good")), "default" => "A"),
    "draft" => array("type" => "boolean", "default" => false),
    "note" => array("type" => "string"),
);
$opts = array("today" => "2024-05-15");
$p = new Params($defs, array(), $opts);
$v = $p->values();
check("defaults: relative range", $v["period"] === array("start" => "2023-05-16", "end" => "2024-05-15"), json_encode($v["period"]));
check("defaults: relative day", $v["day"] === "2024-05-14");
check("defaults: list", $v["status"] === array("Shipped"));
check("defaults: all", $v["country"] === "" && $p->isAll("country") && $p->isUnset("country"));
check("defaults: list all", $v["lines"] === array() && $p->isAll("lines"));
check("defaults: typed", $v["top"] === 10 && $v["minimum"] === 0 && $v["draft"] === false && $v["note"] === "");
check("defaults: no notices", $p->notices() === array());

$given = array(
    "period" => "2024-01-01..2024-03-31", "day" => "2024-02-29", "status" => array("On Hold", "Cancelled"),
    "country" => "France", "lines" => array("Ships"), "top" => "20", "minimum" => "12.5", "grade" => "B",
    "draft" => "1", "note" => "x", "other" => "ignored",
);
$p = new Params($defs, $given, $opts);
$v = $p->values();
check("given: range", $v["period"] === array("start" => "2024-01-01", "end" => "2024-03-31"));
check("given: day", $v["day"] === "2024-02-29");
check("given: list", $v["status"] === array("On Hold", "Cancelled"));
check("given: string with allowAll", $v["country"] === "France" && !$p->isAll("country"));
check("given: option typed as declared", $v["top"] === 20);
check("given: number", $v["minimum"] === 12.5);
check("given: boolean", $v["draft"] === true);
check("given: undeclared ignored", !array_key_exists("other", $v));
check("given: no notices", $p->notices() === array(), json_encode($p->notices()));
check("given: relative phrase in the URL", (new Params($defs, array("period" => "last month"), $opts))->get("period.start") === "2024-04-01");

$bad = array(
    "period" => "2019-01-01..2019-12-31", "day" => "2024-02-30", "status" => array("Shipped", "Lost"),
    "top" => "15", "minimum" => "-1", "grade" => "C", "draft" => "maybe", "country" => array("a", "b"),
);
$p = new Params($defs, $bad, $opts);
$v = $p->values();
check("invalid: each falls back to its default", $v["period"]["start"] === "2023-05-16" && $v["day"] === "2024-05-14" && $v["status"] === array("Shipped")
    && $v["top"] === 10 && $v["minimum"] === 0 && $v["grade"] === "A" && $v["draft"] === false && $p->isAll("country"), json_encode($v));
check("invalid: one notice per param", count($p->notices()) === count($bad), json_encode($p->notices()));
check("invalid: notice names the label", strpos(implode(" ", $p->notices()), "\"Period\"") !== false);
$p = new Params($defs, array("status" => array(""), "lines" => array("")), $opts);
check("list: cleared, with a default, falls back to it with a notice", $p->values()["status"] === array("Shipped") && isset($p->notices()["status"]));
check("list: cleared, with allowAll, is All", $p->isAll("lines") && !isset($p->notices()["lines"]));
check("invalid: SQL text is just a string", (new Params($defs, array("note" => "x' OR 1=1 --"), $opts))->get("note") === "x' OR 1=1 --");

// References, for SQL and for display.
$p = new Params($defs, array("period" => "2024-01-01..2024-03-31", "lines" => "all", "grade" => "B", "status" => array("Shipped", "On Hold")), $opts);
check("get: range start", $p->get("period.start") === "2024-01-01");
check("get: range end, for SQL to the end of the day", $p->get("period.end", true) === "2024-03-31 23:59:59" && $p->get("period.end") === "2024-03-31");
check("get: .all", $p->get("lines.all") === 1 && $p->get("country.all") === 1);
check("get: an all list binds array('') in SQL so IN (...) stays valid", $p->get("lines", true) === array(""));
$numAll = new Params(array("store" => array("type" => "integer", "options" => array(1, 2), "allowAll" => true, "default" => "all")), array(), $opts);
check("get: an all integer binds '' in SQL, like a string", $numAll->get("store", true) === "" && $numAll->get("store") === null && $numAll->get("store.all") === 1);
check("get: a chosen integer binds the number", (new Params(array("store" => array("type" => "integer", "options" => array(1, 2), "allowAll" => true)), array("store" => "2"), $opts))->get("store", true) === 2);
check("reference: parses", Params::reference("@period.start") === array("period", "start") && Params::reference("@top") === array("top", null));
check("reference: rejects others", Params::reference("@a.b") === null && Params::reference("a") === null && Params::reference("@1x") === null);
check("display: range, label, list, all", $p->display("period") === "2024-01-01 – 2024-03-31" && $p->display("grade") === "Good"
    && $p->display("status") === "Shipped, On Hold" && $p->display("country") === "All");
check("interpolate: declared params only", $p->interpolate("Orders {period} ({status}) {nope}") === "Orders 2024-01-01 – 2024-03-31 (Shipped, On Hold) {nope}");

// param() in expressions.
$ast = Expression::bindParams(Expression::parse("amount >= param('minimum') ? param('period.start') : 'no'"), new Params($defs, array("minimum" => "5"), $opts));
check("expression: param()", Expression::evaluate($ast, array("amount" => 6)) === "2023-05-16" && Expression::evaluate($ast, array("amount" => 4)) === "no");
check("expression: lists params", Expression::params(Expression::parse("round(param('minimum') + x, param('top'))")) === array("minimum", "top"));
try {
    Expression::parse("param(x)");
    check("expression: param() needs a quoted name", false);
} catch (\koolreport\spec\SpecException $e) {
    check("expression: param() needs a quoted name", strpos($e->getMessage(), "in quotes") !== false);
}

// Validation of declarations and references.
$spec = array(
    "params" => $defs + array(
        "city" => array("type" => "list", "label" => "City", "options" => array("data" => "cities", "value" => "city"), "dependsOn" => array("country")),
    ),
    "data" => array(
        "cities" => array("source" => "shop", "query" => "SELECT city FROM t WHERE (:country = '' OR country = :country)", "params" => array(":country" => "@country")),
        "orders" => array(
            "source" => "shop",
            "query" => "SELECT * FROM o WHERE d BETWEEN :start AND :end AND status IN (:status) AND (:all_lines = 1 OR line IN (:lines))",
            "params" => array(":start" => "@period.start", ":end" => "@period.end", ":status" => "@status", ":lines" => "@lines", ":all_lines" => "@lines.all"),
            "steps" => array(
                array("filter" => array(array("orderDate", "between", "@period"), array("amount", ">=", "@minimum"))),
                array("calculate" => array("over" => "amount - param('minimum')")),
                array("limit" => "@top"),
            ),
        ),
    ),
    "layout" => array(array("heading" => "Orders {period}"), array("widget" => "Table", "data" => "orders")),
);
$o = array("dataSources" => array("shop" => array()));
$result = Validator::check($spec, $o);
check("params spec: valid", $result["errors"] === array(), json_encode($result["errors"]));
check("params spec: no warnings", $result["warnings"] === array(), json_encode($result["warnings"]));

$paramCases = array(
    array("unknown type", "params.top.type", "text", "params.top.type", "must be one of"),
    array("unknown key", "params.top.choices", array(1), "params.top.choices", "unknown key"),
    array("bad relative default", "params.period.default", "last fortnight", "params.period.default", "relative range"),
    array("default outside options", "params.top.default", 15, "params.top.default", "among \"options\""),
    array("default below min", "params.minimum.default", -5, "params.minimum.default", "min/max"),
    array("all without allowAll", "params.top.default", "all", "params.top.default", "allowAll"),
    array("bad min date", "params.period.min", "the beginning", "params.period.min", "relative date"),
    array("options on a date", "params.day.options", array("2024-01-01"), "params.day.options", "does not take options"),
    array("options store missing", "params.city.options.data", "nope", "params.city.options.data", "data store"),
    array("dependsOn without data options", "params.top.dependsOn", array("country"), "params.top.dependsOn", "only for options"),
    array("dependsOn unknown param", "params.city.dependsOn", array("region"), "params.city.dependsOn[0]", "another declared"),
    array("undeclared reference", "data.orders.params.:start", "@periods.start", "data.orders.params.:start", "not declared"),
    array("bare range in SQL", "data.orders.params.:start", "@period", "data.orders.params.:start", "two values"),
    array(".start on a non-range", "data.orders.params.:start", "@day.start", "data.orders.params.:start", "only for dateRange"),
    array(".all without allowAll", "data.orders.params.:all_lines", "@status.all", "data.orders.params.:all_lines", "allowAll"),
    array("malformed reference", "data.orders.params.:start", "@period.begin", "data.orders.params.:start", "param reference"),
    array("range filter with another operator", "data.orders.steps.0.filter.0", array("orderDate", ">=", "@period"), "data.orders.steps[0].filter[0]", "between"),
    array("filter on an undeclared param", "data.orders.steps.0.filter.1", array("amount", ">=", "@min"), "data.orders.steps[0].filter[1][2]", "not declared"),
    array("limit on a non-integer param", "data.orders.steps.2.limit", "@minimum", "data.orders.steps[2].limit", "integer param"),
    array("param() undeclared", "data.orders.steps.1.calculate.over", "amount - param('min')", "data.orders.steps[1].calculate.over", "not declared"),
    array("param() on a whole range", "data.orders.steps.1.calculate.over", "param('period')", "data.orders.steps[1].calculate.over", "period.start"),
);
foreach ($paramCases as $c) {
    $errors = errorsFor(mutate($spec, $c[1], $c[2]), $o);
    check("rejects: " . $c[0], hasError($errors, $c[3], $c[4]), implode(" | ", $errors));
}
$cycle = mutate(mutate($spec, "params.country", array("type" => "string", "options" => array("data" => "cities", "value" => "c"), "dependsOn" => array("city"))), "params.city.dependsOn", array("country"));
check("rejects: dependsOn cycle", hasError(errorsFor($cycle, $o), "params.", "cycle"), implode(" | ", errorsFor($cycle, $o)));
$prefix = mutate(mutate($spec, "data.orders.params", array(":start" => "@period.start", ":end" => "@period.end", ":status" => "@status", ":lines" => "@lines", ":lines_all" => "@lines.all")),
    "data.orders.query", "SELECT 1 WHERE (:lines_all = 1 OR line IN (:lines)) AND status IN (:status) AND d BETWEEN :start AND :end");
check("rejects: a name that starts with a list param", hasError(errorsFor($prefix, $o), "data.orders.params.:lines_all", "text replacement"), implode(" | ", errorsFor($prefix, $o)));
$noAll = mutate($spec, "data.cities.query", "SELECT city FROM t WHERE country = :country");
$result = Validator::check($noAll, $o);
check("warns: allowAll bound without handling All", $result["errors"] === array() && count($result["warnings"]) === 1
    && strpos($result["warnings"][0]["path"], "data.cities.params.:country") === 0, json_encode($result));
$noDefault = mutate($spec, "params.top", array("type" => "integer"));
$result = Validator::check($noDefault, $o);
check("warns: no default (v0 specs stay valid)", $result["errors"] === array() && hasError(array($result["warnings"][0]["path"] . ": " . $result["warnings"][0]["message"]), "params.top.default", "give this integer param a default"), json_encode($result));
check("strict: params are allowed", !hasError(errorsFor($spec, $o + array("strict" => true)), "params", ""));
