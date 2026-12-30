<?php
/**
 * Says what a spec does, in plain language: its purpose and the request it came from, its
 * inputs, where each data store's rows come from and what happens to them, the calculations and
 * what is shown. Generated from the spec itself (no AI), so it always matches what runs.
 *
 *   echo \koolreport\spec\Explainer::explain($spec);            // Markdown
 *   echo \koolreport\spec\Explainer::explain($spec, "html");
 *
 * The same sentences describe each stage in the "how was this computed" panel of a report run
 * with the "explain" option (see SpecReport).
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 */

namespace koolreport\spec;

class Explainer
{
    protected static $operators = Vocabulary::OPERATOR_PHRASES;

    protected static $buckets = Vocabulary::BUCKET_PHRASES;

    protected $spec;

    /**
     * Explain a spec
     *
     * @param array|string $spec   The spec (array, JSON or file)
     * @param string       $format "markdown" (default) or "html"
     *
     * @return string
     */
    public static function explain($spec, $format = "markdown")
    {
        $e = new static(SpecReport::load($spec));
        $sections = $e->sections();
        return $format === "html" ? static::html($sections) : static::markdown($sections);
    }

    /**
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function __construct($spec)
    {
        $this->spec = Registry::withoutEditorKeys($spec);
    }

    /**
     * The explanation as a list of sections: array(title, list of items); an item is
     * array("text" => ..., "code" => optional SQL, "note" => optional note)
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function sections()
    {
        $spec = $this->spec;
        $sections = array();
        $about = isset($spec["about"]) && is_array($spec["about"]) ? $spec["about"] : array();
        $intro = array();
        if (isset($about["purpose"])) {
            $intro[] = array("text" => "Purpose: " . $about["purpose"]);
        }
        if (isset($about["request"])) {
            $intro[] = array("text" => "Made from the request: \u{201C}" . $about["request"] . "\u{201D}");
        }
        $sections[] = array(isset($spec["title"]) ? $this->placeholders($spec["title"]) : "Report", $intro);

        $inputs = array();
        foreach ($this->paramDefs() as $name => $def) {
            $inputs[] = array("text" => $this->describeInput($name, $def), "note" => isset($def["note"]) ? $def["note"] : null);
        }
        if ($inputs) {
            $sections[] = array("Inputs", $inputs);
        }

        $data = isset($spec["data"]) && is_array($spec["data"]) ? $spec["data"] : array();
        $stores = array();
        foreach ($data as $store => $def) {
            $stores[] = array("text" => "**$store**: " . $this->describeSource($def), "code" => isset($def["query"]) && isset($def["source"]) ? $def["query"] : null,
                "note" => isset($def["note"]) ? $def["note"] : null);
            foreach (isset($def["steps"]) && is_array($def["steps"]) ? $def["steps"] : array() as $step) {
                $name = Registry::stepName($step);
                $stores[] = array("text" => "then " . $this->describeStep($name, $name === null ? null : $step[$name]) . static::idText($step), "indent" => true,
                    "note" => is_array($step) && isset($step["note"]) ? $step["note"] : null);
            }
        }
        $sections[] = array("Data", $stores);

        $lines = function ($layout) {
            $shown = array();
            foreach (is_array($layout) ? $layout : array() as $node) {
                $isRow = is_array($node) && isset($node["row"]) && is_array($node["row"]);
                $shown[] = array("text" => ($isRow ? "Side by side:" : $this->describeNode($node))
                    . (is_array($node) && isset($node["when"]) ? $this->describeWhen($node["when"]) : "") . static::paperText($node) . static::idText($node),
                    "note" => is_array($node) && isset($node["note"]) ? $node["note"] : null);
                foreach ($isRow ? $node["row"] : array() as $child) {
                    $shown[] = array("text" => $this->describeNode($child) . (is_array($child) && isset($child["when"]) ? $this->describeWhen($child["when"]) : "") . static::paperText($child) . static::idText($child),
                        "note" => is_array($child) && isset($child["note"]) ? $child["note"] : null, "indent" => true);
                }
            }
            return $shown;
        };
        $sections[] = array("Shown", $lines(isset($spec["layout"]) ? $spec["layout"] : null));
        foreach (Exports::all($spec) as $name => $export) {
            $title = "Export " . (isset($export["title"]) ? "\u{201C}" . $export["title"] . "\u{201D}, " : "") . "$name (" . (isset($export["type"], Vocabulary::EXPORT_TYPES[$export["type"]]) ? Vocabulary::EXPORT_TYPES[$export["type"]] : "?") . ")";
            if (Exports::onPaper($export)) {
                $paper = PrintMode::paper($export);
                $text = ($export["type"] === "pdf" ? "" : "as wide as ") . $paper["paper"] . " " . $paper["orientation"] . ", margin " . $paper["margin"] . " mm";
                foreach (array("header", "footer") as $key) {
                    $text .= $paper[$key] === null ? "" : ", $key \u{201C}" . $this->placeholders($paper[$key]) . "\u{201D}";
                }
                $own = isset($export["layout"]);
                $sections[] = array($title, array_merge(array(array("text" => $text . ($own ? ". Its own items, not the page\u{2019}s:" : ". It shows what the page does"))), $own ? $lines($export["layout"]) : array()));
                continue;
            }
            if (Exports::isData($export)) {
                $columns = Exports::columns($export);
                $between = array(";" => ", separated by semicolons", "\t" => ", separated by tabs", "|" => ", separated by |");
                $sections[] = array($title, array(array("text" => "the rows of " . (isset($export["data"]) ? $export["data"] : "?") . ": "
                    . ($columns === null ? "the columns it is shown with" : implode(", ", array_map(function ($key, $label) {
                        return (string)$key === $label ? $label : "$key (\u{201C}$label\u{201D})";
                    }, array_keys($columns), $columns)))
                    . (isset($export["delimiter"], $between[$export["delimiter"]]) ? $between[$export["delimiter"]] : "")
                    . (isset($export["header"]) && !$export["header"] ? ", without column names" : ""))));
                continue;
            }
            $charts = isset($export["type"]) && $export["type"] === "xlsx" ? "with its charts" : "without charts";
            if (!isset($export["sheets"])) {
                $sections[] = array($title, array(array("text" => "a sheet per table of the page, $charts")));
                continue;
            }
            $sheets = array();
            foreach ($export["sheets"] as $sheet) {
                $sheets[] = array("text" => "The sheet **" . $sheet["name"] . "**:" . ($sheet["layout"] ? "" : " nothing yet, so it is left out") . static::idText($sheet));
                foreach ($sheet["layout"] as $block) {
                    $sheets[] = array("text" => $this->describeBlock($block) . (isset($block["when"]) ? $this->describeWhen($block["when"]) : "") . static::idText($block),
                        "note" => isset($block["note"]) ? $block["note"] : null, "indent" => true);
                }
            }
            $sections[] = array($title, $sheets);
        }

        $terms = array();
        foreach (isset($about["definitions"]) && is_array($about["definitions"]) ? $about["definitions"] : array() as $term => $meaning) {
            $terms[] = array("text" => "**$term**: $meaning");
        }
        foreach (isset($about["assumptions"]) && is_array($about["assumptions"]) ? $about["assumptions"] : array() as $assumption) {
            $terms[] = array("text" => "Assumed: $assumption");
        }
        if ($terms) {
            $sections[] = array("Definitions and assumptions", $terms);
        }
        return $sections;
    }

    /**
     * "{year}" in a title or text, for readers: "[Year]" (the value chosen when the report runs)
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function placeholders($text)
    {
        $defs = $this->paramDefs();
        return preg_replace_callback('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', function ($m) use ($defs) {
            return isset($defs[$m[1]]) ? "[" . $this->inputName($m[1]) . "]" : $m[0];
        }, (string)$text);
    }

    protected function paramDefs()
    {
        return isset($this->spec["params"]) && is_array($this->spec["params"]) ? $this->spec["params"] : array();
    }

    /**
     * How a param is named for readers: its label, else its name
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function inputName($name)
    {
        $defs = $this->paramDefs();
        return isset($defs[$name]["label"]) ? $defs[$name]["label"] : $name;
    }

    /**
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function describeInput($name, $def)
    {
        $types = array("string" => "text", "number" => "number", "integer" => "whole number", "boolean" => "yes/no",
            "date" => "date", "dateRange" => "date range", "list" => "one or more values");
        $type = Params::typeOf($def);
        $text = "**" . $this->inputName($name) . "**" . (isset($def["label"]) ? " (`$name`)" : "") . ": " . (isset($types[$type]) ? $types[$type] : $type);
        if (isset($def["options"]["data"])) {
            $text .= ", chosen from the data store " . $def["options"]["data"]
                . (isset($def["options"]["value"]) ? " (column " . $def["options"]["value"] . ")" : "");
        } elseif (isset($def["options"]) && is_array($def["options"])) {
            $choices = array();
            foreach ($def["options"] as $option) {
                $choices[] = is_array($option) ? (isset($option["label"]) ? $option["label"] : $this->value($option["value"])) : $this->value($option);
            }
            $text .= ", one of " . implode(", ", $choices);
        }
        if (!empty($def["allowAll"])) {
            $text .= ", or All";
        }
        if (isset($def["dependsOn"]) && is_array($def["dependsOn"])) {
            $text .= "; its choices follow " . implode(" and ", array_map(array($this, "inputName"), $def["dependsOn"]));
        }
        foreach (array("min" => "at least", "max" => "at most") as $bound => $words) {
            if (isset($def[$bound])) {
                $text .= "; $words " . $this->value($def[$bound]);
            }
        }
        if (array_key_exists("default", $def)) {
            $text .= "; default " . ($def["default"] === "all" ? "All" : $this->value($def["default"]));
        }
        return $text;
    }

    /**
     * Where a data store's rows come from
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function describeSource($def)
    {
        if (!is_array($def)) {
            return "not a valid data store";
        }
        if (isset($def["join"]) && is_array($def["join"])) {
            $j = $def["join"];
            $on = array();
            foreach (isset($j["on"]) && is_array($j["on"]) ? $j["on"] : array() as $l => $r) {
                $on[] = "$l = $r";
            }
            $left = isset($j["left"]) ? $j["left"] : "?";
            $right = isset($j["right"]) ? $j["right"] : "?";
            $kinds = array(
                "left" => " (every row of $left, with the matching rows of $right where there are any).",
                "right" => " (every row of $right, with the matching rows of $left where there are any).",
                "full" => " (every row of both; rows match where they can).",
            );
            return "$left joined with $right on " . implode(" and ", $on)
                . (isset($j["type"]) && isset($kinds[$j["type"]]) ? $kinds[$j["type"]] : " (only rows found in both).");
        }
        if (isset($def["from"]) && is_string($def["from"])) {
            return "the rows of " . $def["from"] . ", after its steps.";
        }
        if (isset($def["rows"]) && is_array($def["rows"])) {
            $first = reset($def["rows"]);
            return count($def["rows"]) . " row(s) written in the spec" . (is_array($first) ? ", columns " . implode(", ", array_keys($first)) : "") . ".";
        }
        if (isset($def["dataset"])) {
            return "the dataset " . $def["dataset"] . ", whose query is defined by the developer in PHP" . $this->describeBindings($def) . ".";
        }
        if (isset($def["source"])) {
            if (isset($def["query"])) {
                return "this query on " . $def["source"] . $this->describeBindings($def) . ":";
            }
            return "every row of the data source " . $def["source"] . ".";
        }
        return "not a valid data store";
    }

    protected function describeBindings($def)
    {
        $parts = array();
        foreach (isset($def["params"]) && is_array($def["params"]) ? $def["params"] : array() as $key => $value) {
            $parts[] = $key . " = " . $this->operand($value);
        }
        return $parts ? ", with " . implode(", ", $parts) : "";
    }

    /**
     * A value in a sentence: an input by its name, else the value itself
     */
    protected function operand($value)
    {
        $ref = Params::reference($value);
        if ($ref === null) {
            return $this->value($value);
        }
        $name = $this->inputName($ref[0]);
        switch ($ref[1]) {
        case "start":
            return "the start of $name";
        case "end":
            return "the end of $name";
        case "all":
            return "1 when $name is All";
        }
        return $name;
    }

    protected function value($value)
    {
        if (is_array($value)) {
            return implode(", ", array_map(array($this, "value"), $value));
        }
        if (is_bool($value)) {
            return $value ? "yes" : "no";
        }
        if ($value === null) {
            return "nothing";
        }
        return (string)$value;
    }

    /**
     * One step, as a sentence
     *
     * @param string|null $name The step name
     * @param mixed       $p    Its settings
     *
     * @return string
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function describeStep($name, $p)
    {
        $columns = function ($v) {
            return is_array($v) ? implode(", ", $v) : (string)$v;
        };
        // Steps of new column => column (or start): a verb, then one phrase per pair
        $pairs = array(
            "rename" => array("renames", "%1\$s to %2\$s"),
            "accumulate" => array("adds", "%1\$s = running total of %2\$s"),
            "difference" => array("adds", "%1\$s = change of %2\$s from the previous row"),
            "copy" => array("adds", "%1\$s as a copy of %2\$s"),
            "rowNumber" => array("adds", "%1\$s = the row number, starting at %2\$s"),
        );
        if (isset($pairs[$name])) {
            $parts = array();
            foreach ((array)$p as $key => $value) {
                $parts[] = sprintf($pairs[$name][1], $key, $value);
            }
            return $pairs[$name][0] . " " . implode(", ", $parts);
        }
        switch ($name) {
        case "filter":
            $conditions = array();
            foreach ((array)$p as $c) {
                if (!is_array($c) || count($c) < 3) {
                    continue;
                }
                $op = isset(static::$operators[$c[1]]) ? static::$operators[$c[1]] : $c[1];
                $ref = Params::reference($c[2]);
                $defs = $this->paramDefs();
                if ($ref !== null && $ref[1] === null && isset($defs[$ref[0]]["type"]) && $defs[$ref[0]]["type"] === "dateRange") {
                    $text = "{$c[0]} is " . ($c[1] === "notBetween" ? "outside " : "within ") . $this->inputName($ref[0]);
                    $optional = !empty($defs[$ref[0]]["allowAll"]) ? $ref[0] : null;
                } elseif ($c[2] === "" && ($c[1] === "=" || $c[1] === "!=")) {
                    $text = "{$c[0]} is " . ($c[1] === "=" ? "" : "not ") . "empty";
                    $optional = null;
                } else {
                    $text = "{$c[0]} $op " . $this->operand($c[2]) . (isset($c[3]) ? " and " . $this->operand($c[3]) : "");
                    $upper = isset($c[3]) ? Params::reference($c[3]) : null;
                    $optional = $ref !== null ? $ref[0] : ($upper !== null ? $upper[0] : null);
                }
                // the runtime leaves out a condition on an input that is All or empty
                $conditions[] = $text . ($optional !== null ? " (left out when " . $this->inputName($optional) . " is All or empty)" : "");
            }
            return "keeps the rows where " . implode(", and ", $conditions);
        case "group":
            $parts = array("grouped by " . $columns(isset($p["by"]) ? $p["by"] : "?"));
            foreach ((array)$p as $agg => $cols) {
                if ($agg !== "by") {
                    $parts[] = array("sum" => "adding up", "count" => "counting", "avg" => "averaging", "min" => "taking the smallest", "max" => "taking the largest")[$agg] . " " . $columns($cols);
                }
            }
            return implode(", ", $parts);
        case "sort":
            $parts = array();
            foreach ((array)$p as $col => $dir) {
                $parts[] = "$col " . ($dir === "desc" ? "(descending)" : "(ascending)");
            }
            return "sorted by " . implode(", then ", $parts);
        case "limit":
            if (Params::reference($p) !== null) {
                return "keeps the first rows, as many as " . $this->operand($p);
            }
            return is_array($p) ? "keeps {$p[0]} rows after skipping {$p[1]}" : "keeps the first $p rows";
        case "calculate":
            $parts = array();
            foreach ((array)$p as $col => $expr) {
                $parts[] = "$col = $expr";
            }
            return "calculates " . implode("; ", $parts);
        case "meta":
            return "sets how " . implode(", ", array_keys((array)$p)) . " are shown";
        case "only":
            return "keeps only the columns " . $columns($p);
        case "remove":
            return "removes the columns " . $columns($p);
        case "timeBucket":
            $parts = array();
            foreach ((array)$p as $col => $bucket) {
                $parts[] = "$col becomes " . (isset(static::$buckets[$bucket]) ? static::$buckets[$bucket] : $bucket);
            }
            return implode(", ", $parts);
        case "numberRange":
            $parts = array();
            foreach ((array)$p as $col => $ranges) {
                $labels = array();
                foreach ((array)$ranges as $label => $r) {
                    $labels[] = "$label (" . ($r[0] === null ? "below " . $r[1] : ($r[1] === null ? $r[0] . " and above" : "from {$r[0]} to below {$r[1]}")) . ")";
                }
                $parts[] = "$col is put into ranges: " . implode(", ", $labels);
            }
            return implode("; ", $parts);
        case "valueMap":
            $parts = array();
            foreach ((array)$p as $col => $map) {
                $pairs = array();
                foreach ((array)$map as $from => $to) {
                    $pairs[] = "$from → $to";
                }
                $parts[] = "in $col, " . implode(", ", $pairs);
            }
            return "replaces values: " . implode("; ", $parts);
        case "textCase":
            $words = array("upper" => "upper case", "lower" => "lower case", "first-cap" => "a capital first letter", "all-cap" => "a capital on every word");
            $parts = array();
            foreach ((array)$p as $case => $cols) {
                $parts[] = $columns($cols) . " in " . (isset($words[$case]) ? $words[$case] : $case);
            }
            return "writes " . implode(", ", $parts);
        case "trim":
            return "removes spaces around the values of " . $columns($p);
        case "dateFormat":
            $parts = array();
            foreach ((array)$p as $col => $format) {
                $parts[] = "$col as " . (is_array($format) ? $format["to"] . (isset($format["from"]) ? " (read as " . $format["from"] . ")" : "") : $format);
            }
            return "shows dates: " . implode(", ", $parts);
        case "numberBucket":
            $parts = array();
            foreach ((array)$p as $col => $b) {
                $parts[] = "$col is put into steps of " . (is_array($b) && isset($b["step"]) ? $b["step"] : "?");
            }
            return implode("; ", $parts);
        case "aggregate":
            $parts = array();
            foreach ((array)$p as $new => $agg) {
                $words = array("sum" => "the total", "count" => "the count", "avg" => "the average", "min" => "the smallest", "max" => "the largest");
                $parts[] = "$new = " . (is_array($agg) && isset($words[$agg[0]]) ? $words[$agg[0]] . " of " . $agg[1] : json_encode($agg)) . " over all rows";
            }
            return "adds " . implode(", ", $parts);
        case "appendRows":
            $rows = is_array($p) && isset($p[0]) ? $p : array($p);
            return "adds " . count($rows) . " row(s) written in the spec";
        case "pivot":
            $aggs = array();
            foreach (isset($p["aggregates"]) ? (array)$p["aggregates"] : array() as $op => $cols) {
                $aggs[] = "$op of " . $columns($cols);
            }
            return "pivoted: rows " . $columns(isset($p["rows"]) ? $p["rows"] : "-") . ", columns " . $columns(isset($p["columns"]) ? $p["columns"] : "-") . ", " . implode(", ", $aggs);
        case "cube":
            $aggs = array();
            foreach ((array)$p as $k => $v) {
                if ($k !== "row" && $k !== "column" && $k !== "emptyValue") {
                    $aggs[] = "$k of $v";
                }
            }
            $by = array_filter(array(isset($p["row"]) ? "rows by " . $p["row"] : null, isset($p["column"]) ? "columns by " . $p["column"] : null));
            return "cross-tab" . ($by ? ", " . implode(" and ", $by) : " of the whole table") . ", " . implode(", ", $aggs) . " (total in {{all}})";
        case "shuffle":
            return "puts the rows in a random order";
        case "typeAssure":
            return "turns text into numbers in the number columns";
        case "transpose":
            return $p === "firstColumn" ? "swaps rows and columns; the first column's values name the new columns"
                : "swaps rows and columns; the new columns are c0 (the old column names), c1, c2, ...";
        case "columnsSort":
            return "orders the columns by name, " . ($p === "desc" ? "Z to A" : "A to Z");
        case "jsonSpread":
            $parts = array();
            foreach ((array)$p as $k => $v) {
                $parts[] = is_array($v) ? "$k (keys " . implode(", ", $v) . ")" : $v;
            }
            return "spreads the JSON in " . implode(", ", $parts) . " into columns named column.key";
        }
        if ($name !== null && !isset(Registry::$steps[$name])) {
            return "$name, a step defined by the developer in PHP" . ($p === null || $p === array() ? "" : ", with " . json_encode($p, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        return "step " . ($name === null ? "(invalid)" : $name);
    }

    /**
     * How a node behaves on paper: ", on a new page when printed", ", on the screen only"
     */
    protected static function paperText($node)
    {
        if (!is_array($node)) {
            return "";
        }
        $only = array("screen" => ", on the screen only", "print" => ", on paper only");
        return (isset($node["only"]) && is_string($node["only"]) && isset($only[$node["only"]]) ? $only[$node["only"]] : "")
            . (!empty($node["pageBreak"]) ? ", on a new page when printed" : "");
    }

    /**
     * One layout node, as a sentence
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function describeNode($node)
    {
        if (!is_array($node)) {
            return "(invalid)";
        }
        if (isset($node["export"])) {
            $names = Vocabulary::EXPORT_FORMATS;
            if (!isset($node["data"])) {
                return (count((array)$node["export"]) > 1 ? "links" : "a link") . " to download " . implode(", ", array_map(function ($name) {
                    $export = isset($this->spec["exports"][$name]) ? $this->spec["exports"][$name] : array();
                    return isset($export["title"]) ? "\u{201C}" . $export["title"] . "\u{201D} ($name)" : $name;
                }, (array)$node["export"])) . ", with the inputs chosen";
            }
            return (count((array)$node["export"]) * count((array)$node["data"]) > 1 ? "links" : "a link") . " to download "
                . implode(", ", (array)$node["data"]) . " as "
                . implode(" or ", array_map(function ($f) use ($names) { return isset($names[$f]) ? $names[$f] : $f; }, (array)$node["export"]))
                . ", with the inputs chosen";
        }
        if (isset($node["breadcrumb"])) {
            return "a breadcrumb back up through " . implode(", ", array_map(array($this, "inputName"), (array)$node["breadcrumb"]));
        }
        if (array_key_exists("form", $node)) {
            return $node["form"] ? "a form to choose " . implode(", ", array_map(array($this, "inputName"), (array)$node["form"])) : "(the automatic form is hidden)";
        }
        if (isset($node["extension"])) {
            return "the section " . $node["extension"] . ", defined by the developer in PHP";
        }
        if (isset($node["heading"])) {
            return "the heading \u{201C}" . $this->placeholders($node["heading"]) . "\u{201D}";
        }
        if (isset($node["text"])) {
            return "the text \u{201C}" . $this->placeholders($node["text"]) . "\u{201D}";
        }
        if (!isset($node["widget"])) {
            return "(invalid)";
        }
        $widget = (string)$node["widget"];
        $kind = strpos($widget, ".") !== false ? substr($widget, strpos($widget, ".") + 1) . " (" . substr($widget, 0, strpos($widget, ".")) . ")" : $widget;
        $text = "a " . $kind;
        if (isset($node["data"])) {
            $text .= " of " . $node["data"];
        }
        if (isset($node["columns"]) && is_array($node["columns"])) {
            $cols = array();
            foreach ($node["columns"] as $col => $settings) {
                $label = is_array($settings) && isset($settings["label"]) ? $settings["label"] : (is_int($col) ? $settings : $col);
                $cols[] = (string)$label;
            }
            $text .= ": " . implode(", ", $cols);
        }
        if (isset($node["title"]) && is_string($node["title"])) {
            $text .= ", titled \u{201C}" . $node["title"] . "\u{201D}";
        }
        if (isset($node["drill"]["set"]) && is_array($node["drill"]["set"])) {
            $sets = array();
            foreach ($node["drill"]["set"] as $param => $column) {
                $sets[] = $this->inputName($param) . " to its $column";
            }
            $text .= "; clicking an item sets " . implode(" and ", $sets);
            if (!empty($node["drill"]["clear"])) {
                $text .= " and clears " . implode(", ", array_map(array($this, "inputName"), (array)$node["drill"]["clear"]));
            }
        }
        return $text;
    }

    /**
     * One block of an Excel sheet, as a sentence
     */
    protected function describeBlock($block)
    {
        $places = array("right" => ", to the right of the one before", "under" => ", under the one before");
        $place = isset($block["place"], $places[$block["place"]]) ? $places[$block["place"]] : "";
        if (isset($block["inputs"])) {
            return "the values chosen for " . implode(", ", array_map(array($this, "inputName"), $block["inputs"])) . $place;
        }
        if (isset($block["figures"])) {
            return "the figures " . implode(", ", array_map(function ($f) {
                return isset($f["title"]) ? $this->placeholders($f["title"]) : (string)$f["value"];
            }, $block["figures"])) . $place;
        }
        $text = $this->describeNode($block);
        if (isset($block["limit"])) {
            $text .= ", the first " . $block["limit"] . " rows";
        }
        foreach (isset($block["sorting"]) ? $block["sorting"] : array() as $column => $direction) {
            $text .= ", by $column " . ($direction === "desc" ? "from high to low" : "from low to high");
        }
        return $text . $place;
    }

    /**
     * SQL laid out for reading: a long one-line query is broken before its main clauses
     * (FROM, JOIN, WHERE, GROUP BY, HAVING, ORDER BY, LIMIT, UNION); quoted text is left alone
     *
     * @param string $sql The query
     *
     * @return string
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function formatSql($sql)
    {
        $sql = trim((string)$sql);
        if (strpos($sql, "\n") !== false || strlen($sql) <= 80) {
            return $sql;
        }
        $parts = preg_split('/(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")/', $sql, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $parts[$i] = preg_replace('/\s+(FROM|(?:LEFT |RIGHT |INNER |OUTER |CROSS |FULL )*JOIN|WHERE|GROUP BY|HAVING|ORDER BY|LIMIT|UNION(?: ALL)?)\b/i', "\n$1", $part);
            }
        }
        return implode("", $parts);
    }

    /**
     * " (shown when Year is chosen and Month is not)"
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function describeWhen($when)
    {
        $parts = array();
        foreach ((array)$when as $name => $condition) {
            $input = $this->inputName($name);
            if ($condition === "set") {
                $parts[] = "$input is chosen";
            } elseif ($condition === "unset") {
                $parts[] = "$input is not chosen";
            } elseif (is_array($condition)) {
                $parts[] = "$input is one of " . $this->value($condition);
            } else {
                $parts[] = "$input is " . $this->value($condition);
            }
        }
        return $parts ? " (shown when " . implode(" and ", $parts) . ")" : "";
    }

    // " (id `sales-chart`)" for a node or step with an id, so a reader can name the item to change
    protected static function idText($item)
    {
        return is_array($item) && isset($item["id"]) && is_string($item["id"]) && preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', $item["id"])
            ? " (id `{$item["id"]}`)" : "";
    }

    /**
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function markdown($sections)
    {
        $out = "";
        foreach ($sections as $i => $section) {
            $out .= ($i === 0 ? "# " : "\n## ") . $section[0] . "\n\n";
            foreach ($section[1] as $item) {
                $out .= (empty($item["indent"]) ? "- " : "  - ") . $item["text"] . "\n";
                if (!empty($item["code"])) {
                    $out .= "\n  ```sql\n  " . str_replace("\n", "\n  ", static::formatSql($item["code"])) . "\n  ```\n\n";
                }
                if (!empty($item["note"])) {
                    $out .= (empty($item["indent"]) ? "  " : "    ") . "*Note: " . $item["note"] . "*\n";
                }
            }
        }
        return $out;
    }

    /**
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function html($sections)
    {
        $out = "<div class=\"koolreport-spec-explain\">";
        foreach ($sections as $i => $section) {
            $out .= ($i === 0 ? "<h3>" : "<h4>") . htmlspecialchars($section[0]) . ($i === 0 ? "</h3>" : "</h4>") . "<ul>";
            foreach ($section[1] as $item) {
                $text = preg_replace('/\*\*(.+?)\*\*/', '<b>$1</b>', htmlspecialchars($item["text"]));
                $text = preg_replace('/`(.+?)`/', '<code>$1</code>', $text);
                $out .= "<li" . (empty($item["indent"]) ? "" : " style=\"margin-left:1.5em\"") . ">" . $text;
                if (!empty($item["code"])) {
                    $out .= "<pre style=\"white-space:pre-wrap\"><code>" . htmlspecialchars(static::formatSql($item["code"])) . "</code></pre>";
                }
                if (!empty($item["note"])) {
                    $out .= "<br><i>Note: " . htmlspecialchars($item["note"]) . "</i>";
                }
                $out .= "</li>";
            }
            $out .= "</ul>";
        }
        return $out . "</div>";
    }
}
