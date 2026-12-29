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

// --- Column names and labels: from the spec, and from the data ---
$rowsAs = function ($name) { return array(array("a" => "x", $name => 1), array("a" => "y", $name => 2)); };
class StrictTestRows extends \koolreport\datasources\ArrayDataSource
{
    public function query($query)
    {
        return $this;
    }

    public function params($params)
    {
        return $this;
    }
}
$page = function ($rows, $steps, $node, $strict = true) {   // the rows as a query gives them
    $r = new SpecReport(array("version" => 1, "data" => array("o" => array("dataset" => "d", "steps" => $steps)), "layout" => array($node + array("data" => "o"))), array("strict" => $strict,
        "dataSources" => array("app" => array("class" => "StrictTestRows", "dataFormat" => "associate", "data" => $rows)), "datasets" => array("d" => array("source" => "app", "query" => "SELECT 1"))));
    $r->run();
    return $r->render(null, true);
};
foreach (array("<img src=x onerror=krx()>", "</script><script>krx()</script>", "javascript:krx()", "js:krx()", "function(){krx()}", "(a) => krx()") as $evil) {
    $strictErrors = function ($data) {
        return errorsFor(array("version" => 1, "data" => array("o" => $data), "layout" => array(array("widget" => "Table", "data" => "o"))), array("strict" => true));
    };
    $rows = array(array("a" => "x", "n" => 1));
    foreach (array("rows" => array("rows" => $rowsAs($evil)), "rename" => array("rows" => $rows, "steps" => array(array("rename" => array("n" => $evil)))),
        "meta label" => array("rows" => $rows, "steps" => array(array("meta" => array("n" => array("label" => $evil))))), "copy" => array("rows" => $rows, "steps" => array(array("copy" => array($evil => "n")))),
        "trim" => array("rows" => $rows, "steps" => array(array("trim" => array($evil))))) as $where => $data) {
        check("strict: $where may not name a column $evil", hasError($strictErrors($data), "data.o", "name or label of a column"), json_encode($strictErrors($data)));
    }
    // a value of the data that becomes a column's name: nobody wrote it in the spec
    $steps = array(array("transpose" => "firstColumn"));
    $rows = array(array("k" => $evil, "v" => 1), array("k" => "fine", "v" => 2));
    foreach (array("Table", "google.ColumnChart") as $widget) {
        $html = $page($rows, $steps, array("widget" => $widget));
        check("strict: $evil from the data as a column of $widget is only text", strpos($html, "fine") !== false && strpos($html, "krx()") !== false
            && !preg_match('/<img|<script>krx|(?<![a-z])[:,\[]\s*(krx\(\)|function\(\)\{krx|\(a\) => krx)/', $html), $html);
    }
}
$html = $page(array(array("x" => 1, "function" => 2)), array(array("meta" => array("x" => array("label" => "< 18 & 5 > 3"), "function" => array("label" => "function")))), array("widget" => "Table"));
check("strict: ordinary names stay readable", strpos($html, "‹ 18 & 5 › 3") !== false && preg_match('/>\s*function\s*</', $html), $html);
$html = $page(array(array("x" => 1)), array(array("meta" => array("x" => array("label" => "<i>mine</i>")))), array("widget" => "Table"), false);
check("not strict: a label is the developer's own HTML, as before", strpos($html, "<i>mine</i>") !== false, $html);

// --- Ejected code: the spec's words stay in their comments ---
foreach (array("x\nkrx();//", "x\rkrx();//", "?><?php krx(); ?>", "*/ krx(); /*") as $evil) {
    $files = \koolreport\spec\Ejector::eject(array("version" => 1, "title" => $evil, "params" => array("y" => array("type" => "number", "default" => 1, "note" => $evil)),
        "data" => array("o" => array("rows" => array(array("a" => 1, "b\nkrx();//" => 2)), "note" => $evil, "steps" => array(array("limit" => 5, "note" => $evil)))),
        "layout" => array(array("widget" => "Table", "data" => "o", "note" => $evil), array("text" => $evil, "note" => $evil))), "MyReport", array());
    $code = 0;
    foreach ($files as $file) {
        foreach (token_get_all($file) as $t) {
            $code += is_array($t) && $t[0] === T_STRING && $t[1] === "krx" ? 1 : 0;
        }
    }
    check("eject: " . json_encode($evil) . " in notes and names is never code", $code === 0 && strpos(implode($files), "krx") !== false, implode("\n", $files));
}

call_user_func(function () use ($page) {   // names of its own
// --- A text of the data is only text, whatever shows it: on the page, on paper and in ejected code ---
$evils = array("<img src=x onerror=krx()>", "\"><svg onload=krx()>", "</script><script>krx()</script>", "' onmouseover=krx() x='", "\" onmouseover=krx() x=\"", "<!--<script>krx()");   // the last one makes a script swallow the page after it
$evilRows = array();
foreach ($evils as $i => $evil) {
    $evilRows[] = array("name" => $evil, "city" => $evils[($i + 1) % 6], "v" => $i + 1, "w" => 5);
}
$cube = array(array("cube" => array("row" => "name", "column" => "city", "sum" => "v")));
$shows = array("Table" => array(null, array()), "Table, a format" => array(null, array("columns" => array("name" => array("format" => "value & '!'"), "v" => array()))), "Table, a cube" => array($cube, array()),
    "Table, turned" => array(array(array("transpose" => "firstColumn")), array()), "google.ColumnChart" => array(null, array("columns" => array("name" => array(), "v" => array()))),
    "google.ColumnChart, a cube" => array($cube, array()), "google.Timeline" => array(null, array("columns" => array("name" => array(), "city" => array(), "v" => array("type" => "number"), "w" => array("type" => "number")))));
foreach (array("DataTables" => "koolreport\\datagrid\\DataTables", "apexcharts.PieChart" => "koolreport\\apexcharts\\PieChart", "apexcharts.ColumnChart" => "koolreport\\apexcharts\\ColumnChart",
    "chartjs.ColumnChart" => "koolreport\\chartjs\\ColumnChart", "echarts.PieChart" => "koolreport\\echarts\\PieChart", "morris.Bar" => "koolreport\\morris_chart\\Bar", "d3.PieChart" => "koolreport\\d3\\PieChart") as $widget => $class) {
    if (class_exists($class)) {
        $shows[$widget] = array(null, $widget === "DataTables" ? array() : array("columns" => array("name" => array(), "v" => array())));
        $shows["$widget, turned"] = array($widget === "DataTables" ? array(array("transpose" => "firstColumn")) : $cube, array());
    }
}
if (class_exists("koolreport\\pivot\\widgets\\PivotTable")) {
    $shows["PivotTable"] = array(array(array("pivot" => array("rows" => array("name"), "columns" => array("city"), "aggregates" => array("sum" => array("v"))))), array());
}
// a tag, or an attribute after the end of a quoted one; JSON has "<" as it is
$runs = '/<img src=x|<svg onload|<!--<script|<\/script><script>krx|<[a-z]+\s[^>]*?=(?:\'[^\'<>]*\'|"[^"<>]*")\s*onmouseover=krx/i';
$ejectDir = sys_get_temp_dir() . "/spec-strict-" . getmypid();
@mkdir($ejectDir);
$n = 0;
foreach ($shows as $name => $show) {
    $spec = array("version" => 1, "data" => array("o" => array("dataset" => "d") + ($show[0] ? array("steps" => $show[0]) : array())), "layout" => array(array("widget" => explode(",", $name)[0], "data" => "o") + $show[1]));
    $options = array("strict" => true, "dataSources" => array("app" => array("class" => "StrictTestRows", "dataFormat" => "associate", "data" => $evilRows)), "datasets" => array("d" => array("source" => "app", "query" => "SELECT 1")));
    $made = array();
    $r = new SpecReport($spec, $options);
    $r->run();
    $made["the page"] = $r->render(null, true);
    $r = new SpecReport($spec, $options);
    $r->run();
    $made["the page on paper"] = $r->printHtml();
    $class = "StrictEjected" . ++$n;
    foreach (\koolreport\spec\Ejector::eject($spec, $class, $options) as $file => $code) {
        file_put_contents("$ejectDir/$file", $code);
    }
    require_once "$ejectDir/$class.php";
    $r = new $class();
    $r->run();
    $made["ejected code"] = $r->render(null, true);
    foreach ($made as $where => $html) {
        // DataTables has the rows as JSON in its script too, where a tag is a text
        $html = preg_replace_callback('/rawData = (.*)/', function ($m) { return str_replace(array("<img", "<svg"), array("(img", "(svg"), $m[1]); }, $html);
        check("data: $name shows a script of the data as text, in $where", strpos($html, "krx()") !== false && !preg_match($runs, $html, $m), isset($m[0]) ? $m[0] : substr($html, 0, 300));
        unset($m);
    }
}
array_map("unlink", glob("$ejectDir/*.php"));
@rmdir($ejectDir);
check("data: the test sees such a script", preg_match($runs, $page($evilRows, $cube, array("widget" => "Table"), false)) === 1);
$store = new \koolreport\core\DataStore(array(array("name" => "a < b", "size" => "< 18", "Men's" => "Men's wear", "n" => 5)), array("columns" => array("name" => array("type" => "string"), "size" => array(), "Men's" => array(), "n" => array())));
check("data: ordinary texts stay as they are", \koolreport\spec\Names::textOnly($store, true) === $store);
$store = new \koolreport\core\DataStore(array(array("a" => "<b>x</b>")), array("columns" => array("a" => array())));
check("data: the store keeps its own text", \koolreport\spec\Names::textOnly($store)->get(0, "a") === "‹b>x‹/b>" && $store->get(0, "a") === "<b>x</b>");
foreach (array("' onmouseover=krx() x='", "\" onfocus=krx() x=\"") as $evil) {
    $errors = errorsFor(array("version" => 1, "data" => array("o" => array("rows" => array(array("n" => 1)), "steps" => array(array("rename" => array("n" => $evil))))), "layout" => array()), array("strict" => true));
    check("strict: a step may not name a column $evil", hasError($errors, "data.o", "name or label of a column"), json_encode($errors));
}

// --- No addresses in what a widget is given: a chart would load them, in a PDF from inside the server's network ---
$chart = function ($options) { return errorsFor(array("version" => 1, "data" => array("o" => array("rows" => array(array("a" => "x", "n" => 1)))),
    "layout" => array(array("widget" => "chartjs.ColumnChart", "data" => "o", "options" => $options))), array("strict" => true)); };
foreach (array("http://10.0.0.1/x", " https://x.example/y.png", "ht\ttp://x.example", "//x.example/y", "\\\\x\\y", "file:///etc/hosts", "image://http://x.example", "url(http://x.example)", "u rl(x)", "data:image/svg+xml,x", "ftp://x") as $address) {
    check("strict: no address in an option: " . json_encode($address), hasError($chart(array("title" => array("text" => $address))), "layout[0].options.title.text", "addresses are not allowed"), implode(" | ", $chart(array("title" => array("text" => $address)))));
}
foreach (array("backgroundImage" => "/admin/delete", "src" => array("/a/b.png", "x"), "path" => "../x.png", "image" => "a/b?c=.png") as $key => $v) {
    check("strict: no path in the setting $key", hasError($chart(array("x" => array($key => $v))), "layout[0].options.x.$key", "addresses are not allowed"), implode(" | ", $chart(array("x" => array($key => $v)))));
}
foreach (array("Source: https://www.koolreport.com/data", "24/7 and km/h", "path://M10 10L20,20", "Ratio a:b", "images/a-1.png", "rgba(1,2,3,.5)", "data:image/png;base64,iVBORw0KGgo=") as $text) {
    check("strict: an ordinary text stays: $text", !$chart(array("title" => array("text" => $text), "icon" => strpos($text, "://M") ? $text : "circle")), implode(" | ", $chart(array("title" => array("text" => $text)))));
}
foreach (array(true, false) as $strict) {
    $pdf = new \koolreport\spec\Pdf();
    $r = new \koolreport\spec\SpecReport(array("version" => 1, "data" => array("o" => array("rows" => array(array("n" => 1)))), "layout" => array(array("heading" => "x"))), array("strict" => $strict));
    $html = \Closure::bind(function () use ($r) { $this->report = $r; return $this->closed("<html>\n<head>\n</head></html>"); }, $pdf, "koolreport\\spec\\Pdf")->__invoke();
    check("strict: a PDF's page " . ($strict ? "may load only its own files" : "is left as it was"), (strpos($html, "img-src file:") !== false) === $strict, $html);
}

// --- All that core writes as code is refused, whatever way it is written ---
foreach (array("functiona=(window.HIT=1)||b()", "functiona=HIT,{}", "\0function(){HIT}()", " (HIT,\n()=>1)", "(HIT)||(a=>1)", "FUNCTION a(){}", "js:HIT", "x=>HIT") as $code) {
    $spec = array("version" => 1, "data" => array("d" => array("rows" => array(array("c" => "France", "a" => 5)))),
        "layout" => array(array("widget" => "google.ColumnChart", "data" => "d", "title" => $code, "options" => array("legend" => array("position" => $code)))));
    $e = errorsFor($spec, array("strict" => true));
    check("strict: no code in a title or an option: " . json_encode($code), hasError($e, "layout[0].title", "JavaScript") && hasError($e, "layout[0].options.legend.position", "JavaScript"), implode(" | ", $e));
}
foreach (array("function", "Functional areas", "Functions (2024)", "Sales (France)", "(all) countries", "Up to 5 (new)") as $text) {
    check("strict: an ordinary title stays: $text", !errorsFor(array("version" => 1, "data" => array("d" => array("rows" => array(array("c" => "France", "a" => 5)))),
        "layout" => array(array("widget" => "google.ColumnChart", "data" => "d", "title" => $text))), array("strict" => true)));
}
mt_srand(7);
$parts = array("function", "Function", "js:", "javascript:", "(", ")", "()", "=>", "{", "}", "a", "HIT", " ", "\n", "\0", "\x0B", "\r", "=", ",", "'", "é", ";");
$missed = array();
$seen = 0;
for ($i = 0; $i < 60000; $i++) {
    $text = "";
    for ($k = mt_rand(1, 7); $k > 0; $k--) {
        $text .= $parts[mt_rand(0, count($parts) - 1)];
    }
    if (\koolreport\core\Utility::looksLikeJs($text)) {
        $seen++;
        if (!preg_match(\koolreport\spec\Validator::SCRIPT, $text)) {
            $missed[json_encode($text)] = true;
        }
    }
}
check("strict: whatever core takes for code is refused (random texts)", $seen > 1000 && !$missed, "$seen seen; " . implode(" ", array_slice(array_keys($missed), 0, 8)));

// --- A chosen value in a chart's title is a text, never code: in the page and in ejected PHP, strict or not ---
foreach (array(true, false) as $strict) {
    foreach (array("google.ColumnChart", "chartjs.ColumnChart", "apexcharts.ColumnChart", "echarts.BarChart") as $w) {
        if (!class_exists(\koolreport\spec\Registry::widgetClass($w)) || ($w === "echarts.BarChart" && PHP_VERSION_ID < 70100)) {   // that package needs PHP 7.1
            continue;
        }
        foreach (array("function(){window.HIT=1}()", "(()=>{window.HIT=1})()", "js:window.HIT=1", "javascript:window.HIT=1", "Men's wear") as $chosen) {
            $spec = array("version" => 1, "params" => array("p" => array("type" => "string", "default" => "x")), "data" => array("d" => array("rows" => array(array("c" => "France", "a" => 5)))),
                "layout" => array(array("widget" => $w, "data" => "d", "title" => "{p}")));
            $r = new \koolreport\spec\SpecReport($spec, array("strict" => $strict, "params" => array("p" => $chosen)));
            $pages = array("page" => $r->run()->render(true));
            $class = "ChosenTitle" . md5($w . $chosen . ($strict ? "s" : ""));
            $dir = sys_get_temp_dir() . "/$class";
            @mkdir($dir);
            foreach (\koolreport\spec\Ejector::eject($spec, $class, array("strict" => $strict)) as $name => $code) {
                file_put_contents("$dir/$name", $code);
            }
            require_once "$dir/$class.php";
            $e = new $class(array("p" => $chosen));
            $pages["ejected"] = $e->run()->render(true);
            array_map("unlink", glob("$dir/*"));
            rmdir($dir);
            $as = \koolreport\spec\Names::safeName($chosen, $strict);
            foreach ($pages as $where => $html) {
                check("chart title: a chosen value is a text, $where, $w, " . ($strict ? "strict" : "not strict") . ": $chosen",
                    !\koolreport\core\Utility::looksLikeJs($as) && strpos($html, json_encode($as)) !== false, substr((string)strstr($html, "HIT"), 0, 80));
            }
        }
    }
}

// --- Formulas of a column stay in their comments in ejected code ---
foreach (array("\n", "\r", "\r\n", " ?> ") as $break) {
    $code = 0;
    foreach (array("value & 'z{$break}krx(); //'", "if(value > 1, 'a{$break}krx(); //', value)") as $formula) {
        foreach (\koolreport\spec\Ejector::eject(array("version" => 1, "data" => array("o" => array("rows" => array(array("n" => 1)), "steps" => array(array("calculate" => array("c" => str_replace("value", "n", $formula)))))),
            "layout" => array(array("widget" => "Table", "data" => "o", "columns" => array("n" => array("format" => $formula))))), "MyReport", array()) as $file) {
            foreach (token_get_all($file) as $t) {
                $code += is_array($t) && ($t[0] === T_STRING && $t[1] === "krx" || $t[0] === T_INLINE_HTML && strpos($t[1], "krx") !== false) ? 1 : 0;
            }
        }
    }
    check("eject: " . json_encode($break) . " in a formula is never code", $code === 0, $code);
}
});
