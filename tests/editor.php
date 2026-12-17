<?php
/**
 * Data for editors and other tools: keys starting with "x-" in the spec's own objects, which the runtime, the
 * validator, the explanation and eject ignore (Registry::withoutEditorKeys). Included by tests/run.php.
 */
use koolreport\spec\Ejector;
use koolreport\spec\Explainer;
use koolreport\spec\Registry;
use koolreport\spec\SpecReport;
use koolreport\spec\Validator;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

// Markup in editor data shows whether it reaches the page, the explanation or the PHP
$mark = "<b>XMARK</b>";
$x = array("x-editor" => array("note" => $mark, "collapsed" => true), "x-pos" => 3);
$editorSpec = array(
    "version" => 1, "title" => "Sales", "x-editor" => array("savedBy" => "editor 1.0", "note" => $mark),
    "about" => array("purpose" => "Sales by line") + $x,
    "params" => array(
        "line" => array("type" => "string", "control" => "select", "default" => "Ships", "options" => array(array("label" => "Ships", "value" => "Ships") + $x, "Trains")) + $x,
        "min" => array("type" => "number", "default" => 0) + $x,
    ),
    "data" => array(
        "sales" => array("rows" => array(
            array("line" => "Ships", "amount" => 1200, "x-raw" => "kept"),
            array("line" => "Trains", "amount" => 800, "x-raw" => "kept"),
        ), "steps" => array(
            array("filter" => array(array("amount", ">=", "@min"))) + $x,
            array("calculate" => array("x-double" => "amount * 2")) + $x,
            array("numberBucket" => array("amount" => array("step" => 1000) + $x)),
        )) + $x,
        "targets" => array("rows" => array(array("line" => "Ships", "target" => 1000), array("line" => "Trains", "target" => 900))) + $x,
        "joined" => array("join" => array("left" => "sales", "right" => "targets", "on" => array("line" => "line")) + $x) + $x,
        "byLine" => array("rows" => array(array("line" => "Ships", "amount" => 5)), "steps" => array(
            array("group" => array("by" => "line", "sum" => array("amount")) + $x),
        )),
    ),
    "layout" => array(
        array("heading" => "Sales") + $x,
        array("text" => "By product line") + $x,
        array("form" => array("line", "min")) + $x,
        array("widget" => "Table", "data" => "sales", "columns" => array("line" => array("label" => "Line") + $x, "x-double" => array("label" => "Double")),
            "drill" => array("set" => array("line" => "line")) + $x) + $x,
        array("widget" => "Table", "data" => "joined") + $x,
        array("export" => array("csv"), "data" => "sales") + $x,
    ),
);
foreach (array("not strict" => array(), "strict" => array("strict" => true)) as $mode => $modeOptions) {
    $result = Validator::check($editorSpec, $modeOptions);
    check("x- keys ($mode): no errors and no warnings in any of the spec's own objects",
        !$result["errors"] && !$result["warnings"], json_encode($result));
}
check("x- keys: the same spec without them is what the runtime reads",
    Registry::withoutEditorKeys($editorSpec) === SpecReport::load(json_encode($editorSpec)));
$plain = Registry::withoutEditorKeys($editorSpec);
check("x- keys: names, renames, rows and new columns keep theirs (there a key is data)",
    $plain["data"]["sales"]["rows"][0]["x-raw"] === "kept" && isset($plain["data"]["sales"]["steps"][1]["calculate"]["x-double"])
    && isset($plain["layout"][3]["columns"]["x-double"]) && !isset($plain["layout"][3]["columns"]["line"]["x-editor"])
    && !isset($plain["data"]["sales"]["steps"][2]["numberBucket"]["amount"]["x-pos"]) && !isset($plain["data"]["joined"]["join"]["x-pos"])
    && !isset($plain["params"]["line"]["options"][0]["x-pos"]) && $plain["params"]["line"]["options"][1] === "Trains",
    json_encode($plain));
check("x- keys: options for a chart library keep theirs",
    Registry::withoutEditorKeys(array("layout" => array(array("widget" => "Table", "options" => array("x-axis" => 1)))))["layout"][0]["options"] === array("x-axis" => 1));
check("x- keys: anything that is not an object comes back as it is",
    Registry::withoutEditorKeys("text") === "text" && Registry::withoutEditorKeys(array("layout" => "x")) === array("layout" => "x"));

$html = (function () use ($editorSpec) {
    $r = new SpecReport($editorSpec, array("strict" => true));
    ob_start();
    $r->run()->render();
    return ob_get_clean();
})();
check("x- keys: the page shows the report (a row's x-raw column too: data) and nothing of the editor data",
    strpos($html, "XMARK") === false && strpos($html, "Double") !== false && strpos($html, "2,400") !== false && strpos($html, "kept") !== false,
    substr(strip_tags($html), 0, 400));
$explained = Explainer::explain($editorSpec);
check("x- keys: the explanation leaves them out", strpos($explained, "XMARK") === false && strpos($explained, "x-pos") === false, $explained);
$ejectedCode = implode("\n", Ejector::eject($editorSpec, "SalesReport", array("embedSpec" => false)));   // the spec block keeps them
check("x- keys: eject leaves them out of the code", strpos($ejectedCode, "XMARK") === false && strpos($ejectedCode, "x-editor") === false && strpos($ejectedCode, "x-pos") === false);

// Keys that are still errors: an unknown key without "x-", and "x-" where names are expected
$typo = $editorSpec;
$typo["data"]["sales"]["xNote"] = 1;
check("x- keys: an unknown key without the prefix is still an error", hasError(errorsFor($typo, array()), "data.sales.xNote", "unknown key"), json_encode(errorsFor($typo, array())));
$named = $editorSpec;
$named["data"]["x-store"] = array("rows" => array(array("a" => 1)));
check("x- keys: a store named x-... is a store, checked as a name", errorsFor($named, array()) !== array(), json_encode(errorsFor($named, array())));

// The schema allows them in every closed object of the spec, so editors validating with it agree
$schema = json_decode(file_get_contents(dirname(__DIR__) . "/schema/report-spec.schema.json"), true);
$missing = array();
$walk = function ($node, $pointer) use (&$walk, &$missing) {
    if (!is_array($node)) {
        return;
    }
    if (isset($node["properties"]) && array_key_exists("additionalProperties", $node) && $node["additionalProperties"] !== true
        && !isset($node["patternProperties"]["^x-"])) {
        $missing[] = $pointer;
    }
    foreach ($node as $k => $v) {
        $walk($v, "$pointer/$k");
    }
};
$walk($schema, "");
check("schema: every object with fixed keys allows x- keys", $missing === array(), implode(", ", $missing));

// --- Ids on layout nodes and steps ---

$idSpec = array(
    "params" => array("line" => array("type" => "string", "default" => "")),
    "data" => array("sales" => array("rows" => array(array("line" => "Ships", "amount" => 1200), array("line" => "Trains", "amount" => 800)),
        "steps" => array(array("sort" => array("amount" => "desc"), "id" => "sort-by-amount", "note" => "biggest first")))),
    "layout" => array(
        array("heading" => "Sales", "id" => "title"),
        array("text" => "By line", "id" => "intro"),
        array("form" => array("line"), "id" => "inputs"),
        array("widget" => "Table", "data" => "sales", "id" => "sales-table", "columns" => array("line" => array("label" => "Line"))),
        array("export" => array("csv"), "data" => "sales", "id" => "download"),
        array("widget" => "Table", "data" => "sales"),
    ),
);
foreach (array("not strict" => array(), "strict" => array("strict" => true)) as $mode => $modeOptions) {
    $result = Validator::check($idSpec, $modeOptions);
    check("ids ($mode): on every kind of node and on a step, no errors or warnings", !$result["errors"] && !$result["warnings"], json_encode($result));
}
$bad = $idSpec;
$bad["layout"][1]["id"] = "sales-table";
$bad["layout"][2]["id"] = "2nd input";
$bad["data"]["sales"]["steps"][0]["id"] = "title";
$errors = errorsFor($bad, array());
check("ids: a duplicate is an error at the second use, naming the first",
    hasError($errors, "layout[3].id", "already used at layout[1]") && hasError($errors, "data.sales.steps[0].id", "the id \"title\" is already used at layout[0]"), json_encode($errors));
check("ids: an id that is not a name is an error", hasError($errors, "layout[2].id", "letters, digits"), json_encode($errors));
$named = $idSpec;
$named["layout"][3]["data"] = "nowhere";
$named["data"]["sales"]["steps"][0]["sort"] = array("amount" => "up");
$result = Validator::check($named, array());
$byPath = array();
foreach (array_merge($result["errors"], $result["warnings"]) as $e) {
    $byPath[$e["path"]] = isset($e["id"]) ? $e["id"] : null;
}
check("ids: an error in a node or step with an id names it; others do not",
    isset($byPath["layout[3].data"]) && $byPath["layout[3].data"] === "sales-table"
    && count(array_filter(array_keys($byPath), function ($p) { return strpos($p, "data.sales.steps[0]") === 0; })) > 0
    && !in_array(null, array_intersect_key($byPath, array_flip(array_filter(array_keys($byPath), function ($p) { return strpos($p, "data.sales.steps[0]") === 0; }))), true),
    json_encode($result));
$unnamed = $idSpec;
$unnamed["layout"][5]["data"] = "nowhere";
$result = Validator::check($unnamed, array());
check("ids: an error in a node without one has no id", count($result["errors"]) === 1 && !isset($result["errors"][0]["id"]), json_encode($result));

$html = (function () use ($idSpec) {
    $r = new SpecReport($idSpec);
    ob_start();
    $r->run()->render();
    return ob_get_clean();
})();
check("ids: the page marks each node that has one (data-spec-id), the step's sort still applies",
    substr_count($html, "data-spec-id=") === 5 && strpos($html, "data-spec-id=\"sales-table\"") !== false
    && strpos($html, "Ships") < strpos($html, "Trains"), substr_count($html, "data-spec-id="));
$explained = Explainer::explain($idSpec);
check("ids: the explanation names them", strpos($explained, "(id `sales-table`)") !== false && strpos($explained, "(id `sort-by-amount`)") !== false, $explained);
$ejectedCode = implode("\n", Ejector::eject($idSpec, "SalesReport", array("embedSpec" => false)));   // the spec block keeps them
check("ids: eject does not pass them to widgets", strpos($ejectedCode, "sales-table") === false && strpos($ejectedCode, "sort-by-amount") === false);

// --- Rows: nodes side by side ---

$rowSpec = array(
    "params" => array("line" => array("type" => "string", "default" => "", "label" => "Line"), "big" => array("type" => "string", "default" => "")),
    "data" => array(
        "sales" => array("rows" => array(array("line" => "Ships", "amount" => 1200), array("line" => "Trains", "amount" => 800))),
        "total" => array("rows" => array(array("amount" => 2000))),
    ),
    "layout" => array(
        array("heading" => "Sales"),
        array("row" => array(
            array("widget" => "Card", "data" => "total", "value" => "amount", "title" => "Total", "span" => 3, "id" => "total-card"),
            array("widget" => "Table", "data" => "sales", "columns" => array("line" => array("label" => "Line name")), "drill" => array("set" => array("line" => "line"))),
            array("text" => "Only for big", "when" => array("big" => "set")),
        ), "id" => "top-row", "note" => "the overview"),
        array("row" => array(array("text" => "Picked {line}"), array("export" => array("csv"), "data" => "sales")), "when" => array("line" => "set")),
    ),
);
foreach (array("not strict" => array(), "strict" => array("strict" => true)) as $mode => $modeOptions) {
    $result = Validator::check($rowSpec, $modeOptions);
    check("rows ($mode): valid, no warnings", !$result["errors"] && !$result["warnings"], json_encode($result));
}
check("rows: spans given are kept, the rest share what is left", Registry::rowSpans($rowSpec["layout"][1]["row"]) === array(3, 5, 4)
    && Registry::rowSpans(array(array(), array(), array(), array(), array())) === array(3, 3, 2, 2, 2) && Registry::rowSpans(array(array("span" => 12))) === array(12));
$flat = Registry::layoutNodes($rowSpec["layout"]);
check("rows: the layout's nodes in order, each with its row's when",
    array_keys($flat) === array("layout[0]", "layout[1].row[0]", "layout[1].row[1]", "layout[1].row[2]", "layout[2].row[0]", "layout[2].row[1]")
    && $flat["layout[2].row[1]"]["when"] === array("line" => "set") && $flat["layout[1].row[2]"]["when"] === array("big" => "set"), json_encode(array_keys($flat)));
$rowErrors = array(
    "a row in a row" => array(array("row" => array(array("row" => array(array("text" => "a"))))), "layout[0].row[0].row", "not rows"),
    "an empty row" => array(array("row" => array()), "layout[0].row", "a list of the nodes"),
    "spans over 12" => array(array("row" => array(array("text" => "a", "span" => 8), array("text" => "b", "span" => 6))), "layout[0].row", "more than 12"),
    "no room left" => array(array("row" => array(array("text" => "a", "span" => 12), array("text" => "b"))), "layout[0].row", "more than 12"),
    "a span of 0" => array(array("row" => array(array("text" => "a", "span" => 0))), "layout[0].row[0].span", "1 to 12"),
    "a span outside a row" => array(array("text" => "a", "span" => 6), "layout[0].span", "only a node in a row"),
    "a when on the row and its node for the same param" => array(array("row" => array(array("text" => "a", "when" => array("line" => "set"))), "when" => array("line" => "unset")), "layout[0].row[0].when.line", "already names"),
    "an unknown key on the row" => array(array("row" => array(array("text" => "a")), "span" => 4), "layout[0].span", "unknown key"),
    "a bad node in a row" => array(array("row" => array(array("widget" => "Table", "data" => "nowhere"))), "layout[0].row[0].data", "must name a data store"),
);
foreach ($rowErrors as $what => $case) {
    $bad = $rowSpec;
    $bad["layout"] = array($case[0]);
    $errors = errorsFor($bad, array());
    check("rows: $what is an error", hasError($errors, $case[1], $case[2]), json_encode($errors));
}
$dup = $rowSpec;
$dup["layout"][2]["row"][0]["id"] = "top-row";
check("rows: ids inside rows are unique with the rest", hasError(errorsFor($dup, array()), "layout[2].row[0].id", "already used at layout[1]"), json_encode(errorsFor($dup, array())));

$render = function ($report) {
    ob_start();
    $report->render();
    return ob_get_clean();
};
$visibleText = function ($html) {
    $html = preg_replace('#<(script|style)\b.*?</\1>#s', "", $html);
    return trim(preg_replace('/\s+/', " ", html_entity_decode(strip_tags($html))));
};
foreach (array(array(), array("line" => "Ships"), array("big" => "1")) as $query) {
    $report = new SpecReport($rowSpec, array("params" => $query));
    $report->run();
    $html = $render($report);
    $q = json_encode($query);
    check("rows $q: a grid with a cell per shown node, ids marked", substr_count($html, "class=\"koolreport-spec-row\"") === (isset($query["line"]) ? 2 : 1)
        && strpos($html, "<div class=\"koolreport-spec-row\" data-spec-id=\"top-row\">") !== false
        && strpos($html, "<div style=\"grid-column:span 3\" data-spec-id=\"total-card\">") !== false
        && strpos($html, ".koolreport-spec-row{display:grid") !== false && strpos($html, "koolreportSpecDrill") !== false
        && (strpos($html, "Only for big") !== false) === isset($query["big"])
        && (strpos($html, "Picked Ships") !== false && strpos($html, "Download") !== false) === isset($query["line"]), $visibleText($html));
}
$report = new SpecReport($rowSpec, array("params" => array("line" => "Ships", "__export" => "csv", "__export_data" => "sales"), "query" => array("line" => "Ships", "__export" => "csv", "__export_data" => "sales")));
$report->run();
ob_start();
$sent = $report->sendExport();
$csv = ob_get_clean();
check("rows: an export in a row is offered when the row is shown, with the columns of the row's table", $sent && strpos($csv, "Line name") !== false, $csv);
$report = new SpecReport($rowSpec, array("params" => array("__export" => "csv", "__export_data" => "sales"), "query" => array("__export" => "csv", "__export_data" => "sales")));
$report->run();
ob_start();
$sent = $report->sendExport();
ob_end_clean();
check("rows: not offered when the row's when hides it", !$sent);
$explained = Explainer::explain($rowSpec);
check("rows: the explanation shows the row and its nodes under it", strpos($explained, "- Side by side: (id `top-row`)") !== false || preg_match('/- Side by side:.*\(id `top-row`\)\n\s+\*Note: the overview\*\n  - /', $explained), $explained);

// Eject: the same page text as the spec report, row by row
$class = "EjectedRows";
$dir = "$ejectDir/$class";
@mkdir($dir);
foreach (Ejector::eject($rowSpec, $class) as $name => $code) {
    file_put_contents("$dir/$name", $code);
}
exec(escapeshellarg(PHP_BINARY) . " -l " . escapeshellarg("$dir/$class.php") . " 2>&1", $lint, $status);
check("rows: the ejected report is valid PHP", $status === 0, implode(" ", $lint));
require_once "$dir/$class.php";
foreach (array(array(), array("line" => "Ships"), array("big" => "1")) as $query) {
    $_GET = $query;
    $spec = new SpecReport($rowSpec, array("params" => $query));
    $spec->run();
    $php = new $class();
    $php->run();
    $a = $render($spec);
    $b = $render($php);
    $strip = function ($html) {
        return preg_replace('/ data-spec-id="[^"]*"|<script\b.*?<\/script>/s', "", $html);
    };
    check("rows: ejected, the same rows, cells and text " . json_encode($query),
        substr_count($b, "class=\"koolreport-spec-row\"") === substr_count($a, "class=\"koolreport-spec-row\"")
        && preg_match_all('/grid-column:span \d+/', $strip($a), $ma) === preg_match_all('/grid-column:span \d+/', $strip($b), $mb) && $ma === $mb
        && $visibleText($a) === $visibleText($b), $visibleText($a) . "\n  | ejected: " . $visibleText($b));
}
$_GET = array();
