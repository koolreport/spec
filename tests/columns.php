<?php
/**
 * Tests for Columns: the columns a step reads and makes, the columns after each step, the columns known without
 * running, and the problems they show (also as Validator warnings). Included by tests/run.php (check(), mutate()).
 */

use koolreport\spec\Catalog;
use koolreport\spec\Columns;
use koolreport\spec\Validator;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

check("columns: reads a filter, a calculate, a group", Columns::reads(array("filter" => array(array("a", ">", 1)))) === array("a")
    && Columns::reads(array("calculate" => array("t" => "[price] * [qty]"))) === array("price", "qty")
    && Columns::reads(array("group" => array("by" => "c", "sum" => array("x", "y")))) === array("c", "x", "y"));
check("columns: reads skips {{...}} names and ignores id and note", Columns::reads(array("only" => array("a", "{{all}}"), "id" => "s1", "note" => "n")) === array("a"));
check("columns: makes", Columns::makes(array("rename" => array("a" => "b"))) === array("b") && Columns::makes(array("copy" => array("n" => "a"))) === array("n"));
check("columns: after keeps, adds, renames, picks, removes, groups", Columns::after(array("sort" => array("a" => "asc")), array("a", "b")) === array("a", "b")
    && Columns::after(array("calculate" => array("c" => "[a] + 1")), array("a", "b")) === array("a", "b", "c")
    && Columns::after(array("rename" => array("a" => "x")), array("a", "b")) === array("x", "b")
    && Columns::after(array("only" => array("b")), array("a", "b")) === array("b")
    && Columns::after(array("remove" => array("a")), array("a", "b")) === array("b")
    && Columns::after(array("group" => array("by" => "a", "sum" => array("b"))), array("a", "b", "c")) === array("a", "b"));
check("columns: after a pivot, an extension step, or unknown columns: not known", Columns::after(array("pivot" => array()), array("a")) === null
    && Columns::after(array("myStep" => array()), array("a")) === null && Columns::after(array("sort" => array()), null) === null);

$colSpec = array(
    "data" => array(
        "orders" => array("rows" => array(array("country" => "FR", "amount" => 10), array("country" => "ES", "amount" => 5, "city" => "Madrid")),
            "steps" => array(array("calculate" => array("vat" => "[amount] * 0.2")))),
        "byCountry" => array("from" => "orders", "steps" => array(array("group" => array("by" => "country", "sum" => array("amount", "vat"))), array("sort" => array("vat" => "desc")))),
        "lines" => array("dataset" => "lines"),
        "both" => array("join" => array("left" => "byCountry", "right" => "lines", "on" => array("country" => "country"))),
        "sql" => array("source" => "shop", "query" => "SELECT 1", "steps" => array(array("sort" => array("anything" => "asc")))),
    ),
    "layout" => array(
        array("widget" => "Table", "data" => "byCountry"),
        array("widget" => "Table", "data" => "both"),
        array("widget" => "Table", "data" => "sql"),
    ),
);
$colOptions = array("dataSources" => array("shop" => array()), "datasets" => array("lines" => array("source" => "shop", "query" => "SELECT 1",
    "columns" => array("country" => array("type" => "string"), "target" => array("type" => "number"), "tenant" => array("hidden" => true)))));
$known = Columns::known($colSpec, $colOptions);
$names = function ($cols) {
    return array_column($cols, "name");
};
check("columns: known from rows (every row's keys)", $names($known["orders"]["stages"][0]["columns"]) === array("country", "amount", "city"));
check("columns: known through a from and a group", $names($known["byCountry"]["stages"][0]["columns"]) === array("country", "amount", "city", "vat")
    && $names($known["byCountry"]["columns"]) === array("country", "amount", "vat"));
check("columns: a dataset's declared columns, hidden ones left out", $names($known["lines"]["columns"]) === array("country", "target"));
check("columns: a join has both sides' columns", $names($known["both"]["columns"]) === array("country", "amount", "vat", "target"));
check("columns: a query's columns are not known", $known["sql"]["columns"] === array() && $known["sql"]["stages"][1]["columns"] === array());
check("columns: a correct spec has no problems, and no warnings", Columns::problems($colSpec, $known) === array()
    && Validator::check($colSpec, $colOptions) === array("errors" => array(), "warnings" => array()), json_encode(Validator::check($colSpec, $colOptions)));

// A step reading a column the store does not have there: a warning at the step, naming the columns it has
$bad = mutate($colSpec, "data.byCountry.steps.1", array("sort" => array("city" => "asc")));
$w = Validator::check($bad, $colOptions);
check("columns: a sort on a column the group dropped is a warning at the step", $w["errors"] === array() && count($w["warnings"]) === 1
    && $w["warnings"][0]["path"] === "data.byCountry.steps[1]" && strpos($w["warnings"][0]["message"], "\"city\"") !== false
    && strpos($w["warnings"][0]["message"], "it has: country, amount, vat") !== false, json_encode($w));
$flipped = mutate($colSpec, "data.orders.steps.0", array("copy" => array("amount" => "total")));
$w = Validator::check($flipped, $colOptions);
check("columns: a copy written the wrong way round gets a hint (and the step after, which lost vat, is warned too)", count($w["warnings"]) === 2 && strpos($w["warnings"][0]["message"], "you may mean {\"copy\": {\"total\":\"amount\"}}") !== false, json_encode($w));
$w = Validator::check(mutate($colSpec, "data.both.steps", array(array("filter" => array(array("tenant", "=", 1))))), $colOptions);
check("columns: a hidden dataset column is not there (also after a join)", count($w["warnings"]) === 1 && $w["warnings"][0]["path"] === "data.both.steps[0]", json_encode($w));
check("columns: nothing said where the columns are not known (a query)", Validator::check(mutate($colSpec, "data.sql.steps.0", array("filter" => array(array("ghost", "=", 1)))), $colOptions)["warnings"] === array());
check("columns: no column warnings on a spec with errors", count(Validator::check(mutate($bad, "data.lines.dataset", "nope"), $colOptions)["warnings"]) === 0);

// A chart given one column
$chart = mutate($colSpec, "layout.0", array("widget" => "google.ColumnChart", "data" => "byCountry", "columns" => array("country" => array())));
$w = Validator::check($chart, $colOptions);
check("columns: a chart with one column is a warning", count($w["warnings"]) === 1 && $w["warnings"][0]["path"] === "layout[0].columns", json_encode($w));
$rowed = mutate($colSpec, "layout.0", array("row" => array(array("widget" => "Table", "data" => "byCountry", "columns" => array("country" => array())))));
check("columns: a table with one column is fine (also in a row)", Validator::check($rowed, $colOptions)["warnings"] === array());

// With the columns of a run (Catalog::stores), the problems name the number columns
$stores = Catalog::stores($colSpec, $colOptions + array("__only" => array("orders", "byCountry")));
$p = Columns::problems($chart, $stores);
check("columns: with Catalog::stores, the chart problem lists the number columns", count($p) === 1 && strpos($p[0]["message"], "amount, vat") !== false, json_encode($p));

// "@dim" where a column is named: an input gives a value, it does not choose a column
$inputSpec = function ($data, $more = array(), $node = array("widget" => "Table", "data" => "s")) {
    return $more + array(
        "params" => array("dim" => array("type" => "string", "default" => "country"), "top" => array("type" => "integer", "default" => 5), "period" => array("type" => "dateRange", "default" => "last 12 months")),
        "data" => array("s" => $data, "other" => array("source" => "shop", "query" => "SELECT 2")),
        "layout" => array($node),
    );
};
$sqlSteps = function () use ($inputSpec) {
    return $inputSpec(array("source" => "shop", "query" => "SELECT 1", "steps" => func_get_args()));
};
$asColumn = "is the input \"dim\", and an input cannot be used as a column here";
foreach (array(
    "filter" => array(array(array("@dim", "=", "x")), "filter[0][0]"),
    "group, by" => array(array("by" => "@dim", "sum" => "amount"), "group.by"),
    "group, by in a list" => array(array("by" => array("year", "@dim"), "sum" => "amount"), "group.by[1]"),
    "group, summed" => array(array("by" => "year", "sum" => array("@dim")), "group.sum[0]"),
    "sort" => array(array("@dim" => "asc"), "sort.@dim"),
    "calculate, the new name" => array(array("@dim" => "amount * 2"), "calculate.@dim"),
    "calculate, in the expression" => array(array("x" => "[@dim] * 2"), "calculate.x"),
    "meta" => array(array("@dim" => array("label" => "D")), "meta.@dim"),
    "rename" => array(array("@dim" => "d"), "rename.@dim"),
    "rename, the new name" => array(array("country" => "@dim"), "rename.country"),
    "only" => array(array("amount", "@dim"), "only[1]"),
    "remove" => array(array("@dim"), "remove[0]"),
    "trim" => array(array("@dim"), "trim[0]"),
    "timeBucket" => array(array("@dim" => "month"), "timeBucket.@dim"),
    "numberRange" => array(array("@dim" => array("low" => array(0, 10))), "numberRange.@dim"),
    "numberBucket" => array(array("@dim" => array("step" => 10)), "numberBucket.@dim"),
    "valueMap" => array(array("@dim" => array("a" => "b")), "valueMap.@dim"),
    "dateFormat" => array(array("@dim" => "d/m/Y"), "dateFormat.@dim"),
    "accumulate" => array(array("total" => "@dim"), "accumulate.total"),
    "accumulate, the new name" => array(array("@dim" => "amount"), "accumulate.@dim"),
    "difference" => array(array("change" => "@dim"), "difference.change"),
    "copy" => array(array("c" => "@dim"), "copy.c"),
    "copy, the new name" => array(array("@dim" => "country"), "copy.@dim"),
    "rowNumber" => array(array("@dim" => 1), "rowNumber.@dim"),
    "aggregate" => array(array("total" => array("sum", "@dim")), "aggregate.total"),
    "textCase" => array(array("upper" => "@dim"), "textCase.upper"),
    "textCase, a list" => array(array("upper" => array("a", "@dim")), "textCase.upper[1]"),
    "jsonSpread" => array(array("@dim"), "jsonSpread[0]"),
    "jsonSpread, keys to keep" => array(array("@dim" => array("a")), "jsonSpread.@dim"),
    "appendRows" => array(array("@dim" => "Total"), "appendRows.@dim"),
    "appendRows, a list" => array(array(array("@dim" => "Total")), "appendRows[0].@dim"),
    "cube, row" => array(array("row" => "@dim", "sum" => "amount"), "cube.row"),
    "cube, column" => array(array("row" => "a", "column" => "@dim", "sum" => "amount"), "cube.column"),
    "cube, summed" => array(array("row" => "a", "sum" => "@dim"), "cube.sum"),
    "pivot, rows" => array(array("rows" => array("@dim"), "aggregates" => array("sum" => "amount")), "pivot.rows[0]"),
    "pivot, columns" => array(array("columns" => "@dim", "aggregates" => array("sum" => "amount")), "pivot.columns"),
    "pivot, summed" => array(array("rows" => "a", "aggregates" => array("sum" => array("@dim"))), "pivot.aggregates.sum[0]"),
) as $what => $case) {
    list($settings, $at) = $case;
    $kind = preg_replace('/,.*$/', "", $what);
    $found = array_values(array_filter(errorsFor($sqlSteps(array($kind => $settings)), $colOptions), function ($e) { return strpos($e, "@") !== false; }));
    check("an input is not a column: $what", count($found) === 1 && strpos($found[0], "data.s.steps[0].$at: ") === 0 && strpos($found[0], $asColumn) !== false, json_encode($found));
}
$steps = array();
foreach (array_keys(\koolreport\spec\Vocabulary::STEPS) as $kind) {
    if (!in_array($kind, array("limit", "shuffle", "typeAssure", "transpose", "columnsSort"), true)) {   // these name no column
        $probe = in_array($kind, array("only", "remove", "trim", "jsonSpread"), true) ? array("@dim") : (in_array($kind, array("group", "cube"), true) ? array("sum" => "@dim")
            : ($kind === "pivot" ? array("rows" => "@dim") : ($kind === "filter" ? array(array("@dim", "=", 1)) : ($kind === "textCase" ? array("upper" => "@dim") : array("@dim" => "x")))));
        if (!in_array("@dim", array_column(Columns::names(array($kind => $probe)), 1), true)) $steps[] = $kind;
    }
}
check("an input is not a column: every step that names columns is looked at", $steps === array(), implode(", ", $steps));
check("an input is not a column: what to do instead", hasError(errorsFor($sqlSteps(array("filter" => array(array("@dim", "=", "x")))), $colOptions), "data.s", "[\"column\", \"=\", \"@dim\"]")
    && hasError(errorsFor($sqlSteps(array("calculate" => array("x" => "[@dim]"))), $colOptions), "data.s", "param('dim')"));
check("an input is not a column: a part of one too", count(errorsFor($sqlSteps(array("sort" => array("@period.start" => "asc"))), $colOptions)) === 1);
check("an input is not a column: join", array_column(Validator::validate($inputSpec(array("join" => array("left" => "other", "right" => "other", "on" => array("a" => "@dim", "@dim" => "b")))), $colOptions), "path") === array("data.s.join.on.a", "data.s.join.on.@dim"));
check("an input is not a column: the choices of an input", array_column(Validator::validate($inputSpec(array("source" => "shop", "query" => "SELECT 1"), array("params" => array("dim" => array("type" => "string", "options" => array("data" => "other", "value" => "@dim", "label" => "@dim"))))), $colOptions), "path")
    === array("params.dim.options.value", "params.dim.options.label"));
foreach (array(
    "columns" => array(array("columns" => array("a", "@dim")), "columns[1]"),
    "columns with settings" => array(array("columns" => array("@dim" => array("label" => "D"))), "columns.@dim"),
    "a column's format" => array(array("columns" => array("a" => array("format" => "value & [@dim]"))), "columns.a.format"),
    "sorting" => array(array("sorting" => array("@dim" => "asc")), "sorting.@dim"),
    "grouping" => array(array("grouping" => array("@dim")), "grouping[0]"),
    "removeDuplicate" => array(array("removeDuplicate" => array("@dim")), "removeDuplicate[0]"),
    "drill" => array(array("drill" => array("set" => array("dim" => "@dim"))), "drill.set.dim"),
    "a Card's value" => array(array("widget" => "Card", "value" => "@dim"), "value"),
    "a Card's baseValue" => array(array("widget" => "Card", "value" => "a", "baseValue" => "@dim"), "baseValue"),
) as $what => $case) {
    foreach (array("layout[0]" => array(), "exports.p.layout[0]" => array("exports" => array("p" => array("type" => "pdf", "layout" => array($case[0] + array("widget" => "Table", "data" => "s")))))) as $at => $more) {
        if ($what === "drill" && $more) continue;   // refused on paper as a whole
        $found = errorsFor($inputSpec(array("source" => "shop", "query" => "SELECT 1"), $more, ($more ? array() : $case[0]) + array("widget" => "Table", "data" => "s")), $colOptions);
        check("an input is not a column: $what, in $at", count($found) === 1 && strpos($found[0], "$at.$case[1]: ") === 0 && strpos($found[0], $asColumn) !== false, json_encode($found));
    }
}
$found = Validator::validate($inputSpec(array("source" => "shop", "query" => "SELECT 1"), array("exports" => array(
    "c" => array("type" => "csv", "data" => "s", "columns" => array("a", "@dim")), "j" => array("type" => "json", "data" => "s", "columns" => array("@dim")),
    "x" => array("type" => "xlsx", "sheets" => array(array("name" => "S", "layout" => array(array("widget" => "Table", "data" => "s", "columns" => array("@dim" => array()), "sorting" => array("@dim" => "asc")),
        array("widget" => "BarChart", "data" => "s", "columns" => array("a", "@dim")), array("figures" => array(array("data" => "s", "value" => "@dim", "baseValue" => "@dim")))))))))), $colOptions);
$paths = array_column($found, "path");
sort($paths);
check("an input is not a column: CSV, JSON and Excel exports", $paths === array("exports.c.columns[1]", "exports.j.columns[0]", "exports.x.sheets[0].layout[0].columns.@dim", "exports.x.sheets[0].layout[0].sorting.@dim",
    "exports.x.sheets[0].layout[1].columns[1]", "exports.x.sheets[0].layout[2].figures[0].baseValue", "exports.x.sheets[0].layout[2].figures[0].value"), json_encode($found));
$fine = $sqlSteps(array("filter" => array(array("country", "=", "@dim"), array("day", "between", "@period"), array("day", ">=", "@period.start"))), array("limit" => "@top"), array("valueMap" => array("country" => array("@dim" => "@top"))),
    array("calculate" => array("x" => "param('dim') & country")), array("appendRows" => array("country" => "@dim")));
$fine["data"]["s"]["params"] = array(":dim" => "@dim", ":from" => "@period.start");
$fine["layout"][] = array("heading" => "By {dim}");
$fine["layout"][] = array("text" => "@dim");
$fine["layout"][] = array("widget" => "Table", "data" => "s", "when" => array("dim" => "country"), "cssClass" => array("table" => "@dim"));
check("an input is not a column: inputs as values stay as they were", Validator::check($fine, $colOptions) === array("errors" => array(), "warnings" => array()), json_encode(Validator::check($fine, $colOptions)));
$real = $inputSpec(array("rows" => array(array("@dim" => "a", "@id" => 1, "n" => 2)), "steps" => array(array("group" => array("by" => array("@dim", "@id"), "sum" => "n")), array("sort" => array("@dim" => "asc")))), array(),
    array("widget" => "Table", "data" => "s", "columns" => array("@dim", "@id", "n")));
check("a column really called @dim: known from the data, so it is that column", Validator::check($real, $colOptions) === array("errors" => array(), "warnings" => array()), json_encode(Validator::check($real, $colOptions)));
$real["data"]["s"]["steps"][] = array("remove" => array("@dim"));
check("a column really called @dim: not after it is gone", array_column(Validator::validate($real, $colOptions), "path") === array("layout[0].columns[0]"));
$other = Validator::check($sqlSteps(array("group" => array("by" => "@attributes", "sum" => "n"))), $colOptions);
check("@name that is no input: taken as a column's name, with a warning when the columns are not known", $other["errors"] === array() && array_column($other["warnings"], "path") === array("data.s.steps[0].group.by"), json_encode($other));
check("an input is not a column: found next to other mistakes", count(array_filter(Validator::validate(array("data" => array("s" => array("join" => array("left" => array(), "right" => 5, "on" => "x"), "steps" => array(array("remove" => array(array(1))), array("sort" => array("@dim" => "asc")))))) + $inputSpec(array()), $colOptions),
    function ($e) { return $e["path"] === "data.s.steps[1].sort.@dim"; })) === 1);
