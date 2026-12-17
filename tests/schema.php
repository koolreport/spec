<?php
/**
 * The JSON Schema (schema/report-spec.schema.json) is the one source of the spec language: src/Vocabulary.php (the
 * names the code uses) and the reference blocks of docs/SPEC.md are generated from it by generate.php. Included by
 * tests/run.php.
 */

use koolreport\spec\Form;
use koolreport\spec\Params;
use koolreport\spec\Registry;
use koolreport\spec\Vocabulary;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$generate = function ($dir, $args = "") {
    exec(escapeshellarg(PHP_BINARY) . " " . escapeshellarg("$dir/generate.php") . " $args 2>&1", $out, $code);
    return array($code, implode("\n", $out));
};
list($code, $out) = $generate($root, "--check");
check("schema is the source: src/Vocabulary.php and docs/SPEC.md are generated from it and up to date", $code === 0, $out);
check("the code reads the generated names", Registry::$steps === Vocabulary::STEPS && Registry::$filterOperators === Vocabulary::FILTER_OPERATORS
    && Params::$keys === Vocabulary::PARAM_KEYS && Form::$controls === Vocabulary::CONTROLS);

// A value added to the schema without its x- entry stops the generation: planted in a copy
$tmp = sys_get_temp_dir() . "/koolreport-spec-schema-" . getmypid();
foreach (array("generate.php", "schema/report-spec.schema.json", "docs/SPEC.md", "src/Vocabulary.php") as $file) {
    @mkdir(dirname("$tmp/$file"), 0777, true);
    copy("$root/$file", "$tmp/$file");
}
$schema = json_decode(file_get_contents("$tmp/schema/report-spec.schema.json"), true);
$schema['$defs']["steps"]["items"]["properties"]["filter"]["items"]["prefixItems"][1]["enum"][] = "like";
file_put_contents("$tmp/schema/report-spec.schema.json", json_encode($schema));
list($code, $out) = $generate($tmp);
check("an operator without its phrase (x-phrases) stops the generation", $code === 1 && strpos($out, "no entry for \"like\"") !== false, $out);
exec("rm -r " . escapeshellarg($tmp));

// Format version 1 (spec 1.0); version 0, or none, is read the same
$v1 = mutate($valid, "version", 1);
$v2 = mutate($valid, "version", 2);
$none = $valid;
unset($none["version"]);
check("version 1, 0 and none are valid", !errorsFor($v1, $options) && !errorsFor($valid, $options) && !errorsFor($none, $options),
    json_encode(array(errorsFor($v1, $options), errorsFor($valid, $options), errorsFor($none, $options))));
check("version 2 is refused, naming the versions read", hasError(errorsFor($v2, $options), "version", "reads spec versions 0 and 1"), json_encode(errorsFor($v2, $options)));

// Widget settings: each package's koolreport-options.json says which options a widget reads (WidgetOptions)
require_once __DIR__ . "/fixtures/options-package/Fixture.php";
check("widget options: own and inherited, from the package's koolreport-options.json",
    \koolreport\spec\WidgetOptions::of("koolreport\\spec\\test\\FixtureWidget") === array(array("columns", "showHeader", "name"), false,
        array("columns" => array("array", null), "showHeader" => array("bool", "Show the header row."))));
check("widget options: an open class says so; an undescribed class is not checked",
    \koolreport\spec\WidgetOptions::of("koolreport\\spec\\test\\OpenWidget") === array(array("name"), true, array())
    && \koolreport\spec\WidgetOptions::of("koolreport\\spec\\test\\UndescribedWidget") === null);
$lookup = function ($class) {
    return $class === "koolreport\\widgets\\koolphp\\Table" ? array(array("columns", "showHeader", "dataSource"), false) : null;
};
$typo = mutate($valid, "layout", array(array("widget" => "Table", "data" => "sales", "colums" => array("a"), "showHeader" => false, "note" => "x")));
$result = \koolreport\spec\Validator::check($typo, $options, null, $lookup);
check("a setting the widget does not read is a warning with the setting meant; the spec's own keys pass", !$result["errors"]
    && array_column($result["warnings"], "message") === array("Table has no setting \"colums\"; KoolReport ignores it. Did you mean \"columns\"?"), json_encode($result));
$typed = function ($class) {
    return $class === "koolreport\\widgets\\koolphp\\Table"
        ? array(array("columns", "paging", "dataSource"), false, array("paging" => array("array|bool", "true or an array turns paging on."), "columns" => array("array", null)))
        : null;
};
$paging = function ($value) use ($valid, $options, $typed) {
    $result = \koolreport\spec\Validator::check(mutate($valid, "layout", array(array("widget" => "Table", "data" => "sales", "paging" => $value))), $options, null, $typed);
    return array_column($result["warnings"], "message");
};
check("a setting given a kind of value its widget does not work with is a warning, with the note",
    $paging("yes") === array("Table setting \"paging\" takes array|bool, not a string. true or an array turns paging on.")
    && $paging(10) === array("Table setting \"paging\" takes array|bool, not a number. true or an array turns paging on.")
    && $paging(true) === array() && $paging(false) === array() && $paging(array("pageSize" => 5)) === array(),
    json_encode(array($paging("yes"), $paging(10), $paging(false))));
// Editors label their forms and assistants read what each property means: every property has a title and a
// description, on itself or on the definition it refers to
$schemaDoc = json_decode(file_get_contents("$root/schema/report-spec.schema.json"), true);
$undescribed = array();
$describe = function ($node, $pointer) use (&$describe, &$undescribed, $schemaDoc) {
    if (!is_array($node)) {
        return;
    }
    foreach (isset($node["properties"]) && is_array($node["properties"]) ? $node["properties"] : array() as $name => $p) {
        $target = $p;
        if (isset($p['$ref']) && strpos($p['$ref'], '#/$defs/') === 0) {
            $target = $p + $schemaDoc['$defs'][substr($p['$ref'], 8)];
        }
        foreach (array("title", "description") as $key) {
            if (!isset($target[$key]) || !is_string($target[$key]) || trim($target[$key]) === "") {
                $undescribed[] = "$pointer/$name: $key";
            }
        }
    }
    foreach ($node as $k => $v) {
        $describe($v, "$pointer/$k");
    }
};
$describe($schemaDoc, "");
check("schema: every property has a title and a description", $undescribed === array(), implode(", ", $undescribed));
