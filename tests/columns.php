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
