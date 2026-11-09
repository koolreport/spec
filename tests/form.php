<?php
/**
 * Tests for the input form and options from data, on "rows" stores (no database).
 * Included by tests/run.php, which provides check(), errorsFor(), hasError() and mutate().
 */

use koolreport\spec\Form;
use koolreport\spec\SpecReport;
use koolreport\spec\Validator;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

$places = array(
    array("country" => "France", "city" => "Paris"), array("country" => "France", "city" => "Lyon"),
    array("country" => "Japan", "city" => "Tokyo"), array("country" => "Japan", "city" => "Osaka"),
    array("country" => "Spain", "city" => "Madrid"),
);
$formSpec = array(
    "title" => "Shops in {city}",
    "params" => array(
        "period" => array("type" => "dateRange", "label" => "Period", "default" => "current month"),
        "country" => array("type" => "string", "label" => "Country", "options" => array("data" => "countries", "value" => "country"), "default" => "Japan"),
        "city" => array("type" => "list", "label" => "City", "options" => array("data" => "cities", "value" => "city"), "dependsOn" => array("country")),
        "size" => array("type" => "string", "label" => "Size", "options" => array("S", "M", "L"), "allowAll" => true, "default" => "all"),
        "open" => array("type" => "boolean", "label" => "Open only", "default" => true),
        "minimum" => array("type" => "number", "label" => "Minimum", "default" => 0, "min" => 0),
        "q" => array("type" => "string", "label" => "Search"),
        "hidden" => array("type" => "integer", "default" => 3),
    ),
    "data" => array(
        "places" => array("rows" => $places),
        "countries" => array("rows" => $places, "steps" => array(array("group" => array("by" => "country", "count" => array("city"))))),
        "cities" => array("rows" => $places, "steps" => array(array("filter" => array(array("country", "=", "@country"))))),
    ),
    "layout" => array(array("widget" => "Table", "data" => "cities")),
);
$render = function ($spec, $given, $query = array()) {
    $report = new SpecReport($spec, array("params" => $given, "query" => $query, "today" => "2024-05-15"));
    ob_start();
    $report->run()->render();
    return array($report, ob_get_clean());
};
check("form spec: valid, no warnings", Validator::check($formSpec) === array("errors" => array(), "warnings" => array()), json_encode(Validator::check($formSpec)));

Form::$proInputs = false;
list($report, $html) = $render($formSpec, array(), array("spec" => "shops"));
$v = $report->getSpecParams()->values();
check("choices: default among data choices", $v["country"] === "Japan");
check("choices: a list without default chooses nothing", $v["city"] === array());
check("form: one form, method GET", substr_count($html, "<form method=\"get\"") === 1);
check("form: labelled params only, in order", preg_match_all('/<(?:label for|legend)[^>]*>([^<]+)</', $html, $m) && $m[1] === array("Period", "Country", "City", "Size", "Open only", "Minimum", "Search"), json_encode(isset($m[1]) ? $m[1] : null));
check("form: keeps other URL values", strpos($html, "<input type=\"hidden\" name=\"spec\" value=\"shops\">") !== false);
check("form: date range as two dates", strpos($html, "name=\"period[start]\" value=\"2024-05-01\"") !== false && strpos($html, "name=\"period[end]\" value=\"2024-05-31\"") !== false);
check("form: data choices as a select", strpos($html, "<select id=\"ksp_country\" name=\"country\" onchange=\"koolreportSpecSubmit(this.form)\"><option value=\"France\">France</option><option value=\"Japan\" selected>Japan</option>") !== false);
check("form: cascading child lists its parent's choices", strpos($html, "<option value=\"Tokyo\">") !== false && strpos($html, "Paris") === false);
check("form: list sends an empty marker", strpos($html, "<input type=\"hidden\" name=\"city[]\" value=\"\">") !== false);
check("form: few options as radios with All", strpos($html, "name=\"size\" value=\"all\" checked> All") !== false && strpos($html, "name=\"size\" value=\"S\"> S") !== false);
check("form: boolean as hidden 0 + checkbox", strpos($html, "<input type=\"hidden\" name=\"open\" value=\"0\"><input type=\"checkbox\" id=\"ksp_open\" name=\"open\" value=\"1\" checked>") !== false);
check("form: number with min and step", strpos($html, "type=\"number\" id=\"ksp_minimum\" name=\"minimum\" step=\"any\" min=\"0\" value=\"0\"") !== false);
check("form: no Pro widgets when switched off", strpos($html, "select2") === false && strpos($html, "DateRangePicker") === false);

list($report, $html) = $render($formSpec, array("country" => "France", "city" => array("", "Lyon"), "size" => "M", "open" => "0", "q" => "a\"<b>"), array("spec" => "shops", "country" => "France", "city" => array("", "Lyon")));
$v = $report->getSpecParams()->values();
check("given: data choice and cascading list", $v["country"] === "France" && $v["city"] === array("Lyon"), json_encode($v));
check("given: the table shows the child's store", $report->dataStore("cities")->count() === 2);
check("given: title from a data choice", strpos($html, "<h1>Shops in Lyon</h1>") !== false);
check("given: form fields are not repeated as hidden", substr_count($html, "name=\"country\"") === 1 && strpos($html, "type=\"hidden\" name=\"city[]\" value=\"Lyon\"") === false);
check("given: text value escaped", strpos($html, "value=\"a&quot;&lt;b&gt;\"") !== false && strpos($html, "a\"<b>") === false);
check("given: radio and checkbox follow", strpos($html, "name=\"size\" value=\"M\" checked>") !== false && strpos($html, "name=\"open\" value=\"1\">") !== false);

$v = $render($formSpec, array("country" => "Spain", "city" => array("Lyon")))[0]->getSpecParams()->values();
check("cascading: a city left from another country is dropped", $v["country"] === "Spain" && $v["city"] === array(), json_encode($v));
$v = $render($formSpec, array("country" => "Atlantis' OR 1=1"))[0]->getSpecParams()->values();
check("choices: a value not among them falls back to the default", $v["country"] === "Japan");
$noDefault = mutate($formSpec, "params.country", array("type" => "string", "label" => "Country", "options" => array("data" => "countries", "value" => "country")));
check("choices: no default takes the first choice", $render($noDefault, array())[0]->getSpecParams()->values()["country"] === "France");
$allowAll = mutate($noDefault, "params.country.allowAll", true);
list($report, $html) = $render($allowAll, array());
check("choices: allowAll with no default is All", $report->getSpecParams()->isAll("country") && strpos($html, "<option value=\"all\" selected>All</option>") !== false);
$p = $render($formSpec, array("city" => array("")))[0]->getSpecParams();
check("list: only the marker means nothing chosen", $p->values()["city"] === array() && !$p->notices());
$escapes = mutate($formSpec, "data.countries", array("rows" => array(array("country" => "<b>Ö & \"Co\"</b>"))));
$escapes = mutate($escapes, "params.country.default", "<b>Ö & \"Co\"</b>");
check("choices: labels from data are escaped", strpos($render($escapes, array())[1], "<option value=\"&lt;b&gt;Ö &amp; &quot;Co&quot;&lt;/b&gt;\" selected>") !== false);

// Placement: a form node puts the form there; an empty one hides it.
$placed = $formSpec;
$placed["layout"] = array(array("heading" => "Top"), array("form" => array("size", "country"), "submit" => "Show"), array("widget" => "Table", "data" => "cities"));
$html = $render($placed, array())[1];
check("placement: where the node is, with its params", strpos($html, "<h2>Top</h2>") < strpos($html, "<form") && strpos($html, ">Show</button>") !== false
    && strpos($html, "ksp_city") === false && strpos($html, "name=\"size\"") < strpos($html, "name=\"country\""));
$hidden = $formSpec;
$hidden["layout"][] = array("form" => array());
check("placement: an empty form node hides the form", strpos($render($hidden, array())[1], "<form") === false);

// Validation of forms and controls.
$formCases = array(
    array("form names an undeclared param", "layout", array(array("form" => array("nope"))), "layout[0].form[0]", "declared"),
    array("form is not a list", "layout", array(array("form" => "size")), "layout[0].form", "list of param names"),
    array("param in two forms", "layout", array(array("form" => array("size")), array("form" => array("size"))), "layout[1].form[0]", "one form"),
    array("form with another key", "layout", array(array("form" => array("size"), "title" => "x")), "layout[0].title", "submit"),
    array("control not for the type", "params.open.control", "select", "params.open.control", "for a boolean"),
    array("control needs options", "params.q.control", "radio", "params.q.control", "needs \"options\""),
);
foreach ($formCases as $c) {
    $errors = errorsFor(mutate($formSpec, $c[1], $c[2]));
    check("rejects: " . $c[0], hasError($errors, $c[3], $c[4]), implode(" | ", $errors));
}
$result = Validator::check(mutate($formSpec, "params.city.dependsOn", null));
check("warns: options store uses a param missing from dependsOn", $result["errors"] === array() && strpos(json_encode($result["warnings"]), "add \\\"country\\\" to dependsOn") !== false, json_encode($result));
check("control: radio for a few options, select for more", Form::controlOf(array("type" => "list"), array_fill(0, 5, array(1, "1"))) === "checkboxes"
    && Form::controlOf(array("type" => "integer"), array_fill(0, 6, array(1, "1"))) === "select" && Form::controlOf(array("type" => "string", "control" => "select"), array(array(1, "1"))) === "select");

// With KoolReport Pro inputs installed: DateRangePicker and Select2, under "ksp_" names.
Form::$proInputs = true;
if (class_exists("koolreport\\inputs\\Select2")) {
    $many = mutate($formSpec, "params.size.options", array("XS", "S", "M", "L", "XL", "XXL"));
    $html = $render($many, array())[1];
    check("pro: date range picker", strpos($html, "new DateRangePicker('ksp_period'") !== false && strpos($html, "name=\"ksp_period[]\"") !== false);
    check("pro: Select2 for data choices and long lists", strpos($html, "<select id=\"ksp_country\" name=\"ksp_country\"") !== false && strpos($html, "<select id=\"ksp_size\" name=\"ksp_size\"") !== false);
    check("pro: cascading parent submits on change", strpos($html, "ksp_country.on('change',function(){ koolreportSpecSubmit(this.form); })") !== false);
    check("pro: All first in a single Select2", strpos($html, "<option value=\"all\" selected>All</option>") !== false);
    check("pro: radios stay plain HTML", strpos($render($formSpec, array())[1], "name=\"size\" value=\"all\" checked> All") !== false);
    check("pro: choices with special characters stay plain HTML", strpos($render($escapes, array())[1], "<select id=\"ksp_country\" name=\"country\"") !== false);
} else {
    echo "     (KoolReport Pro inputs not installed: Pro form checks skipped)\n";
}

// "about": purpose, definitions and assumptions, escaped, folded under the title.
$about = $formSpec;
$about["about"] = array("purpose" => "Shops <by> city", "definitions" => array("Open" => "trading today & tomorrow"), "assumptions" => array("Sizes are floor areas"));
$html = $render($about, array())[1];
check("about: rendered folded and escaped", strpos($html, "<details class=\"koolreport-spec-about\"><summary>About this report</summary>") !== false
    && strpos($html, "<p>Shops &lt;by&gt; city</p>") !== false && strpos($html, "<dt>Open</dt><dd>trading today &amp; tomorrow</dd>") !== false
    && strpos($html, "<li>Sizes are floor areas</li>") !== false && strpos($html, "</h1>") < strpos($html, "<details"));
foreach (array(
    array("about not an object", "about", "text", "about", "must be an object"),
    array("about unknown key", "about.owner", "me", "about.owner", "unknown key"),
    array("definitions not an object", "about.definitions", array("x"), "about.definitions", "term => meaning"),
    array("assumption not a text", "about.assumptions", array(1), "about.assumptions[0]", "text"),
) as $c) {
    $errors = errorsFor(mutate($about, $c[1], $c[2]));
    check("rejects: " . $c[0], hasError($errors, $c[3], $c[4]), implode(" | ", $errors));
}
