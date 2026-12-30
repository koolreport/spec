<?php
/**
 * Tests for the report as an Excel workbook: what goes on which sheet, texts that stay texts, formats, and the same
 * workbook from an ejected report. Included by tests/run.php after print.php. The workbooks need koolreport/excel.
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

$widgetJson = '{"excelWidget":true,"type":"image","path":"' . str_replace("\\", "/", __DIR__) . '/no.png"}';
$bookSpec = array(
    "title" => "Sales {who}",
    "params" => array(
        "who" => array("type" => "string", "label" => "Who", "default" => "me"),
        "view" => array("type" => "string", "label" => "View", "options" => array("a", "b"), "default" => "a"),
    ),
    "data" => array(
        "sales_by_month" => array("rows" => array(
            array("month" => "2024-01", "day" => "2024-01-31", "amount" => 1200.5, "cost" => 700, "code" => "=1+1"),
            array("month" => "2024-02", "day" => "2024-02-29", "amount" => -300, "cost" => 650.25, "code" => "+84912345678"),
            array("month" => "2024-03", "day" => null, "amount" => 2100, "cost" => 900, "code" => $widgetJson),
            array("month" => "2024-04", "day" => "2024-04-30", "amount" => 10, "cost" => 0, "code" => "1e5"),
        )),
        "regions" => array("rows" => array(array("region" => "North", "total" => 5), array("region" => "South", "total" => 7))),
        "byRegion" => array("rows" => array(array("r" => "N", "c" => "x", "v" => 1500.5), array("r" => "S", "c" => "x", "v" => 3)),
            "steps" => array(array("pivot" => array("rows" => array("r"), "columns" => array("c"), "aggregates" => array("sum" => array("v")))))),
    ),
    "exports" => array("pdf-1" => array("type" => "pdf"), "excel-1" => array("type" => "xlsx")),
    "layout" => array(
        array("export" => array("pdf-1", "excel-1")),
        array("export" => array("xlsx"), "data" => "sales_by_month"),
        array("row" => array(
            array("widget" => "Card", "data" => "sales_by_month", "value" => "amount", "baseValue" => "cost", "title" => "Revenue {who}", "format" => array("value" => array("prefix" => "$", "decimals" => 2))),
            array("widget" => "Card", "value" => 5, "title" => "Five", "when" => array("view" => "b")),
        )),
        array("widget" => "google.ColumnChart", "data" => "sales_by_month", "columns" => array("month", "amount", "cost"), "title" => "Month {who}", "options" => array("isStacked" => true)),
        array("widget" => "chartjs.BarChart", "data" => "regions", "columns" => array("region", "total"), "title" => "Regions"),
        array("widget" => "Table", "data" => "sales_by_month", "showFooter" => true, "sorting" => array("amount" => "desc"), "columns" => array(
            "month" => array(), "day" => array("label" => "Day", "type" => "date"),
            "amount" => array("label" => "Amount", "type" => "number", "decimals" => 2, "prefix" => "$", "footer" => "sum"),
            "cost" => array("type" => "number", "thousandSep" => "", "format" => "value > 700 ? 'high' : 'low'"), "code" => array(),
        )),
        array("widget" => "google.Gauge", "data" => "regions", "columns" => array("region", "total")),
        array("widget" => "pivot.PivotTable", "data" => "byRegion"),
        array("widget" => "Table", "data" => "regions", "only" => "print"),
    ),
);
check("excel spec: valid", Validator::check($bookSpec) === array("errors" => array(), "warnings" => array()), json_encode(Validator::check($bookSpec)));
$plan = Excel::plan($bookSpec);
check("excel plan: a sheet per table, in the order of the page, print-only items left out", array_column($plan["sheets"], "name") === array("Regions", "Sales by month", "By region"), json_encode(array_column($plan["sheets"], "name")));
check("excel plan: a chart is on the sheet of its data", array_map(function ($s) { return count($s["charts"]); }, $plan["sheets"]) === array(1, 1, 0));
check("excel plan: a chart draws the sheet's own cells only when they are all its", Excel::book($bookSpec)[1]["layout"][1]["own"] === "sheet1" && Excel::book($bookSpec)[2]["layout"][1]["own"] === null);
check("excel warnings: what is not drawn, and where its data is", array_column(Excel::warnings($bookSpec), "message") === array("google.Gauge is not drawn in Excel: its data is on the sheet \"Regions\"."), json_encode(Excel::warnings($bookSpec)));
$names = Excel::plan(array("layout" => array_map(function ($store) { return array("widget" => "Table", "data" => $store); },
    array("top_products", "Top Products", "summary", "a/b:c?*[d]", str_repeat("long", 10), str_repeat("long", 10)))));
$names = array_column($names["sheets"], "name");
check("excel plan: sheet names Excel accepts, none twice", $names === array("Top products", "Top Products 2", "Summary 2", "A b c d", substr("L" . substr(str_repeat("long", 10), 1), 0, 31), "L" . substr(str_repeat("long", 10), 1, 28) . " 2"), json_encode($names));
check("excel formats: numbers", Excel::numberCode(array("prefix" => "$", "decimals" => 2)) === '"$"#,##0.00' && Excel::numberCode(array("suffix" => " 5\"", "thousandSep" => "")) === '#0" 5"\"');
check("excel formats: dates", Excel::dateCode("d/m/Y H:i") === "dd/mm/yyyy hh:mm" && Excel::dateCode("j M y") === "d mmm yy" && Excel::dateCode("\\W Y") === '"W" yyyy' && Excel::dateCode("W") === null);
check("excel cells: past Z, and back", \koolreport\spec\ExcelPlacer::split("AJ19") === array(36, 19) && (new \koolreport\spec\ExcelPlacer())->beside("Z3", 1, 2) === "AA5");

// A workbook made by hand: every kind of block, blocks beside and under each other, over data of any length
$sheetSpec = $bookSpec;
$sheetSpec["data"]["byRegion"] = array("rows" => array(array("r" => "N", "s" => "a", "c" => "x", "d" => "1", "v" => 1500.5), array("r" => "S", "s" => "b", "c" => "x", "d" => "2", "v" => 3),
    array("r" => "S", "s" => "a", "c" => "y", "d" => "1", "v" => 4)), "steps" => array(array("pivot" => array("rows" => array("r", "s"), "columns" => array("c", "d"), "aggregates" => array("sum" => array("v"))))));
$sheetSpec["data"]["none"] = array("from" => "regions", "steps" => array(array("filter" => array(array("total", ">", 1000)))));
$styled = array("bold" => true, "color" => "#FFFFFF", "background" => "#1F4E79");
$sheetSpec["exports"]["excel-1"] = array("type" => "xlsx", "x-y" => 1, "sheets" => array(
    array("name" => "All & more", "id" => "s1", "x-y" => 1, "layout" => array(
        array("text" => "Sales {who}", "bold" => true, "size" => 14, "color" => "#1F4E79", "id" => "b1", "x-y" => 1),
        array("inputs" => array("who", "view"), "place" => "right"),
        array("widget" => "Table", "data" => "sales_by_month", "limit" => 3, "sorting" => array("amount" => "desc"), "showFooter" => true, "header" => $styled, "columns" => array(
            "month" => array("width" => 30), "amount" => array("label" => "Amount", "prefix" => "$", "decimals" => 2, "footer" => "sum"), "code" => array())),
        array("widget" => "LineChart", "data" => "sales_by_month", "columns" => array("month", "amount", "cost"), "title" => "T {who}", "place" => "right", "legend" => "bottom", "showValues" => true,
            "xAxisTitle" => "Month", "yAxisTitle" => "USD", "width" => 6, "height" => 8),
        array("widget" => "BarChart", "data" => "none", "columns" => array("region", "total"), "place" => "under", "height" => 5),
        array("widget" => "Table", "data" => "regions", "place" => "right", "columns" => array("region" => array("width" => 22), "total" => array())),
        array("widget" => "PieChart", "data" => "regions", "columns" => array("region", "total"), "place" => "under"),
        array("figures" => array(array("title" => "Five", "value" => 5, "when" => array("view" => "b")),
            array("title" => "First {who}", "data" => "sales_by_month", "value" => "amount", "baseValue" => "cost", "format" => array("prefix" => "$")))),
        array("widget" => "PivotMatrix", "data" => "byRegion", "hideSubTotalRows" => true),
        array("text" => "After the pivot", "when" => array("view" => "b")),
        array("widget" => "PivotTable", "data" => "byRegion", "hideGrandTotalColumn" => true, "hideSubTotalColumns" => true, "showDataHeaders" => true, "place" => "under"),
        array("text" => "Beside", "place" => "right", "width" => 2),
        array("text" => "The end"),
    )),
    array("name" => "Only b", "layout" => array(array("widget" => "Table", "data" => "regions", "when" => array("view" => "b")))),
    array("name" => "Nothing yet", "layout" => array()),
    array("name" => "Plain", "layout" => array(array("widget" => "Table", "data" => "regions"), array("widget" => "ColumnChart", "data" => "regions", "place" => "right"))),
));
$checked = Validator::check($sheetSpec);
check("excel own sheets: valid", $checked === array("errors" => array(), "warnings" => array()), json_encode($checked));
check("excel own sheets: valid in strict mode", ($e = Validator::validate(array("layout" => array($bookSpec["layout"][4])) + $sheetSpec, array("strict" => true))) === array(), json_encode($e));
$wrong = function ($path, $value) use ($sheetSpec) {
    $spec = $sheetSpec;
    $at = &$spec["exports"]["excel-1"]["sheets"];
    foreach (explode("/", $path) as $key) {
        $at = &$at[$key];
    }
    $at = $value;
    return array_column(Validator::validate($spec), "path");
};
foreach (array("0/name" => "a/b", "3/name" => "ALL & MORE", "2/name" => "History", "0/layout/2/data" => "nope", "0/layout/2/widget" => "Gauge", "0/layout/2/limit" => 0, "0/layout/2/sorting" => array("amount" => "up"),
    "0/layout/2/header/color" => "red", "0/layout/2/header/x" => 1, "0/layout/2/columns/amount/formatValue" => "strtoupper", "0/layout/2/columns/amount/footer" => "system", "0/layout/2/columns/month/width" => "9px",
    "0/layout/3/columns" => array("month"), "0/layout/3/place" => "A25", "0/layout/3/legend" => "none", "0/layout/1/inputs/0" => "nobody", "0/layout/7/figures/1/data" => "nope", "0/layout/7/figures/1/format/decimals" => 99,
    "0/layout/8/headerMap" => "strtoupper", "0/layout/8/rowSort" => array("v" => "strcmp"), "0/layout/8/data" => "regions", "0/layout/2/when" => array("nobody" => 1), "0/layout/0/size" => 500, "0/layout/0/id" => "s1", "3/layout" => "x") as $path => $value) {
    $found = $wrong($path, $value);
    $want = "exports.excel-1.sheets[" . preg_replace(array('#^(\d+)#', '#/(\d+)#', '#/#'), array('$1]', '[$1]', "."), $path);
    check("excel own sheets, refused: $path", count($found) === 1 && ($found[0] === $want || $found[0] === "$want.id" || $path === "0/layout/2/when" && $found[0] === "$want.nobody" || $path === "0/layout/2/sorting"), json_encode(array($found, $want)));
}
$old = $sheetSpec;
$old["exports"]["excel-1"]["sheets"][3] = array("name" => "Plain", "blocks" => $old["exports"]["excel-1"]["sheets"][3]["layout"]);
$old = Validator::validate($old);
check("excel own sheets: \"blocks\" (before 1.0) is told its name", count($old) === 1 && $old[0]["path"] === "exports.excel-1.sheets[3].blocks" && strpos($old[0]["message"], "\"layout\"") !== false, json_encode($old));
check("excel own sheets: explained", strpos($text = Explainer::explain($sheetSpec), "Export excel-1 (Excel)") !== false && strpos($text, "by amount from high to low, to the right") === false && strpos($text, "the first 3 rows, by amount from high to low") !== false, $text);
$missing = Excel::missing($sheetSpec, "excel-1");
check("excel own sheets: data only the page shows, as sheets to add", array_column($missing, "name") === array() && array_column(Excel::missing(mutate($sheetSpec, "exports.excel-1.sheets", array($sheetSpec["exports"]["excel-1"]["sheets"][3])), "excel-1"), "name")
    === array("Summary", "Sales by month", "By region"), json_encode(Excel::missing(mutate($sheetSpec, "exports.excel-1.sheets", array($sheetSpec["exports"]["excel-1"]["sheets"][3])), "excel-1")));
check("excel own sheets: no notes about the page", Excel::warnings($sheetSpec, "excel-1") === array());
$drafted = $bookSpec;
// what the database does not know is an empty cell in a table of the page, not 0; a real 0 is one. The exported PHP too
$unknown = array("version" => 1, "data" => array("d" => array("rows" => array(array("m" => "x", "a" => null), array("m" => "y", "a" => 0)))), "layout" => array(array("widget" => "Table", "data" => "d", "columns" => array("m" => array(), "a" => array("type" => "number", "decimals" => 2)))));
$report = new \koolreport\spec\SpecReport($unknown, array("strict" => true));
$report->run();
preg_match_all('~<td rv="[^"]*"[^>]*>(.*?)</td>~s', $report->render(true), $cells);
check("table: unknown is empty, 0 is 0", array_map("trim", $cells[1]) === array("x", "", "y", "0.00"), json_encode($cells[1]));
check("table: unknown is empty in the exported PHP", strpos(json_encode(\koolreport\spec\Ejector::eject($unknown, "Unknown", array("strict" => true))), "emptyValue") !== false);
// whether more is good or bad, nobody said: the change on a card is grey, unless the report has a style of its own
$card = function ($more = array()) { return array("version" => 1, "data" => array("d" => array("rows" => array(array("a" => 5, "b" => 4)))), "layout" => array(array("widget" => "Card", "data" => "d", "value" => "a", "baseValue" => "b") + $more)); };
$shown = function ($spec) { $r = new \koolreport\spec\SpecReport($spec); $r->run(); return preg_match('~<div class="card-indicator[^>]*>~', $r->render(true), $m) ? $m[0] : null; };
check("card: the change is grey", strpos((string) $shown($card()), "color:#666") !== false, (string) $shown($card()));
check("card: a style of its own stays", strpos((string) $shown($card(array("cssStyle" => array("indicator" => "color:navy")))), "#666") === false);
check("card: grey in the exported PHP", strpos(json_encode(\koolreport\spec\Ejector::eject($card(), "Change")), "color:#666") !== false);
// a column with a total brings the row of totals, as on the page; "showFooter": false hides it
$totals = function ($more) {
    $sheets = Excel::draft(array("version" => 1, "data" => array("d" => array("rows" => array(array("m" => 1, "a" => 5)))), "layout" => array(array("widget" => "Table", "data" => "d", "columns" => array("m" => array(), "a" => array("footer" => "sum"))) + $more)));
    return isset($sheets["sheets"][0]["layout"][0]["showFooter"]);
};
check("excel: a total without showFooter", $totals(array()) && $totals(array("showFooter" => true)) && !$totals(array("showFooter" => false)));
$drafted["exports"]["excel-1"] += json_decode(json_encode(Excel::draft($bookSpec)), true);
check("excel draft: valid sheets that makes the same book", Validator::validate($drafted) === array() && Excel::book($drafted, "excel-1") == Excel::book($bookSpec, "excel-1"), json_encode(Validator::validate($drafted)));

if (class_exists("koolreport\\excel\\ExportHandler") && class_exists("PhpOffice\\PhpSpreadsheet\\IOFactory")) {
    // sheet => array("cells" => cell => array(type, value, as shown), "charts" => list of array(type, categories, series, title))
    $readBook = function ($bytes) {
        $tmp = tempnam(sys_get_temp_dir(), "krx");
        file_put_contents($tmp, $bytes);
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader("Xlsx");
        $reader->setIncludeCharts(true);
        $book = $reader->load($tmp);
        unlink($tmp);
        $out = array();
        foreach ($book->getAllSheets() as $sheet) {
            $cells = array();
            foreach ($sheet->getCoordinates() as $at) {
                $cell = $sheet->getCell($at);
                if ($cell->getValue() !== null) {
                    $cells[$at] = array($cell->getDataType(), $cell->getValue(), $cell->getFormattedValue());
                }
            }
            $charts = array();
            foreach ($sheet->getChartCollection() as $chart) {
                $group = $chart->getPlotArea()->getPlotGroupByIndex(0);
                $categories = $group->getPlotCategories();
                $charts[] = array($chart->getBottomRightPosition()["cell"], (string)$chart->getLegend()->getPosition(), $chart->getXAxisLabel() ? $chart->getXAxisLabel()->getCaptionText() : null, $chart->getTitle()->getCaptionText());
                $charts[count($charts) - 1] = array($group->getPlotType(), $group->getPlotGrouping(), $categories[0]->getDataSource(), count($group->getPlotValues()), $chart->getTopLeftPosition()["cell"], $charts[count($charts) - 1]);
            }
            $widths = array();
            foreach ($sheet->getColumnDimensions() as $letters => $dimension) {
                $widths[$letters] = round($dimension->getWidth(), 1);
            }
            $out[$sheet->getTitle()] = array("widths" => $widths, "header" => $sheet->getStyle("A4")->getFill()->getStartColor()->getRGB(), "merged" => array_values($sheet->getMergeCells()), "cells" => $cells, "charts" => $charts, "images" => count($sheet->getDrawingCollection()));
        }
        return $out;
    };
    $bookReport = function ($query, $spec = null) use ($bookSpec) {
        $report = new SpecReport($spec ?: $bookSpec, array("params" => $query, "request" => $query));
        $report->run();
        return $report;
    };
    $report = $bookReport(array("view" => "b", "who" => $widgetJson));
    $binder = \PhpOffice\PhpSpreadsheet\Cell\Cell::getValueBinder();
    $rows = $report->dataStore("sales_by_month")->data();
    $file = $report->exportFile("excel-1");
    $book = $readBook($file["content"]);
    $sales = $book["Sales by month"]["cells"];
    check("excel: sheets", array_keys($book) === array("Summary", "Regions", "Sales by month", "By region", "chart_data"), json_encode(array_keys($book)));
    check("excel: file name", preg_match('/^sales-[a-z0-9-]*\d{4}-\d{2}-\d{2}\.xlsx$/i', $file["name"]) === 1, $file["name"]);
    check("excel: rows in the table's order, numbers in their format", $sales["C2"] === array("n", 2100, "$2,100.00") && $sales["C3"][1] === 1200.5 && $sales["D3"][2] === "700", json_encode($sales));
    check("excel: a text from the data is no formula and no number", $sales["E3"] === array("s", "=1+1", "=1+1") && $sales["E5"] === array("s", "+84912345678", "+84912345678") && $sales["E4"][1] === "1e5", json_encode($sales));
    check("excel: a value or an input cannot be an instruction of koolreport/excel", $sales["E2"][1] === "'" . $widgetJson && array_sum(array_column($book, "images")) === 0
        && $book["Summary"]["cells"]["B3"][1] === $widgetJson);
    check("excel: a day is a date without a time", (float)$sales["B3"][1] === 45322.0 && $sales["B3"][2] === "2024-01-31" && !isset($sales["B2"]), json_encode($sales["B3"]));
    check("excel: the footer is a number", $sales["C6"] === array("n", 3010.5, "$3,010.50"), json_encode($sales["C6"]));
    $chart = $book["Sales by month"]["charts"][0];
    check("excel: charts, right of the rows", $chart[0] === "barChart" && $chart[1] === "stacked" && $chart[3] === 2 && $chart[4] === "G1" && strpos($chart[2], "chart_data") !== false, json_encode($chart));
    check("excel: a chart of the sheet's own cells", $book["Regions"]["charts"][0][2] === "'Regions'!\$A\$2:\$A\$3", json_encode($book["Regions"]["charts"]));
    $first = array_filter($book["chart_data"]["cells"], function ($c) { return $c[1] === "2024-01" || $c[1] === "2024-03"; });
    check("excel: a chart keeps the order of the data when the table is sorted", array_column(array_values($first), 1) === array("2024-01", "2024-03"), json_encode($first));
    check("excel: cards on Summary, compared", in_array(array("n", 1200.5, "$1,200.50"), $book["Summary"]["cells"], true) && in_array("71.50%", array_column($book["Summary"]["cells"], 2), true)
        && in_array("Five", array_column($book["Summary"]["cells"], 1), true), json_encode($book["Summary"]["cells"]));
    check("excel: a pivot's cells are numbers", in_array(array("n", 1500.5, "1,501"), $book["By region"]["cells"], true), json_encode($book["By region"]["cells"]));
    check("excel: the report is as it was after", $report->dataStore("sales_by_month")->data() === $rows && \PhpOffice\PhpSpreadsheet\Cell\Cell::getValueBinder() === $binder && $report->excelExportHandler === null);
    ob_start();
    $report->render();
    check("excel: the page renders after", strpos(ob_get_clean(), "href=\"?") !== false);
    $other = $readBook($bookReport(array("view" => "a"))->exportFile("excel-1")["content"]);
    check("excel: a card's \"when\"", !in_array("Five", array_column($other["Summary"]["cells"], 1), true));
    $alone = $bookSpec;   // the table is the first widget of the store here: its columns are the file's
    $alone["layout"] = array($bookSpec["layout"][1], $bookSpec["layout"][5]);
    $alone = new SpecReport($alone);
    $one = $readBook($alone->run()->exportFile("xlsx", "sales_by_month")["content"]);
    $one = reset($one);
    check("excel, one store: texts, formats, no footer", $one["cells"]["E2"] === array("s", "=1+1", "=1+1") && $one["cells"]["C2"][2] === "$1,200.50" && $one["cells"]["B2"][2] === "2024-01-31" && !isset($one["cells"]["C6"]), json_encode($one["cells"]));
    $inData = new SpecReport(array("data" => array("x" => array("rows" => array(array("n" => "a", "v" => 1500)), "steps" => array(array("meta" => array("v" => array("type" => "number", "prefix" => "$")))))),
        "exports" => array("excel-1" => array("type" => "xlsx")), "layout" => array(array("widget" => "Table", "data" => "x", "showFooter" => true, "columns" => array("n" => array(), "v" => array("footer" => "sum"))))));
    $inData = $readBook($inData->run()->exportFile("excel-1")["content"]);
    check("excel: a footer has the format set on the data", $inData["X"]["cells"]["B3"][2] === "$1,500", json_encode($inData["X"]["cells"]));
    try {
        $none = new SpecReport(array("data" => array("x" => array("rows" => array(array("a" => 1)))), "layout" => array(array("text" => "T")), "exports" => array("excel-1" => array("type" => "xlsx"))));
        $none->run();
        $none->exportFile("excel-1");
        check("excel: nothing to show is a clear error", false);
    } catch (SpecException $e) {
        check("excel: nothing to show is a clear error", strpos($e->getMessage(), "shows data") !== false);
    }

    // The cells the blocks say they have are the ones they fill, whatever is shown, and no two blocks share one
    foreach (array("a", "b") as $view) {
        $own = $bookReport(array("view" => $view), $sheetSpec);
        $bytes = $own->exportFile("excel-1")["content"];
        $made = $readBook($bytes);
        $names = $view === "a" ? array("All & more", "Plain") : array("All & more", "Only b", "Plain");
        check("excel own sheets $view: sheets with nothing to show are left out", array_diff(array_keys($made), array("chart_data")) === $names, json_encode(array_keys($made)));
        $used = array();
        $clash = array();
        foreach ($own->excelBlocks as $b) {
            if ($b["sheet"] !== "All & more") {
                continue;
            }
            foreach (\PhpOffice\PhpSpreadsheet\Cell\Coordinate::extractAllCellReferencesInRange($b["range"]) as $cell) {
                $clash = array_merge($clash, isset($used[$cell]) ? array("$cell: {$used[$cell]} and {$b["path"]}") : array());
                $used[$cell] = $b["path"] . " " . $b["kind"] . " " . $b["range"];
            }
        }
        check("excel own sheets $view: no two blocks on one cell", $clash === array(), json_encode($clash));
        $outside = array_diff_key($made["All & more"]["cells"], $used);
        check("excel own sheets $view: nothing outside its block", $outside === array(), json_encode(array($outside, $own->excelBlocks)));
        $short = array();   // a block as large as it says: something in its last row and its last column
        foreach ($own->excelBlocks as $b) {
            list($from, $to) = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::rangeBoundaries($b["range"]);
            $row = $column = $b["kind"] === "chart" || $b["kind"] === "text" ? 1 : 0;
            foreach ($made[$b["sheet"]]["cells"] as $at => $cell) {
                list($c, $r) = \koolreport\spec\ExcelPlacer::split($at);
                $row += $r == $to[1] && $c >= $from[0] && $c <= $to[0] ? 1 : 0;
                $column += $c == $to[0] && $r >= $from[1] && $r <= $to[1] ? 1 : 0;
            }
            $short = array_merge($short, $row && $column ? array() : array($b));
        }
        check("excel own sheets $view: blocks as large as they say", $short === array(), json_encode($short));
    }
    $all = $made["All & more"];
    check("excel own sheets: first rows, order, total, header, width", array($all["cells"]["A4"][1], $all["cells"]["A5"][1], $all["cells"]["A7"][1], $all["cells"]["B8"][2], $all["header"], $all["widths"]["A"]) == array("month", "2024-03", "2024-04", "$3,310.50", "1F4E79", 30.0), json_encode($all));
    check("excel own sheets: a width of a table that starts further right", in_array(22.0, array_diff_key($all["widths"], array("A" => 1))), json_encode($all["widths"]));
    check("excel own sheets: chart options", $all["charts"][0][5] === array("J11", "b", "Month", "T me") && count($all["charts"]) === 2, json_encode($all["charts"]));
    check("excel own sheets: a chart of every column of the data draws the table's cells", strpos($made["Plain"]["charts"][0][2], "'Plain'!") === 0, json_encode($made["Plain"]["charts"]));
    try {
        $bookReport(array("view" => "a"), mutate($sheetSpec, "exports.excel-1.sheets", array($sheetSpec["exports"]["excel-1"]["sheets"][1])))->exportFile("excel-1");
        check("excel own sheets: nothing to show is a clear error", false);
    } catch (SpecException $e) {
        check("excel own sheets: nothing to show is a clear error", strpos($e->getMessage(), "no sheet of \"excel-1\"") !== false, $e->getMessage());
    }

    // Two workbooks in one report, made one after the other
    $two = $sheetSpec;
    $two["exports"]["plain"] = array("type" => "xlsx", "title" => "Page", "sheets" => array(array("name" => "Mine", "layout" => array(array("widget" => "Table", "data" => "regions")))));
    $two["exports"]["page"] = array("type" => "xlsx");
    $report = $bookReport(array(), $two);
    $names = array();
    foreach (array("plain", "page", "excel-1", "plain") as $name) {
        $names[] = array_values(array_diff(array_keys($readBook($report->exportFile($name)["content"])), array("chart_data")));
    }
    check("excel: several workbooks, each its own sheets", $names === array(array("Mine"), array("Summary", "Regions", "Sales by month", "By region"), array("All & more", "Plain"), array("Mine")), json_encode($names));
    check("excel: the blocks' places name the export", $report->excelBlocks[0]["path"] === "exports.plain.sheets[0].layout[0]");

    $files = Ejector::eject($bookSpec, "EjectedBook");
    $sheetFiles = Ejector::eject($sheetSpec, "EjectedSheets");
    check("eject excel: a view of its own, an import that knows it", isset($files["EjectedBookExcel1.view.php"]) && Ejector::import($files)["edited"] === array()
        && Ejector::import(array("EjectedBookExcel1.view.php" => "x") + $files)["edited"] === array("EjectedBookExcel1.view.php"));
    if (trait_exists("koolreport\\inputs\\Bindable")) {
        $dir = sys_get_temp_dir() . "/krspec-excel-" . getmypid();
        @mkdir($dir);
        file_put_contents("$dir/EjectedBook.php", $files["EjectedBook.php"]);
        file_put_contents("$dir/EjectedBookExcel1.view.php", $files["EjectedBookExcel1.view.php"]);
        require_once "$dir/EjectedBook.php";
        foreach (array(array(), array("view" => "b", "who" => $widgetJson)) as $query) {
            $_GET = $query;
            $php = new EjectedBook();
            $php->run();
            $mine = $readBook($php->makeExcel1());
            $theirs = $readBook($bookReport($query)->exportFile("excel-1")["content"]);
            check("eject excel: the same workbook " . count($query), $mine === $theirs, json_encode(array($mine, $theirs)));
            $php = new EjectedBook();
            $php->run();
            check("eject excel: the same data store " . count($query), $readBook($php->excel("sales_by_month")) === $readBook($bookReport($query)->exportFile("xlsx", "sales_by_month")["content"]));
        }
        file_put_contents("$dir/EjectedSheets.php", $sheetFiles["EjectedSheets.php"]);
        file_put_contents("$dir/EjectedSheetsExcel1.view.php", $sheetFiles["EjectedSheetsExcel1.view.php"]);
        require_once "$dir/EjectedSheets.php";
        foreach (array(array(), array("view" => "b", "who" => $widgetJson)) as $query) {
            $_GET = $query;
            $php = new EjectedSheets();
            $mine = $readBook($php->run()->makeExcel1());
            $theirs = $readBook($bookReport($query, $sheetSpec)->exportFile("excel-1")["content"]);
            $differ = array();
            foreach ($theirs as $name => $sheet) {
                foreach ($sheet as $what => $v) {
                    if (!isset($mine[$name][$what]) || $mine[$name][$what] !== $v) {
                        $differ[] = array($name, $what, isset($mine[$name][$what]) ? $mine[$name][$what] : null, $v);
                    }
                }
            }
            check("eject excel own sheets: the same workbook " . count($query), $mine === $theirs, json_encode($differ));
        }
        unlink("$dir/EjectedSheets.php");
        unlink("$dir/EjectedSheetsExcel1.view.php");
        $_GET = array();
        unlink("$dir/EjectedBook.php");
        unlink("$dir/EjectedBookExcel1.view.php");
        rmdir($dir);
    }
    $laravel = Ejector::eject($bookSpec, "EjectedBook", array("framework" => "laravel"));
    check("eject excel: Laravel serves both", isset($laravel["app/Reports/EjectedBookExcel1.view.php"]) && strpos($laravel["app/Http/Controllers/EjectedBookController.php"], "\"makeExcel1\"") !== false
        && strpos($laravel["app/Http/Controllers/EjectedBookController.php"], "\$report->excel(\$store)") !== false);
} else {
    echo "     (KoolReport Pro excel not installed: the workbooks are skipped)\n";
}
