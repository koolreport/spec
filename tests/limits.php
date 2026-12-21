<?php
/**
 * Tests for the "limits" option: a source, a join or a data store with more rows than allowed, or a report that runs
 * too long, stops with a LimitException at that store; on by default in strict mode only; ejected code has no
 * guards. Included by tests/run.php (check()).
 */

use koolreport\spec\Ejector;
use koolreport\spec\LimitException;
use koolreport\spec\SpecException;
use koolreport\spec\SpecReport;

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

/** Every row twice (an extension step that makes more rows than it gets) */
class LimitsTestTwice extends \koolreport\core\Process
{
    protected function onInput($row)
    {
        $this->next($row);
        $this->next($row);
    }
}

/** A slow step: 2 ms per row */
class LimitsTestSlow extends \koolreport\core\Process
{
    protected function onInput($row)
    {
        usleep(2000);
        $this->next($row);
    }
}

/** Runs the spec; returns null when it ran, else the LimitException's errors and message */
function limitsRun($spec, $options)
{
    try {
        $r = new SpecReport($spec, $options);
        $r->run();
        return null;
    } catch (LimitException $e) {
        return array("errors" => $e->getErrors(), "message" => $e->getMessage());
    }
}

$five = array();
for ($i = 1; $i <= 5; $i++) {
    $five[] = array("k" => 1, "n" => $i, "amount" => $i * 10);
}
$table = function ($store) {
    return array(array("widget" => "Table", "data" => $store));
};

// a source with more rows than allowed
$spec = array("version" => 1, "data" => array("d" => array("rows" => $five)), "layout" => $table("d"));
$r = limitsRun($spec, array("strict" => true, "limits" => array("rows" => 3)));
check("limits: a source over the row limit stops the run at its store", $r !== null && $r["errors"][0]["path"] === "data.d"
    && strpos($r["errors"][0]["message"], "it reads more than 3 rows") === 0 && strpos($r["message"], "Report stopped:") === 0, json_encode($r));
check("limits: at the limit it runs", limitsRun($spec, array("strict" => true, "limits" => array("rows" => 5))) === null);

// a join that multiplies rows: 5 x 5 on the same key
$spec = array("version" => 1, "data" => array("a" => array("rows" => $five), "b" => array("rows" => $five),
    "j" => array("join" => array("left" => "a", "right" => "b", "on" => array("k" => "k")))), "layout" => $table("j"));
$r = limitsRun($spec, array("strict" => true, "limits" => array("rows" => 20)));
check("limits: a join that makes too many rows stops at the join", $r !== null && $r["errors"][0]["path"] === "data.j"
    && strpos($r["errors"][0]["message"], "the join makes more than 20 rows") === 0, json_encode($r));

// a step that makes more rows than it gets: the data store's guard; limits set outside strict mode apply
$spec = array("version" => 1, "data" => array("d" => array("rows" => $five, "steps" => array(array("twice" => true)))), "layout" => $table("d"));
$ext = array("extensions" => array("steps" => array("twice" => "LimitsTestTwice")));
$r = limitsRun($spec, $ext + array("limits" => array("rows" => 8)));
check("limits: a data store with too many rows stops at the store (limits given outside strict mode)", $r !== null && $r["errors"][0]["path"] === "data.d"
    && strpos($r["errors"][0]["message"], "it holds more than 8 rows") === 0, json_encode($r));
check("limits: none outside strict mode by default", limitsRun($spec, $ext) === null);

// the time limit, checked as rows go by: 300 rows through a 2 ms step, 0.1 s allowed
$many = array();
for ($i = 0; $i < 300; $i++) {
    $many[] = array("n" => $i);
}
$spec = array("version" => 1, "data" => array("d" => array("rows" => $many, "steps" => array(array("slow" => true)))), "layout" => $table("d"));
$r = limitsRun($spec, array("extensions" => array("steps" => array("slow" => "LimitsTestSlow")), "limits" => array("seconds" => 0.1, "rows" => null)));
check("limits: a report that runs too long stops", $r !== null && strpos($r["errors"][0]["message"], "the report ran longer than 0.1 seconds") === 0, json_encode($r));

// defaults and the option's forms
check("limits: strict mode has the defaults", SpecReport::limitsOf(array("strict" => true)) === array("rows" => 100000, "seconds" => 20.0));
check("limits: false turns them off, also in strict mode", SpecReport::limitsOf(array("strict" => true, "limits" => false)) === null);
check("limits: a key left out keeps its default; null turns that kind off", SpecReport::limitsOf(array("limits" => array("seconds" => null))) === array("rows" => 100000, "seconds" => null));
$bad = array();
foreach (array("yes", array("rows" => 0), array("rows" => 1.5), array("seconds" => -1), array("memory" => 5)) as $wrong) {
    try {
        new SpecReport(array("version" => 1, "data" => array("d" => array("rows" => $five)), "layout" => $table("d")), array("limits" => $wrong));
        $bad[] = json_encode($wrong);
    } catch (SpecException $e) {
        if (strpos($e->getMessage(), "\"limits\"") === false) $bad[] = json_encode($wrong) . ": " . $e->getMessage();
    }
}
check("limits: a wrong option is an error before anything runs", $bad === array(), implode("; ", $bad));

// a store that others read from: its source is read and counted once
$spec = array("version" => 1, "data" => array("all" => array("rows" => $five), "x" => array("from" => "all"), "y" => array("from" => "all", "steps" => array(array("limit" => 2)))),
    "layout" => array(array("widget" => "Table", "data" => "x"), array("widget" => "Table", "data" => "y")));
check("limits: a store read by others is counted once", limitsRun($spec, array("strict" => true, "limits" => array("rows" => 5))) === null);

// the choices of an input run under the same limits
$spec = array("version" => 1, "params" => array("n" => array("type" => "integer", "options" => array("data" => "d", "value" => "n"))),
    "data" => array("d" => array("rows" => $five)), "layout" => $table("d"));
$r = limitsRun($spec, array("strict" => true, "limits" => array("rows" => 3)));
check("limits: the run that lists an input's choices has them too", $r !== null && $r["errors"][0]["path"] === "data.d", json_encode($r));

// ejected code: the developer's own, no guards
$files = Ejector::eject(array("version" => 1, "data" => array("d" => array("rows" => $five)), "layout" => $table("d")), "GuardEjected", array("strict" => true));
check("limits: ejected code has no guards", stripos(implode("", $files), "limit") === false);
