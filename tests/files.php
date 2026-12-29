<?php
/**
 * Tests for the exports of a data store (csv, json) and the other types of workbook (ods, xls), the same from an ejected
 * report. Included by tests/run.php after excel.php. The workbooks need koolreport/excel.
 */

use koolreport\spec\Ejector;
use koolreport\spec\Excel;
use koolreport\spec\Explainer;
use koolreport\spec\SpecException;
use koolreport\spec\SpecReport;
use koolreport\spec\Validator;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

$fileSpec = array(
    "title" => "Sales",
    "data" => array("orders" => array("rows" => array(
        array("day" => "2024-01-31", "city" => "Huế; \"A\"", "amount" => 1200.5, "code" => "=1+1", "none" => null),
        array("day" => "2024-02-29", "city" => "Paris\tX", "amount" => -3.0, "code" => "1e5", "none" => null),
    ))),
    "exports" => array(
        "all" => array("type" => "csv", "data" => "orders"),
        "some" => array("type" => "csv", "title" => "For the bank", "data" => "orders", "columns" => array("amount" => array("label" => "Số tiền"), "city" => array("x-open" => true)), "delimiter" => ";", "x-tab" => 1),
        "tabs" => array("type" => "csv", "data" => "orders", "columns" => array("code", "city"), "delimiter" => "\t", "header" => false),
        "json-1" => array("type" => "json", "data" => "orders"),
        "json-2" => array("type" => "json", "data" => "orders", "columns" => array("none", "city", "amount")),
    ),
    "layout" => array(
        array("export" => array("all", "some", "tabs", "json-1", "json-2")),
        array("widget" => "Table", "data" => "orders", "columns" => array("day" => array("label" => "Day", "type" => "date"), "amount" => array("label" => "Amount", "type" => "number", "decimals" => 2, "prefix" => "$"), "code" => array())),
        array("widget" => "google.ColumnChart", "data" => "orders", "columns" => array("day", "amount")),
    ),
);
check("files: valid", Validator::check($fileSpec) === array("errors" => array(), "warnings" => array()), json_encode(Validator::check($fileSpec)));
$fileReport = function ($spec) { return (new SpecReport($spec))->run(); };
$file = function ($name) use ($fileSpec, $fileReport) { return $fileReport($fileSpec)->exportFile($name); };
$bom = "\xEF\xBB\xBF";
check("csv file: the columns the page shows", $file("all")["content"] === $bom . "Day,Amount,code\n2024-01-31,1200.5,'=1+1\n2024-02-29,-3,1e5\n", $file("all")["content"]);
check("csv file: its own columns, labels and separator", $file("some")["content"] === $bom . "\"Số tiền\";city\n1200.5;\"Huế; \"\"A\"\"\"\n-3;\"Paris\tX\"\n", $file("some")["content"]);
check("csv file: tabs, no column names", $file("tabs")["content"] === $bom . "'=1+1\t\"Huế; \"\"A\"\"\"\n1e5\t\"Paris\tX\"\n", json_encode($file("tabs")["content"]));
check("csv file: name and type", $file("some")["name"] === "sales-for-the-bank-" . date("Y-m-d") . ".csv" && $file("some")["type"] === "text/csv; charset=utf-8");
$csv = \koolreport\spec\DataFile::csvText(array(array("a" => "-12.50", "b" => "\\\",=1+1,\"", "c" => array("=1+1", "x")), array("a" => "+x", "b" => "C:\\", "c" => "\n=1+1")), array("a" => "=1+1", "b" => "B", "c" => "@SUM(1)"));
check("csv: no formula from a name, a list or a text that ends its quotes; a negative amount stays a number", $csv === $bom . "'=1+1,B,'@SUM(1)\n-12.50,\"\\\"\",=1+1,\"\"\",\"'=1+1, x\"\n'+x,\"C:\\\",\"'\n=1+1\"\n", json_encode($csv));
check("json file: values as in the data", $file("json-1")["content"] === '[{"day":"2024-01-31","amount":1200.5,"code":"=1+1"},{"day":"2024-02-29","amount":-3.0,"code":"1e5"}]' && $file("json-1")["type"] === "application/json", $file("json-1")["content"]);
check("json file: its own columns, null kept", $file("json-2")["content"] === '[{"none":null,"city":"Huế; \"A\"","amount":1200.5},{"none":null,"city":"Paris\tX","amount":-3.0}]', $file("json-2")["content"]);
try {
    $fileReport(mutate($fileSpec, "exports.tabs.columns", array("nope")))->exportFile("tabs");
    check("csv file: an unknown column is a clear error", false);
} catch (SpecException $e) {
    check("csv file: an unknown column is a clear error", strpos($e->getMessage(), "has no column \"nope\"; it has: day") !== false, $e->getMessage());
}
$html = (function () use ($fileReport, $fileSpec) { return $fileReport($fileSpec)->render(true); })();
check("files: links", strpos($html, "__export=some\">Download For the bank (CSV)</a>") !== false && strpos($html, "Download json-2 (JSON)</a>") !== false, $html);
foreach (array(
    array("no data", "exports.all", array("type" => "csv"), "exports.all.data", "required"),
    array("an unknown store", "exports.all.data", "nope", "exports.all.data", "defined: orders"),
    array("no columns", "exports.all.columns", array(), "exports.all.columns", "list"),
    array("a column twice", "exports.all.columns", array("day", "day"), "exports.all.columns", "twice"),
    array("another column setting", "exports.all.columns", array("day" => array("prefix" => "$")), "exports.all.columns.day", "label"),
    array("labels in JSON", "exports.json-1.columns", array("day" => array("label" => "D")), "exports.json-1.columns", "list"),
    array("a separator of its own", "exports.all.delimiter", "::", "exports.all.delimiter", "\";\""),
    array("a separator in JSON", "exports.json-1.delimiter", ";", "exports.json-1", "delimiter"),
    array("a header that is a text", "exports.all.header", "no", "exports.all.header", "true or false"),
    array("a layout", "exports.all.layout", array(array("text" => "x")), "exports.all", "layout"),
) as $c) {
    $errors = errorsFor(mutate($fileSpec, $c[1], $c[2]));
    check("rejects: data file with " . $c[0], hasError($errors, $c[3], $c[4]), implode(" | ", $errors));
}
$text = Explainer::explain($fileSpec);
check("files: explained", strpos($text, "the rows of orders: amount (\u{201C}Số tiền\u{201D}), city, separated by semicolons") !== false && strpos($text, "code, city, separated by tabs, without column names") !== false
    && strpos($text, "the rows of orders: the columns it is shown with") !== false, $text);

// The same files from ejected code
$run = function ($spec, $class) {
    $dir = sys_get_temp_dir() . "/krspec-files-" . getmypid();
    @mkdir($dir);
    $files = Ejector::eject($spec, $class);
    foreach ($files as $name => $code) {
        file_put_contents("$dir/$name", $code);
    }
    require_once "$dir/$class.php";
    $report = new $class();
    $report->run();
    return array($report, $files, function () use ($dir, $files) { foreach ($files as $name => $code) { unlink("$dir/$name"); } rmdir($dir); });
};
list($php, $files, $done) = $run($fileSpec, "EjectedFiles");
foreach (array("all" => "makeAll", "some" => "makeSome", "tabs" => "makeTabs", "json-1" => "makeJson1", "json-2" => "makeJson2") as $name => $method) {
    check("eject files: the same $name", $php->$method() === $file($name)["content"], $php->$method());
}
$done();
check("eject files: no view for a data file, served with their type", count($files) === 3 && strpos($files["index.php"], "\"json-1\" => array(\"makeJson1\", \"application/json\"") !== false, $files["index.php"]);
$noShown = mutate($fileSpec, "layout", array(array("export" => array("all"))));
list($php, , $done) = $run($noShown, "EjectedAllColumns");
check("eject files: every column when the page shows none", $php->makeAll() === $fileReport($noShown)->exportFile("all")["content"] && strpos($php->makeAll(), "day,city,amount,code,none") !== false, $php->makeAll());
$done();

// Workbooks of another type
$otherSpec = mutate($fileSpec, "exports", array("ods-1" => array("type" => "ods"), "xls-1" => array("type" => "xls"), "x" => array("type" => "xlsx"),
    "own" => array("type" => "ods", "sheets" => array(
        array("name" => "One", "layout" => array(array("widget" => "LineChart", "data" => "orders", "columns" => array("day", "amount")), array("widget" => "Table", "data" => "orders", "place" => "right"))),
        array("name" => "Only a chart", "layout" => array(array("widget" => "PieChart", "data" => "orders", "columns" => array("day", "amount")))),
    ))));
$otherSpec["layout"][0] = array("export" => array("ods-1", "xls-1", "own", "x"));
check("ods, xls: valid", Validator::check($otherSpec) === array("errors" => array(), "warnings" => array()), json_encode(Validator::check($otherSpec)));
$kinds = function ($name) use ($otherSpec) { return array_map(function ($s) { return array_column($s["layout"], "kind"); }, Excel::book($otherSpec, $name)); };
check("ods, xls: no charts, and it says so", $kinds("ods-1") === array(array("table")) && $kinds("own") === array(array("table"), array()) && $kinds("x") === array(array("table", "chart"))
    && Excel::warnings($otherSpec, "xls-1") === array(array("path" => "exports.xls-1", "message" => "A file of the type xls has no charts: only xlsx has."))
    && count(Excel::warnings($otherSpec, "own")) === 1 && Excel::warnings($otherSpec, "x") === array(), json_encode($kinds("own")));
check("ods: explained", strpos(Explainer::explain($otherSpec), "a sheet per table of the page, without charts") !== false);
$format = new \ReflectionMethod("koolreport\\spec\\ExcelAs", "odsFormat");
if (PHP_VERSION_ID < 80100) {
    $format->setAccessible(true);
}
foreach (array(
    "General" => "",
    "\"$\"#,##0.00\" k<g\"" => "<number:number-style style:name=\"N1\"><number:text>$</number:text><number:number number:decimal-places=\"2\" number:min-decimal-places=\"2\" number:min-integer-digits=\"1\" number:grouping=\"true\"/><number:text> k&lt;g</number:text></number:number-style>",
    "0.00%" => "<number:percentage-style style:name=\"N1\"><number:number number:decimal-places=\"2\" number:min-decimal-places=\"2\" number:min-integer-digits=\"1\"/><number:text>%</number:text></number:percentage-style>",
    "yyyy-mm-dd hh:mm:ss" => "<number:date-style style:name=\"N1\"><number:year number:style=\"long\"/><number:text>-</number:text><number:month number:style=\"long\"/><number:text>-</number:text><number:day number:style=\"long\"/><number:text> </number:text><number:hours number:style=\"long\"/><number:text>:</number:text><number:minutes number:style=\"long\"/><number:text>:</number:text><number:seconds number:style=\"long\"/></number:date-style>",
    "d mmm yy;@" => "<number:date-style style:name=\"N1\"><number:day/><number:text> </number:text><number:month number:textual=\"true\"/><number:text> </number:text><number:year/></number:date-style>",
) as $code => $want) {
    $got = $format->invoke(null, "N1", $code);
    check("ods format: $code", $got === $want, $got);
}
if (!class_exists("koolreport\\excel\\ExportHandler") || !class_exists("PhpOffice\\PhpSpreadsheet\\IOFactory")) {
    echo "     (KoolReport Pro excel not installed: the .ods and .xls checks are skipped)\n";
    return;
}
$read = function ($bytes, $type) {
    $tmp = tempnam(sys_get_temp_dir(), "krf");
    file_put_contents($tmp, $bytes);
    $book = \PhpOffice\PhpSpreadsheet\IOFactory::createReader($type)->load($tmp);
    $out = array();
    foreach ($book->getAllSheets() as $sheet) {
        $out[$sheet->getTitle()] = $sheet->toArray(null, false, false);
    }
    if ($type === "Ods") {
        $zip = new \ZipArchive();
        $zip->open($tmp);
        $out["xml"] = $zip->getFromName("content.xml");
    } elseif ($type === "Xls") {
        $out["formats"] = $book->getSheet(0)->rangeToArray("A2:B2");
    }
    unlink($tmp);
    return $out;
};
$level = error_reporting(error_reporting() & ~E_DEPRECATED);   // PhpSpreadsheet's own
$report = $fileReport($otherSpec);
$ods = $report->exportFile("ods-1");
$inOds = $read($ods["content"], "Ods");
$rows = array(array("Day", "Amount", "code"), array(45322, 1200.5, "=1+1"), array(45351, -3, "1e5"));
check("ods: the values, texts as texts", $ods["name"] === "sales-" . date("Y-m-d") . ".ods" && $ods["type"] === "application/vnd.oasis.opendocument.spreadsheet" && array_keys($inOds) === array("Orders", "xml") && $inOds["Orders"] == $rows, json_encode($inOds));
$dom = new \DOMDocument();
check("ods: number and date formats", @$dom->loadXML($inOds["xml"]) && strpos($inOds["xml"], "<number:year number:style=\"long\"/>") !== false && strpos($inOds["xml"], "<number:text>$</number:text>") !== false
    && preg_match_all('/style:data-style-name="(N\d+)"/', $inOds["xml"], $m) >= 2 && !array_filter($m[1], function ($n) use ($inOds) { return strpos($inOds["xml"], "style style:name=\"$n\"") === false; }));
$xls = $report->exportFile("xls-1");
$inXls = $read($xls["content"], "Xls");
check("xls: the values and formats", $xls["type"] === "application/vnd.ms-excel" && $inXls["Orders"] == $rows && $inXls["formats"] == array(array("2024-01-31", "$1,200.50")), json_encode($inXls));
$own = $read($report->exportFile("own")["content"], "Ods");
check("ods: own sheets, one with only a chart is left out", array_keys($own) === array("One", "xml") && $own["One"][0][0] === "day", json_encode($own));
if (trait_exists("koolreport\\excel\\ExcelExportable")) {
    list($php, $files, $done) = $run($otherSpec, "EjectedBooks");
    foreach (array("makeOds1" => array("ods-1", "Ods"), "makeXls1" => array("xls-1", "Xls"), "makeOwn" => array("own", "Ods"), "makeX" => array("x", "Xlsx")) as $method => $of) {
        check("eject: the same workbook {$of[0]}", $read($php->$method(), $of[1]) == $read($report->exportFile($of[0])["content"], $of[1]));
    }
    $done();
}
error_reporting($level);
