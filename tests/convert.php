<?php
/**
 * Tests for Converter (a KoolReport report as PHP -> a spec). Included by tests/run.php (check()). Needs
 * nikic/php-parser (PHP 7.4+): without it the checks are skipped and say so.
 */

use koolreport\spec\Converter;
use koolreport\spec\Validator;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

if (PHP_VERSION_ID >= 70400 && !class_exists("PhpParser\\ParserFactory") && is_file(__DIR__ . "/../vendor/autoload.php")) {
    require_once __DIR__ . "/../vendor/autoload.php";
}
if (!class_exists("PhpParser\\ParserFactory") || PHP_VERSION_ID < 70400) {
    echo "skip convert: needs nikic/php-parser 5 and PHP 7.4+\n";
    return;
}

/** Converts a report class (and view); returns the result with the skipped reasons as a list of "kind: reason" */
function convertReport($class, $view = null)
{
    $files = array("SalesReport.php" => "<?php\n" . $class);
    if ($view !== null) {
        $files["SalesReport.view.php"] = $view;
    }
    $r = Converter::convert($files);
    $r["reasons"] = array_map(function ($s) {
        return $s["kind"] . ": " . $s["reason"];
    }, $r["skipped"]);
    $r["json"] = json_decode(json_encode($r["spec"]), true);
    return $r;
}
function hasReason($r, $words)
{
    foreach ($r["reasons"] as $reason) {
        if (strpos($reason, $words) !== false) {
            return true;
        }
    }
    return false;
}

// A report as people write it: sources, a chain of processes, saveTo branches, a view with headings and a row
$class = <<<'PHP'
use \koolreport\processes\Group;
use \koolreport\processes\Sort;
use \koolreport\processes\Limit;
use \koolreport\processes\CalculatedColumn;
use \koolreport\processes\Filter;
class SalesReport extends \koolreport\KoolReport
{
    use \koolreport\clients\Bootstrap;
    protected function settings()
    {
        return array("dataSources" => array(
            "sales" => array("class" => "\koolreport\datasources\CSVDataSource", "filePath" => "sales.csv", "fieldSeparator" => ";"),
        ));
    }
    protected function setup()
    {
        $this->src("sales")
            ->pipe(new Filter(array(array("country", "startsWith", "U"), array("amount", ">", 0))))
            ->pipe(new CalculatedColumn(array("n" => "{#}", "total" => "{price}*{qty}")))
            ->saveTo($base);
        $base->pipe(new Group(array("by" => "customer", "sum" => "total, qty")))
            ->pipe(new Sort(array("total" => "desc")))
            ->pipe(new Limit(array(10)))
            ->pipe($this->dataStore("top"));
        $base->pipe($this->dataStore("all"));
    }
}
PHP;
$view = <<<'PHP'
<?php use \koolreport\widgets\koolphp\Table; use \koolreport\widgets\google\ColumnChart; ?>
<div class="report-content">
    <h1>Top &amp; customers</h1>
    <p class="lead">Sales <b>by</b> customer</p>
    <div class="row">
        <div class="col-md-8"><?php ColumnChart::create(array("dataSource" => $this->dataStore("top"), "columns" => array("customer", "total" => array("prefix" => "$")))); ?></div>
        <div class="col-md-4"><?php Table::create(array("dataStore" => $this->dataStore("top"), "name" => "t1")); ?></div>
    </div>
    <h3>All rows</h3>
    <?php Table::create(array("dataSource" => $this->dataStore("all"), "cssClass" => array("table" => "table"))); ?>
</div>
PHP;
$r = convertReport($class, $view);
$s = $r["json"];
check("convert: nothing skipped in a plain report", $r["skipped"] === array(), json_encode($r["reasons"]));
check("convert: the data source is kept as PHP options", $r["sources"]["sales"]["fieldSeparator"] === ";" && $s["data"]["all"]["source"] === "sales");
check("convert: saveTo branches: the store holding the shared part comes first, the other reads it with \"from\"",
    array_keys($s["data"]) === array("all", "top") && $s["data"]["top"]["from"] === "all" && count($s["data"]["top"]["steps"]) === 3
    && count($s["data"]["all"]["steps"]) === 3 && !isset($s["data"]["top"]["source"]), json_encode($s["data"]));
check("convert: Filter operator aliases take the spec's names", $s["data"]["all"]["steps"][0]["filter"][0] === array("country", "startWith", "U"));
check("convert: {#} is a rowNumber step from 0, {col} is [col]", $s["data"]["all"]["steps"][1] === array("rowNumber" => array("n" => 0))
    && $s["data"]["all"]["steps"][2] === array("calculate" => array("total" => "([price] * [qty])")), json_encode($s["data"]["all"]["steps"]));
check("convert: Group columns written as text become lists", $s["data"]["top"]["steps"][0]["group"] === array("by" => "customer", "sum" => array("total", "qty")));
check("convert: Limit(array(10)) is 10", $s["data"]["top"]["steps"][2]["limit"] === 10);
check("convert: <h1> is the title (entities decoded), <p> a text, <h3> a heading", $s["title"] === "Top & customers"
    && $s["layout"][0] === array("text" => "Sales by customer") && $s["layout"][2] === array("heading" => "All rows"), json_encode($s["layout"]));
check("convert: a Bootstrap row is a row with spans", isset($s["layout"][1]["row"]) && $s["layout"][1]["row"][0]["span"] === 8
    && $s["layout"][1]["row"][1]["span"] === 4 && $s["layout"][1]["row"][1]["widget"] === "Table", json_encode($s["layout"][1]));
check("convert: widget names, data first, columns as an object, the HTML name left out", $s["layout"][1]["row"][0]["widget"] === "google.ColumnChart"
    && array_keys($s["layout"][1]["row"][0])[1] === "data" && $s["layout"][1]["row"][0]["columns"]["total"] === array("prefix" => "$")
    && !isset($s["layout"][1]["row"][1]["name"]));
$v = Validator::check($s, array("dataSources" => $r["sources"]));
check("convert: the spec is valid", $v["errors"] === array(), json_encode($v["errors"]));
check("convert: the class name", $r["class"] === "SalesReport");

// What has no spec form is listed, and nothing after it reads a stale value
$r = convertReport(<<<'PHP'
class SalesReport extends \koolreport\KoolReport
{
    protected function settings()
    {
        return array("dataSources" => array("s" => array("class" => "\koolreport\datasources\CSVDataSource", "filePath" => __DIR__ . "/a.csv")));
    }
    protected function setup()
    {
        $node = $this->src("s")->pipe(new \koolreport\processes\Sort(array("a" => "asc")));
        $node->saveTo($kept);
        $node = $this->src("s")->pipe(new \koolreport\processes\Map(array("{value}" => function ($row) { return $row; })));
        $node->pipe($this->dataStore("mapped"));
        $kept->pipe(new \koolreport\processes\Filter(array(array("a", ">", 1), "or", array("b", ">", 1))))->saveTo($kept);
        $kept->pipe($this->dataStore("stale"));
        $this->src("s")->pipe(new \koolreport\pivot\processes\Pivot(array("dimensions" => array("row" => "a"), "aggregates" => array("sum" => "b"), "partialProcessing" => true)))->pipe($this->dataStore("pivoted"));
        $this->src("s")->pipe(new \koolreport\processes\StringTrim(array("a", "character_mask" => "x")))->pipe($this->dataStore("trimmed"));
        if ($this->params["all"]) {
            $this->src("s")->pipe($this->dataStore("inIf"));
        }
    }
}
PHP
);
$s = $r["json"];
check("convert: a process with no spec step is listed", hasReason($r, "content: a process with no spec step (koolreport\\processes\\Map)"), json_encode($r["reasons"]));
check("convert: a later use of a variable that was not converted is listed", hasReason($r, "uses \$node, which was not converted") && !isset($s["data"]["mapped"]));
check("convert: a failed saveTo() does not leave the old value", !isset($s["data"]["stale"]) && hasReason($r, "uses \$kept, which was not converted"), json_encode(array_keys($s["data"])));
check("convert: Filter with \"or\" is listed", hasReason($r, "Filter with \"or\""));
check("convert: an unknown Pivot setting is listed, not dropped", !isset($s["data"]["pivoted"]) && hasReason($r, "Pivot setting \"partialProcessing\""));
check("convert: an unknown StringTrim setting is listed", !isset($s["data"]["trimmed"]) && hasReason($r, "StringTrim setting \"character_mask\""));
check("convert: a pipeline in an if is kept, the if listed", isset($s["data"]["inIf"]) && hasReason($r, "content: a PHP condition in setup()"));
check("convert: a data source setting written as PHP is a source note", hasReason($r, "source: data source \"s\"") && $r["sources"]["s"] === array("class" => "\\koolreport\\datasources\\CSVDataSource", "filePath" => "a.csv"));

// Params: defaults with their types; a param read but not declared
$r = convertReport(<<<'PHP'
class SalesReport extends \koolreport\KoolReport
{
    use \koolreport\inputs\Bindable;
    use \koolreport\inputs\POSTBinding;
    protected function defaultParamValues()
    {
        return array("year" => 2004, "ratio" => 0.5, "range" => array("2004-01-01", "2004-12-31 23:59:59"), "on" => true, "names" => array("A", "B"), "q" => "x", "day" => "2004-05-01");
    }
    protected function setup()
    {
        $this->src("db")->query("SELECT * FROM t WHERE y = :y AND d >= :start AND c = :c")
            ->params(array(":y" => $this->params["year"], ":start" => $this->params["range"][0], ":c" => $this->params["country"]))
            ->pipe($this->dataStore("t"));
    }
}
PHP
);
$s = $r["json"];
check("convert: param types from their defaults", $s["params"]["year"] === array("type" => "integer", "default" => 2004) && $s["params"]["ratio"]["type"] === "number"
    && $s["params"]["range"] === array("type" => "dateRange", "default" => array("start" => "2004-01-01", "end" => "2004-12-31"))
    && $s["params"]["on"]["type"] === "boolean" && $s["params"]["names"] === array("type" => "list", "default" => array("A", "B"))
    && $s["params"]["q"]["type"] === "string" && $s["params"]["day"] === array("type" => "date", "default" => "2004-05-01"), json_encode($s["params"]));
check("convert: \$this->params in query params are @params (a range end is .start)", $s["data"]["t"]["params"] === array(":y" => "@year", ":start" => "@range.start", ":c" => "@country"));
check("convert: a param read with no default is declared as text and noted", $s["params"]["country"] === array("type" => "string", "default" => "")
    && hasReason($r, "context: the param \"country\" is read but has no default"));
check("convert: the inputs traits need nothing", !hasReason($r, "Bindable") && !hasReason($r, "property"), json_encode($r["reasons"]));

// The view: data written in it, conditions and loops, settings with no spec form
$r = convertReport('class SalesReport extends \koolreport\KoolReport { protected function setup() { $this->src("s")->pipe($this->dataStore("d")); } }', <<<'PHP'
<?php
$queue = "unused";
$data = array(array("month", "sales"), array("Jan", 10), array("Feb", 20));
$cols = array("month", "sales" => array("prefix" => "$"));
?>
<form><h2>Inside a form</h2></form>
<?php
\koolreport\chartjs\LineChart::create(array("dataSource" => $data, "columns" => $cols));
\koolreport\widgets\koolphp\Table::create(array("dataSource" => $data));
if ($this->params["show"]) {
    \koolreport\widgets\koolphp\Table::create(array("dataSource" => function () {
        return $this->src("s")->query("SELECT 1");
        // a comment after the return: a statement of its own
    }));
}
foreach (array(1, 2) as $i) {
    echo "<p>x</p>";
}
\koolreport\d3\ColumnChart::create(array("dataSource" => $this->dataStore("d"), "columns" => array("a", "b" => array("format" => "function(d){ return d; }"))));
\koolreport\apexcharts\LineChart::create(array("options" => array("series" => array())));
\koolreport\inputs\Select::create(array("name" => "x"));
$t = \koolreport\widgets\koolphp\Table::create(array("dataSource" => $this->dataStore("d"), "showHeader" => (object) array()));
\koolreport\widgets\koolphp\Table::create(array("dataSource" => $this->dataStore("d"), "columns" => array("a" => array("formatValue" => function ($v) { return $v; }))));
PHP
);
$s = $r["json"];
check("convert: rows in a view variable (a table) become one store both widgets share", $s["data"]["data"]["rows"] === array(array("month" => "Jan", "sales" => 10), array("month" => "Feb", "sales" => 20))
    && $s["layout"][1]["data"] === "data" && $s["layout"][2]["data"] === "data" && count($s["data"]) === 3, json_encode($s["data"]));
// a view variable PHP changes after setting it (columns added in a loop) is not taken at its first value
$rc = convertReport('class SalesReport extends \koolreport\KoolReport { protected function setup() { $this->src("db")->query("SELECT 1")->pipe($this->dataStore("d")); } }',
    '<?php $cols = array("month"); for ($i = 1; $i <= 2; $i++) { array_push($cols, "Dataset " . $i); } $more = array("a"); $more[] = "b"; $same = array("x", "y");
\koolreport\chartjs\ColumnChart::create(array("dataSource" => $this->dataStore("d"), "columns" => $cols));
\koolreport\chartjs\ColumnChart::create(array("dataSource" => $this->dataStore("d"), "columns" => $more));
\koolreport\chartjs\ColumnChart::create(array("dataSource" => $this->dataStore("d"), "columns" => $same)); ?>');
$wc = array_map(function ($n) { return isset($n["columns"]) ? $n["columns"] : null; }, $rc["json"]["layout"]);
check("convert: columns changed after they are set are left out and listed; unchanged ones are kept", $wc[0] === null && $wc[1] === null && $wc[2] === array("x" => array(), "y" => array())
    && hasReason($rc, "uses \$cols, which PHP code changes after it is set") && hasReason($rc, "uses \$more, which PHP code changes after it is set"), json_encode(array($wc, $rc["reasons"])));
check("convert: columns from a view variable", $s["layout"][1]["columns"] === array("month" => array(), "sales" => array("prefix" => "$")), json_encode($s["layout"][1]));
check("convert: a heading inside a form", $s["layout"][0] === array("heading" => "Inside a form"));
check("convert: a simple variable that nothing converted uses is not listed", !hasReason($r, "\$queue"));
check("convert: a widget in an if is kept, the if listed", $s["layout"][3]["widget"] === "Table" && hasReason($r, "content: a PHP condition in the view"));
check("convert: a dataSource function that returns a pipeline (with a comment) is a store", $s["data"]["table1"] === array("source" => "s", "query" => "SELECT 1") && $s["layout"][3]["data"] === "table1", json_encode($s["data"]));
check("convert: a loop is listed and its content converted once", hasReason($r, "content: a PHP loop in the view") && $s["layout"][4] === array("text" => "x"), json_encode($s["layout"]));
check("convert: a column format that is not an expression is listed", hasReason($r, "column \"b\": \"format\" is not a spec expression") && $s["layout"][5]["columns"]["b"] === array());
check("convert: a widget without dataSource is kept and listed", $s["layout"][6]["widget"] === "apexcharts.LineChart" && hasReason($r, "apexcharts.LineChart has no dataSource"));
check("convert: an input widget is the form, where it stood", $s["layout"][7] === array("form" => array("x")) && $s["params"]["x"]["label"] === "X", json_encode($s["layout"][7]));
check("convert: \$t = Table::create() is a widget, (object) array() an object", $s["layout"][8]["widget"] === "Table" && json_encode($r["spec"]["layout"][8]["showHeader"]) === "{}", json_encode($r["spec"]["layout"][8]));
check("convert: formatValue returning the value is format \"value\"", $s["layout"][9]["columns"]["a"] === array("format" => "value"), json_encode($s["layout"][9]));

// Bootstrap columns that wrap; ArrayDataSource rows; broken PHP
$r = convertReport('class SalesReport extends \koolreport\KoolReport {}', '<?php $data = []; foreach (array(1, 2) as $i) { $data[] = array("n" => $i); }
\koolreport\widgets\koolphp\Table::create(array("dataSource" => $data));');
$r3 = convertReport('class SalesReport extends \koolreport\KoolReport {}', "<h1>T</h1>\n<?php foreach (array(2003, 2004) as \$y) { ?>\n<h2>Year <?php echo \$y; ?></h2>\n<?php } ?>\n<p>end</p>");
$loop = null;
foreach ($r3["skipped"] as $sk) if (strpos($sk["reason"], "a PHP loop in the view") === 0) $loop = $sk;
check("convert: a listed loop carries its code as written, HTML inside it included, not the text after it",
    $loop !== null && $loop["code"] === "foreach (array(2003, 2004) as \$y) { ?>\n<h2>Year <?php echo \$y; ?></h2>\n<?php }" && $loop["line"] === 2, json_encode($loop));
$r2 = convertReport('class SalesReport extends \koolreport\KoolReport {}', '<?php $rows = [["hour", "value"]];
\koolreport\widgets\koolphp\Table::create(array("dataSource" => $rows));');
check("convert: a table with its header row only makes no store, listed", empty($r2["json"]["data"]) && hasReason($r2, "no rows: the data starts with its header row only"), json_encode($r2["reasons"]));
check("convert: rows that start empty and are filled by PHP make no store, listed", empty($r["json"]["data"]) && hasReason($r, "\"dataSource\": no rows: the data starts empty"), json_encode($r["reasons"]));
$r = convertReport(<<<'PHP'
class SalesReport extends \koolreport\KoolReport
{
    protected function settings()
    {
        return array("dataSources" => array("arr" => array("class" => "\koolreport\datasources\ArrayDataSource", "dataFormat" => "table",
            "data" => array(array("a", "b"), array(1, 2)))));
    }
    protected function setup() { $this->src("arr")->pipe($this->dataStore("d")); }
}
PHP
, '<div class="row"><div class="col-md-6"><?php \koolreport\widgets\koolphp\Card::create(array("dataSource" => $this->dataStore("d"), "value" => "a")); ?></div>'
. '<div class="col-md-6"><?php \koolreport\widgets\koolphp\Card::create(array("dataSource" => $this->dataStore("d"), "value" => "b")); ?></div>'
. '<div class="col-md-6"><?php \koolreport\widgets\koolphp\Card::create(array("dataSource" => $this->dataStore("d"), "value" => "a")); ?></div></div>');
$s = $r["json"];
check("convert: ArrayDataSource rows written out are the store's rows", $s["data"]["d"] === array("rows" => array(array("a" => 1, "b" => 2))), json_encode($s["data"]));
check("convert: columns past 12 wrap onto a new row", count($s["layout"]) === 2 && count($s["layout"][0]["row"]) === 2 && $s["layout"][1]["widget"] === "Card" && !isset($s["layout"][1]["span"]), json_encode($s["layout"]));
$r = convertReport('class SalesReport extends \koolreport\KoolReport { protected function setup() { $this->src("s")->pipe($this->dataStore("d")); } }',
    '<div class="row"><div class="col-md-8"><?php \koolreport\widgets\koolphp\Table::create(array("dataSource" => $this->dataStore("d"))); ?></div>'
    . '<div class="col-md-5"><?php \koolreport\widgets\koolphp\Table::create(array("dataSource" => $this->dataStore("d"))); ?></div></div>');
check("convert: 8 + 5 columns are more than 12: two rows", count($r["json"]["layout"]) === 2 && !isset($r["json"]["layout"][0]["row"]), json_encode($r["json"]["layout"]));
$r = Converter::convert(array("R.php" => "<?php class R extends \\koolreport\\KoolReport { function setup( }"));
check("convert: PHP that does not parse is listed, not thrown", count($r["skipped"]) >= 1 && strpos($r["skipped"][0]["reason"], "does not parse") !== false, json_encode($r["skipped"]));
$r = Converter::convert(array("R.php" => "<?php class R extends \\koolreport\\KoolReport { }"));
check("convert: a class with no view says the layout is empty", strpos($r["skipped"][0]["reason"], "no view (R.view.php)") !== false && $r["spec"]["layout"] === array());

// ---- C2: inputs, PHP functions as expressions, DataStore methods in the view

// Input widgets set params: label, control, choices, the form where they stood
$r = convertReport(<<<'PHP'
class SalesReport extends \koolreport\KoolReport
{
    use \koolreport\inputs\Bindable;
    use \koolreport\inputs\POSTBinding;
    protected function defaultParamValues()
    {
        return array("range" => array(date("Y-m-01"), date("Y-m-d")), "since" => date("Y-m-d", strtotime("-30 days")),
            "fixed" => array(date("2004-01-01"), date("2004-12-31")), "customers" => array(), "status" => "", "who" => 0);
    }
    protected function bindParamsToInputs()
    {
        return array("range" => "rangeInput", "customers", "status", "since", "who");
    }
    protected function setup()
    {
        $this->src("db")->query("SELECT customerNumber, customerName FROM customers")->pipe($this->dataStore("customers"));
    }
}
PHP
, <<<'PHP'
<h1>Orders</h1>
<form method="post">
    <label>Order period</label>
    <?php \koolreport\inputs\DateRangePicker::create(array("name" => "rangeInput")); ?>
    <?php \koolreport\inputs\MultiSelect::create(array("name" => "customers", "dataStore" => $this->dataStore("customers"),
        "dataBind" => array("text" => "customerName", "value" => "customerNumber"))); ?>
    <?php \koolreport\inputs\Select::create(array("name" => "status", "data" => array("Shipped" => "S", "On hold" => "H"), "defaultOption" => array("-- All --" => ""))); ?>
    <label>Stray label</label><p>A note between</p>
    <?php \koolreport\inputs\RadioList::create(array("name" => "size", "data" => array("Small", "Large"))); ?>
    <?php \koolreport\inputs\Select2::create(array("name" => "who", "dataSource" => $this->dataStore("customers"), "dataBind" => "customerNumber")); ?>
    <button type="submit" class="btn">Load orders</button>
</form>
<?php \koolreport\inputs\RangeSlider::create(array("name" => "price")); ?>
PHP
);
$s = $r["json"];
check("convert C2: date() defaults are relative days, date(\"2004-01-01\") a date", $s["params"]["range"]["default"] === array("start" => "start of current month", "end" => "today")
    && $s["params"]["since"]["default"] === "30 days ago" && $s["params"]["fixed"]["default"] === array("start" => "2004-01-01", "end" => "2004-12-31"), json_encode($s["params"]));
check("convert C2: a bound input sets its param, with the <label> before it", $s["params"]["range"]["type"] === "dateRange" && $s["params"]["range"]["label"] === "Order period");
check("convert C2: MultiSelect is a list with choices from a store (dataBind text/value)", $s["params"]["customers"]["type"] === "list"
    && $s["params"]["customers"]["options"] === array("data" => "customers", "value" => "customerNumber", "label" => "customerName")
    && $s["params"]["customers"]["control"] === "select" && $s["params"]["customers"]["label"] === "Customers", json_encode($s["params"]["customers"]));
check("convert C2: Select data text => value, defaultOption \"\" is All", $s["params"]["status"]["options"] === array(array("value" => "S", "label" => "Shipped"), array("value" => "H", "label" => "On hold"))
    && $s["params"]["status"]["allowAll"] === true && $s["params"]["status"]["default"] === "all", json_encode($s["params"]["status"]));
check("convert C2: an input with no default param is declared, its first choice preselected", $s["params"]["size"] === array("type" => "string", "label" => "Size",
    "options" => array("Small", "Large"), "control" => "radio", "default" => "Small"), json_encode($s["params"]["size"]));
check("convert C2: a placeholder default on choices from data is listed", hasReason($r, "content: Select2: the default 0 is not one of the choices"));
check("convert C2: the form stands where the inputs were, with the button's text", $s["layout"][0] === array("form" => array("range", "customers", "status", "size", "who"), "submit" => "Load orders"), json_encode($s["layout"]));
check("convert C2: an input with no spec control is listed", hasReason($r, "no spec control (koolreport\\inputs\\RangeSlider)"));
check("convert C2: the converted params are valid", Validator::check($s)["errors"] === array(), json_encode(Validator::check($s)["errors"]));
check("convert C2: bindParamsToInputs is not an unknown method", !hasReason($r, "bindParamsToInputs"));

// PHP functions that are expressions give the same text as the PHP did
$formats = array(
    'function ($value) { return "$" . number_format($value, 2); }' => array(1234.5, array()),
    'function ($value, $row) { return $row["name"] . ": " . round($value / 1000, 1) . "k"; }' => array(25500, array("name" => "Ann")),
    'fn($v) => $v > 100 ? "big" : "small"' => array(150, array()),
    'function ($value) { return date("d/m/Y", strtotime($value)); }' => array("2004-05-01 10:00:00", array()),
    'function ($value) { return strtoupper(substr($value, 0, 3)) . (strlen($value) > 3 ? "..." : ""); }' => array("Classic Cars", array()),
    'function ($value, $row) { return $value ?? "none"; }' => array(null, array()),
    'function ($v) { return $v ?? "-"; }' => array(5, array()),
    'function ($value) { return "it\'s " . abs($value) . "\\\\"; }' => array(-3, array()),
);
foreach ($formats as $src => $case) {
    $r = convertReport('class SalesReport extends \koolreport\KoolReport { protected function setup() { $this->src("s")->pipe($this->dataStore("d")); } }',
        '<?php \koolreport\widgets\koolphp\Table::create(array("dataSource" => $this->dataStore("d"), "columns" => array("c" => array("formatValue" => ' . $src . ')))); ?>');
    $format = isset($r["json"]["layout"][0]["columns"]["c"]["format"]) ? $r["json"]["layout"][0]["columns"]["c"]["format"] : null;
    $php = eval("return $src;");
    $want = (string) $php($case[0], $case[1]);
    $got = $format === null ? null : (string) call_user_func(\koolreport\spec\Expression::compile($format), array_merge($case[1], array("value" => $case[0])));
    check("convert C2: formatValue $src is format $format, same text", $got === $want, "PHP " . json_encode($want) . ", spec " . json_encode($got) . " " . json_encode($r["reasons"]));
}
foreach (array('function ($v) { return "<b>" . $v . "</b>"; }' => "returns HTML", 'function ($v) use ($x) { return $v; }' => "a PHP function",
    'function ($v) { $a = 1; return $v + $a; }' => "does more than return", 'function ($v) { return sprintf("%d", $v); }' => "sprintf() has no spec form") as $src => $why) {
    $r = convertReport('class SalesReport extends \koolreport\KoolReport { protected function setup() { $this->src("s")->pipe($this->dataStore("d")); } }',
        '<?php \koolreport\widgets\koolphp\Table::create(array("dataSource" => $this->dataStore("d"), "columns" => array("c" => array("formatValue" => ' . $src . ')))); ?>');
    check("convert C2: formatValue $src is listed ($why)", hasReason($r, $why) && !isset($r["json"]["layout"][0]["columns"]["c"]["format"]), json_encode($r["reasons"]));
}
// CalculatedColumn: its text is PHP with {column} values (core ExpressionTemplate); a function of the row
$calcs = array("{price}*{qty}" => array("price" => 2.5, "qty" => 4), "'{country} : $'.number_format({amount})" => array("country" => "USA", "amount" => 12345.6),
    '"Total {amount} for {country}"' => array("country" => "France", "amount" => 7), "{qty} > 2 ? 'many' : 'few'" => array("qty" => 3), "round({price}/3, 2)" => array("price" => 10));
foreach ($calcs as $template => $row) {
    $r = convertReport('class SalesReport extends \koolreport\KoolReport { protected function setup() { $this->src("s")->pipe(new \koolreport\processes\CalculatedColumn(array("x" => ' . var_export($template, true) . ')))->pipe($this->dataStore("d")); } }');
    $exp = isset($r["json"]["data"]["d"]["steps"][0]["calculate"]["x"]) ? $r["json"]["data"]["d"]["steps"][0]["calculate"]["x"] : null;
    $placeholders = array();
    foreach ($row as $k => $v) $placeholders["{" . $k . "}"] = $k;
    $want = \koolreport\core\ExpressionTemplate::evaluate($template, $placeholders, $row);
    $got = $exp === null ? null : call_user_func(\koolreport\spec\Expression::compile($exp), $row);
    check("convert C2: CalculatedColumn $template is $exp, same value", $exp !== null && (string) $got === (string) $want, json_encode(array($want, $got, $r["reasons"])));
}
$r = convertReport('class SalesReport extends \koolreport\KoolReport { protected function setup() { $this->src("s")->pipe(new \koolreport\processes\CalculatedColumn(array("t" => function ($row) { return $row["a"] * $row["b"]; }, "u" => "{a} & {b}")))->pipe($this->dataStore("d")); } }');
check("convert C2: a CalculatedColumn function of the row is an expression; PHP & (bits) is listed", hasReason($r, "PHP operator & has no spec form") && !isset($r["json"]["data"]["d"]), json_encode($r["reasons"]));
$r = convertReport('class SalesReport extends \koolreport\KoolReport { protected function setup() { $this->src("s")->pipe(new \koolreport\processes\CalculatedColumn(array("t" => function ($row) { return $row["a"] * $row["b"]; })))->pipe($this->dataStore("d")); } }');
check("convert C2: function (\$row) { return \$row[\"a\"] * \$row[\"b\"]; } is ([a] * [b])", $r["json"]["data"]["d"]["steps"][0]["calculate"]["t"] === "([a] * [b])", json_encode($r["json"]["data"]));

// Branches of a variable that no store holds alone: a store named after the variable holds the shared part
$r = convertReport('class SalesReport extends \koolreport\KoolReport { protected function setup() {
    $node = $this->src("s")->query("SELECT * FROM o")->pipe(new \koolreport\processes\Filter(array(array("amount", ">", 0))));
    $node->pipe(new \koolreport\processes\Group(array("by" => "country", "sum" => "amount")))->pipe($this->dataStore("byCountry"));
    $node->pipe(new \koolreport\processes\Group(array("by" => "city", "sum" => "amount")))->pipe($this->dataStore("byCity"));
    $one = $this->src("s")->query("SELECT 2");
    $one->pipe(new \koolreport\processes\Limit(array(3)))->pipe($this->dataStore("alone"));
} }');
$s = $r["json"];
check("convert: branches no store holds alone read a new store named after the variable", array_keys($s["data"]) === array("node", "byCountry", "byCity", "alone")
    && $s["data"]["node"] === array("source" => "s", "query" => "SELECT * FROM o", "steps" => array(array("filter" => array(array("amount", ">", 0)))))
    && $s["data"]["byCountry"]["from"] === "node" && count($s["data"]["byCountry"]["steps"]) === 1 && $s["data"]["byCity"]["from"] === "node", json_encode($s["data"]));
check("convert: a variable used by one store stays as it is", $s["data"]["alone"] === array("source" => "s", "query" => "SELECT 2", "steps" => array(array("limit" => 3))), json_encode($s["data"]["alone"]));
$withLayout = array("data" => $s["data"], "layout" => array(array("widget" => "Table", "data" => "byCountry")));
check("convert: the converted spec is valid", \koolreport\spec\Validator::validate($withLayout, array("dataSources" => array("s" => array()))) === array(),
    json_encode(\koolreport\spec\Validator::validate($withLayout, array("dataSources" => array("s" => array())))));

// A chain that goes on after a data store reads that store's rows
$r = convertReport('class SalesReport extends \koolreport\KoolReport { protected function setup() {
    $this->src("s")->query("SELECT 1")->pipe($this->dataStore("raw"))->pipe(new \koolreport\processes\Sort(array("a" => "desc")))->pipe($this->dataStore("sorted"));
} }');
$s = $r["json"];
check("convert: piping on after a data store is \"from\" that store", $s["data"]["raw"] === array("source" => "s", "query" => "SELECT 1")
    && $s["data"]["sorted"] === array("from" => "raw", "steps" => array(array("sort" => array("a" => "desc")))), json_encode($s["data"]));

// DataStore methods in the view: a store with the extra steps
$r = convertReport('class SalesReport extends \koolreport\KoolReport { protected function setup() { $this->src("s")->query("SELECT 1")->pipe(new \koolreport\processes\Sort(array("a" => "asc")))->pipe($this->dataStore("d")); } }', <<<'PHP'
<?php
use \koolreport\widgets\koolphp\Table;
Table::create(array("dataSource" => $this->dataStore("d")->data()));
Table::create(array("dataSource" => $this->dataStore("d")->filter("amount", "gt", 10)->only("a", "amount")->top(5)));
$us = $this->dataStore("d")->where("country", "USA")->whereNotIn("city", array("NYC"))->except(array("x"));
Table::create(array("dataSource" => $us));
Table::create(array("dataSource" => $this->dataStore("d")->sort(array("amount" => "desc"))));
Table::create(array("dataSource" => $this->dataStore("d")));
Table::create(array("dataSource" => $this->dataStore("d")));
Table::create(array("dataSource" => $this->dataStore("d")->filter(function ($row) { return true; })));
Table::create(array("dataSource" => $this->dataStore("ghost")->top(3)));
echo $this->params["@drilldown"];
PHP
);
$s = $r["json"];
check("convert C2: ->data() is the store itself", $s["layout"][0]["data"] === "d");
check("convert C2: filter/only/top are steps on the rows of the store (\"from\")", $s["data"][$s["layout"][1]["data"]] === array("from" => "d", "steps" => array(
    array("filter" => array(array("amount", ">", 10))), array("only" => array("a", "amount")), array("limit" => 5))), json_encode($s["data"]));
check("convert C2: where/whereNotIn/except through a view variable", $s["data"][$s["layout"][2]["data"]]["steps"] === array(array("filter" => array(array("country", "=", "USA"))),
    array("filter" => array(array("city", "notIn", array("NYC")))), array("remove" => array("x"))), json_encode($s["data"]));
check("convert C2: ->sort() is listed only when a later widget shows the store", hasReason($r, "content: DataStore->sort() sorts \"d\" itself") && count(array_filter($r["reasons"], function ($x) { return strpos($x, "DataStore->sort()") !== false; })) === 1);
check("convert C2: DataStore methods with a PHP function, or on a store not converted, are listed", hasReason($r, "DataStore->filter() with a PHP function") && hasReason($r, "on \"ghost\", which was not converted"), json_encode($r["reasons"]));
$r2 = convertReport('class SalesReport extends \koolreport\KoolReport { protected function setup() { $this->src("s")->query("SELECT :x")->params(array(":x" => $this->params["@drilldown"]))->pipe($this->dataStore("d")); } }');
check("convert C2: a param name a spec cannot hold is listed", hasReason($r2, "the param name \"@drilldown\""), json_encode($r2["reasons"]));

// The command line: koolreport-spec convert
$dir = sys_get_temp_dir() . "/koolreport-spec-convert-" . getmypid();
@mkdir($dir);
file_put_contents("$dir/CliReport.php", '<?php class CliReport extends \koolreport\KoolReport {
    protected function settings() { return array("dataSources" => array("db" => array("class" => "\koolreport\datasources\PdoDataSource", "password" => "hunter2"))); }
    protected function setup() { $this->src("db")->query("SELECT a, b FROM t")->pipe($this->dataStore("d")); } }');
file_put_contents("$dir/CliReport.view.php", '<h1>Cli</h1><?php foreach (array(1) as $i) { echo $i; } \koolreport\widgets\koolphp\Table::create(array("dataSource" => $this->dataStore("d"))); ?>');
$proc = proc_open(escapeshellarg(PHP_BINARY) . " " . escapeshellarg(__DIR__ . "/../bin/koolreport-spec") . " convert " . escapeshellarg("$dir/CliReport.php") . " " . escapeshellarg("$dir/CliReport.view.php"),
    array(1 => array("pipe", "w"), 2 => array("pipe", "w")), $pipes);
$cliOut = stream_get_contents($pipes[1]);
$cliErr = stream_get_contents($pipes[2]);
$cliStatus = proc_close($proc);
$cliSpec = json_decode($cliOut, true);
check("convert CLI: the spec on stdout, the list on stderr, exit 0", $cliStatus === 0 && is_array($cliSpec) && $cliSpec["title"] === "Cli" && $cliSpec["data"]["d"]["source"] === "db"
    && strpos($cliErr, "not converted: CliReport.view.php:1: a PHP loop in the view") !== false && strpos($cliErr, "data sources to define in PHP (settings are not copied): db") !== false, $cliErr . $cliOut);
check("convert CLI: data source settings are not printed", strpos($cliOut . $cliErr, "hunter2") === false);
unlink("$dir/CliReport.php");
unlink("$dir/CliReport.view.php");
rmdir($dir);

$r = \koolreport\spec\Converter::convert(array("PathReport.php" => '<?php class PathReport extends \koolreport\KoolReport {
    protected function settings() { return array("dataSources" => array("a" => array("class" => "\koolreport\datasources\CSVDataSource", "filePath" => dirname(__FILE__) . "/../data/x.csv"),
        "b" => array("filePath" => __DIR__ . "/y.csv"), "c" => array("filePath" => $root . "/z.csv"))); } }'));
check("convert: a data source path from dirname(__FILE__) or __DIR__ is kept as a path from the report's folder (still listed), others are not",
    $r["sources"]["a"]["filePath"] === "../data/x.csv" && $r["sources"]["b"]["filePath"] === "y.csv" && !isset($r["sources"]["c"]["filePath"])
    && count(array_filter($r["skipped"], function ($s) { return $s["kind"] === "source"; })) === 3, json_encode($r["sources"]));

$r = convertReport('class SalesReport extends \koolreport\KoolReport {}', '<?php \koolreport\widgets\koolphp\Card::create(array("title" => "Member Online", "value" => 2000, "baseValue" => 1800));
    \koolreport\amazing\SimpleCard::create(array("title" => "Member online", "value" => 7.5)); \koolreport\widgets\koolphp\Card::create(array("title" => "Cost", "value" => $x));');
$s = $r["spec"];
check("convert: cards given numbers share a one-row cards store and show its columns by name",
    isset($s["data"]["cards"]) && $s["data"]["cards"]["rows"] === array(array("memberOnline" => 2000, "memberOnlineBase" => 1800, "memberOnline2" => 7.5))
    && $s["layout"][0]["data"] === "cards" && $s["layout"][0]["value"] === "memberOnline" && $s["layout"][0]["baseValue"] === "memberOnlineBase"
    && $s["layout"][1]["value"] === "memberOnline2", json_encode($s));
check("convert: a card whose value is PHP is still listed, not given the cards store", !isset($s["layout"][2]["data"]) && hasReason($r, "Card has no dataSource"), json_encode($r["reasons"]));

$r = convertReport('class SalesReport extends \koolreport\KoolReport {}', '<?php \koolreport\widgets\koolphp\Table::create(array("dataSource" => array(array("m" => "2005-05", "d" => "2005-05-31")),
    "columns" => array("m" => array("type" => "datetime", "format" => "Y-n", "displayFormat" => "F, Y"), "d" => array("type" => "date", "format" => "Y-m-d"))));');
$cols = $r["spec"]["layout"][0]["columns"];
check("convert: a date column's displayFormat becomes a date() format; its input pattern is not taken for an expression",
    $cols["m"] === array("type" => "datetime", "format" => "date(value, 'F, Y')") && $cols["d"] === array("type" => "date"), json_encode($cols));

// The report's other views: the PDF's, the workbook's, and the script that exports them
$views = array(
    "SalesReport.php" => '<?php class SalesReport extends \koolreport\KoolReport { use \koolreport\export\Exportable; use \koolreport\excel\ExcelExportable;
        protected function setup() { $this->src("db")->query("SELECT region, amount FROM orders")->pipe($this->dataStore("orders")); } }',
    "SalesReport.view.php" => '<h1>Sales</h1><?php \koolreport\widgets\koolphp\Table::create(array("dataSource" => $this->dataStore("orders")));
        \koolreport\widgets\koolphp\Card::create(array("title" => "Goal", "value" => 500)); ?>',
    "SalesReportPdf.view.php" => '<html><body style="margin:0.5in 1in">
        <div class="page-header" style="text-align:right"><i>Sales of 2025</i></div>
        <div class="page-footer"><div>Page {pageNum} of {numPages}</div> {strange}</div>
        <h1>Sales</h1><?php \koolreport\inputs\Select::create(array("name" => "region", "dataSource" => $this->dataStore("orders"), "dataBind" => "region")); ?>
        <div class="row"><div class="col-md-4"><?php \koolreport\widgets\koolphp\Card::create(array("title" => "Goal", "value" => 500)); ?></div>
        <div class="col-md-8"><?php \koolreport\widgets\google\ColumnChart::create(array("dataSource" => $this->dataStore("orders"))); ?></div></div>
        <div class="page-break"></div>
        <h2>Every order</h2><?php \koolreport\widgets\koolphp\Table::create(array("dataSource" => $this->dataStore("orders"))); ?></body></html>',
    "SalesReportExcel.view.php" => '<?php $title = array("font" => array("bold" => true, "size" => 16, "color" => array("rgb" => "1f4e79"))); $sheet = "Sales: all/of them in a very long name"; ?>
        <div sheet-name="<?php echo $sheet; ?>">
        <div cell="A1" range="A1:F1" excelStyle=\'<?php echo json_encode($title); ?>\'>Sales</div>
        <div cell="A3"><?php \koolreport\excel\Table::create(array("name" => "t", "dataSource" => "orders", "columns" => array("region", "amount" => array("type" => "number", "prefix" => "$")), "paging" => array(5, 1),
            "excelStyle" => array("header" => array("font" => array("bold" => true))))); ?></div>
        <div range="H3:N20"><?php \koolreport\excel\BarChart::create(array("excelDataSource" => "t", "direction" => "horizontal", "title" => "By region")); ?></div>
        <div>After<b> it</b></div></div>
        <div sheet-name="Other"><div><?php \koolreport\excel\PieChart3D::create(array("dataSource" => $this->dataStore("orders"))); ?></div>
        <div><?php \koolreport\excel\Image::create(array("path" => "logo.png")); ?></div></div>',
    "export.php" => '<?php require "SalesReport.php"; $report = new SalesReport; $secret = "tok-hunter2";
        $report->run()->export("SalesReportPdf")->settings(array("phantomjs" => "/hidden/phantomjs"))->pdf(array("format" => "Letter", "orientation" => "landscape", "dpi" => 72))->toBrowser("x.pdf");
        $report->run()->cloudExport("SalesReportPdf")->chromeHeadlessio($secret)->jpg()->toBrowser("x.jpg");',
    "exportExcel.php" => '<?php $report->run()->exportToExcel("SalesReportExcel")->toBrowser("x.xlsx");',
);
$convert = function ($files) {
    $r = Converter::convert($files);
    $r["reasons"] = array_map(function ($s) { return $s["kind"] . ": " . $s["file"] . ": " . $s["reason"]; }, $r["skipped"]);
    $r["json"] = json_decode(json_encode($r["spec"]), true);
    return $r;
};
$r = $convert($views);
$s = $r["json"];
check("convert views: the page, the PDF and the workbook in one valid spec", Validator::validate($s, array("dataSources" => array("db" => array()))) === array() && count($s["layout"]) === 3, json_encode(Validator::validate($s, array("dataSources" => array("db" => array())))));
check("convert views: the page offers what the scripts export", $s["layout"][0] === array("export" => array("pdf-1", "excel-1", "jpg-1")), json_encode($s["layout"][0]));
check("convert views: paper from the script, margin, header and footer from the PDF's view", array_diff_key($s["exports"]["pdf-1"], array("layout" => 1)) == array("type" => "pdf", "paper" => "Letter", "orientation" => "landscape", "margin" => "0.5in", "header" => "Sales of 2025", "footer" => "Page {page} of {pages}"), json_encode($s["exports"]["pdf-1"]));
check("convert views: the picture is of the PDF's view, without header and footer", $s["exports"]["jpg-1"] == array("type" => "jpg") + array_diff_key($s["exports"]["pdf-1"], array("header" => 1, "footer" => 1)));
$pdf = $s["exports"]["pdf-1"]["layout"];
check("convert views: the PDF's layout: no title twice, no input, its row, a page break before what follows", count($pdf) === 3 && count($pdf[0]["row"]) === 2 && !isset($pdf[0]["pageBreak"])
    && $pdf[1] === array("heading" => "Every order", "pageBreak" => true) && $pdf[2]["widget"] === "Table" && !isset($pdf[2]["pageBreak"]), json_encode($pdf));
check("convert views: both views share the data and the card's number", array_keys($s["data"]) === array("orders", "cards") && $s["data"]["cards"]["rows"] === array(array("goal" => 500)), json_encode($s["data"]));
$x = $s["exports"]["excel-1"]["sheets"];
check("convert views: sheets, with names Excel takes", count($x) === 2 && strlen($x[0]["name"]) <= 31 && strpos($x[0]["name"], "/") === false && $x[1]["name"] === "Other", json_encode(array_column($x, "name")));
check("convert views: a sheet's title with its style, table, a chart on the table's data beside it, text after",
    $x[0]["blocks"][0] === array("text" => "Sales", "bold" => true, "size" => 16, "color" => "#1F4E79", "width" => 6)
    && $x[0]["blocks"][1]["limit"] === 5 && $x[0]["blocks"][1]["header"] === array("bold" => true) && $x[0]["blocks"][1]["columns"]["amount"]["prefix"] === "$"
    && $x[0]["blocks"][2] === array("widget" => "BarChart", "data" => "orders", "title" => "By region", "columns" => array("region", "amount"), "width" => 7, "height" => 18, "place" => "right")
    && $x[0]["blocks"][3] === array("text" => "After it"), json_encode($x[0]["blocks"]));
check("convert views: what a workbook cannot show is listed", count($x[1]["blocks"]) === 1 && $x[1]["blocks"][0]["widget"] === "PieChart" && hasReason($r, "PieChart3D is converted as a flat chart") && hasReason($r, "Image has no spec form") && hasReason($r, "\"dpi\""), implode("\n", $r["reasons"]));
check("convert views: no token or path of the export script in the result", strpos(json_encode($r), "hunter2") === false && strpos(json_encode($r), "/hidden/") === false);
$r = $convert(array_intersect_key($views, array("SalesReport.php" => 1, "SalesReportPdf.view.php" => 1)));
check("convert views: one view is the page, whatever its name", count($r["json"]["layout"]) >= 3 && !isset($r["json"]["exports"]) && $r["json"]["title"] === "Sales", json_encode($r["json"]));
$same = array("SalesReportPdf.view.php" => $views["SalesReport.view.php"]) + $views;
check("convert views: a PDF view like the page is left out: the PDF follows the page", !isset($convert($same)["json"]["exports"]["pdf-1"]["layout"]));
$many = $convert(array("OldPdf.view.php" => "<p>Only this</p>", "SalesReportByRegionPdf.view.php" => '<div class="page-footer">Regions</div><h2>Regions</h2>', "Plain.view.php" => "<p>y</p>",
    "SalesReportFlatExcel.view.php" => '<div sheet-name="Flat"><div><?php \koolreport\excel\Table::create(array("dataSource" => "orders", "columns" => array("region" => array("label" => "Where")))); ?></div></div>',
    "more.php" => '<?php $doc = $report->run()->export("SalesReportByRegionPdf"); $doc->pdf(array("format" => "A5")); $report->export("SalesReport")->pdf(array("orientation" => "landscape")); $report->export("SalesReportPdf")->pdf(array("format" => "Letter", "orientation" => "landscape", "dpi" => 72));
        $report->exportToODS("SalesReportFlatExcel")->toBrowser("a.ods"); $report->exportToBigCSV("SalesReportFlatExcel")->toBrowser("a.csv"); $report->export("Gone")->png();') + $views);
$x = $many["json"]["exports"];
check("convert many: an export for every view and file, the same one once, all linked", array_keys($x) === array("pdf-1", "pdf-2", "pdf-3", "pdf-4", "excel-1", "ods-1", "jpg-1", "csv-1") && $many["json"]["layout"][0]["export"] === array_keys($x)
    && Validator::validate($many["json"], array("dataSources" => array("db" => array()))) === array(), json_encode(array_keys($x)) . json_encode(Validator::validate($many["json"], array("dataSources" => array("db" => array())))));
$byPaper = array();
foreach ($x as $k => $e) $byPaper[$k] = array(isset($e["title"]) ? $e["title"] : null, isset($e["paper"]) ? $e["paper"] : null, isset($e["footer"]) ? $e["footer"] : null, isset($e["layout"]) ? count($e["layout"]) : null);
check("convert many: each PDF has its own title, paper, footer and items; one of the page follows it", $byPaper["pdf-3"] === array(null, "Letter", "Page {page} of {pages}", 3) && $byPaper["pdf-1"] === array("By region", "A5", "Regions", 1)
    && $byPaper["pdf-2"] === array(null, null, null, null) && $x["pdf-2"]["orientation"] === "landscape" && $byPaper["pdf-4"] === array("Old", null, null, 1), json_encode($byPaper));
check("convert many: an ODS of its own view, and a CSV of that view's table", $x["ods-1"]["sheets"][0]["name"] === "Flat" && $x["csv-1"] === array("type" => "csv", "data" => "orders", "columns" => array("region" => array("label" => "Where"))), json_encode(array($x["ods-1"], $x["csv-1"])));
check("convert many: a view nobody exports, and one not given, are listed", hasReason($many, "a report has one page; this other view") && hasReason($many, 'the view "Gone" was not chosen with the report: its export was left out'), implode("\n", $many["reasons"]));
$r = $convert(array("export.php" => $views["export.php"]) + array_slice($views, 0, 2));
check("convert many: without its view an export follows the page, said once", $r["json"]["exports"] === array("pdf-1" => array("type" => "pdf", "paper" => "Letter", "orientation" => "landscape"), "jpg-1" => array("type" => "jpg", "paper" => "Letter", "orientation" => "landscape"))
    && count(preg_grep('/"SalesReportPdf" was not chosen with the report: what exports it follows the page/', $r["reasons"])) === 1, json_encode($r["json"]["exports"]) . implode("\n", $r["reasons"]));
$r = $convert(array("csv.php" => '<?php $r->exportToCSV(array("separator" => ";", "BOM" => true, "dataStores" => array("orders" => array("enclosure" => "\"", "showHeader" => false, "columns" => array("region", "amount" => array("label" => "Net", "footer" => "sum"))), "lost")));
    $r->exportToJSON("orders", array("columns" => array("region"))); $r->exportToCSV("orders", array("fieldDelimiter" => "#"));') + array_slice($views, 0, 2));
check("convert data files: separator, first line, columns and their names", $r["json"]["exports"] == array("csv-1" => array("type" => "csv", "data" => "orders", "delimiter" => ";", "columns" => array("region" => array(), "amount" => array("label" => "Net")), "header" => false),
    "csv-2" => array("type" => "csv", "data" => "orders"), "json-1" => array("type" => "json", "data" => "orders", "columns" => array("region"))), json_encode($r["json"]["exports"]));
check("convert data files: valid", Validator::validate(json_decode(json_encode($r["spec"]), true), array("dataSources" => array("db" => array()))) === array(), json_encode(Validator::validate(json_decode(json_encode($r["spec"]), true), array("dataSources" => array("db" => array())))));
check("convert data files: what they cannot have is listed", hasReason($r, 'no "footer"') && hasReason($r, "a separator the spec does not have") && hasReason($r, '"lost", which was not converted') && hasReason($r, "how values are quoted"), implode("\n", $r["reasons"]));
$r = $convert(array("export.php" => '<?php $v = $_GET["v"]; $report->export($v)->pdf(array("format" => "A3"));') + array_slice($views, 0, 3));
check("convert many: a view named by a variable is the one no script names", count($r["json"]["exports"]) === 1 && $r["json"]["exports"]["pdf-1"]["paper"] === "A3" && isset($r["json"]["exports"]["pdf-1"]["layout"]), json_encode(array_keys($r["json"]["exports"])));
$r = $convert(array("export.php" => '<?php $r = new SalesReport; $r->run()->exportToExcel(array("dataStores" => array("orders" => array("columns" => array("region")))))->toBrowser("a.xlsx");') + array_slice($views, 0, 2));
check("convert views: exportToExcel(dataStores) makes a sheet for each", $r["json"]["exports"]["excel-1"]["sheets"] === array(array("name" => "orders", "blocks" => array(array("widget" => "Table", "data" => "orders", "columns" => array("region"))))) && $r["json"]["layout"][0]["export"] === array("excel-1"), json_encode($r["json"]));
