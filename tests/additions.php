<?php
/**
 * The 1.0 additions that let the playground offer KoolReport's samples: steps shuffle, transpose, typeAssure,
 * columnsSort and jsonSpread; cube with only a row, only a column or neither; and in strict mode Table
 * removeDuplicate and headers, DataTables plugins and rowspan. Included by tests/run.php (after eject.php, for
 * roundTrip()).
 */
use koolreport\spec\Explainer;
use koolreport\spec\SpecReport;
use koolreport\spec\Validator;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

$people = array(
    array("name" => "John", "age" => "26", "income" => "50000", "info" => '{"city":"Hanoi","zip":"100"}'),
    array("name" => "Mary", "age" => "29", "income" => "60000", "info" => '{"city":"Hue","zip":"530"}'),
    array("name" => "Peter", "age" => "34", "income" => "100000", "info" => '{"city":"Hanoi","zip":"101"}'),
);
$withSteps = function ($steps, $layout = null) use ($people) {
    return array("version" => 1, "data" => array("d" => array("rows" => $people, "steps" => $steps)),
        "layout" => $layout ? $layout : array(array("widget" => "Table", "data" => "d")));
};
$runStore = function ($spec, $options = array()) {
    $report = new SpecReport($spec, $options);
    $report->run();
    return $report->dataStore("d")->data();
};

// ---------------------------------------------------------------- steps: valid, run, explain, eject

$cases = array(
    "typeAssure" => array(
        array(array("meta" => array("income" => array("type" => "number"))), array("typeAssure" => true)),
        function ($rows) {
            return $rows[0]["income"] === 50000.0 && $rows[0]["age"] === "26";
        },
        "turns text into numbers",
    ),
    "transpose" => array(
        array(array("only" => array("name", "income")), array("transpose" => true)),
        function ($rows) {
            return count($rows) === 2 && $rows[0] == array("c0" => "name", "c1" => "John", "c2" => "Mary", "c3" => "Peter")
                && $rows[1]["c3"] === "100000";
        },
        "the new columns are c0",
    ),
    "transpose firstColumn" => array(
        array(array("only" => array("name", "age", "income")), array("transpose" => "firstColumn")),
        function ($rows) {
            return count($rows) === 2 && $rows[0] == array("c0" => "age", "John" => "26", "Mary" => "29", "Peter" => "34");
        },
        "the first column's values name the new columns",
    ),
    "columnsSort" => array(
        array(array("columnsSort" => "desc")),
        function ($rows) {
            return array_keys($rows[0]) === array("name", "info", "income", "age");
        },
        "orders the columns by name, Z to A",
    ),
    "jsonSpread" => array(
        array(array("jsonSpread" => array("info"))),
        function ($rows) {
            return $rows[1]["info.city"] === "Hue" && $rows[1]["info.zip"] === "530";
        },
        "spreads the JSON in info",
    ),
    "jsonSpread with keys" => array(
        array(array("jsonSpread" => array("info" => array("city")))),
        function ($rows) {
            return $rows[0]["info.city"] === "Hanoi" && !array_key_exists("info.zip", $rows[0]);
        },
        "info (keys city)",
    ),
    "cube without row and column" => array(
        array(array("meta" => array("income" => array("type" => "number"))), array("cube" => array("sum" => "income"))),
        function ($rows) {
            return count($rows) === 1 && $rows[0]["{{all}}"] == 210000;
        },
        "cross-tab of the whole table",
    ),
    "cube with empty cells" => array(
        array(array("cube" => array("row" => "name", "column" => "age", "sum" => "income", "emptyValue" => null))),
        function ($rows) {
            $first = $rows[0];
            return count(array_filter($first, function ($v) { return $v === null; })) === count($first) - 3 && count($first) > 3 && !in_array(0, $first, true);
        },
        "rows by name and columns by age, sum of income (total",
    ),
    "cube with a row only" => array(
        array(array("cube" => array("row" => "name", "count" => "age"))),
        function ($rows) {
            return count($rows) === 3 && $rows[0]["name"] === "John" && $rows[0]["{{all}}"] == 1;
        },
        "rows by name",
    ),
    "cube with a column only" => array(
        array(array("cube" => array("column" => "name", "count" => "age"))),
        function ($rows) {
            return count($rows) === 1 && isset($rows[0]["John"], $rows[0]["Peter"]);
        },
        "columns by name",
    ),
);
foreach ($cases as $label => $case) {
    list($steps, $test, $words) = $case;
    $spec = $withSteps($steps);
    foreach (array(false, true) as $strict) {
        $errors = errorsFor($spec, array("strict" => $strict));
        check("$label: valid" . ($strict ? " in strict mode" : ""), !$errors, implode("; ", $errors));
    }
    $rows = $runStore($spec, array("strict" => true));
    check("$label: the data", $test($rows), json_encode($rows));
    $explain = Explainer::explain($spec);
    check("$label: the explanation says \"$words\"", strpos($explain, $words) !== false, $explain);
    roundTrip($label, $spec, array(), array(array()));
}

// shuffle: the same rows, in some order (compared sorted; the eject round trip would compare the order)
$spec = $withSteps(array(array("shuffle" => true)));
check("shuffle: valid in strict mode", !errorsFor($spec, array("strict" => true)), implode("; ", errorsFor($spec, array("strict" => true))));
$shuffled = $runStore($spec);
$sorted = function ($rows) {
    $rows = array_map("json_encode", $rows);
    sort($rows);
    return $rows;
};
check("shuffle: the same rows", $sorted($shuffled) === $sorted($people), json_encode($shuffled));
check("shuffle: the explanation", strpos(Explainer::explain($spec), "puts the rows in a random order") !== false);
$code = implode("\n", \koolreport\spec\Ejector::eject($spec, "ShuffleReport"));
check("shuffle: eject pipes Shuffle", strpos($code, "->pipe(new \\koolreport\\processes\\Shuffle(array()))") !== false);
$code = implode("\n", \koolreport\spec\Ejector::eject($withSteps(array(array("transpose" => "firstColumn"))), "TransposeReport"));
check("transpose firstColumn: eject pipes Transpose2", strpos($code, "\\koolreport\\processes\\Transpose2(array())") !== false);

// ---------------------------------------------------------------- steps: invalid

$invalid = array(
    "shuffle false" => array(array("shuffle" => false), "data.d.steps[0].shuffle", "must be true"),
    "typeAssure 1" => array(array("typeAssure" => 1), "data.d.steps[0].typeAssure", "must be true"),
    "transpose other" => array(array("transpose" => "rows"), "data.d.steps[0].transpose", "firstColumn"),
    "columnsSort up" => array(array("columnsSort" => "up"), "data.d.steps[0].columnsSort", "\"asc\" or \"desc\""),
    "columnsSort object" => array(array("columnsSort" => array("{name}" => "asc")), "data.d.steps[0].columnsSort", "\"asc\" or \"desc\""),
    "jsonSpread empty" => array(array("jsonSpread" => array()), "data.d.steps[0].jsonSpread", "list of columns"),
    "jsonSpread keys not a list" => array(array("jsonSpread" => array("info" => "city")), "data.d.steps[0].jsonSpread.info", "list of the JSON keys"),
    "cube emptyValue a text" => array(array("cube" => array("row" => "name", "sum" => "age", "emptyValue" => "-")), "data.d.steps[0].cube.emptyValue", "null for an empty cell"),
    "cube only with emptyValue" => array(array("cube" => array("row" => "name", "emptyValue" => null)), "data.d.steps[0].cube", "needs an aggregate"),
    "cube without aggregate" => array(array("cube" => array("row" => "name")), "data.d.steps[0].cube", "needs an aggregate"),
    "cube unknown key" => array(array("cube" => array("row" => "name", "sum" => "age", "rows" => "x")), "data.d.steps[0].cube.rows", "unknown key"),
    "PivotTable without a pivot step" => array(array("group" => array("by" => array("name"), "sum" => array("income"))), "layout[0].data", "a PivotTable shows a store whose last step is \"pivot\"", array("widget" => "pivot.PivotTable")),
    "Table on a pivot step" => array(array("pivot" => array("rows" => array("name"), "aggregates" => array("sum" => array("income")))), "layout[0].data", "only a PivotTable can show"),
    "group empty" => array(array("group" => array()), "data.d.steps[0].group", "is empty: it needs"),
    "copy empty" => array(array("copy" => array()), "data.d.steps[0].copy", "is empty: it needs"),
    "cube column not a name" => array(array("cube" => array("row" => array("name"), "sum" => "age")), "data.d.steps[0].cube.row", "column name"),
);
foreach ($invalid as $label => $case) {
    $errors = errorsFor($withSteps(array($case[0]), isset($case[3]) ? array($case[3] + array("data" => "d")) : null));
    check("$label: an error at {$case[1]}", hasError($errors, $case[1], $case[2]), implode("; ", $errors));
}

// ---------------------------------------------------------------- strict mode: widget settings

$lines = array(array("line" => "Cars", "name" => "A", "sales" => 1), array("line" => "Cars", "name" => "B", "sales" => 2), array("line" => "Ships", "name" => "C", "sales" => 3));
$page = function ($node) use ($lines) {
    $spec = array("version" => 1, "data" => array("d" => array("rows" => $lines)), "layout" => array($node));
    $errors = errorsFor($spec, array("strict" => true));
    if ($errors) {
        return array($errors, "");
    }
    $report = new SpecReport($spec, array("strict" => true));
    $report->run();
    return array(array(), $report->render(true));
};
$allowed = array(
    "Table removeDuplicate" => array(array("widget" => "Table", "data" => "d", "removeDuplicate" => array("line")), '"removeDuplicate":["line"]'),
    "Table headers" => array(array("widget" => "Table", "data" => "d", "headers" => array(array("Product" => array("colSpan" => 2), "Money" => array("colSpan" => 1, "label" => "Sales $")))), "colSpan='2'>Product</th>"),
    "DataTables plugins" => array(array("widget" => "DataTables", "data" => "d", "plugins" => array("Buttons"), "options" => array("dom" => "Bfrtip", "buttons" => array("copy", "csv"))), "Buttons-1.6.2"),
    "DataTables rowspan" => array(array("widget" => "DataTables", "data" => "d", "rowspan" => array(0, "name")), "RowsGroup"),
);
foreach ($allowed as $label => $case) {
    list($errors, $html) = $page($case[0]);
    check("strict $label: allowed", !$errors, implode("; ", $errors));
    check("strict $label: on the page", strpos($html, $case[1]) !== false, substr($html, 0, 300));
}
$refused = array(
    "a plugin file" => array(array("widget" => "DataTables", "data" => "d", "plugins" => array("https://example.com/x.js")), "layout[0].plugins[0]", "one of AutoFill"),
    "a plugin name in the wrong case" => array(array("widget" => "DataTables", "data" => "d", "plugins" => array("buttons")), "layout[0].plugins[0]", "one of AutoFill"),
    "a header attribute" => array(array("widget" => "Table", "data" => "d", "headers" => array(array("P" => array("onclick" => "x")))), "layout[0].headers[0].P.onclick", "colSpan, rowSpan"),
    "a header colSpan as text" => array(array("widget" => "Table", "data" => "d", "headers" => array(array("P" => array("colSpan" => "2' onclick='x")))), "layout[0].headers[0].P.colSpan", "whole numbers"),
    "HTML in a header" => array(array("widget" => "Table", "data" => "d", "headers" => array(array("<b>P</b>" => array("colSpan" => 1)))), "layout[0].headers", "HTML is not allowed"),
    "HTML in a header label" => array(array("widget" => "Table", "data" => "d", "headers" => array(array("P" => array("label" => "<i>x</i>")))), "layout[0].headers", "HTML is not allowed"),
    "headers not a list" => array(array("widget" => "Table", "data" => "d", "headers" => array("P" => array("colSpan" => 1))), "layout[0].headers", "a list of header rows"),
    "a quote in removeDuplicate" => array(array("widget" => "Table", "data" => "d", "removeDuplicate" => array("a'b")), "layout[0].removeDuplicate[0]", "a column name"),
    "rowspan on Table is not offered" => array(array("widget" => "Table", "data" => "d", "plugins" => array("Buttons")), "layout[0].plugins", "not allowed in strict mode"),
);
foreach ($refused as $label => $case) {
    list($errors) = $page($case[0]);
    check("strict refuses $label", hasError($errors, $case[1], $case[2]), implode("; ", $errors));
}
// Outside strict mode these settings were already passed to the widget
$errors = errorsFor(array("version" => 1, "data" => array("d" => array("rows" => $lines)),
    "layout" => array(array("widget" => "DataTables", "data" => "d", "plugins" => array("extra.js")))));
check("outside strict mode a plugin file is the developer's choice", !$errors, implode("; ", $errors));
