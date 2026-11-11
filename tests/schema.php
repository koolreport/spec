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
