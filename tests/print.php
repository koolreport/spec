<?php
/**
 * Tests for the report on paper: "exports" of the types pdf, png and jpg, "pageBreak", "only", the whole-report PDF, its engines' options, and the
 * ejected print view. Included by tests/run.php after export.php. The PDFs themselves are made only where an engine
 * is installed: CHROME_PATH=/path/to/chrome, koolreport/printpdf (mPDF), koolreport/export with its PhantomJS binary.
 */

use koolreport\spec\Ejector;
use koolreport\spec\Explainer;
use koolreport\spec\Pdf;
use koolreport\spec\PrintMode;
use koolreport\spec\Registry;
use koolreport\spec\SpecException;
use koolreport\spec\SpecReport;
use koolreport\spec\Validator;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

$paperRows = array();
for ($i = 1; $i <= 30; $i++) {
    $paperRows[] = array("name" => "Item-$i-end", "v" => $i);
}
$paperSpec = array(
    "title" => "Sales {who}",
    "about" => array("purpose" => "ABOUT-TEXT"),
    "exports" => array("pdf-1" => array("type" => "pdf", "orientation" => "landscape", "margin" => "1.5cm", "header" => "For {who}", "footer" => "Page {page} of {pages}, {date}")),
    "params" => array("who" => array("type" => "string", "label" => "Who", "default" => "me")),
    "data" => array("items" => array("rows" => $paperRows)),
    "layout" => array(
        array("export" => array("pdf-1")),
        array("export" => array("csv"), "data" => "items"),
        array("form" => array("who")),
        array("text" => "SCREEN-TEXT", "only" => "screen"),
        array("text" => "PAPER-TEXT", "only" => "print"),
        array("row" => array(
            array("widget" => "google.ColumnChart", "data" => "items", "columns" => array("name", "v"), "options" => array("animation" => array("startup" => true))),
            array("widget" => "Card", "value" => 5, "title" => "CARD-TITLE", "span" => 3),
            array("text" => "SCREEN-CELL", "only" => "screen", "span" => 3),
        )),
        array("widget" => "Table", "data" => "items", "paging" => array("pageSize" => 5), "pageBreak" => true),
    ),
);
check("print spec: valid", Validator::check($paperSpec) === array("errors" => array(), "warnings" => array()), json_encode(Validator::check($paperSpec)));
$paperReport = function ($spec, $query = array(), $options = array()) {
    $report = new SpecReport($spec, $options + array("params" => $query, "request" => $query));
    $report->run();
    return $report;
};

foreach (array(
    array("exports that are no object", "exports", "A4", "exports", "must be an object"),
    array("exports that are a list", "exports", array(array("type" => "pdf")), "exports", "must be an object"),
    array("an export's name with a space", "exports", array("pdf 1" => array("type" => "pdf")), "exports.pdf 1", "letters, digits"),
    array("an export without a type", "exports.b", array("paper" => "A4"), "exports.b.type", "pdf, png, jpg, xlsx"),
    array("an export of an unknown type", "exports.b", array("type" => "docx"), "exports.b.type", "pdf, png, jpg, xlsx"),
    array("an unknown key of a PDF", "exports.pdf-1.size", "A4", "exports.pdf-1.size", "unknown key"),
    array("sheets on a PDF", "exports.pdf-1.sheets", array(), "exports.pdf-1.sheets", "unknown key"),
    array("a footer on a picture", "exports.b", array("type" => "png", "footer" => "x"), "exports.b.footer", "unknown key"),
    array("a paper for a workbook", "exports.b", array("type" => "xlsx", "paper" => "A4"), "exports.b.paper", "unknown key"),
    array("an export's title that is no text", "exports.pdf-1.title", 5, "exports.pdf-1.title", "a text"),
    array("a link to an export that is not there", "layout.0.export", array("pdf-2"), "layout[0].export[0]", "defined: pdf-1"),
    array("a link to a type", "layout.0.export", array("pdf"), "layout[0].export[0]", "must name a file of \"exports\""),
    array("an unknown paper", "exports.pdf-1.paper", "B5", "exports.pdf-1.paper", "A3, A4, A5, Letter, Legal"),
    array("an unknown orientation", "exports.pdf-1.orientation", "wide", "exports.pdf-1.orientation", "portrait, landscape"),
    array("a margin without a unit", "exports.pdf-1.margin", "10", "exports.pdf-1.margin", "cm, mm or in"),
    array("a margin that is CSS", "exports.pdf-1.margin", "1cm; } body { display: none", "exports.pdf-1.margin", "cm, mm or in"),
    array("a margin with a line break", "exports.pdf-1.margin", "1cm\n", "exports.pdf-1.margin", "cm, mm or in"),
    array("a header that is not text", "exports.pdf-1.header", array("x"), "exports.pdf-1.header", "must be a text"),
    array("an export with data", "layout.0.data", "items", "layout[0].export[0]", "in an export node of its own"),
    array("csv without data", "layout.0.export", array("csv", "pdf-1"), "layout[0].export[0]", "add \"data\""),
    array("pageBreak that is not true or false", "layout.6.pageBreak", "yes", "layout[6].pageBreak", "true to start"),
    array("pageBreak inside a row", "layout.5.row.1.pageBreak", true, "layout[5].row[1].pageBreak", "put it on the row"),
    array("only with another word", "layout.6.only", "pdf", "layout[6].only", "\"screen\" or \"print\""),
    array("only on a form", "layout.2.only", "print", "layout[2].only", "never printed"),
    array("pageBreak on download links", "layout.0.pageBreak", true, "layout[0].pageBreak", "never printed"),
) as $c) {
    $errors = errorsFor(mutate($paperSpec, $c[1], $c[2]));
    check("rejects: " . $c[0], hasError($errors, $c[3], $c[4]), implode(" | ", $errors));
}
$named = mutate($paperSpec, "params.page", array("type" => "integer", "default" => 7));
check("warns: {page} in a footer is the page number, not an input called page", in_array("exports.pdf-1.footer", array_column(Validator::check($named)["warnings"], "path"), true));
check("pageBreak and only on a row are valid", !errorsFor(mutate(mutate($paperSpec, "layout.5.pageBreak", true), "layout.5.only", "print")));

// The screen
ob_start();
$paperReport($paperSpec)->render();
$screen = ob_get_clean();
check("screen: no print-only item, the screen-only ones, a PDF link", strpos($screen, "PAPER-TEXT") === false && strpos($screen, "SCREEN-TEXT") !== false
    && strpos($screen, "SCREEN-CELL") !== false && strpos($screen, "href=\"?__export=pdf-1\">Download (PDF)</a>") !== false);
check("request: the whole report", $paperReport($paperSpec, array("__export" => "pdf-1"))->exportRequest() === array("pdf-1", null));
check("request: an export with a store, csv of the whole report: not offered", $paperReport($paperSpec, array("__export" => "pdf-1", "__export_data" => "items"))->exportRequest() === null
    && $paperReport($paperSpec, array("__export" => "csv"))->exportRequest() === null);

// The page
$paper = $paperReport($paperSpec, array("who" => "<b>x</b>"))->printHtml("pdf-1", "chrome");
check("paper: every row, no paging", substr_count($paper, "-end") >= 30 && strpos($paper, "display:none;") === false && strpos($paper, "<nav") === false);
check("paper: no form, links, about or screen-only item", strpos($paper, "<form") === false && strpos($paper, "__export") === false && strpos($paper, "ABOUT-TEXT") === false
    && strpos($paper, "SCREEN-TEXT") === false && strpos($paper, "SCREEN-CELL") === false && strpos($paper, "PAPER-TEXT") !== false);
check("paper: the title's input is text", strpos($paper, "<h1>Sales &lt;b&gt;x&lt;/b&gt;</h1>") !== false && strpos($paper, "<b>x") === false);
check("paper: a cell left out gives its width to the others", strpos($paper, "width:66.67%") !== false && strpos($paper, "width:33.33%") !== false, $paper);
check("paper: size, margin and page break", strpos($paper, "size: 297mm 210mm; margin: 15mm;") !== false && strpos($paper, "class=\"print-item print-page\"") !== false);
check("paper: where the page has its form, what was chosen, as text", strpos($paper, "<p>Who: &lt;b&gt;x&lt;/b&gt;</p>") !== false
    && strpos($paper, "<p>Who: ") < strpos($paper, "PAPER-TEXT"), $paper);
$chosen = function ($layout, $more = array(), $query = array(), $name = "pdf-1") use ($paperReport) {
    $params = array("year" => array("type" => "string", "label" => "Year", "allowAll" => true, "default" => "2026"),
        "period" => array("type" => "dateRange", "label" => "Period", "default" => array("2026-01-01", "2026-03-31")),
        "of" => array("type" => "list", "label" => "Lines", "options" => array(array("value" => "a", "label" => "Planes"), array("value" => "b", "label" => "Ships")), "default" => array("a", "b")),
        "hidden" => array("type" => "string", "default" => "HIDDEN"));
    $html = $paperReport($more + array("params" => $params, "data" => array("items" => array("rows" => array(array("v" => 1)))), "layout" => $layout, "exports" => array("pdf-1" => array("type" => "pdf"), "own" => array("type" => "pdf", "layout" => array(array("text" => "OWN"))))), $query)->printHtml($name);
    preg_match_all('/<p>(.*?)<\/p>/', $html, $m);
    return $m[1];
};
check("paper: the form the page puts at its top by itself: every labelled input, by the labels of its choices", $chosen(array(array("text" => "A"))) === array("Year: 2026 \u{00B7} Period: 2026-01-01 – 2026-03-31 \u{00B7} Lines: Planes, Ships", "A"), $chosen(array(array("text" => "A"))));
check("paper: all of them is said too", $chosen(array(array("form" => array("year"))), array(), array("year" => "all")) === array("Year: All"));
check("paper: a form beside other items, and one that is hidden", $chosen(array(array("row" => array(array("text" => "A"), array("form" => array("year")))))) === array("A", "Year: 2026")
    && $chosen(array(array("form" => array()), array("text" => "A"))) === array("A"));
check("paper: a layout of its own says what it wants", $chosen(array(array("form" => array("year"))), array(), array(), "own") === array("OWN"));
$plain = $paperReport($paperSpec)->printHtml("pdf-1", "mpdf");
check("paper: mPDF's page has no chart, and the card takes the row", strpos($plain, "GoogleChart") === false && stripos($plain, "googlechart") === false && strpos($plain, "print-card\" style=\"width:100%") !== false);
$after = $paperReport($paperSpec);
$after->printHtml("pdf-1", "chrome");
ob_start();
$after->render();
check("paper: the screen page is the same after printing", strpos(ob_get_clean(), "SCREEN-TEXT") !== false);

$s = function ($class, $settings) { return PrintMode::settings($class, $settings); };
check("settings: charts are drawn at once", $s("koolreport\\chartjs\\BarChart", array())["options"]["animation"] === false
    && $s("koolreport\\echarts\\BarChart", array())["options"]["animation"] === false
    && $s("koolreport\\apexcharts\\BarChart", array("options" => array("chart" => array("stacked" => true))))["options"]["chart"]
        === array("stacked" => true, "animations" => array("enabled" => false), "toolbar" => array("show" => false))
    && $s("koolreport\\widgets\\google\\BarChart", array("options" => array("animation" => array("startup" => true)))) === array());
$grid = $s("koolreport\\datagrid\\DataTables", array("plugins" => array("Buttons", "RowGroup"), "options" => array("paging" => true, "dom" => "Bfrtip", "order" => array(array(1, "desc")))));
check("settings: DataTables shows every row, keeps its order and grouping, no tools", $grid === array("plugins" => array("RowGroup"),
    "options" => array("paging" => false, "order" => array(array(1, "desc")), "searching" => false, "info" => false)), json_encode($grid));
check("css text: nothing in a value ends the string or the style", PrintMode::cssString("a\"</style>\\\nü") === "\"a\\22 \\3c \\2f style\\3e \\5c \\a \\fc \"", PrintMode::cssString("a\"</style>\\\nü"));

check("engines: what each leaves out is said", array_column(Pdf::warnings($paperSpec, "mpdf"), "path") === array("layout[5].row[0]") && Pdf::warnings($paperSpec, "chrome") === array()
    && count(Pdf::warnings(array("layout" => array(array("widget" => "apexcharts.BarChart", "data" => "x", "id" => "a1"))), "phantomjs")) === 1);
foreach (array(
    array(array("engine" => "word"), "must be one of"), array(array("engine" => "chrome"), "needs \"binary\""), array(array("engine" => "cloud"), "needs \"token\""),
    array(array("engin" => "chrome"), "unknown key"), array("chrome", "must be an array"),
) as $c) {
    try {
        $paperReport($paperSpec, array(), array("export" => array("pdf" => $c[0])));
        check("rejects the option export: " . json_encode($c[0]), false);
    } catch (SpecException $e) {
        check("rejects the option export: " . json_encode($c[0]), strpos($e->getMessage(), $c[1]) !== false, $e->getMessage());
    }
}
try {
    $paperReport($paperSpec, array(), array("export" => array("pdf" => array("engine" => "chrome", "binary" => "/nope/chrome"))))->exportFile("pdf-1");
    check("a missing Chrome: a clear error", false);
} catch (SpecException $e) {
    check("a missing Chrome: a clear error, no path in it", strpos($e->getMessage(), "no program at") !== false && strpos($e->getMessage(), "/nope") === false);
}
if (DIRECTORY_SEPARATOR === "/") {
    $slow = tempnam(sys_get_temp_dir(), "krslow");
    file_put_contents($slow, "#!/bin/sh\nsleep 30\n");
    chmod($slow, 0755);
    $t = microtime(true);
    try {
        $paperReport($paperSpec, array(), array("export" => array("pdf" => array("engine" => "chrome", "binary" => $slow, "timeout" => 1))))->exportFile("pdf-1");
        check("an engine that hangs is stopped", false);
    } catch (SpecException $e) {
        check("an engine that hangs is stopped", strpos($e->getMessage(), "did not finish in 1 seconds") !== false && microtime(true) - $t < 5, $e->getMessage());
    }
    unlink($slow);
}
check("no temporary folder stays behind", !glob(sys_get_temp_dir() . "/krspec-pdf-*") && !glob(sys_get_temp_dir() . "/report-*"));
$words = Explainer::explain($paperSpec, "markdown");
check("explain: the PDF, the paper, breaks and where items show", strpos($words, "a link to download pdf-1") !== false && strpos($words, "Export pdf-1 (PDF)") !== false && strpos($words, "It shows what the page does") !== false
    && strpos($words, "on a new page") !== false && strpos($words, "on the screen only") !== false && strpos($words, "on paper only") !== false, $words);

// Ejected
$engines = array("phantomjs", "chrome", "mpdf", "cloud");
foreach ($engines as $engine) {
    $option = array("engine" => $engine, "binary" => "/secret/place", "token" => "SECRET-TOKEN");
    $files = Ejector::eject($paperSpec, "Paper", array("export" => array("pdf" => $option)));
    $all = implode("\n", $files);
    check("eject $engine: a view and a method per export, the download; no path or token", array_keys($files) === array("Paper.php", "Paper.view.php", "PaperPdf1.view.php", "index.php")
        && strpos($files["Paper.php"], "public function makePdf1()") !== false && strpos($files["index.php"], "\"makePdf1\", \"application/pdf\"") !== false
        && strpos($all, "SECRET-TOKEN") === false && strpos($all, "/secret/place") === false, implode(",", array_keys($files)));
    foreach ($files as $name => $code) {
        $tmp = tempnam(sys_get_temp_dir(), "krlint");
        file_put_contents($tmp, $code);
        $lint = array();
        exec(escapeshellarg(PHP_BINARY) . " -l " . escapeshellarg($tmp) . " 2>&1", $lint, $status);
        unlink($tmp);
        if ($status !== 0) {
            check("eject $engine: $name is valid PHP", false, implode(" ", $lint));
        }
    }
}
check("eject: the screen view has no print-only item, the print view no screen-only one", strpos($files["Paper.view.php"], "PAPER-TEXT") === false && strpos($files["Paper.view.php"], "SCREEN-CELL") !== false
    && strpos($files["PaperPdf1.view.php"], "PAPER-TEXT") !== false && strpos($files["PaperPdf1.view.php"], "SCREEN-") === false && strpos($files["PaperPdf1.view.php"], "paging") === false);
check("eject: the print view says what was chosen", preg_match('/<p><\?php echo htmlspecialchars\("?.?Who: /', $files["PaperPdf1.view.php"]) === 1 && strpos($files["PaperPdf1.view.php"], "::create") !== false, $files["PaperPdf1.view.php"]);
$unlinked = Ejector::eject(mutate($paperSpec, "layout.0", array("text" => "x")), "Paper", array());
check("eject: an export the page does not offer is made by its method, not by the page", isset($unlinked["PaperPdf1.view.php"]) && strpos($unlinked["Paper.php"], "makePdf1(") !== false && strpos($unlinked["index.php"], "makePdf1") === false);
$back = Ejector::import($files);
check("import: the spec comes back, no file changed", $back["spec"] === $paperSpec && $back["edited"] === array(), json_encode($back["edited"]));
$changed = $files;
$changed["PaperPdf1.view.php"] .= "<!-- mine -->";
check("import: a changed print view is named", Ejector::import($changed)["edited"] === array("PaperPdf1.view.php"));
$laravel = Ejector::eject($paperSpec, "Paper", array("framework" => "laravel"));
check("eject laravel: the print view beside the class, the controller serves the PDF", isset($laravel["app/Reports/PaperPdf1.view.php"])
    && strpos($laravel["app/Http/Controllers/PaperController.php"], "response(\$report->\$make(), 200") !== false);
$twice = Ejector::eject(mutate($paperSpec, "layout.4", array("extension" => "note")), "Paper", array("extensions" => array("layout" => array("note" => function ($report, $node) { return "NOTE"; }))));
check("eject: a PHP section shown on both pages is one method", substr_count($twice["Paper.php"], "function layout_note") + substr_count($twice["Paper.php"], "function layoutNote") === 1, $twice["Paper.php"]);

// A PDF of its own: what it shows is "pdf", the page is as before; and the page's draft prints what the page does
$body = function ($html) { return preg_replace(array('/ data-spec-id="[^"]*"/', '/\b[a-z_]*[0-9a-f]{13,}\b/i'), "", substr($html, strpos($html, "<body>"))); };
$paperDraft = PrintMode::draft($paperSpec);
check("pdf draft: what prints, without what only the screen has", array_map(function ($n) { return key($n); }, $paperDraft["layout"]) === array("text", "text", "row", "widget")
    && count($paperDraft["layout"][2]["row"]) === 2 && array_column($paperDraft["layout"][2]["row"], "span") === array(8, 4) && strpos(json_encode($paperDraft), "only") === false, json_encode($paperDraft));
$same = mutate($paperSpec, "layout.5.row.2", array("text" => "THIRD", "span" => 3));
$sameOwn = $same;
$sameOwn["exports"]["pdf-1"] += PrintMode::draft($same);
unset($sameOwn["layout"][4]);
$sameOwn["layout"] = array_values($sameOwn["layout"]);
check("pdf draft: valid, and prints the same page", ($e = Validator::check($sameOwn)) === array("errors" => array(), "warnings" => array())
    && $body($paperReport($same)->printHtml("pdf-1", "chrome")) === $body($paperReport($sameOwn)->printHtml("pdf-1", "chrome")), json_encode($e));
$ownPdf = mutate($paperSpec, "layout.4", array("text" => "PAGE-ONLY", "id" => "page-1"));
$ownPdf["exports"]["pdf-1"] += array("x-open" => true, "layout" => array(
    array("text" => "OWN-TEXT {who}", "id" => "own-1", "x-y" => 1),
    array("row" => array(array("widget" => "Card", "value" => 7, "title" => "OWN-CARD"), array("widget" => "google.PieChart", "data" => "items", "columns" => array("name", "v"))), "pageBreak" => true, "id" => "own-2"),
));
check("pdf of its own: valid, x- keys too", Validator::check($ownPdf) === array("errors" => array(), "warnings" => array()), json_encode(Validator::check($ownPdf)));
$html = $paperReport($ownPdf, array("who" => "<i>"))->printHtml("pdf-1", "chrome");
check("pdf of its own: only its items, with the title and paper", strpos($html, "OWN-TEXT &lt;i&gt;") !== false && strpos($html, "OWN-CARD") !== false && strpos($html, "PAGE-ONLY") === false && strpos($html, "Item-1-end\"") !== false
    && strpos($html, "CARD-TITLE") === false && strpos($html, "<h1>") !== false && strpos($html, "297mm 210mm") !== false && strpos($html, "data-spec-id=\"own-1\"") !== false, substr($html, -1500));
ob_start();
$paperReport($ownPdf)->render();
$page = ob_get_clean();
check("pdf of its own: the page is not changed", strpos($page, "OWN-") === false && strpos($page, "PAGE-ONLY") !== false);
check("pdf of its own: data only the page shows", PrintMode::missing($ownPdf, "pdf-1") === array() && array_column(PrintMode::missing(mutate($ownPdf, "exports.pdf-1.layout", array(array("text" => "x"))), "pdf-1"), "widget") === array("google.ColumnChart", "Table"));
check("pdf of its own: what an engine leaves out is named there", array_column(Pdf::warnings($ownPdf, "mpdf", "pdf-1"), "path") === array("exports.pdf-1.layout[1].row[1]"), json_encode(Pdf::warnings($ownPdf, "mpdf", "pdf-1")));
$words = Explainer::explain($ownPdf);
check("pdf of its own: explained", strpos($words, "Its own items") !== false && strpos($words, "OWN-TEXT") > strpos($words, "Export pdf-1"), $words);
foreach (array(
    array("pdf.layout", "x", "pdf.layout"), array("pdf.layout", array(), "pdf.layout"), array("pdf.layout.0", array("form" => array("who")), "pdf.layout[0].form"),
    array("pdf.layout.0", array("export" => array("pdf-1")), "pdf.layout[0].export"), array("pdf.layout.0.only", "print", "pdf.layout[0].only"), array("pdf.layout.1.row.0.only", "print", "pdf.layout[1].row[0].only"),
    array("pdf.layout.0.id", "page-1", "pdf.layout[0].id"), array("pdf.layout.1.row.1.data", "nope", "pdf.layout[1].row[1].data"), array("pdf.layout.1.row.1.drill", array("set" => array("who" => "name")), "pdf.layout[1].row[1].drill"),
    array("pdf.layout.1.row.1.widget", "Nope", "pdf.layout[1].row[1].widget"),
) as $case) {
    $paths = array_column(Validator::validate(mutate($ownPdf, "exports." . str_replace("pdf.", "pdf-1.", $case[0]), $case[1])), "path");
    check("pdf of its own, refused: {$case[2]}", in_array("exports." . str_replace("pdf.", "pdf-1.", $case[2]), $paths, true), json_encode($paths));
}
check("pdf of its own: an item only for paper on the page is warned about", array_column(Validator::check(mutate($ownPdf, "layout.4.only", "print"))["warnings"], "path") === array("layout[4].only"));
$files = Ejector::eject($ownPdf, "Paper", array("export" => array("pdf" => array("engine" => "chrome"))));
check("eject, a pdf of its own: only its items in the print view, none in the page's", strpos($files["PaperPdf1.view.php"], "OWN-TEXT") !== false && strpos($files["PaperPdf1.view.php"], "PAGE-ONLY") === false
    && strpos($files["PaperPdf1.view.php"], "CARD-TITLE") === false && strpos($files["Paper.view.php"], "OWN-") === false);

// The report as a picture: png, jpg
$imageSpec = mutate($paperSpec, "layout.0", array("export" => array("pdf-1", "png-1", "jpg-1")));
foreach (array("png", "jpg") as $type) {
    $imageSpec["exports"]["$type-1"] = array("type" => $type, "orientation" => "landscape", "margin" => "1.5cm");
}
check("image: valid; refused for a data store", Validator::validate($imageSpec) === array()
    && array_column(Validator::validate(mutate($imageSpec, "layout.0.data", "items")), "path") === array("layout[0].export[0]", "layout[0].export[1]", "layout[0].export[2]"));
$fails = function ($call) { try { $call(); } catch (SpecException $e) { return $e->getMessage(); } return ""; };
check("image: mPDF makes none, unless \"image\" names another engine", strpos($fails(function () { Pdf::options(array("export" => array("pdf" => array("engine" => "mpdf"))), "png"); }), "mPDF makes no images") !== false
    && Pdf::options(array("export" => array("pdf" => array("engine" => "mpdf"), "image" => array("engine" => "phantomjs"))), "png")["engine"] === "phantomjs"
    && Pdf::options(array("export" => array("pdf" => array("engine" => "chrome", "binary" => "/c"))), "jpg")["binary"] === "/c");
check("image: a data store has no picture", strpos($fails(function () use ($paperReport, $imageSpec) { $paperReport($imageSpec)->exportFile("png", "items"); }), "can be downloaded as") !== false);
foreach (array("phantomjs", "chrome", "cloud") as $engine) {
    foreach (array(array(), array("framework" => "laravel")) as $extra) {
        $files = Ejector::eject($imageSpec, "Paper", $extra + array("export" => array("pdf" => array("engine" => $engine, "binary" => "/secret/place", "token" => "SECRET-TOKEN"))));
        $bad = array();
        foreach ($files as $name => $code) {
            $tmp = tempnam(sys_get_temp_dir(), "krlint");
            file_put_contents($tmp, $code);
            exec(escapeshellarg(PHP_BINARY) . " -l " . escapeshellarg($tmp) . " 2>&1", $bad[$name], $status);
            unlink($tmp);
            if ($status === 0) unset($bad[$name]);
        }
        $all = implode("\n", $files);
        check("eject $engine" . ($extra ? " laravel" : "") . ": a method per picture and its download, valid PHP, no path or token", $bad === array() && strpos($all, "function makePng1(") !== false && strpos($all, "function makeJpg1(") !== false && strpos($all, "\$report->\$make()") !== false
            && strpos($all, "SECRET-TOKEN") === false && strpos($all, "/secret/place") === false, json_encode($bad));
    }
}
$only = Ejector::eject(array("exports" => array("png-1" => $imageSpec["exports"]["png-1"])) + mutate($imageSpec, "layout.0.export", array("png-1")), "Paper", array());
check("eject, a picture only: its view, no PDF", isset($only["PaperPng1.view.php"]) && strpos($only["Paper.php"], "makePdf1(") === false && strpos($only["Paper.php"], "export\\Exportable") !== false && strpos($only["index.php"], "jpeg") === false);
check("eject: a picture with mPDF is refused", strpos($fails(function () use ($imageSpec) { Ejector::eject($imageSpec, "Paper", array("export" => array("pdf" => array("engine" => "mpdf")))); }), "mPDF makes no images") !== false);

// Several exports of one type: each with its own paper, items, view, method and link
$many = $ownPdf;
$many["exports"] += array("pdf_1" => array("type" => "pdf"), "board" => array("type" => "pdf", "title" => "For the <board>", "paper" => "A5", "layout" => array(array("text" => "BOARD-TEXT"))), "run" => array("type" => "png"));
$many["layout"][0] = array("export" => array("pdf-1", "board", "run"));
check("several exports: valid", ($e = Validator::check($many)) === array("errors" => array(), "warnings" => array()), json_encode($e));
$manyReport = $paperReport($many);
$board = $manyReport->printHtml("board");
$first = $manyReport->printHtml("pdf-1");
$plain = $manyReport->printHtml("pdf_1");
check("several exports: each has its own items and paper", strpos($board, "BOARD-TEXT") !== false && strpos($board, "OWN-TEXT") === false && strpos($board, "148mm 210mm") !== false
    && strpos($first, "OWN-TEXT") !== false && strpos($first, "BOARD-TEXT") === false && strpos($plain, "PAGE-ONLY") !== false && strpos($plain, "210mm 297mm") !== false);
ob_start();
$manyReport->render();
$page = ob_get_clean();
check("several exports: links say which: the title, the name when others are of the type, else the type", strpos($page, ">Download pdf-1 (PDF)</a>") !== false && strpos($page, ">Download For the &lt;board&gt; (PDF)</a>") !== false && strpos($page, ">Download (PNG image)</a>") !== false, $page);
check("several exports: one that no link offers cannot be asked for", $paperReport($many, array("__export" => "pdf_1"))->exportRequest() === null && $paperReport($many, array("__export" => "board"))->exportRequest() === array("board", null));
check("several exports: one that is not there is a clear error", strpos($fails(function () use ($manyReport) { $manyReport->exportFile("nope"); }), "it has: pdf-1, pdf_1, board, run") !== false);
$files = Ejector::eject($many, "Paper", array("export" => array("pdf" => array("engine" => "chrome"))));
check("several exports: a view and a method each, no two of one name", array_keys($files) === array("Paper.php", "Paper.view.php", "PaperPdf1.view.php", "PaperPdf1_2.view.php", "PaperBoard.view.php", "PaperRun.view.php", "index.php")
    && !array_filter(array("makePdf1", "makePdf1_2", "makeBoard", "makeRun"), function ($m) use ($files) { return substr_count($files["Paper.php"], "public function $m()") !== 1; })
    && substr_count($files["Paper.php"], "function inFolder(") === 1 && strpos($files["index.php"], "makePdf1_2") === false && strpos($files["index.php"], "sales-for-the-board-") !== false, implode(",", array_keys($files)) . $files["index.php"]);
check("several exports: a changed view is named", Ejector::import(array("PaperBoard.view.php" => "x") + $files)["edited"] === array("PaperBoard.view.php") && Ejector::import($files)["edited"] === array());
$mixed = Ejector::eject($many, "Paper", array("export" => array("pdf" => array("engine" => "mpdf"), "image" => array("engine" => "phantomjs"))));
check("several exports: PDFs and pictures by two engines", strpos($mixed["Paper.php"], "new \\Mpdf\\Mpdf") !== false && strpos($mixed["Paper.php"], "->export(\"PaperRun\")") !== false, $mixed["Paper.php"]);
check("several exports: an item only for paper is shown by one that follows the page", Validator::check(mutate($many, "layout.4.only", "print"))["warnings"] === array());

// Real PDFs, where an engine is installed: the spec's and the ejected report's (run without koolreport/spec)
$chrome = getenv("CHROME_PATH");
$available = array(
    "chrome" => $chrome ? array("binary" => $chrome) : null,
    "mpdf" => class_exists("Mpdf\\Mpdf") ? array() : null,
    "phantomjs" => class_exists("koolreport\\export\\Handler") && is_executable(dirname((new ReflectionClass("koolreport\\export\\Handler"))->getFileName()) . "/bin/phantomjs") ? array() : null,
);
foreach ($available as $engine => $option) {
    if ($option === null || getenv("KR_NO_PDF")) {
        echo "     ($engine not here: its PDF is not made)\n";
        continue;
    }
    $option += array("engine" => $engine);
    $own = $paperReport($ownPdf, array("who" => "Ann"), array("export" => array("pdf" => $option)))->exportFile("pdf-1")["content"];
    check("pdf with $engine: one of its own", substr($own, 0, 4) === "%PDF");
    $pdf = $paperReport($paperSpec, array("who" => "Ann"), array("export" => array("pdf" => $option)))->exportFile("pdf-1");
    $pages = function ($bytes) { return preg_match_all('~/Type\s*/Page\b~', $bytes); };
    check("pdf with $engine: a PDF of the report", substr($pdf["content"], 0, 4) === "%PDF" && $pdf["name"] === "sales-ann-" . date("Y-m-d") . ".pdf" && $pages($pdf["content"]) >= 2, $pages($pdf["content"]) . " pages");
    $dir = sys_get_temp_dir() . "/krspec-paper-" . getmypid();
    @mkdir($dir);
    foreach (Ejector::eject($paperSpec, "Paper", array("export" => array("pdf" => $option))) as $name => $code) {
        file_put_contents("$dir/$name", $code);
    }
    file_put_contents("$dir/make.php", "<?php error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED & ~E_USER_WARNING); \$_SERVER['REQUEST_URI'] = '/index.php'; \$_SERVER['DOCUMENT_ROOT'] = " . var_export($dir, true) . "; \$_GET = array('who' => 'Ann');\n"
        . "require " . var_export(realpath($autoload), true) . "; require __DIR__ . '/Paper.php';\n\$r = new Paper(); \$r->run(); file_put_contents(__DIR__ . '/out.pdf', \$r->makePdf1());\n"
        . "echo class_exists('koolreport\\\\spec\\\\SpecReport', false) ? 'spec loaded' : 'ok';");
    $out = array();
    exec(escapeshellarg(PHP_BINARY) . " " . escapeshellarg("$dir/make.php") . " 2>/dev/null", $out);
    $made = is_file("$dir/out.pdf") ? file_get_contents("$dir/out.pdf") : "";
    if (trait_exists("koolreport\\inputs\\Bindable")) {
        check("pdf with $engine: the ejected report makes one with as many pages, without koolreport/spec", substr($made, 0, 4) === "%PDF" && end($out) === "ok" && $pages($made) === $pages($pdf["content"]), implode(" ", $out) . " " . $pages($made) . " pages");
    }
    if (getenv("KR_KEEP_PDF")) {
        file_put_contents(getenv("KR_KEEP_PDF") . "/$engine-spec.pdf", $pdf["content"]);
        file_put_contents(getenv("KR_KEEP_PDF") . "/$engine-ejected.pdf", $made);
    }
    if ($engine !== "mpdf") {
        // the picture: the paper's width with the whole report under it; the ejected report makes the same
        foreach (array("png", "jpg") as $type) {
            $image = $paperReport($imageSpec, array("who" => "Ann"), array("export" => array("pdf" => $option)))->exportFile("$type-1");
            $size = getimagesizefromstring($image["content"]);
            check("$type with $engine: a picture as wide as the paper, taller than a page", $size && $size["mime"] === $image["type"] && $size[0] === ($engine === "chrome" ? 2246 : 1684) && $size[1] > $size[0] * 210 / 297 && substr($image["name"], -4) === ".$type", json_encode($size));
            foreach (Ejector::eject($imageSpec, "Paper", array("export" => array("pdf" => $option))) as $name => $code) {
                file_put_contents("$dir/$name", $code);
            }
            file_put_contents("$dir/image.php", str_replace(array("/out.pdf", "makePdf1"), array("/out.$type", "make" . ucfirst($type) . "1"), file_get_contents("$dir/make.php")));
            $out = array();
            exec(escapeshellarg(PHP_BINARY) . " " . escapeshellarg("$dir/image.php") . " 2>/dev/null", $out);
            $made = is_file("$dir/out.$type") ? file_get_contents("$dir/out.$type") : "";
            $theirs = $made === "" ? null : getimagesizefromstring($made);
            if (trait_exists("koolreport\\inputs\\Bindable")) {
                check("$type with $engine: the ejected report makes the same size", $theirs && end($out) === "ok" && array_slice($theirs, 0, 3) === array_slice($size, 0, 3), json_encode($theirs) . implode(" ", $out));
            }
            if (getenv("KR_KEEP_PDF")) {
                file_put_contents(getenv("KR_KEEP_PDF") . "/$engine-spec.$type", $image["content"]);
                file_put_contents(getenv("KR_KEEP_PDF") . "/$engine-ejected.$type", $made);
            }
        }
    }
    exec("rm -r " . escapeshellarg($dir));
}
