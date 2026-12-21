<?php
/**
 * Tests for a store that takes its rows from another store ({"from": "store", "steps": [...]}): the same rows as
 * repeating the source and steps, the source read once, ejected, explained, validated. Included by tests/run.php
 * (check(), errorsFor(), hasError(), roundTrip()).
 */

use koolreport\spec\Catalog;
use koolreport\spec\Explainer;
use koolreport\spec\SpecReport;
use koolreport\spec\Validator;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

class FromTestCountingSource extends \koolreport\datasources\ArrayDataSource
{
    public static $starts = 0;

    public function start()
    {
        static::$starts++;
        parent::start();
    }
}

$fromRows = array(
    array("country" => "France", "city" => "Paris", "amount" => 120),
    array("country" => "France", "city" => "Lyon", "amount" => 80),
    array("country" => "Spain", "city" => "Madrid", "amount" => 50),
    array("country" => "Spain", "city" => "Seville", "amount" => 5),
    array("country" => "Italy", "city" => "Rome", "amount" => 70),
);
$big = array(array("filter" => array(array("amount", ">", 10))), array("calculate" => array("vat" => "amount * 0.2")));
$fromSpec = array(
    "data" => array(
        "orders" => array("rows" => $fromRows, "steps" => $big),
        "byCountry" => array("from" => "orders", "steps" => array(
            array("group" => array("by" => "country", "sum" => array("amount", "vat"))),
            array("sort" => array("amount" => "desc")),
        )),
        "top" => array("from" => "byCountry", "steps" => array(array("limit" => 1))),
        "plain" => array("from" => "orders"),
        // the same as byCountry, written out
        "repeated" => array("rows" => $fromRows, "steps" => array_merge($big, array(
            array("group" => array("by" => "country", "sum" => array("amount", "vat"))),
            array("sort" => array("amount" => "desc")),
        ))),
    ),
    "layout" => array(
        array("widget" => "Table", "data" => "orders"),
        array("widget" => "Table", "data" => "byCountry"),
        array("widget" => "Table", "data" => "top"),
        array("widget" => "Table", "data" => "plain"),
        array("widget" => "Table", "data" => "repeated"),
    ),
);

check("from: a valid spec", Validator::check($fromSpec) === array("errors" => array(), "warnings" => array()), json_encode(Validator::check($fromSpec)));
$r = new SpecReport($fromSpec);
$r->run();
check("from: the same rows as the source and steps written out",
    $r->dataStore("byCountry")->data() === $r->dataStore("repeated")->data() && count($r->dataStore("byCountry")->data()) === 3,
    json_encode($r->dataStore("byCountry")->data()));
check("from: the other store keeps its own rows", count($r->dataStore("orders")->data()) === 4 && $r->dataStore("plain")->data() === $r->dataStore("orders")->data(),
    json_encode($r->dataStore("orders")->data()));
check("from: a chain of from (top from byCountry from orders)", $r->dataStore("top")->data() === array_slice($r->dataStore("byCountry")->data(), 0, 1),
    json_encode($r->dataStore("top")->data()));
check("from: a group in the derived store leaves the other store's rows whole", isset($r->dataStore("orders")->data()[0]["city"]));

// The source is read once for every store that reads it
FromTestCountingSource::$starts = 0;
$counted = array(
    "data" => array(
        "all" => array("source" => "counted"),
        "big" => array("from" => "all", "steps" => array(array("filter" => array(array("amount", ">", 60))))),
        "byCountry" => array("from" => "big", "steps" => array(array("group" => array("by" => "country", "sum" => array("amount"))))),
    ),
    "layout" => array(array("widget" => "Table", "data" => "all"), array("widget" => "Table", "data" => "byCountry")),
);
$countedOptions = array("dataSources" => array("counted" => array("class" => "\\FromTestCountingSource", "dataFormat" => "associate", "data" => $fromRows)));
$r = new SpecReport($counted, $countedOptions);
$r->run();
check("from: the source is read once for three stores", FromTestCountingSource::$starts === 1, "started " . FromTestCountingSource::$starts . " times");
check("from: each store filled", count($r->dataStore("all")->data()) === 5 && count($r->dataStore("big")->data()) === 3 && count($r->dataStore("byCountry")->data()) === 2);
FromTestCountingSource::$starts = 0;
$r = new SpecReport($counted, $countedOptions + array("__only" => array("byCountry")));
$r->run();
check("from: running one store builds the stores it reads", FromTestCountingSource::$starts === 1 && count($r->dataStore("byCountry")->data()) === 2);

// Explained: the store it reads comes first
$r = new SpecReport($fromSpec, array("explain" => true));
$r->run();
$html = $r->computedHtml("top");
check("from: the explanation says where the rows come from", strpos((new Explainer($fromSpec))->describeSource($fromSpec["data"]["top"]), "the rows of byCountry") === 0);
check("from: 'how was this computed' shows orders, then byCountry, then top",
    ($a = strpos($html, "<b>orders</b>")) !== false && ($b = strpos($html, "<b>byCountry</b>")) > $a && strpos($html, "<b>top</b>") > $b, substr(strip_tags($html), 0, 300));

// The catalog: the derived store starts with the other store's last columns
$stores = Catalog::stores($fromSpec);
$names = function ($cols) {
    return array_column($cols, "name");
};
check("from: catalog stage 0 of a derived store = the other store's columns at its end",
    $names($stores["byCountry"]["stages"][0]["columns"]) === $names($stores["orders"]["columns"]) && $stores["byCountry"]["stages"][0]["rows"] === 4,
    json_encode($stores["byCountry"]["stages"][0]));

// Ejected: valid PHP with the same rows in every store
$files = roundTrip("from", $fromSpec, array(), array(array()));
$code = reset($files);
check("from: ejected, the derived store pipes on from the other store's node", strpos($code, "\$node_orders = ") !== false && strpos($code, "\$node_orders\n") !== false, substr($code, strpos($code, "function setup"), 900));
roundTrip("from (source read once)", $counted, $countedOptions, array(array()));

// Validation
$errors = errorsFor(mutate($fromSpec, "data.byCountry.from", "nope"));
check("from: an unknown store is an error at its path", hasError($errors, "data.byCountry.from", "must name another data store"), json_encode($errors));
$errors = errorsFor(mutate($fromSpec, "data.byCountry.from", "byCountry"));
check("from: the store itself is an error", hasError($errors, "data.byCountry.from", "itself"), json_encode($errors));
$errors = errorsFor(mutate($fromSpec, "data.orders", array("from" => "top")));
check("from: stores reading each other in a cycle", hasError($errors, "data.", "cycle"), json_encode($errors));
$cycle = $fromSpec;
$cycle["data"]["orders"] = array("join" => array("left" => "top", "right" => "repeated", "on" => array("country" => "country")));
check("from: a cycle through a join and from", hasError(errorsFor($cycle), "data.", "cycle"), json_encode(errorsFor($cycle)));
$errors = errorsFor(mutate($fromSpec, "data.plain.rows", $fromRows));
check("from: with another kind, an error", hasError($errors, "data.plain", "exactly one of"), json_encode($errors));
$errors = errorsFor(mutate($fromSpec, "data.plain.from", 3));
check("from: not a name, an error", hasError($errors, "data.plain.from", "must name another data store"), json_encode($errors));
check("from: allowed in strict mode", errorsFor($fromSpec, array("strict" => true)) === array(), json_encode(errorsFor($fromSpec, array("strict" => true))));

// A param whose choices come from a derived store follows the params of the stores it reads
$choice = array(
    "params" => array(
        "year" => array("type" => "integer", "default" => 2004),
        "country" => array("type" => "string", "options" => array("data" => "countries", "value" => "country"), "default" => "France"),
    ),
    "data" => array(
        "orders" => array("source" => "shop", "query" => "SELECT * FROM o WHERE y = :y", "params" => array(":y" => "@year")),
        "countries" => array("from" => "orders", "steps" => array(array("group" => array("by" => "country", "count" => array("country"))))),
    ),
    "layout" => array(array("widget" => "Table", "data" => "orders")),
);
$w = Validator::check($choice, array("dataSources" => array("shop" => array())));
check("from: choices from a derived store follow the other store's params (dependsOn warning)",
    count($w["warnings"]) === 1 && strpos($w["warnings"][0]["message"], "\"year\"") !== false, json_encode($w));
