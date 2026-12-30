<?php
/**
 * Tests for the readable side: notes, about.request, the plain-language explanation and the
 * "how was this computed" panel. Included by tests/run.php (check(), errorsFor(), hasError(),
 * mutate()).
 */

use koolreport\spec\Explainer;
use koolreport\spec\SpecReport;
use koolreport\spec\Validator;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

$sales = array(
    array("region" => "North", "product" => "A", "amount" => 100, "qty" => 2),
    array("region" => "North", "product" => "B", "amount" => 250, "qty" => 5),
    array("region" => "South", "product" => "A", "amount" => 80, "qty" => 1),
    array("region" => "South", "product" => "C", "amount" => 40, "qty" => 4),
    array("region" => "West", "product" => "B", "amount" => 300, "qty" => 6),
);
$explainSpec = array(
    "title" => "Sales in {region}",
    "about" => array("purpose" => "Sales per product", "request" => "sales per product for one region, biggest first",
        "definitions" => array("Amount" => "price × quantity"), "assumptions" => array("Returns are not subtracted")),
    "params" => array(
        "region" => array("type" => "string", "label" => "Region", "options" => array("North", "South", "West"), "allowAll" => true, "default" => "North"),
        "minimum" => array("type" => "number", "label" => "Minimum", "default" => 50, "note" => "small sales are noise"),
    ),
    "data" => array(
        "sales" => array("rows" => $sales, "note" => "sample rows", "steps" => array(
            array("filter" => array(array("region", "=", "@region"), array("amount", ">=", "@minimum")), "note" => "the chosen region only"),
            array("calculate" => array("unit" => "amount / qty")),
            array("group" => array("by" => "product", "sum" => array("amount", "qty"))),
            array("sort" => array("amount" => "desc")),
        )),
        "targets" => array("rows" => array(array("product" => "A", "target" => 90), array("product" => "B", "target" => 200))),
        "vs" => array("join" => array("left" => "sales", "right" => "targets", "on" => array("product" => "product"))),
    ),
    "layout" => array(
        array("heading" => "By product in {region}", "note" => "the main view"),
        array("widget" => "Table", "data" => "sales", "columns" => array("product" => array("label" => "Product"), "amount" => array("type" => "number")), "note" => "for exact figures"),
        array("widget" => "Table", "data" => "vs"),
    ),
);
check("explain spec: valid (notes, request)", Validator::check($explainSpec) === array("errors" => array(), "warnings" => array()), json_encode(Validator::check($explainSpec)));

$md = Explainer::explain($explainSpec);
foreach (array(
    "# Sales in [Region]",
    "Purpose: Sales per product",
    "Made from the request: \u{201C}sales per product for one region, biggest first\u{201D}",
    "**Region** (`region`): text, one of North, South, West, or All; default North",
    "*Note: small sales are noise*",
    "**sales**: 5 row(s) written in the spec, columns region, product, amount, qty.",
    "then keeps the rows where region is Region (left out when Region is All or empty), and amount is at least Minimum (left out when Minimum is All or empty)",
    "*Note: the chosen region only*",
    "then calculates unit = amount / qty",
    "then grouped by product, adding up amount, qty",
    "then sorted by amount (descending)",
    "**vs**: sales joined with targets on product = product (only rows found in both).",
    "the heading \u{201C}By product in [Region]\u{201D}",
    "a Table of sales: Product, amount",
    "**Amount**: price × quantity",
    "Assumed: Returns are not subtracted",
) as $expected) {
    check("explain: " . substr($expected, 0, 60), strpos($md, $expected) !== false, $md);
}
$html = Explainer::explain($explainSpec, "html");
check("explain html: escaped and structured", strpos($html, "<h3>Sales in [Region]</h3>") !== false && strpos($html, "<b>Amount</b>: price × quantity") !== false
    && strpos($html, "<script") === false);
$xss = mutate($explainSpec, "about.purpose", "<script>x</script>");
check("explain html: text from the spec is escaped", strpos(Explainer::explain($xss, "html"), "&lt;script&gt;x&lt;/script&gt;") !== false);

// Each step type has its own sentence (no fallback "step <name>")
foreach (array(
    array("limit", 10, "keeps the first 10 rows"), array("limit", array(5, 10), "keeps 5 rows after skipping 10"),
    array("meta", array("amount" => array("type" => "number")), "sets how amount are shown"),
    array("rename", array("amount" => "Revenue"), "renames amount to Revenue"),
    array("only", array("a", "b"), "keeps only the columns a, b"), array("remove", array("a"), "removes the columns a"),
    array("timeBucket", array("orderDate" => "month"), "orderDate becomes its month"),
    array("numberRange", array("credit" => array("low" => array(null, 50000), "high" => array(50000, null))), "credit is put into ranges: low (below 50000), high (50000 and above)"),
    array("valueMap", array("status" => array("Shipped" => "Done")), "replaces values: in status, Shipped → Done"),
    array("accumulate", array("total" => "amount"), "adds total = running total of amount"),
    array("difference", array("change" => "amount"), "adds change = change of amount from the previous row"),
    array("pivot", array("rows" => array("year"), "columns" => array("line"), "aggregates" => array("sum" => array("amount"))), "pivoted: rows year, columns line, sum of amount"),
    array("cube", array("row" => "country", "column" => "status", "count" => "id"), "cross-tab, rows by country and columns by status, count of id (total in {{all}})"),
) as $c) {
    $text = (new Explainer(array()))->describeStep($c[0], $c[1]);
    check("explain step $c[0]", $text === $c[2], $text);
}

// The report: notes never reach widgets; with "explain", the panels show real row counts
$run = function ($spec, $options) {
    $report = new SpecReport($spec, $options);
    ob_start();
    $report->run()->render();
    return array($report, ob_get_clean());
};
list($report, $plain) = $run($explainSpec, array());
check("render: notes accepted, no panels without explain", strpos($plain, "How was this computed") === false && strpos($plain, "How this report works") === false
    && strpos($plain, "Requested: sales per product") !== false);
list($report, $page) = $run($explainSpec, array("explain" => true));
$lineage = $report->lineage();
check("lineage: rows after each stage", $lineage["sales"]["rows"] === 5 && $lineage["sales"]["steps"][0]["rows"] === 2
    && $lineage["sales"]["steps"][2]["rows"] === 2 && $lineage["vs"]["rows"] === 2, json_encode($lineage["sales"]["steps"]));
check("render: explain block and panels", strpos($page, "<summary>How this report works</summary>") !== false && substr_count($page, "<summary>How was this computed?</summary>") === 2);
check("panel: inputs in effect", strpos($page, "Region: <b>North</b>") !== false && strpos($page, "Minimum: <b>50</b>") !== false);
check("panel: stages with row counts", strpos($page, "5 row(s) written in the spec") !== false && strpos($page, "Keeps the rows where region is Region") !== false
    && strpos($page, "<b>→ 2 rows</b>") !== false);
check("panel: a join shows its inputs first", strpos($page, "<p><b>targets</b></p>") < strpos($page, "<p><b>vs</b></p>") && strpos($page, "<p><b>sales</b></p>") !== false);
list($report, $page) = $run($explainSpec, array("explain" => true, "params" => array("region" => "all")));
check("panel: All drops only its own condition", strpos($page, "Region: <b>All</b>") !== false && $report->lineage()["sales"]["steps"][0]["rows"] === 4);
$regionOnly = mutate($explainSpec, "data.sales.steps.0.filter", array(array("region", "=", "@region")));
list($report, $page) = $run($regionOnly, array("explain" => true, "params" => array("region" => "all")));
check("panel: a filter whose conditions are all on All is not applied", $report->lineage()["sales"]["steps"][0]["skipped"] === true
    && $report->lineage()["sales"]["steps"][0]["rows"] === 5 && strpos($page, "(not applied: its inputs are All or empty)") !== false);

// Validation of the new keys
foreach (array(
    array("request not text", "about.request", 3, "about.request", "text"),
    array("store note not text", "data.sales.note", array("x"), "data.sales.note", "text"),
    array("step with two step keys", "data.sales.steps.3", array("sort" => array("amount" => "desc"), "limit" => 3), "data.sales.steps[3]", "one step key"),
    array("step note not text", "data.sales.steps.0.note", 1, "data.sales.steps[0].note", "text"),
    array("heading with another key", "layout.0.text", "x", "layout[0]", "alone"),
) as $c) {
    $errors = errorsFor(mutate($explainSpec, $c[1], $c[2]));
    check("rejects: " . $c[0], hasError($errors, $c[3], $c[4]), implode(" | ", $errors));
}

$empty = Explainer::explain(mutate($explainSpec, "data.sales.steps", array(array("filter" => array(array("region", "=", ""), array("amount", "!=", ""))))));
check("explain: empty and not empty", strpos($empty, "where region is empty, and amount is not empty") !== false, $empty);

// SQL laid out for reading; quoted text is never broken
$sql = Explainer::formatSql("SELECT a, 'x FROM y WHERE z' AS t FROM orders o JOIN customers c ON c.id = o.cid WHERE o.status IN (:s) GROUP BY a ORDER BY a DESC");
check("formatSql: breaks before clauses", $sql === "SELECT a, 'x FROM y WHERE z' AS t\nFROM orders o\nJOIN customers c ON c.id = o.cid\nWHERE o.status IN (:s)\nGROUP BY a\nORDER BY a DESC", $sql);
check("formatSql: short or already laid out SQL unchanged", Explainer::formatSql("SELECT 1 FROM t") === "SELECT 1 FROM t" && Explainer::formatSql("SELECT a\nFROM t WHERE b = 1 AND c = 2 AND d = 3 AND e = 4 AND f = 5 AND g = 6") === "SELECT a\nFROM t WHERE b = 1 AND c = 2 AND d = 3 AND e = 4 AND f = 5 AND g = 6");
