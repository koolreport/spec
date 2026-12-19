<?php
/**
 * Tests for the boundary specs from untrusted authors rely on: values fixed on datasets in PHP, and (strict mode)
 * no HTML or script from the spec in the page. Included by tests/run.php (check(), errorsFor(), hasError()).
 */
// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

use koolreport\spec\SpecException;
use koolreport\spec\SpecReport;
use koolreport\spec\Validator;

// --- Dataset params set in PHP are fixed ---

$fixedOptions = array(
    "dataSources" => array("app" => array()),
    "datasets" => array("my_orders" => array("source" => "app",
        "query" => "SELECT tenant, amount FROM orders WHERE tenant = :tenant AND amount >= :min",
        "params" => array(":tenant" => 1))),
);
$fixedSpec = function ($params) {
    $store = array("dataset" => "my_orders");
    if ($params !== null) {
        $store["params"] = $params;
    }
    return array("version" => 1, "data" => array("o" => $store), "layout" => array(array("widget" => "Table", "data" => "o")));
};
$errors = errorsFor($fixedSpec(array(":tenant" => 2, ":min" => 0)), $fixedOptions);
check("dataset: a spec cannot set a param the dataset fixes in PHP", hasError($errors, "data.o.params.:tenant", "fixed by the dataset"), json_encode($errors));
check("dataset: a param the dataset leaves open is still bound by the spec", !hasError($errors, "data.o.params.:min", ""), json_encode($errors));
$errors = errorsFor($fixedSpec(array(":tenant" => 2, ":min" => 0)), $fixedOptions + array("strict" => true));
check("dataset: the same in strict mode", hasError($errors, "data.o.params.:tenant", "fixed by the dataset"), json_encode($errors));
$errors = errorsFor($fixedSpec(array(":min" => 0)), $fixedOptions);
check("dataset: no error when the spec binds only open params", $errors === array(), json_encode($errors));

if (extension_loaded("pdo_sqlite")) {
    $db = sys_get_temp_dir() . "/koolreport-spec-strict-" . getmypid() . ".sqlite";
    $pdo = new PDO("sqlite:$db");
    $pdo->exec("CREATE TABLE orders (tenant INTEGER, amount INTEGER)");
    $pdo->exec("INSERT INTO orders VALUES (1, 10), (1, 50), (2, 999)");
    $pdo = null;
    $runOptions = $fixedOptions;
    $runOptions["dataSources"] = array("app" => array("class" => "\\koolreport\\datasources\\PdoDataSource", "connectionString" => "sqlite:$db"));
    $amounts = function ($spec) use (&$runOptions) {
        $report = new SpecReport($spec, $runOptions);
        $report->run();
        $out = array();
        foreach ($report->dataStore("o")->data() as $row) {
            $out[] = (int)$row["tenant"] . ":" . (int)$row["amount"];
        }
        return $out;
    };
    $rows = $amounts($fixedSpec(array(":min" => 20)));
    check("dataset: runs with the fixed value and the spec's open value", $rows === array("1:50"), json_encode($rows));
    $thrown = null;
    try {
        $amounts($fixedSpec(array(":tenant" => 2, ":min" => 0)));
    } catch (SpecException $e) {
        $thrown = $e->getMessage();
    }
    check("dataset: running a spec that sets a fixed param fails before any query", $thrown !== null && strpos($thrown, "fixed by the dataset") !== false, (string)$thrown);
    // "defaults": values the developer offers that a spec may replace
    $runOptions["datasets"]["my_orders"]["defaults"] = array(":min" => 40);
    $rows = $amounts($fixedSpec(null));
    check("dataset: a default applies when the spec binds nothing", $rows === array("1:50"), json_encode($rows));
    $rows = $amounts($fixedSpec(array(":min" => 0)));
    check("dataset: a spec replaces a default", $rows === array("1:10", "1:50"), json_encode($rows));
    $errors = errorsFor($fixedSpec(array(":min" => 0)), $runOptions);
    check("dataset: replacing a default is no error", $errors === array(), json_encode($errors));
    $files = \koolreport\spec\Ejector::eject($fixedSpec(array(":min" => 0)), "FixedOrders", $runOptions);
    $code = implode("\n", $files);
    check("eject: the fixed value and the spec's value replacing the default",
        preg_match('/":tenant" => 1,/', $code) && preg_match('/":min" => 0,/', $code) && !preg_match('/":min" => 40\b/', $code), $code);
    unlink($db);
} else {
    check("dataset: runtime check skipped (no pdo_sqlite)", true);
}

// --- Strict mode: no HTML from the spec in the page ---

$markup = function ($layoutNode, $rows = null) {
    return array("version" => 1,
        "data" => array("o" => array("rows" => $rows ?: array(array("name" => "A", "amount" => 5)))),
        "layout" => array($layoutNode));
};
$cases = array(
    "a column label" => array(array("widget" => "Table", "data" => "o", "columns" => array("name" => array("label" => "<b>x</b>"))), "layout[0].columns.name.label"),
    "footerText" => array(array("widget" => "Table", "data" => "o", "columns" => array("amount" => array("footerText" => "<i>t</i>"))), "layout[0].columns.amount.footerText"),
    "a prefix" => array(array("widget" => "Table", "data" => "o", "columns" => array("amount" => array("prefix" => "<s>"))), "layout[0].columns.amount.prefix"),
    "a Card title" => array(array("widget" => "Card", "data" => "o", "title" => "<img src=x>", "value" => "amount"), "layout[0].title"),
    "a chart option" => array(array("widget" => "echarts.ColumnChart", "data" => "o", "options" => array("tooltip" => array("formatter" => "<img src=x onerror=alert(1)>"))), "layout[0].options.tooltip.formatter"),
    "a column name" => array(array("widget" => "Table", "data" => "o", "columns" => array("<b>n</b>" => array())), "layout[0].columns.<b>n</b>"),
);
foreach ($cases as $what => $case) {
    $errors = errorsFor($markup($case[0]), array("strict" => true));
    check("strict: HTML in $what is an error", hasError($errors, $case[1], "HTML is not allowed"), json_encode($errors));
    $errors = errorsFor($markup($case[0]), array());
    check("not strict: HTML in $what is allowed as before", !hasError($errors, $case[1], "HTML"), json_encode($errors));
}
$errors = errorsFor($markup(array("widget" => "Table", "data" => "o"), array(array("name" => "<script>x</script>"))), array("strict" => true));
check("strict: HTML in inline rows is an error", hasError($errors, "data.o.rows[0].name", "HTML is not allowed"), json_encode($errors));
$fmt = array("widget" => "Table", "data" => "o", "columns" => array("amount" => array("format" => "value > 3 ? 'big' : 'small'")));
$errors = errorsFor($markup($fmt), array("strict" => true));
check("strict: a format expression may use > and <", !hasError($errors, "layout[0].columns.amount.format", "HTML"), json_encode($errors));
$errors = errorsFor($markup(array("widget" => "Table", "data" => "o", "columns" => array("name" => array("label" => "Sales & margin, it's \"net\"")))), array("strict" => true));
check("strict: ordinary text with & and quotes is allowed", $errors === array(), json_encode($errors));

// Data a dataset returns, and format results, are text in strict mode (the data is not the spec's to check)
if (extension_loaded("pdo_sqlite")) {
    $db = sys_get_temp_dir() . "/koolreport-spec-markup-" . getmypid() . ".sqlite";
    $pdo = new PDO("sqlite:$db");
    $pdo->exec("CREATE TABLE t (name TEXT, amount INTEGER)");
    $pdo->exec("INSERT INTO t VALUES ('<b id=\"data\">x</b>', 5)");
    $pdo = null;
    $render = function ($node, $strict) use ($db) {
        $spec = array("version" => 1, "data" => array("o" => array("dataset" => "t")), "layout" => array($node));
        $options = array(
            "dataSources" => array("app" => array("class" => "\\koolreport\\datasources\\PdoDataSource", "connectionString" => "sqlite:$db")),
            "datasets" => array("t" => array("source" => "app", "query" => "SELECT name, amount FROM t")),
            "strict" => $strict,
        );
        $report = new SpecReport($spec, $options);
        return $report->run()->render(null, true);
    };
    $table = array("widget" => "Table", "data" => "o", "columns" => array("name" => array(), "amount" => array()));
    $html = $render($table, true);
    check("strict: a Table shows data values as text", strpos($html, "<b id=\"data\">") === false && strpos($html, "&lt;b id=") !== false);
    $html = $render($table, false);
    check("not strict: a Table shows data values as before", strpos($html, "<b id=\"data\">") !== false);
    $formatted = array("widget" => "Table", "data" => "o", "columns" => array("name" => array("format" => "value & '!'"), "amount" => array()));
    $html = $render($formatted, true);
    check("strict: a format result is text", strpos($html, "<b id=\"data\">x</b>!") === false && strpos($html, "&lt;b id=") !== false);
    $html = $render($formatted, false);
    check("not strict: a format result is printed as before", strpos($html, "<b id=\"data\">x</b>!") !== false);
    if (class_exists("koolreport\\datagrid\\DataTables")) {
        $html = $render(array("widget" => "DataTables", "data" => "o", "columns" => array("name" => array(), "amount" => array())), true);
        check("strict: DataTables shows data values as text", strpos($html, "<b id=\"data\">") === false && strpos($html, "&lt;b id=") !== false);
    }
    unlink($db);
}

// --- Strict mode: only settings on the allow-list, with values of their kind ---

$allow = function ($node) {
    return array("version" => 1, "data" => array("o" => array("rows" => array(array("name" => "A", "amount" => 5))),
        "p" => array("rows" => array(array("name" => "A", "amount" => 5)), "steps" => array(array("pivot" => array("rows" => array("name"), "aggregates" => array("sum" => array("amount"))))))),
        "layout" => array($node + array("data" => "o")));
};
$strictOnly = array(
    "a Card href" => array(array("widget" => "Card", "value" => "amount", "href" => "#"), "layout[0].href", "not allowed in strict mode"),
    "a template setting" => array(array("widget" => "morris.Donut", "formatterTemplate" => "{value}"), "layout[0].formatterTemplate", "not allowed in strict mode"),
    "an unlisted setting" => array(array("widget" => "Table", "cssClass" => array("table" => "x")), "layout[0].cssClass", "not allowed in strict mode"),
    "an unlisted column setting" => array(array("widget" => "Table", "columns" => array("name" => array("escapeHtml" => false))), "layout[0].columns.name.escapeHtml", "not allowed in strict mode"),
    "a quote in a prefix" => array(array("widget" => "Table", "columns" => array("amount" => array("prefix" => "'+x+'"))), "layout[0].columns.amount.prefix", "quotes"),
    "a backtick in a suffix" => array(array("widget" => "Table", "columns" => array("amount" => array("suffix" => "`"))), "layout[0].columns.amount.suffix", "quotes"),
    "a quote in cssStyle" => array(array("widget" => "Table", "columns" => array("amount" => array("cssStyle" => "color:red\" x=\""))), "layout[0].columns.amount.cssStyle", "quotes"),
    "url() in cssStyle" => array(array("widget" => "Table", "columns" => array("amount" => array("cssStyle" => "background:url(//x)"))), "layout[0].columns.amount.cssStyle", "url("),
    "decimals as a string" => array(array("widget" => "d3.PieChart", "columns" => array("name" => array(), "amount" => array("decimals" => "2);x("))), "layout[0].columns.amount.decimals", "takes a whole number"),
    "a quote in a column name" => array(array("widget" => "Table", "columns" => array("na'me" => array())), "layout[0].columns.na'me", "quotes"),
    "a quote in a Card format prefix" => array(array("widget" => "Card", "value" => "amount", "format" => array("value" => array("prefix" => "'"))), "layout[0].format.value.prefix", "quotes"),
    "a quote in a cssStyle cell" => array(array("widget" => "Table", "columns" => array("name" => array("cssStyle" => array("td" => "x' y")))), "layout[0].columns.name.cssStyle.td", "quotes"),
    "a quote in height" => array(array("widget" => "morris.Bar", "height" => "300px\" x=\""), "layout[0].height", "quotes"),
    "combination on a widget outside ApexCharts" => array(array("widget" => "google.ColumnChart", "columns" => array("name" => array(), "r" => array("combination" => array("amount", "amount")))), "layout[0].columns.r.combination", "not allowed in strict mode"),
    "a quote in a combination column" => array(array("widget" => "apexcharts.RangeAreaChart", "columns" => array("name" => array(), "r" => array("combination" => array("amount", "x'y")))), "layout[0].columns.r.combination[1]", "quotes"),
    "a quote in a column name" . " under combination" => array(array("widget" => "apexcharts.RangeAreaChart", "columns" => array("name" => array(), "r\"" => array("combination" => array("amount")))), "layout[0].columns.r\"", "quotes"),
    "series on a widget that does not take it" => array(array("widget" => "google.ScatterChart", "series" => array(array("amount", "amount"))), "layout[0].series", "not allowed in strict mode"),
    "series as one flat list" => array(array("widget" => "d3.ScatterChart", "series" => array("amount", "amount")), "layout[0].series[0]", "at least two column names"),
    "a series of one column" => array(array("widget" => "chartjs.ScatterChart", "series" => array(array("amount"))), "layout[0].series[0]", "at least two column names"),
    "series options on d3" => array(array("widget" => "d3.ScatterChart", "series" => array(array("amount", "amount", array("label" => "x")))), "layout[0].series[0][2]", "a string or a number"),
    "a quote in a series column" => array(array("widget" => "chartjs.BubbleChart", "series" => array(array("amount", "am'ount", "amount"))), "layout[0].series[0][1]", "quotes"),
    "JavaScript in series options" => array(array("widget" => "chartjs.ScatterChart", "series" => array(array("amount", "amount", array("label" => "function(){x()}")))), "layout[0].series.0.2.label", "JavaScript"),
);
foreach ($strictOnly as $what => $case) {
    $errors = errorsFor($allow($case[0]), array("strict" => true));
    check("strict: $what is an error", hasError($errors, $case[1], $case[2]), json_encode($errors));
    $errors = errorsFor($allow($case[0]), array());
    check("not strict: $what is not an error", !hasError($errors, $case[1], ""), json_encode($errors));
}
$fine = array(
    "a Table with labels, prefix \$, suffix %, decimals, footer, format and paging" => array("widget" => "Table", "showFooter" => true, "paging" => array("pageSize" => 10),
        "columns" => array("name" => array("label" => "Customer's name"), "amount" => array("type" => "number", "prefix" => "$", "suffix" => " %", "decimals" => 2, "footer" => "sum", "format" => "value > 3 ? 'big' : 'small'"))),
    "a chart with title, columns as a list, options, height and colors" => array("widget" => "google.ColumnChart", "title" => "Sales & margin", "columns" => array("name", "amount"),
        "options" => array("legend" => array("position" => "none"), "isStacked" => true), "height" => "300px", "colorScheme" => array("#336699", "red")),
    "a Card with value and baseValue" => array("widget" => "Card", "title" => "Revenue", "value" => "amount", "baseValue" => 4),
    "a Card with format" => array("widget" => "Card", "value" => "amount", "baseValue" => 4, "format" => array("value" => array("prefix" => "$", "decimals" => 0), "indicator" => array("suffix" => "%"))),
    "an amazing card with format" => array("widget" => "amazing.SimpleCard", "value" => "amount", "format" => array("value" => array("prefix" => "$"))),
    "a Table with cssStyle per cell type and numeric column names" => array("widget" => "Table",
        "columns" => array("name" => array("cssStyle" => array("td" => "color:red;font-weight:bold")), "2004" => array("label" => "2004"))),
    "ApexCharts columns combining two columns into one series" => array("widget" => "apexcharts.RangeAreaChart", "columns" => array("name" => array("label" => "Name"), "Range" => array("label" => "Low to high", "combination" => array("amount", "amount")))),
    "ApexCharts combination of columns with spaces (from a cube)" => array("widget" => "apexcharts.RangeBarChart", "columns" => array("name" => array(), "Span" => array("combination" => array("Classic Cars", "Vintage Cars")))),
    "Chart.js bubbles from series, with dataset options, and scale" => array("widget" => "chartjs.BubbleChart", "scale" => 0.5, "series" => array(array("amount", "amount", "amount", array("label" => "Sales")))),
    "Chart.js scatter from series" => array("widget" => "chartjs.ScatterChart", "series" => array(array("amount", "amount"), array("amount", "amount", array("label" => "Second")))),
    "D3 scatter from series" => array("widget" => "d3.ScatterChart", "series" => array(array("amount", "amount"))),
    "Google curveType function (smooth lines)" => array("widget" => "google.LineChart", "columns" => array("name", "amount"), "options" => array("curveType" => "function")),
    "a PivotTable with its settings" => array("widget" => "pivot.PivotTable", "data" => "p", "rowDimension" => "row", "measures" => array("amount - sum"), "totalName" => "All", "rowCollapseLevels" => array(0)),
);
foreach ($fine as $what => $node) {
    $result = Validator::check($allow($node), array("strict" => true));
    $msgs = array();
    foreach ($result["errors"] as $e) {
        $msgs[] = $e["path"] . ": " . $e["message"];
    }
    check("strict: $what pass", $msgs === array(), json_encode($msgs));
}

// --- Registry::strictSettings and WidgetOptions::descriptions (for editors) ---
$dt = \koolreport\spec\Registry::strictSettings("koolreport\\datagrid\\DataTables");
check("strictSettings: DataTables takes the shared settings and its own, with kinds",
    $dt["settings"]["showFooter"] === "bool" && $dt["settings"]["plugins"] === "list:plugin" && $dt["settings"]["rowspan"] === "list:column"
    && !isset($dt["settings"]["paging"]) && $dt["columns"]["footer"] === "code" && !isset($dt["columns"]["combination"]), json_encode($dt));
$apex = \koolreport\spec\Registry::strictSettings("koolreport\\apexcharts\\RangeAreaChart");
$google = \koolreport\spec\Registry::strictSettings("koolreport\\widgets\\google\\ColumnChart");
check("strictSettings: combination only on ApexCharts", $apex["columns"]["combination"] === "list:code" && !isset($google["columns"]["combination"]), json_encode(array($apex["columns"], $google["columns"])));
$bubble = \koolreport\spec\Registry::strictSettings("koolreport\\chartjs\\BubbleChart");
check("strictSettings: Chart.js bubbles take series with options, and scale", $bubble["settings"]["series"] === "series:options" && $bubble["settings"]["scale"] === "number", json_encode($bubble["settings"]));
if (class_exists("koolreport\\datagrid\\DataTables")) {
    $d = \koolreport\spec\WidgetOptions::descriptions("koolreport\\datagrid\\DataTables");
    check("descriptions: DataTables options have their text, parents included", isset($d["ajaxUrl"]) && strpos($d["ajaxUrl"], "AJAX") !== false && count($d) > 10, json_encode(array_slice($d, 0, 3)));
}
check("descriptions: an unknown class has none", \koolreport\spec\WidgetOptions::descriptions("koolreport\\NoSuchWidget") === array());
