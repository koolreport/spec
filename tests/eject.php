<?php
/**
 * Tests for ejecting a spec to KoolReport PHP: the generated report must hold the same data as
 * the spec report, for the default inputs and for others given in the URL. Included by
 * tests/run.php (check()).
 */

use koolreport\spec\Ejector;
use koolreport\spec\SpecReport;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

$ejectDir = sys_get_temp_dir() . "/koolreport-spec-eject-" . getmypid();
@mkdir($ejectDir);
$ejected = 0;

/**
 * Eject $spec as a new class, then run both reports with each URL query and compare every data
 * store. Returns the generated files.
 */
function roundTrip($label, $spec, $options, $queries)
{
    global $ejectDir, $ejected;
    $class = "Ejected" . (++$ejected);
    $files = Ejector::eject($spec, $class, $options);
    $dir = "$ejectDir/$class";
    @mkdir($dir);
    foreach ($files as $name => $code) {
        file_put_contents("$dir/$name", $code);
    }
    $lint = array();
    exec(escapeshellarg(PHP_BINARY) . " -l " . escapeshellarg("$dir/$class.php") . " 2>&1", $lint, $status);
    check("eject $label: the report class is valid PHP", $status === 0, implode(" ", $lint));
    if ($status !== 0) {
        return $files;
    }
    require_once "$dir/$class.php";
    foreach ($queries as $query) {
        $_GET = $query;
        $specReport = new SpecReport($spec, $options + array("params" => $query));
        $specReport->run();
        $php = new $class();
        $php->run();
        $same = true;
        $detail = "";
        foreach (array_keys($spec["data"]) as $store) {
            $a = json_encode($specReport->dataStore($store)->data());
            $b = json_encode($php->dataStore($store)->data());
            if ($a !== $b) {
                $same = false;
                $detail = "$store: spec " . substr($a, 0, 200) . " | php " . substr($b, 0, 200);
                break;
            }
        }
        check("eject $label: same data " . ($query ? json_encode($query) : "(defaults)"), $same, $detail);
    }
    $_GET = array();
    return $files;
}

$staff = array(
    array("name" => " Ann", "dept" => "Sales", "joined" => "2024-03-05", "salary" => 5200, "bonus" => 300),
    array("name" => "bob ", "dept" => "Sales", "joined" => "2024-11-20", "salary" => 4100, "bonus" => 0),
    array("name" => "Cy", "dept" => "Ops", "joined" => "2025-01-02", "salary" => 3900, "bonus" => 150),
    array("name" => "Dee", "dept" => "Ops", "joined" => "2023-07-14", "salary" => 6100, "bonus" => 500),
    array("name" => "Eve", "dept" => "R&D", "joined" => "2022-02-28", "salary" => 7000, "bonus" => 900),
);
$depts = array(array("dept" => "Sales", "floor" => 1), array("dept" => "Ops", "floor" => 2), array("dept" => "R&D", "floor" => 3));

// Every built-in step, no inputs
roundTrip("steps", array(
    "data" => array(
        "s" => array("rows" => $staff, "note" => "staff list", "steps" => array(
            array("trim" => array("name")),
            array("textCase" => array("first-cap" => array("name"))),
            array("copy" => array("base" => "salary")),
            array("calculate" => array("total" => "salary + bonus", "label" => "upper(name) & ' (' & dept & ')'", "share" => "round(bonus / salary * 100, 1)",
                "band" => "if(salary >= 5000, 'high', 'normal')", "year" => "year(joined)"), "note" => "pay"),
            array("filter" => array(array("salary", ">=", 3900), array("dept", "in", array("Sales", "Ops", "R&D")))),
            array("dateFormat" => array("joined" => array("from" => "Y-m-d", "to" => "d/m/Y"))),
            array("numberBucket" => array("base" => array("step" => 1000))),
            array("valueMap" => array("dept" => array("R&D" => "Research"))),
            array("rename" => array("bonus" => "extra")),
            array("aggregate" => array("all" => array("sum", "salary"))),
            array("sort" => array("salary" => "desc")),
            array("rowNumber" => array("rank" => 1)),
            array("limit" => 4),
            array("appendRows" => array(array("name" => "Total"))),
        )),
        "g" => array("rows" => $staff, "steps" => array(array("group" => array("by" => "dept", "sum" => array("salary"), "count" => array("name"))), array("only" => array("dept", "salary", "name")))),
        "a" => array("rows" => $staff, "steps" => array(array("accumulate" => array("running" => "salary")), array("difference" => array("change" => "salary")), array("remove" => array("bonus")))),
        "t" => array("rows" => $staff, "steps" => array(array("timeBucket" => array("joined" => "year")), array("numberRange" => array("salary" => array("low" => array(null, 5000), "high" => array(5000, null)))))),
        "d" => array("rows" => $depts),
        "j" => array("join" => array("left" => "g", "right" => "d", "on" => array("dept" => "dept"))),
        "r" => array("join" => array("left" => "d", "right" => "g", "on" => array("dept" => "dept"), "type" => "right")),
    ),
    "layout" => array(array("heading" => "Staff", "note" => "top"), array("widget" => "Table", "data" => "s", "columns" => array("name" => array(), "salary" => array("format" => "number(value, 0) & ' $'")))),
), array(), array(array()));

// Inputs: defaults and URL values, with All, lists, dates, ranges, numbers
$inputs = array(
    "title" => "Staff in {dept}",
    "params" => array(
        "dept" => array("type" => "string", "label" => "Department", "options" => array("Sales", "Ops", "R&D"), "allowAll" => true, "default" => "all"),
        "names" => array("type" => "list", "label" => "Names", "options" => array("Ann", "Bob", "Cy", "Dee", "Eve"), "allowAll" => true, "default" => "all"),
        "min" => array("type" => "number", "label" => "Minimum", "default" => 4000),
        "since" => array("type" => "date", "label" => "Joined since", "default" => "2023-01-01"),
        "period" => array("type" => "dateRange", "label" => "Joined in", "default" => array("2022-01-01", "2025-12-31")),
        "top" => array("type" => "integer", "label" => "Show", "options" => array(2, 3, 5), "default" => 3),
        "withBonus" => array("type" => "boolean", "label" => "With bonus", "default" => false),
    ),
    "data" => array("s" => array("rows" => $staff, "steps" => array(
        array("trim" => array("name")),
        array("filter" => array(array("dept", "=", "@dept"), array("name", "in", "@names"), array("salary", ">=", "@min"), array("joined", ">=", "@since"), array("joined", "between", "@period"))),
        array("calculate" => array("over" => "salary - param('min')", "flag" => "if(param('withBonus'), bonus, 0)")),
        array("sort" => array("salary" => "desc")),
        array("limit" => "@top"),
    ))),
    "layout" => array(array("text" => "{dept}: {names}, from {min}"), array("widget" => "Table", "data" => "s")),
);
// the ejected report binds its inputs with koolreport/inputs (KoolReport Pro)
if (!trait_exists("koolreport\\inputs\\Bindable")) {
    echo "     (KoolReport Pro inputs not installed: the ejected-inputs round trip is skipped)\n";
} else roundTrip("inputs", $inputs, array(), array(
    array(),
    array("dept" => "Ops"),
    array("dept" => "all", "names" => array("Ann", "Dee", "Eve"), "min" => "3000", "top" => "5"),
    array("since" => "2022-01-01", "period" => array("2024-01-01", "2025-01-31"), "withBonus" => "1", "top" => "2"),
));

// Extensions: a step class, a step function, an expression function and a layout section
$extOptions = array("extensions" => array(
    "steps" => array(
        "dup" => "koolreport\\processes\\CopyColumn",
        "atLeast" => function ($settings, $report) {
            return new \koolreport\processes\Filter(array(array("salary", ">=", $settings["salary"])));
        },
    ),
    "functions" => array("monthly" => function ($yearly) {
        return round($yearly / 12, 2);
    }),
    "layout" => array("banner" => function ($report, $node) {
        echo "<div class=\"banner\">" . htmlspecialchars($node["message"]) . "</div>";
    }),
));
$files = roundTrip("extensions", array(
    "data" => array("s" => array("rows" => $staff, "steps" => array(
        array("dup" => array("copy" => "salary")),
        array("atLeast" => array("salary" => 4000)),
        array("calculate" => array("perMonth" => "monthly(salary)")),
    ))),
    "layout" => array(array("extension" => "banner", "message" => "Payroll"), array("widget" => "Table", "data" => "s", "columns" => array("name" => array(), "copy" => array("format" => "monthly(value)")))),
), $extOptions, array(array()));
$classFile = reset($files);
check("eject: closures are copied into the class", strpos($classFile, "new \\koolreport\\processes\\Filter(array(array(\"salary\", \">=\", \$settings[\"salary\"])))") !== false
    && strpos($classFile, "return round(\$yearly / 12, 2);") !== false && strpos($classFile, "copied from eject.php") !== false);
check("eject: a step class is used directly", strpos($classFile, "->pipe(new \\koolreport\\processes\\CopyColumn(array(\"copy\" => \"salary\")))") !== false);

// What a developer reads
check("eject: notes become comments", strpos(Ejector::eject(array("data" => array("s" => array("rows" => $staff, "note" => "staff list", "steps" => array(array("sort" => array("salary" => "desc"), "note" => "highest first")))),
    "layout" => array(array("widget" => "Table", "data" => "s"))), "N")["N.php"], "// staff list") !== false);
$withSource = Ejector::eject(array("data" => array("s" => array("source" => "db", "query" => "SELECT 1")), "layout" => array(array("widget" => "Table", "data" => "s"))), "Q",
    array("dataSources" => array("db" => array("connectionString" => "mysql:host=h;dbname=x", "username" => "root", "password" => "s3cret"))));
check("eject: credentials are not copied", strpos($withSource["Q.php"], "s3cret") === false && strpos($withSource["Q.php"], "\"root\"") === false
    && strpos($withSource["Q.php"], "\"connectionString\" => \"mysql:host=h;dbname=x\"") !== false);
try {
    Ejector::eject(array("data" => array(), "layout" => array()), "Bad");
    check("eject: an invalid spec is refused", false);
} catch (\koolreport\spec\SpecException $e) {
    check("eject: an invalid spec is refused", true);
}

register_shutdown_function(function () use ($ejectDir) {
    foreach (glob("$ejectDir/*/*") as $f) {
        unlink($f);
    }
    foreach (glob("$ejectDir/*") as $d) {
        rmdir($d);
    }
    rmdir($ejectDir);
});

// Laravel: a namespaced class with Friendship, a controller, a Blade view and the route to add
$lv = Ejector::eject(array(
    "params" => array("country" => array("type" => "string", "label" => "Country", "options" => array("FR", "JP"), "allowAll" => true, "default" => "all")),
    "data" => array("orders" => array("source" => "mysql", "query" => "SELECT * FROM orders WHERE (:c = '' OR country = :c)", "params" => array(":c" => "@country")),
        "sales" => array("source" => "sales_csv")),
    "layout" => array(array("export" => array("csv", "xlsx"), "data" => "orders"), array("widget" => "Table", "data" => "orders"), array("widget" => "Table", "data" => "sales")),
), "OrdersReport", array("framework" => "laravel", "dataSources" => array(
    "mysql" => array("connectionString" => "mysql:host=h;dbname=x", "username" => "root", "password" => "s3cret"),
    "sales_csv" => array("class" => "\\koolreport\\datasources\\CSVDataSource", "filePath" => "/data/sales.csv"))));
check("eject laravel: file layout", array_keys($lv) === array("app/Reports/OrdersReport.php", "app/Reports/OrdersReport.view.php", "app/Http/Controllers/OrdersReportController.php",
    "resources/views/reports/orders-report.blade.php", "routes"), json_encode(array_keys($lv)));
$cls = $lv["app/Reports/OrdersReport.php"];
check("eject laravel: namespace and Friendship", strpos($cls, "namespace App\\Reports;") !== false && strpos($cls, "use \\koolreport\\laravel\\Friendship;") !== false);
check("eject laravel: app connections left to Friendship, other sources kept, no credentials", strpos($cls, "\"mysql\" => array(") === false && strpos($cls, "\"sales_csv\" => array(") !== false
    && strpos($cls, "s3cret") === false && strpos($cls, "root") === false);
$ctl = $lv["app/Http/Controllers/OrdersReportController.php"];
check("eject laravel: controller with view and download responses", strpos($ctl, "namespace App\\Http\\Controllers;") !== false && strpos($ctl, "return view(\"reports.orders-report\"") !== false
    && strpos($ctl, "return response(\$report->excel(\$store), 200") !== false && strpos($ctl, "return response(\$report->csv(\$store), 200") !== false);
check("eject laravel: Blade renders the report, route given", strpos($lv["resources/views/reports/orders-report.blade.php"], "{!! \$report->render(true) !!}") !== false
    && $lv["routes"] === "Route::get('/reports/orders-report', \\App\\Http\\Controllers\\OrdersReportController::class);");
foreach ($lv as $name => $code) {
    if (substr($name, -4) === ".php" && strpos($name, ".blade.") === false) {
        $tmp = tempnam(sys_get_temp_dir(), "krlv");
        file_put_contents($tmp, $code);
        exec(escapeshellarg(PHP_BINARY) . " -l " . escapeshellarg($tmp) . " 2>&1", $o, $status);
        unlink($tmp);
        check("eject laravel: $name is valid PHP", $status === 0);
    }
}
try {
    Ejector::eject(array("data" => array("t" => array("rows" => array(array("a" => 1)))), "layout" => array(array("widget" => "Table", "data" => "t"))), "X", array("framework" => "symfony"));
    check("eject: an unknown framework is refused", false);
} catch (\koolreport\spec\SpecException $e) {
    check("eject: an unknown framework is refused", strpos($e->getMessage(), "laravel") !== false);
}

// Settings long enough to be written over several lines take one comma, not two, before what is added to them
$long = array("params" => array("line" => array("type" => "string", "label" => "Product line", "default" => "all", "allowAll" => true, "options" => array("data" => "lines", "value" => "productLine"))),
    "data" => array("lines" => array("rows" => array(array("productLine" => "Planes", "amount" => 1)))),
    "layout" => array(array("form" => array("line")), array("widget" => "Table", "data" => "lines", "columns" => array("productLine",
        "amount" => array("label" => "A label that is long enough", "type" => "number", "decimals" => 2, "prefix" => "$", "suffix" => " per year", "format" => "value * 2")))));
$tmp = tempnam(sys_get_temp_dir(), "krlv");
file_put_contents($tmp, Ejector::eject($long, "LongSettings")["LongSettings.view.php"]);
$o = array();
exec(escapeshellarg(PHP_BINARY) . " -l " . escapeshellarg($tmp) . " 2>&1", $o, $status);
check("eject: long settings of an input and a column are valid PHP", $status === 0 && strpos(file_get_contents($tmp), "\"dataStore\" =>") !== false && strpos(file_get_contents($tmp), "\"formatValue\" =>") !== false, implode(" ", $o));
unlink($tmp);
