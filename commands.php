<?php
/**
 * koolreport/spec's commands, defined once: the usage of bin/koolreport-spec, and with koolreport/mcp installed
 * the `koolreport spec ...` help and the MCP tools koolreport_spec_explain|inputs|eject|convert (their descriptions and
 * input schemas). {name} in a usage is the command that runs it ("koolreport-spec" or "koolreport spec").
 *
 * Each command: "usage"; "summary" (shared by the help and the tool); "cli" (added to the help); "tool" (added to
 * the tool's description as "note", and its "inputSchema").
 */

$spec = array("description" => "The spec, as a JSON object or a JSON string");

return array(
    "explain" => array(
        "usage" => "{name} explain <spec.json> [--html]",
        "summary" => "Explain a KoolReport report spec in plain language: what it is for, its inputs, where each number comes from (queries, filters, steps) and what each chart and table shows.",
        "cli" => "Markdown, or HTML with --html.",
        "tool" => array(
            "note" => "Show it to the person who asked for the report so they can confirm the definitions before relying on the numbers.",
            "inputSchema" => array(
                "type" => "object",
                "properties" => array(
                    "spec" => $spec,
                    "format" => array("type" => "string", "enum" => array("markdown", "html"), "description" => "markdown (default) or html"),
                ),
                "required" => array("spec"),
            ),
        ),
    ),
    "inputs" => array(
        "usage" => "{name} inputs <spec.json>",
        "summary" => "A spec's inputs as JSON Schema: names, labels, types, choices, defaults, limits, and how they go in the report's URL (lists as name[]=a, date ranges as START..END or \"last quarter\", \"all\" for All). Choices taken from data are listed only by a running report (SpecReport::describeInputs()).",
        "tool" => array(
            "note" => "Use it to turn a person's words (\"France, last quarter\") into the report's URL values.",
            "inputSchema" => array(
                "type" => "object",
                "properties" => array("spec" => $spec),
                "required" => array("spec"),
            ),
        ),
    ),
    "eject" => array(
        "usage" => "{name} eject <spec.json> <ClassName> [dir] [--framework=laravel]",
        "summary" => "Turn a spec into ordinary KoolReport PHP that a developer keeps working on: the report class, its view and an index.php; for Laravel, a report under App\\Reports using koolreport\\laravel\\Friendship, a controller, a Blade view and the route to add. Credentials are never written.",
        "cli" => "Writes the files to dir (default: the current directory) and never overwrites one.",
        "tool" => array(
            "note" => "Returns the files; write them where they belong.",
            "inputSchema" => array(
                "type" => "object",
                "properties" => array(
                    "spec" => $spec,
                    "class" => array("type" => "string", "description" => "The report class name, e.g. SalesReport"),
                    "framework" => array("type" => "string", "enum" => array("laravel"), "description" => "Optional: laravel"),
                    "namespace" => array("type" => "string", "description" => "Optional, for Laravel: the report namespace (default App\\Reports)"),
                ),
                "required" => array("spec", "class"),
            ),
        ),
    ),
    "import" => array(
        "usage" => "{name} import <ReportName.php> [ReportName.view.php]",
        "summary" => "Read back the spec of a report ejected from a spec (the koolreport-spec block at the end of its class), to edit it as a spec again. Says which file was changed since ejection: those changes are not read back.",
        "cli" => "Prints the spec as JSON; notes go to stderr. Hand-written KoolReport PHP has no spec block and is refused (convert it instead).",
    ),
    "convert" => array(
        "usage" => "{name} convert <ReportName.php> [ReportName.view.php] [ReportNamePdf.view.php] [ReportNameExcel.view.php] [export.php]",
        "summary" => "Convert a KoolReport report written in PHP (its class and view) into a spec: data sources by name, queries, processes, params and inputs, widgets and the page layout. Given with them, the views it exports become the spec's \"exports\", and the script that exports it gives the paper and the download links. The PHP is parsed, never run. What has no spec form (PHP logic in the view, loops, conditions, functions with more than a value) is listed with its file, line and code, as not converted. Needs nikic/php-parser 5 (PHP 7.4+).",
        "cli" => "Prints the spec as JSON; the list of what was not converted goes to stderr. Data source settings are not copied: the spec names the sources, give their settings in PHP as for any spec.",
        "tool" => array(
            "note" => "Read the not-converted list: translate what the spec can express (a loop over values may become one widget per value or a grouped store; a condition may become a param-driven filter), tell the person what it cannot, then call koolreport_spec_check. The spec's data sources keep the report's names: the project's dataSources setting must define them.",
            "inputSchema" => array(
                "type" => "object",
                "properties" => array(
                    "files" => array("type" => "object", "additionalProperties" => array("type" => "string"),
                        "description" => "File name => PHP code: the report class (ReportName.php), its view (ReportName.view.php) when there is one, and the PDF's and Excel's views and the script that exports them"),
                ),
                "required" => array("files"),
            ),
        ),
    ),
);
