<?php
/**
 * Tests for reading a spec back from an ejected report (Ejector::import): the spec block at the end of the report
 * class, which file was edited since, and the errors for code that holds no spec. Included by tests/run.php (check()).
 */

use koolreport\spec\Ejector;
use koolreport\spec\SpecException;
use koolreport\spec\SpecReport;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

$importSpec = array(
    "version" => 1,
    "title" => "Tricky */ title with koolreport-spec-end class:0000000000000000 inside",
    "about" => array("purpose" => "Ends a comment? */ No: \"/\" is written as \"\\/\""),
    "data" => array("d" => array("rows" => array(array("name" => "*/ <?php echo 1; ?>", "amount" => 5), array("name" => "B", "amount" => 7)),
        "steps" => array(array("rowNumber" => array("n" => 1))))),
    "layout" => array(array("id" => "sales-table", "x-editor" => array("collapsed" => true), "widget" => "Table", "data" => "d")),
    "x-sample" => "Sample_Test",
);
$importExpected = json_encode($importSpec);   // as written: the editor's x- keys come back too
$files = Ejector::eject($importSpec, "ImportedReport");
$back = Ejector::import($files);
check("import: the spec comes back as it was ejected", json_encode($back["spec"]) === $importExpected, json_encode($back["spec"]));
check("import: nothing edited", $back["edited"] === array() && $back["file"] === "ImportedReport.php", json_encode($back));
check("import: the editor's x- keys are kept in the block, not in the code", strpos($files["ImportedReport.php"], "x-sample") > strpos($files["ImportedReport.php"], Ejector::SPEC_BLOCK_START)
    && strpos(Ejector::eject($importSpec, "ImportedReport", array("embedSpec" => false))["ImportedReport.php"], "x-") === false);
check("import: \"*/\" in the spec cannot end the comment", substr_count($files["ImportedReport.php"], "*/") === substr_count(Ejector::eject($importSpec, "ImportedReport", array("embedSpec" => false))["ImportedReport.php"], "*/") + 1);

$dir = sys_get_temp_dir() . "/koolreport-spec-import-" . getmypid();
@mkdir($dir);
file_put_contents("$dir/ImportedReport.php", $files["ImportedReport.php"]);
exec(escapeshellarg(PHP_BINARY) . " -l " . escapeshellarg("$dir/ImportedReport.php") . " 2>&1", $lint, $status);
check("import: the class with its spec block is valid PHP", $status === 0, implode(" ", $lint));
$tokens = token_get_all($files["ImportedReport.php"]);
$last = null;
foreach ($tokens as $t) {
    if (is_array($t) && $t[0] !== T_WHITESPACE) {
        $last = $t;
    }
}
check("import: the block is one comment at the end of the file", $last !== null && $last[0] === T_COMMENT && strpos($last[1], Ejector::SPEC_BLOCK_START) === 0);
unlink("$dir/ImportedReport.php");
rmdir($dir);

check("import: the class code alone is enough", json_encode(Ejector::import($files["ImportedReport.php"])["spec"]) === $importExpected);
$crlf = array_map(function ($code) { return str_replace("\n", "\r\n", $code); }, $files);
check("import: Windows line ends are not an edit", Ejector::import($crlf)["edited"] === array());
$edited = $files;
$edited["ImportedReport.php"] = str_replace("protected function setup()", "protected function setup() // changed", $edited["ImportedReport.php"]);
check("import: an edited class is reported", Ejector::import($edited)["edited"] === array("ImportedReport.php"));
$edited = $files;
$edited["ImportedReport.view.php"] .= "<p>mine</p>";
check("import: an edited view is reported", Ejector::import($edited)["edited"] === array("ImportedReport.view.php"));
check("import: the spec still comes back from edited code", json_encode(Ejector::import($edited)["spec"]) === $importExpected);

$noBlock = Ejector::eject($importSpec, "ImportedReport", array("embedSpec" => false));
check("import: embedSpec false leaves the block out", strpos($noBlock["ImportedReport.php"], Ejector::SPEC_BLOCK_START) === false);
$raised = function ($input) {
    try {
        Ejector::import($input);
        return "";
    } catch (SpecException $e) {
        return $e->getErrors()[0]["message"];
    }
};
check("import: hand-written PHP is refused with the reason", strpos($raised($noBlock), "No koolreport-spec block found") === 0, $raised($noBlock));
$damaged = $files;
$damaged["ImportedReport.php"] = str_replace('"version": 1', '"version": 1,,', $damaged["ImportedReport.php"]);
check("import: a damaged block is refused", strpos($raised($damaged), "does not hold a JSON spec") !== false, $raised($damaged));
$cut = $files;
$cut["ImportedReport.php"] = substr($cut["ImportedReport.php"], 0, strrpos($cut["ImportedReport.php"], Ejector::SPEC_BLOCK_END));
check("import: a block without its end line is refused", strpos($raised($cut), "is damaged") !== false, $raised($cut));

$laravel = Ejector::eject($importSpec, "ImportedReport", array("framework" => "laravel"));
$back = Ejector::import($laravel);
check("import: a Laravel ejection finds the spec in the report class", $back["file"] === "app/Reports/ImportedReport.php" && json_encode($back["spec"]) === $importExpected && $back["edited"] === array(), json_encode($back["edited"]));

$bad = array();
foreach (glob(__DIR__ . "/../examples/*.json") as $example) {
    $spec = SpecReport::read($example);
    $sources = array("dataSources" => array("automaker" => array("connectionString" => "mysql:host=h;dbname=automaker", "username" => "u", "password" => "p"),
        "sakila" => array("connectionString" => "mysql:host=h;dbname=sakila", "username" => "u", "password" => "p"),
        "sales_csv" => array("class" => "\\koolreport\\datasources\\CSVDataSource", "filePath" => "x.csv")));
    $back = Ejector::import(Ejector::eject($spec, "Example", $sources));
    if (json_encode($back["spec"]) !== json_encode($spec) || $back["edited"] !== array()) {
        $bad[] = basename($example);
    }
}
check("import: every example comes back as it was", $bad === array(), implode(", ", $bad));
$lossless = array();
foreach (glob(__DIR__ . "/../examples/*.json") as $example) {
    $back = Ejector::import(Ejector::eject($example, "Example", $sources));
    if (json_encode(json_decode($back["json"])) !== json_encode(json_decode(file_get_contents($example)))) {
        $lossless[] = basename($example);
    }
}
check("import: a spec given as JSON comes back as the same JSON ({} stays {})", $lossless === array(), implode(", ", $lossless));
check("import: an example with {} kept it", strpos(file_get_contents(__DIR__ . "/../examples/t24-params-year.json"), "{}") === false
    || strpos(Ejector::import(Ejector::eject(__DIR__ . "/../examples/t24-params-year.json", "Example", $sources))["json"], "{}") !== false);
