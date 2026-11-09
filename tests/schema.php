<?php
/**
 * The JSON Schema (schema/report-spec.schema.json) and the code list the same names: steps, param types and keys,
 * controls, operators, aggregates, buckets, cases, joins, export formats. Included by tests/run.php.
 */

use koolreport\spec\Form;
use koolreport\spec\Params;
use koolreport\spec\Registry;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

$schema = json_decode(file_get_contents(__DIR__ . "/../schema/report-spec.schema.json"), true);
$steps = $schema['$defs']["steps"]["items"]["properties"];
$param = $schema["properties"]["params"]["additionalProperties"]["properties"];
$node = function ($key) use ($schema) {
    foreach ($schema['$defs']["node"]["oneOf"] as $n) {
        if (isset($n["properties"][$key])) {
            return $n["properties"][$key];
        }
    }
    return null;
};
$store = function ($key) use ($schema) {
    foreach ($schema['$defs']["store"]["oneOf"] as $s) {
        if (isset($s["properties"][$key])) {
            return $s["properties"][$key];
        }
    }
    return null;
};
$same = function ($label, $inSchema, $inCode) {
    $a = array_values($inSchema);
    $b = array_values($inCode);
    sort($a);
    sort($b);
    check("schema = code: $label", $a === $b, "schema " . json_encode($a) . " | code " . json_encode($b));
};
$same("step names", array_diff(array_keys($steps), array("note")), array_keys(Registry::$steps));
$same("param types", $param["type"]["enum"], Params::$types);
$same("param keys", array_keys($param), Params::$keys);
$same("controls", $param["control"]["enum"], array_unique(call_user_func_array("array_merge", array_values(Form::$controls))));
$same("filter operators", $steps["filter"]["items"]["prefixItems"][1]["enum"], Registry::$filterOperators);
$same("aggregates", $steps["aggregate"]["additionalProperties"]["prefixItems"][0]["enum"], Registry::$aggregates);
$same("time buckets", $steps["timeBucket"]["additionalProperties"]["enum"], Registry::$timeBuckets);
$same("text cases", $steps["textCase"]["propertyNames"]["enum"], Registry::$cases);
$same("join types", $store("join")["properties"]["type"]["enum"], array_keys(Registry::$joins));
$same("export formats", $node("export")["items"]["enum"], array_keys(Registry::$exportFormats));
