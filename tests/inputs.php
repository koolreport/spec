<?php
/**
 * Tests for the inputs as JSON Schema (Params::schema, SpecReport::describeInputs): what the schema
 * says, and that every value it offers is one the report accepts. Included by tests/run.php
 * (check(), errorsFor(), hasError(), mutate()).
 */

use koolreport\spec\Params;
use koolreport\spec\SpecReport;
use koolreport\spec\Validator;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

$inputSpec = array(
    "title" => "Orders",
    "about" => array("purpose" => "Orders by country and city"),
    "params" => array(
        "country" => array("type" => "string", "label" => "Country", "options" => array("data" => "countries", "value" => "country"), "allowAll" => true, "default" => "all"),
        "city" => array("type" => "list", "label" => "City", "options" => array("data" => "cities", "value" => "city"), "dependsOn" => array("country"), "note" => "only the chosen country's cities"),
        "status" => array("type" => "list", "label" => "Status", "options" => array("Shipped", array("value" => "On Hold", "label" => "Waiting")), "allowAll" => true, "default" => "all"),
        "year" => array("type" => "integer", "label" => "Year", "min" => 2003, "max" => 2005, "default" => 2004),
        "minimum" => array("type" => "number", "label" => "Minimum", "min" => 0, "default" => 0),
        "big" => array("type" => "boolean", "label" => "Big orders only", "default" => false),
        "day" => array("type" => "date", "label" => "Day", "default" => "2004-05-31"),
        "period" => array("type" => "dateRange", "label" => "Period", "default" => "2004-01-01..2004-03-31", "min" => "2003-01-01"),
        "q" => array("type" => "string", "label" => "Search", "default" => ""),
    ),
    "data" => array(
        "countries" => array("rows" => array(array("country" => "FR"), array("country" => "JP"))),
        "cities" => array("rows" => array(array("country" => "FR", "city" => "Paris"), array("country" => "FR", "city" => "Lyon"), array("country" => "JP", "city" => "Tokyo")),
            "steps" => array(array("filter" => array(array("country", "=", "@country"))))),
    ),
    "layout" => array(array("widget" => "Table", "data" => "cities")),
);
check("inputs spec: valid", Validator::check($inputSpec)["errors"] === array(), json_encode(Validator::check($inputSpec)));

// From the spec alone (what the MCP tool gives): data choices are named, not listed
$static = Params::schema($inputSpec);
$p = $static["properties"];
check("schema: draft 2020-12 object, title, the URL rules, only these inputs", $static["\$schema"] === "https://json-schema.org/draft/2020-12/schema" && $static["type"] === "object"
    && $static["title"] === "Orders" && strpos($static["description"], "Orders by country and city. The report reads these inputs from its URL") === 0
    && $static["additionalProperties"] === false && array_keys($p) === array_keys($inputSpec["params"]));
check("schema: choices from data are named by their source", $p["country"]["x-koolreport"]["choicesFrom"] === "countries.country" && !isset($p["country"]["oneOf"])
    && strpos($p["country"]["description"], "a running report lists them") !== false);
check("schema: allowAll adds \"all\"", $p["country"]["anyOf"][1] === array("const" => "all", "title" => "All") && $p["country"]["default"] === "all");
check("schema: a list of literal options with labels, or All", $p["status"]["anyOf"][0]["type"] === "array"
    && $p["status"]["anyOf"][0]["items"]["oneOf"] === array(array("const" => "Shipped", "title" => "Shipped"), array("const" => "On Hold", "title" => "Waiting"))
    && $p["status"]["anyOf"][0]["uniqueItems"] === true && $p["status"]["anyOf"][1]["const"] === "all", json_encode($p["status"]));
check("schema: numbers with limits", $p["year"]["type"] === "integer" && $p["year"]["minimum"] === 2003 && $p["year"]["maximum"] === 2005 && $p["minimum"]["type"] === "number" && $p["minimum"]["minimum"] === 0);
check("schema: dependsOn and the note", $p["city"]["x-koolreport"]["dependsOn"] === array("country") && strpos($p["city"]["description"], "only the chosen country's cities") === 0);
check("schema: dates and ranges say what they accept", $p["day"]["type"] === "string" && strpos($p["day"]["description"], "yesterday") !== false
    && $p["period"]["oneOf"][0]["examples"][0] === "2024-01-01..2024-03-31" && $p["period"]["oneOf"][1]["required"] === array("start", "end")
    && $p["period"]["x-koolreport"]["min"] === "2003-01-01");
check("schema: no current values without a report", !isset($p["year"]["x-koolreport"]["value"]));
check("schema: json_encode works, also with no inputs", is_string(json_encode($static)) && json_encode(Params::schema(array("layout" => array()))["properties"]) === "{}");

// From a running report: data choices listed for the values in effect, and the values
$report = new SpecReport($inputSpec, array("params" => array("country" => "FR", "year" => "2005")));
$live = $report->describeInputs()["properties"];
check("describeInputs: data choices listed, with All", array_column($live["country"]["oneOf"], "const") === array("FR", "JP", "all"), json_encode($live["country"]));
check("describeInputs: dependent choices for the values in effect", array_column($live["city"]["items"]["oneOf"], "const") === array("Paris", "Lyon")
    && strpos($live["city"]["description"], "listed for the values in effect") !== false, json_encode($live["city"]));
check("describeInputs: the values in effect", $live["country"]["x-koolreport"]["value"] === "FR" && $live["year"]["x-koolreport"]["value"] === 2005
    && $live["status"]["x-koolreport"]["value"] === "all" && $live["period"]["x-koolreport"]["value"] === array("start" => "2004-01-01", "end" => "2004-03-31"));

// Every value the schema offers is accepted by the report (no notice), and values outside it are not
$offered = array(
    "country" => array("FR", "JP", "all"), "city" => array(array("Paris"), array("Paris", "Lyon")),
    "status" => array(array("Shipped"), array("On Hold"), "all"), "year" => array("2003", "2005"), "minimum" => array("0", "12.5"),
    "big" => array("1", "0", "true", "no"), "day" => array("2004-02-29", "yesterday", "3 days ago", "end of last month"),
    "period" => array_merge($p["period"]["oneOf"][0]["examples"], array(array("start" => "2004-01-01", "end" => "2004-01-31"), "last 7 days", "month to date")),
    "q" => array("anything"),
);
$refused = array();
foreach ($offered as $name => $values) {
    foreach ($values as $value) {
        $params = new Params($inputSpec["params"], array($name => $value), array("today" => "2005-05-31"));
        if (isset($params->notices()[$name])) {
            $refused[] = "$name=" . json_encode($value);
        }
    }
}
check("every offered value is accepted by the report", $refused === array(), implode(", ", $refused));
$outside = array("status" => array("Cancelled"), "year" => "2006", "minimum" => "-1", "big" => "maybe", "day" => "someday", "period" => "2002-01-01..2002-12-31");
$accepted = array();
foreach ($outside as $name => $value) {
    $params = new Params($inputSpec["params"], array($name => $value), array("today" => "2005-05-31"));
    if (!isset($params->notices()[$name])) {
        $accepted[] = "$name=" . json_encode($value);
    }
}
check("values outside the schema are refused", $accepted === array(), implode(", ", $accepted));
$report = new SpecReport($inputSpec, array("params" => array("country" => "JP", "city" => array("Paris"))));
check("a dependent value outside its listed choices is not kept", $report->getSpecParams()->values()["city"] === array()
    && array_column($report->describeInputs()["properties"]["city"]["items"]["oneOf"], "const") === array("Tokyo"));

// Each input's URL example (copied by assistants) is accepted by the report, with and without data
$examples = 0;
$bad = array();
foreach (array($static, (new SpecReport($inputSpec, array("params" => array("country" => "JP"))))->describeInputs()) as $schemaVersion) {
    foreach ($schemaVersion["properties"] as $name => $property) {
        check("url example for $name is in its description", strpos($property["description"], "In the URL: " . $property["x-koolreport"]["url"] . ".") !== false, $property["description"]);
        foreach (preg_split('/, or | or /', $property["x-koolreport"]["url"]) as $example) {
            parse_str($example, $given);
            $params = new Params($inputSpec["params"], $given, array("today" => "2005-05-31"));
            $examples++;
            if (!array_key_exists($name, $given) || isset($params->notices()[$name])) {
                $bad[] = $example;
            }
        }
    }
}
check("every URL example is accepted by the report ($examples examples)", $bad === array(), implode(" | ", $bad));
check("url examples use real choices", Params::schema($inputSpec)["properties"]["status"]["x-koolreport"]["url"] === "status[]=Shipped&status[]=On+Hold, or status=all");

// A choice written in another case is taken when exactly one choice matches; the choice's own spelling is used
$values = function ($given, $extraDefs = array()) use ($inputSpec) {
    $params = new Params($extraDefs + $inputSpec["params"], $given, array("today" => "2005-05-31"));
    return array($params->values(), $params->notices(), $params);
};
list($v, $n) = $values(array("status" => array("on hold", "SHIPPED")));
check("case: literal list choices in another case", $v["status"] === array("On Hold", "Shipped") && !$n, json_encode(array($v["status"], $n)));
list($v, $n, $p) = $values(array("status" => "ALL"));
check("case: ALL and All mean All", $p->isAll("status") && !$n && (new Params($inputSpec["params"], array("country" => "All")))->isAll("country"));
$twins = array("town" => array("type" => "string", "options" => array("Paris", "PARIS", "Lyon")));
list($v, $n) = $values(array("town" => "paris"), $twins);
check("case: refused when several choices differ only in case", isset($n["town"]), json_encode($v["town"]));
list($v, $n) = $values(array("town" => "PARIS"), $twins);
check("case: an exact match wins over another case", $v["town"] === "PARIS" && !$n);
list($v, $n) = $values(array("town" => "lyon"), $twins);
check("case: the one other-case match", $v["town"] === "Lyon" && !$n);
list($v, $n) = $values(array("q" => "France"));
check("case: free text is kept as written", $v["q"] === "France");
$report = new SpecReport($inputSpec, array("params" => array("country" => "fr", "city" => array("paris", "LYON"))));
$v = $report->getSpecParams()->values();
check("case: choices from data, also in a dependent list", $v["country"] === "FR" && $v["city"] === array("Paris", "Lyon"), json_encode($v));
$report->run();
check("case: the data filter uses the choice's spelling", array_column($report->dataStore("cities")->data(), "city") === array("Paris", "Lyon"));

// A note is a text everywhere: inputs and every kind of layout node
$noteBase = array("params" => array("y" => array("type" => "integer", "label" => "Y", "default" => 1)), "data" => array("t" => array("rows" => array(array("a" => 1)))),
    "layout" => array(array("widget" => "Table", "data" => "t")));
check("note: a number on an input is rejected", hasError(errorsFor(mutate($noteBase, "params.y.note", 5)), "params.y.note", "text"));
foreach (array("widget" => array("widget" => "Table", "data" => "t"), "heading" => array("heading" => "H"), "text" => array("text" => "T"),
    "form" => array("form" => array("y")), "export" => array("export" => array("csv"), "data" => "t"), "breadcrumb" => array("breadcrumb" => array("y"))) as $kind => $node) {
    check("note: a number on a $kind node is rejected", hasError(errorsFor(mutate($noteBase, "layout.0", $node + array("note" => 5))), "layout[0].note", "text"),
        implode(" | ", errorsFor(mutate($noteBase, "layout.0", $node + array("note" => 5)))));
}

// The fixture using every feature stays valid (tests/schema.php checks that the schema lists the same names)
$allFeatures = json_decode(file_get_contents(__DIR__ . "/fixtures/all-features.json"), true);
$registered = array("extensions" => array("steps" => array("over" => function ($s) { return new \koolreport\processes\Filter(array()); }),
    "layout" => array("banner" => function () { return ""; })));
check("fixtures/all-features.json is valid", errorsFor($allFeatures, $registered) === array(), implode(" | ", errorsFor($allFeatures, $registered)));
