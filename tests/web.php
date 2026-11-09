<?php
/**
 * Tests that the test scripts never run on a web request (when vendor/ is under a web root) and that
 * Packagist downloads leave tests/ out. Included by tests/run.php.
 */

// Command line only: when vendor/ is under a web root, a request for this file gets an empty 404
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

// Requests files under $root through PHP's built-in web server; returns path => [HTTP status, body]
function webGet($root, $paths)
{
    $probe = stream_socket_server("tcp://127.0.0.1:0");
    $port = substr(strrchr(stream_socket_get_name($probe, false), ":"), 1);
    fclose($probe);
    $server = proc_open("exec " . escapeshellarg(PHP_BINARY) . " -S 127.0.0.1:$port -t " . escapeshellarg($root),
        array(0 => array("pipe", "r"), 1 => array("file", "/dev/null", "w"), 2 => array("file", "/dev/null", "w")), $pipes);
    for ($i = 0; $i < 50 && !($up = @fsockopen("127.0.0.1", $port)); $i++) {
        usleep(100000);
    }
    $results = array();
    foreach ($paths as $path) {
        $http_response_header = array();
        $body = @file_get_contents("http://127.0.0.1:$port/$path", false,
            stream_context_create(array("http" => array("ignore_errors" => true, "timeout" => 10))));
        $status = isset($http_response_header[0]) && preg_match('/ (\d{3})/', $http_response_header[0], $m) ? (int) $m[1] : 0;
        $results[$path] = array($status, $body);
    }
    proc_terminate($server);
    proc_close($server);
    return $results;
}

$root = dirname(__DIR__);
$paths = array_map(function ($f) { return "tests/" . basename($f); }, glob(__DIR__ . "/*.php"));
$served = webGet($root, $paths);
check("web request: tests/*.php answer 404 with nothing (" . count($paths) . " files)", count($paths) > 10
    && array_values(array_unique(array_map("json_encode", $served))) === array(json_encode(array(404, ""))), json_encode($served));

if (is_dir("$root/.git")) {
    exec("git -C " . escapeshellarg($root) . " archive --worktree-attributes HEAD | tar -t", $listed, $code);
    $tests = preg_grep('#^tests/#', $listed);
    check("Packagist download (git archive): no tests/, still bin/ and autoload-dev.php", $code === 0 && !$tests
        && in_array("bin/koolreport-spec", $listed, true) && in_array("autoload-dev.php", $listed, true), json_encode(array_values($tests)));
}
