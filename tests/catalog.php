<?php
/**
 * The catalog for editors and assistants (Catalog): the datasets a spec may read, with their columns, and the
 * columns after each step of a store; datasets' "columns" setting (labels, types, hidden columns). Included by
 * tests/run.php.
 */
use koolreport\spec\Catalog;
use koolreport\spec\Ejector;
use koolreport\spec\SpecException;
use koolreport\spec\SpecReport;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

if (!extension_loaded("pdo_sqlite")) {
    check("catalog: skipped (no pdo_sqlite)", true);
    return;
}
$db = sys_get_temp_dir() . "/koolreport-spec-catalog-" . getmypid() . ".sqlite";
$pdo = new PDO("sqlite:$db");
$pdo->exec("CREATE TABLE orders (tenant INTEGER, region TEXT, amount INTEGER, cost INTEGER, secret TEXT)");
$pdo->exec("INSERT INTO orders VALUES (1, 'North', 10, 4, 's1'), (1, 'South', 50, 20, 's2'), (1, 'North', 30, 10, 's3'), (2, 'North', 999, 1, 's4')");
$pdo = null;
$catalogOptions = array(
    "strict" => true,
    "dataSources" => array("app" => array("class" => "\\koolreport\\datasources\\PdoDataSource", "connectionString" => "sqlite:$db")),
    "datasets" => array(
        "orders" => array("source" => "app", "query" => "SELECT region, amount, cost, secret FROM orders WHERE tenant = :tenant",
            "params" => array(":tenant" => 1), "label" => "Orders", "description" => "Your orders",
            "columns" => array("region" => array("label" => "Sales region"), "amount" => array("label" => "Order amount", "type" => "number"),
                "cost" => array("type" => "number"), "secret" => array("hidden" => true))),
        "regions" => array("source" => "app", "query" => "SELECT DISTINCT region FROM orders WHERE tenant = :tenant", "params" => array(":tenant" => 1)),
        "broken" => array("source" => "app", "query" => "SELECT nothing FROM nowhere"),
    ),
);

// Datasets
$list = Catalog::datasets($catalogOptions);
$byName = array();
foreach ($list["datasets"] as $d) {
    $byName[$d["name"]] = $d;
}
check("catalog: every dataset, with its label and description", array_keys($byName) === array("orders", "regions", "broken")
    && $byName["orders"]["label"] === "Orders" && $byName["orders"]["description"] === "Your orders" && $byName["regions"]["label"] === "regions",
    json_encode($list));
check("catalog: declared columns with labels and types, hidden ones left out",
    $byName["orders"]["columns"] === array(array("name" => "region", "type" => "string", "label" => "Sales region"),
        array("name" => "amount", "type" => "number", "label" => "Order amount"), array("name" => "cost", "type" => "number", "label" => null)),
    json_encode($byName["orders"]["columns"]));
check("catalog: a dataset without declared columns is run once for them; one that cannot run has none",
    is_array($byName["regions"]["columns"]) && array_column($byName["regions"]["columns"], "name") === array("region") && $byName["broken"]["columns"] === null,
    json_encode(array($byName["regions"], $byName["broken"])));
check("catalog: strict mode lists no data sources; otherwise their names only",
    $list["sources"] === array() && Catalog::datasets(array("strict" => false) + $catalogOptions, false)["sources"] === array("app")
    && strpos(json_encode(Catalog::datasets(array("strict" => false) + $catalogOptions, false)), "sqlite:") === false);
check("catalog: without running, an undeclared dataset's columns are unknown", Catalog::datasets($catalogOptions, false)["datasets"][1]["columns"] === null);

// Stores: the columns after each step
$catalogSpec = array(
    "data" => array("sales" => array("dataset" => "orders", "steps" => array(
        array("filter" => array(array("amount", ">", 5))),
        array("calculate" => array("margin" => "amount - cost"), "id" => "add-margin"),
        array("group" => array("by" => "region", "sum" => array("amount", "margin"))),
    ))),
    "layout" => array(array("widget" => "Table", "data" => "sales")),
);
$stores = Catalog::stores($catalogSpec, $catalogOptions);
$stages = $stores["sales"]["stages"];
$names = function ($stage) {
    return array_column($stage["columns"], "name");
};
check("catalog: a store's stages, the source then each step, with their columns",
    count($stages) === 4 && $stages[0]["step"] === null && $names($stages[0]) === array("region", "amount", "cost")
    && $names($stages[2]) === array("region", "amount", "cost", "margin")
    // a group keeps only its "by" and aggregated columns (KoolReport's Group alone would keep "cost" too)
    && $names($stages[3]) === array("region", "amount", "margin")
    && $stages[2]["name"] === "calculate" && $stages[2]["id"] === "add-margin" && $stages[1]["id"] === null,
    json_encode(array_map($names, $stages)));
check("catalog: row counts and the first rows of each stage",
    $stages[0]["rows"] === 3 && $stages[3]["rows"] === 2 && $stores["sales"]["rows"] === 2 && count($stages[0]["sample"]) === 3
    && $stores["sales"]["columns"] === $stages[3]["columns"], json_encode($stages[3]));
check("catalog: labels and types from the dataset's columns reach the stages",
    $stages[0]["columns"][1] === array("name" => "amount", "type" => "number", "label" => "Order amount"), json_encode($stages[0]["columns"]));
check("catalog: a hidden column is in no stage and no row", strpos(json_encode($stores), "secret") === false && strpos(json_encode($stores), "\"s1\"") === false);
$thrown = null;
try {
    Catalog::stores(array("data" => array(), "layout" => array()), $catalogOptions);
} catch (SpecException $e) {
    $thrown = $e;
}
check("catalog: a spec that is not valid throws, with the errors", $thrown !== null);

// Hidden columns cannot be used: a spec naming one gets nothing from it
$peek = array("data" => array("o" => array("dataset" => "orders", "steps" => array(array("calculate" => array("leak" => "secret & ''"))))),
    "layout" => array(array("widget" => "Table", "data" => "o", "columns" => array("region", "secret"))));
$report = new SpecReport($peek, $catalogOptions);
$report->run();
ob_start();
$report->render();
$html = ob_get_clean();
check("catalog: a hidden column cannot be shown or computed from", strpos($html, "s1") === false && strpos(json_encode($report->dataStore("o")->data()), "s1") === false, substr(strip_tags($html), 0, 300));

// Eject does the same
$files = Ejector::eject($catalogSpec, "CatalogOrders", $catalogOptions);
check("catalog: eject removes hidden columns and sets labels after the dataset's query",
    strpos($files["CatalogOrders.php"], "->pipe(new \\koolreport\\processes\\RemoveColumn(array(\"secret\")))") !== false
    && strpos($files["CatalogOrders.php"], "ColumnMeta") !== false, $files["CatalogOrders.php"]);
roundTrip("catalog dataset columns", $catalogSpec, $catalogOptions, array(array()));
unlink($db);

// The "request" option (the URL values the form keeps), named "query" before 1.0
$formSpec = array("params" => array("region" => array("type" => "string", "default" => "", "label" => "Region")),
    "data" => array("o" => array("rows" => array(array("a" => 1)))), "layout" => array(array("form" => array("region")), array("widget" => "Table", "data" => "o")));
$formHtml = function ($options) use ($formSpec) {
    $r = new SpecReport($formSpec, $options);
    $r->run();
    ob_start();
    $r->render();
    return ob_get_clean();
};
check("request: the form keeps the URL values given as \"request\", or as \"query\" (before 1.0); \"request\" wins",
    strpos($formHtml(array("request" => array("keep" => "R1"))), "R1") !== false && strpos($formHtml(array("query" => array("keep" => "Q1"))), "Q1") !== false
    && strpos($both = $formHtml(array("request" => array("keep" => "R2"), "query" => array("keep" => "Q2"))), "R2") !== false && strpos($both, "Q2") === false);

// group: only the "by" and aggregated columns, in the report and in the ejected code
$groupSpec = array("data" => array("g" => array("rows" => array(
        array("country" => "FR", "city" => "Paris", "amount" => 5, "id" => 1, "note" => "x"),
        array("country" => "FR", "city" => "Paris", "amount" => 7, "id" => 2, "note" => "y"),
        array("country" => "JP", "city" => "Tokyo", "amount" => 1, "id" => 3, "note" => "z")),
    "steps" => array(array("group" => array("by" => array("country", "city"), "count" => array("id"), "sum" => array("amount")))))),
    "layout" => array(array("widget" => "Table", "data" => "g")));
$report = new SpecReport($groupSpec);
$report->run();
check("group: only the by columns, then the aggregated ones as given",
    $report->dataStore("g")->data() === array(array("country" => "FR", "city" => "Paris", "id" => 2, "amount" => 12), array("country" => "JP", "city" => "Tokyo", "id" => 1, "amount" => 1)),
    json_encode($report->dataStore("g")->data()));
$files = Ejector::eject($groupSpec, "GroupOnly");
check("group: the ejected code keeps the same columns", strpos($files["GroupOnly.php"], "->pipe(new \\koolreport\\processes\\OnlyColumn(array(\"country\", \"city\", \"id\", \"amount\")))") !== false, $files["GroupOnly.php"]);
roundTrip("group columns", $groupSpec, array(), array(array()));
