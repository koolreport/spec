<?php
/**
 * Generates what is derived from the JSON Schema (schema/report-spec.schema.json), the one source of the spec
 * language:
 * - src/Vocabulary.php: the names the code uses (steps and their processes, operators, buckets, keys, ...);
 * - the reference blocks of docs/SPEC.md, between <!-- spec:NAME:start --> and <!-- spec:NAME:end --> markers.
 *
 * Besides standard keywords the schema carries "x-" keywords, which JSON Schema validators ignore:
 * x-kind (what an item of an Excel sheet is), x-process (the KoolReport process of a step or join), x-phrases (words for each value of an enum, used by the
 * explanation and the docs), x-labels, x-controls, x-prefixes, x-names, and x-doc / x-doc-also / x-example / x-rows
 * (the docs table cells). In x-doc, {codes:NAME} is the list NAME as `a` `b` and {list:NAME} as a b.
 *
 *   php generate.php            write the files
 *   php generate.php --check    exit 1 if a file is out of date (tests/run.php runs this)
 */

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

$schema = json_decode(file_get_contents(__DIR__ . "/schema/report-spec.schema.json"), true);
$errors = array();

$def = function ($pointer) use ($schema) {
    $node = $schema;
    foreach (explode("/", $pointer) as $key) {
        if (!isset($node[$key])) {
            throw new Exception("schema has no $pointer");
        }
        $node = $node[$key];
    }
    return $node;
};
$oneOf = function ($pointer, $key) use ($def) {
    foreach ($def($pointer)["oneOf"] as $form) {
        if (isset($form["properties"][$key])) {
            return $form;
        }
    }
    throw new Exception("$pointer has no form with $key");
};
// An enum and its x-phrases (or x-labels, x-process): every value needs one
$mapped = function ($enum, $map, $what) use (&$errors) {
    $out = array();
    foreach ($enum as $value) {
        if (!isset($map[$value])) {
            $errors[] = "$what: no entry for \"$value\"";
            continue;
        }
        $out[$value] = $map[$value];
    }
    foreach (array_diff(array_keys($map), $enum) as $extra) {
        $errors[] = "$what: \"$extra\" is not one of the values";
    }
    return $out;
};

$steps = $def('$defs/steps/items/properties');
$param = $def("properties/params/additionalProperties/properties");
$filter = $steps["filter"]["items"]["prefixItems"][1];
$bucket = $steps["timeBucket"]["additionalProperties"];
$joinType = $oneOf('$defs/store', "join")["properties"]["join"]["properties"]["type"];
$export = $oneOf('$defs/node', "export")["properties"]["export"]["items"];
$widget = $oneOf('$defs/node', "widget")["properties"];

$processes = array();
foreach ($steps as $name => $step) {
    if ($name !== "note" && $name !== "id") {
        if (!isset($step["x-process"])) {
            $errors[] = "step $name: no x-process";
        }
        $processes[$name] = isset($step["x-process"]) ? $step["x-process"] : null;
    }
}
$storeKeys = array();
foreach ($def('$defs/store')["oneOf"] as $form) {
    $storeKeys = array_merge($storeKeys, array_keys($form["properties"]));
}

$excelBlocks = array();
$excelWidgets = array();
$blockRows = array();
foreach ($def('$defs/excelItem')["oneOf"] as $form) {
    $kind = $form["x-kind"];
    $excelBlocks[$kind] = array_keys($form["properties"]);
    if (isset($form["properties"]["widget"])) {
        $excelWidgets += array_fill_keys($form["properties"]["widget"]["enum"], $kind);
    }
    $blockRows[] = array($kind, $form["x-example"]);
}

// The files of "exports": type => its label, and the keys each type takes
$exportTypes = array();
$exportKeys = array();
$exportRows = array();
foreach ($def("properties/exports/additionalProperties/oneOf") as $form) {
    $type = $form["properties"]["type"];
    $exportTypes += $mapped($type["enum"], $type["x-labels"], "export type x-labels");
    $exportKeys += array_fill_keys($type["enum"], array_keys($form["properties"]));
    $exportRows[] = array("`" . implode("`, `", $type["enum"]) . "`", $form["x-example"], "`" . implode("`, `", array_diff(array_keys($form["properties"]), array("type"))) . "`");
}
$pdf = "properties/exports/additionalProperties/oneOf/0/properties";

$vocabulary = array(
    "VERSIONS" => $def("properties/version")["enum"],
    "TOP_KEYS" => array_keys($def("properties")),
    "PARAM_TYPES" => $param["type"]["enum"],
    "PARAM_KEYS" => array_keys($param),
    "CONTROLS" => $param["control"]["x-controls"],
    "OPTION_KEYS" => array_keys($param["options"]["oneOf"][1]["properties"]),
    "STORE_KEYS" => array_values(array_unique($storeKeys)),
    "STEPS" => $processes,
    "JOINS" => $mapped($joinType["enum"], $joinType["x-process"], "join type x-process"),
    "FILTER_OPERATORS" => $filter["enum"],
    "OPERATOR_PHRASES" => $mapped($filter["enum"], $filter["x-phrases"], "filter operator x-phrases"),
    "AGGREGATES" => $steps["aggregate"]["additionalProperties"]["prefixItems"][0]["enum"],
    "TIME_BUCKETS" => $bucket["enum"],
    "BUCKET_PHRASES" => $mapped($bucket["enum"], $bucket["x-phrases"], "time bucket x-phrases"),
    "CASES" => $steps["textCase"]["propertyNames"]["enum"],
    // What a download of a data store can be; and the files of "exports", by type
    "EXPORT_FORMATS" => $export["x-labels"],
    "EXPORT_TYPES" => $exportTypes,
    "EXPORT_KEYS" => $exportKeys,
    "EXPORT_NAME" => $def("properties/exports/propertyNames/pattern"),
    "DELIMITERS" => $def("properties/exports/additionalProperties/oneOf/3/properties/delimiter")["enum"],
    "DRILL_KEYS" => array_keys($widget["drill"]["properties"]),
    "PAPERS" => $def("$pdf/paper")["enum"],
    "ORIENTATIONS" => $def("$pdf/orientation")["enum"],
    "MARGIN_PATTERN" => $def("$pdf/margin")["pattern"],
    "ONLY" => $def('$defs/only')["enum"],
    // The items of an Excel sheet: the keys each kind takes, by its first key or its widgets
    "EXCEL_BLOCKS" => $excelBlocks,
    "EXCEL_WIDGETS" => $excelWidgets,
    "EXCEL_COLUMN_KEYS" => array_keys($def('$defs/excelColumn/properties')),
    "EXCEL_FIGURE_KEYS" => array_keys($oneOf('$defs/excelItem', "figures")["properties"]["figures"]["items"]["properties"]),
    "EXCEL_FORMAT_KEYS" => array_keys($oneOf('$defs/excelItem', "figures")["properties"]["figures"]["items"]["properties"]["format"]["properties"]),
    "EXCEL_PLACES" => $def('$defs/excelPlace')["enum"],
    "EXCEL_LEGENDS" => end($def('$defs/excelItem')["oneOf"])["properties"]["legend"]["enum"],
    "WIDGET_PREFIXES" => $widget["widget"]["x-prefixes"],
    "WIDGET_NAMES" => $widget["widget"]["x-names"],
    // Keys of a widget node that are the spec's own; every other key is a setting of the widget
    "WIDGET_NODE_KEYS" => array_keys($widget),
);
$controls = array();
foreach ($vocabulary["CONTROLS"] as $type => $list) {
    $controls = array_merge($controls, $list);
}
$vocabulary["CONTROL_NAMES"] = array_values(array_unique($controls));
foreach (array_diff($vocabulary["CONTROL_NAMES"], $param["control"]["enum"]) as $c) {
    $errors[] = "control $c (x-controls) is not in the control enum";
}
foreach (array_diff($param["control"]["enum"], $vocabulary["CONTROL_NAMES"]) as $c) {
    $errors[] = "control $c is in no type's x-controls";
}
$lists = array("operators" => $vocabulary["FILTER_OPERATORS"], "buckets" => $vocabulary["TIME_BUCKETS"], "cases" => $vocabulary["CASES"],
    "controls" => $param["control"]["enum"], "aggregates" => $vocabulary["AGGREGATES"]);

// PHP source of a value: lists on one line, maps one entry per line
function spec_gen_export($value, $indent)
{
    if (!is_array($value)) {
        return var_export($value, true);
    }
    if ($value === array_values($value)) {
        return "array(" . implode(", ", array_map(function ($v) use ($indent) {
            return spec_gen_export($v, $indent);
        }, $value)) . ")";
    }
    $pad = str_repeat("    ", $indent + 1);
    $lines = array();
    foreach ($value as $k => $v) {
        $lines[] = $pad . var_export($k, true) . " => " . spec_gen_export($v, $indent + 1) . ",";
    }
    return "array(\n" . implode("\n", $lines) . "\n" . str_repeat("    ", $indent) . ")";
}

$php = "<?php\n/**\n * The spec language's names, generated by generate.php from schema/report-spec.schema.json. Do not edit:\n"
    . " * change the schema and run `php generate.php`.\n *\n * @category  Spec\n * @package   KoolReport\n */\n\n"
    . "namespace koolreport\\spec;\n\n/**\n * @internal Not part of the stable API: it may change in a 1.x release\n */\nclass Vocabulary\n{\n";
foreach ($vocabulary as $name => $value) {
    $php .= "    const $name = " . spec_gen_export($value, 1) . ";\n";
}
$php .= "}\n";

// The docs blocks
$cell = function ($text) use ($lists, &$errors) {
    return preg_replace_callback('/\{(codes|list):([a-z]+)\}/', function ($m) use ($lists, &$errors) {
        if (!isset($lists[$m[2]])) {
            $errors[] = "x-doc: unknown list {$m[2]}";
            return $m[0];
        }
        return $m[1] === "list" ? implode(" ", $lists[$m[2]]) : "`" . implode("` `", $lists[$m[2]]) . "`";
    }, $text);
};
// Table rows from a map of entries with x-doc; x-doc-also joins entries into one row
$rows = function ($entries, $joiner, $docKey = "x-doc") use ($cell) {
    $rows = array();
    foreach ($entries as $name => $entry) {
        if (!isset($entry[$docKey])) {
            continue;
        }
        $names = array_merge(array($name), isset($entry["x-doc-also"]) ? $entry["x-doc-also"] : array());
        $rows[] = array("`" . implode("`$joiner`", $names) . "`", $cell($entry[$docKey]));
    }
    return $rows;
};
$table = function ($head, $rows) {
    $out = "| " . implode(" | ", $head) . " |\n|" . str_repeat("---|", count($head)) . "\n";
    foreach ($rows as $row) {
        $out .= "| " . implode(" | ", $row) . " |\n";
    }
    return $out;
};
$required = $def("required");
$top = array();
foreach ($def("properties") as $key => $p) {
    if (isset($p["x-doc"])) {
        $top[] = array("`$key`", in_array($key, $required, true) ? "yes" : "no", $cell($p["x-doc"]));
    }
}
$stores = array();
foreach ($def('$defs/store')["oneOf"] as $form) {
    // x-rows: a form shown as several rows (a source piped as is, or queried)
    foreach (isset($form["x-rows"]) ? array_slice($form["x-rows"], 0, -1) : array() as $row) {
        $stores[] = $row;
    }
    list($doc, $example) = isset($form["x-rows"]) ? end($form["x-rows"]) : array($form["x-doc"], $form["x-example"]);
    if (isset($form["properties"]["join"])) {
        $types = array();
        foreach ($joinType["x-phrases"] as $type => $phrase) {
            $types[] = "`$type`" . ($phrase === "" ? "" : " ($phrase)");
        }
        $example .= " (`type`: " . implode(", ", array_slice($types, 0, -1)) . " or " . end($types) . ")";
    }
    $stores[] = array($doc, $example);
}
$nodes = array();
foreach ($def('$defs/node')["oneOf"] as $form) {
    $nodes[] = array($form["required"][0], $form["x-example"]);
}
$typeCell = array();
foreach ($param["type"]["enum"] as $type) {
    $typeCell[] = "`$type`" . (isset($param["type"]["x-phrases"][$type]) ? " (" . $param["type"]["x-phrases"][$type] . ")" : "");
}
$param["type"]["x-doc"] = implode(" ", $typeCell);
$names = "`" . implode("`, `", array_keys($vocabulary["WIDGET_NAMES"])) . "`";
$prefixes = "`" . implode("`, `", array_keys($vocabulary["WIDGET_PREFIXES"])) . "`";
$blocks = array(
    "top" => $table(array("key", "required", "what"), $top),
    "stores" => $table(array("form", "example"), $stores),
    "steps" => $table(array("step", "shape"), $rows($steps, " / ")),
    "params" => $table(array("key", "what"), $rows($param, ", ")),
    "nodes" => $table(array("node", "example"), $nodes),
    "exports" => $table(array("type", "example", "takes"), $exportRows),
    "excel" => $table(array("item", "example"), $blockRows),
    "widgets" => wordwrap("Widget names: $names, or `prefix.ClassName` with the prefixes $prefixes (e.g. `google.ColumnChart`, "
        . "`chartjs.LineChart`, `apexcharts.DonutChart`, `datagrid.DataTables`, `pivot.PivotTable`). A full `koolreport\\...` "
        . "class name also works. Pro widgets need their package installed.", 114) . "\n",
);

if ($errors) {
    fwrite(STDERR, "generate FAILED:\n  - " . implode("\n  - ", array_unique($errors)) . "\n");
    exit(1);
}

$md = file_get_contents(__DIR__ . "/docs/SPEC.md");
foreach ($blocks as $name => $content) {
    $pattern = '/(<!-- spec:' . $name . ':start[^>]*-->\n).*?(<!-- spec:' . $name . ':end -->)/s';
    if (!preg_match($pattern, $md)) {
        fwrite(STDERR, "generate FAILED: docs/SPEC.md has no spec:$name markers\n");
        exit(1);
    }
    $md = preg_replace_callback($pattern, function ($m) use ($content) {
        return $m[1] . $content . $m[2];
    }, $md);
}

$files = array(__DIR__ . "/src/Vocabulary.php" => $php, __DIR__ . "/docs/SPEC.md" => $md);
$stale = array();
foreach ($files as $file => $content) {
    if (!is_file($file) || file_get_contents($file) !== $content) {
        $stale[] = basename($file);
        if (!in_array("--check", $argv, true)) {
            file_put_contents($file, $content);
        }
    }
}
if (in_array("--check", $argv, true)) {
    echo $stale ? "Out of date (run php generate.php): " . implode(", ", $stale) . "\n" : "Generated files are up to date.\n";
    exit($stale ? 1 : 0);
}
echo $stale ? "Written: " . implode(", ", $stale) . "\n" : "Up to date.\n";
