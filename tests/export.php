<?php
/**
 * Tests for export: download links, CSV (built in), Excel (KoolReport Pro), only what the page
 * offers, and the same CSV from an ejected report. Included by tests/run.php after eject.php
 * (check(), errorsFor(), hasError(), mutate()).
 */

use koolreport\spec\Ejector;
use koolreport\spec\Explainer;
use koolreport\spec\SpecReport;
use koolreport\spec\Validator;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

$exportSpec = array(
    "title" => "Customers",
    "params" => array("country" => array("type" => "string", "label" => "Country", "options" => array("FR", "JP"), "allowAll" => true, "default" => "all")),
    "data" => array(
        "customers" => array("rows" => array(
            array("name" => "Élise & Co", "country" => "FR", "credit" => 1200.5, "code" => "=1+1"),
            array("name" => "Kenji", "country" => "JP", "credit" => 900, "code" => "@SUM(A1)"),
            array("name" => "Marc", "country" => "FR", "credit" => -15, "code" => "plain"),
        ), "steps" => array(array("filter" => array(array("country", "=", "@country"))))),
        "secret" => array("rows" => array(array("x" => 1))),
    ),
    "layout" => array(
        array("export" => array("csv", "xlsx"), "data" => "customers"),
        array("widget" => "Table", "data" => "customers", "columns" => array("name" => array("label" => "Customer"), "credit" => array("label" => "Credit", "type" => "number"), "code" => array())),
        array("export" => array("csv"), "data" => "secret", "when" => array("country" => "JP")),
    ),
);
check("export spec: valid", Validator::check($exportSpec) === array("errors" => array(), "warnings" => array()), json_encode(Validator::check($exportSpec)));
$make = function ($query) use ($exportSpec) {
    $report = new SpecReport($exportSpec, array("params" => $query, "query" => $query));
    $report->run();
    return $report;
};

$report = $make(array("country" => "FR"));
$csv = $report->exportFile("csv", "customers");
check("csv: name, type and byte order mark", preg_match('/^customers-\d{4}-\d{2}-\d{2}\.csv$/', $csv["name"]) && $csv["type"] === "text/csv; charset=utf-8" && substr($csv["content"], 0, 3) === "\xEF\xBB\xBF");
$lines = array_map(function ($l) { return str_getcsv($l, ",", "\"", "\\"); }, explode("\n", trim(substr($csv["content"], 3))));
check("csv: the shown columns with their labels", $lines[0] === array("Customer", "Credit", "code"), json_encode($lines[0]));
check("csv: the rows of the current inputs (France)", count($lines) === 3 && $lines[1][0] === "Élise & Co" && $lines[2][0] === "Marc", json_encode($lines));
check("csv: a formula-like text is written as text", $lines[1][2] === "'=1+1" && $lines[2][1] === "-15", json_encode($lines));
check("csv: other formula starts too", strpos($make(array())->exportFile("csv", "customers")["content"], "'@SUM(A1)") !== false);

$html = (function () use ($make) { $r = $make(array("country" => "FR")); ob_start(); $r->render(); return ob_get_clean(); })();
check("links: one per format, with the current inputs", strpos($html, "href=\"?country=FR&amp;__export=csv&amp;__export_data=customers\">Download (CSV)</a>") !== false
    && strpos($html, "__export=xlsx&amp;__export_data=customers\">Download (Excel)</a>") !== false);
check("links: a hidden export node shows no links", strpos($html, "__export_data=secret") === false);

$request = function ($query) use ($make) { return $make($query)->exportRequest(); };
check("request: an offered store", $request(array("__export" => "csv", "__export_data" => "customers")) === array("csv", "customers"));
check("request: a store no export node offers", $request(array("__export" => "csv", "__export_data" => "nope")) === null);
check("request: a format not offered for it", $request(array("country" => "JP", "__export" => "xlsx", "__export_data" => "secret")) === null);
check("request: a store offered only by a hidden node", $request(array("__export" => "csv", "__export_data" => "secret")) === null
    && $request(array("country" => "JP", "__export" => "csv", "__export_data" => "secret")) === array("csv", "secret"));
$sent = (function () use ($make) { $r = $make(array("country" => "JP", "__export" => "csv", "__export_data" => "customers")); ob_start(); $ok = $r->sendExport(); return array($ok, ob_get_clean()); })();
check("sendExport: sends the file", $sent[0] === true && strpos($sent[1], "Kenji") !== false && strpos($sent[1], "Marc") === false);
check("sendExport: nothing asked, nothing sent", $make(array())->sendExport() === false);

if (class_exists("koolreport\\excel\\ExportHandler") && class_exists("PhpOffice\\PhpSpreadsheet\\IOFactory")) {
    $xlsx = $make(array("country" => "FR"))->exportFile("xlsx", "customers");
    $tmp = tempnam(sys_get_temp_dir(), "krx") . ".xlsx";
    file_put_contents($tmp, $xlsx["content"]);
    $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getActiveSheet()->toArray();
    unlink($tmp);
    check("xlsx: labels and the rows of the current inputs", $xlsx["name"] === "customers-" . date("Y-m-d") . ".xlsx" && $sheet[0] === array("Customer", "Credit", "code")
        && $sheet[1][0] === "Élise & Co" && $sheet[2][0] === "Marc" && count(array_filter($sheet, function ($r) { return $r[0] !== null; })) === 3, json_encode($sheet));
} else {
    echo "     (KoolReport Pro excel not installed: the Excel checks are skipped)\n";
    try {
        $make(array())->exportFile("xlsx", "customers");
        check("xlsx without koolreport/excel: a clear error", false);
    } catch (\koolreport\spec\SpecException $e) {
        check("xlsx without koolreport/excel: a clear error", strpos($e->getMessage(), "KoolReport Pro (package koolreport/excel)") !== false);
    }
}

foreach (array(
    array("an unknown format", "layout.0.export", array("docx"), "layout[0].export[0]", "csv"),
    array("no data", "layout.0", array("export" => array("csv")), "layout[0].export[0]", "add \"data\""),
    array("an unknown store", "layout.0.data", "nope", "layout[0].data", "must name a data store"),
    array("another key", "layout.0.title", "x", "layout[0].title", "export node"),
) as $c) {
    $errors = errorsFor(mutate($exportSpec, $c[1], $c[2]));
    check("rejects: export with " . $c[0], hasError($errors, $c[3], $c[4]), implode(" | ", $errors));
}
check("explain: export", (new Explainer($exportSpec))->describeNode($exportSpec["layout"][0]) === "links to download customers as CSV or Excel, with the inputs chosen");

// Ejected: the same CSV, an index that serves only what is offered, Excel through koolreport/excel
$files = Ejector::eject($exportSpec, "EjectedExport");
check("eject export: index serves offered downloads, Excel via ExcelExportable", strpos($files["index.php"], "\$offers = array(\"csv\" => array(\"customers\", \"secret\"), \"xlsx\" => array(\"customers\"));") !== false
    && strpos($files["EjectedExport.php"], "use \\koolreport\\excel\\ExcelExportable;") !== false && strpos($files["EjectedExport.view.php"], "__export_data") !== false);
if (trait_exists("koolreport\\inputs\\Bindable") && trait_exists("koolreport\\excel\\ExcelExportable")) {
    $dir = sys_get_temp_dir() . "/krspec-export-" . getmypid();
    @mkdir($dir);
    file_put_contents("$dir/EjectedExport.php", $files["EjectedExport.php"]);
    require_once "$dir/EjectedExport.php";
    foreach (array(array(), array("country" => "JP")) as $query) {
        $_GET = $query;
        $php = new EjectedExport();
        $php->run();
        check("eject export: the same CSV " . json_encode($query), $php->csv("customers") === $make($query)->exportFile("csv", "customers")["content"]);
    }
    $_GET = array();
    unlink("$dir/EjectedExport.php");
    rmdir($dir);
} else {
    echo "     (KoolReport Pro inputs/excel not installed: the ejected-export run is skipped)\n";
}
