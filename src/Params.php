<?php
/**
 * Report params: the declared inputs of a spec. Turns request values (from the URL, a form or
 * PHP) into typed values, falling back to the default with a notice when a value is not valid,
 * and answers "@name" references (with .start, .end and .all) for queries, steps and expressions.
 *
 * Values by type
 *   string, number, integer, boolean   the value
 *   date                               "YYYY-MM-DD"
 *   dateRange                          array("start" => "YYYY-MM-DD", "end" => "YYYY-MM-DD")
 *   list                               a list of values
 * A param with "allowAll" may instead be "all": the value is then "" (string), array() (list) or
 * null, and isAll() is true.
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 */

namespace koolreport\spec;

class Params
{
    public static $types = Vocabulary::PARAM_TYPES;
    public static $keys = Vocabulary::PARAM_KEYS;

    protected $defs;
    protected $today;
    protected $weekStart;
    protected $values = array();
    protected $all = array();
    protected $notices = array();
    protected $choices = array();

    /**
     * @param array $defs    The spec's "params"
     * @param array $given   Request values: name => value; undeclared names are ignored
     * @param array $options SpecReport options: today, timezone, weekStart
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function __construct($defs, $given = array(), $options = array())
    {
        $this->defs = is_array($defs) ? $defs : array();
        $this->today = RelativeDate::today($options);
        $this->weekStart = isset($options["weekStart"]) && $options["weekStart"] === "sunday" ? "sunday" : "monday";
        foreach ($this->defs as $name => $def) {
            $default = isset($def["default"]) ? $def["default"] : null;
            if (is_array($given) && array_key_exists($name, $given) && $given[$name] !== null) {
                list($ok, $value, $all) = $this->coerce($def, $given[$name]);
                if (!$ok) {
                    $label = isset($def["label"]) ? $def["label"] : $name;
                    $this->notices[$name] = "\"$label\": the value given is not valid, so the default is used";
                    list($ok, $value, $all) = $this->coerce($def, $default);
                }
            } else {
                list($ok, $value, $all) = $this->coerce($def, $default);
            }
            $this->all[$name] = $ok && $all;
            $this->values[$name] = $ok && !$all ? $value : $this->emptyValue($def);
        }
    }

    /**
     * Check one value against a declaration, as the request would give it
     *
     * @param array $def   The param's declaration
     * @param mixed $value The value
     *
     * @return array array(bool valid, mixed typed value, bool is "all")
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function coerce($def, $value)
    {
        $type = static::typeOf($def);
        $allowAll = !empty($def["allowAll"]);
        if ($value === null) {
            // No default: string params start empty, others need a value
            return array($type === "string" || $type === "list", $this->emptyValue($def), false);
        }
        if ($allowAll && (static::isAllWord($value) || $value === "" || $value === array() || (is_array($value) && count($value) === 1 && static::isAllWord(reset($value))))) {
            return array(true, null, true);
        }
        if ($type === "list") {
            // "" items are the marker a form sends so that "nothing chosen" is not "not given"
            $items = array_values(array_filter(is_array($value) ? $value : array($value), function ($item) {
                return $item !== "";
            }));
            if (!$items) {
                // nothing chosen: All when allowed; the default instead when there is one
                if ($allowAll) {
                    return array(true, null, true);
                }
                return empty($def["default"]) ? array(true, array(), false) : array(false, null, false);
            }
            $typed = array();
            foreach ($items as $item) {
                list($ok, $v) = $this->scalar($def, $item);
                if (!$ok) {
                    return array(false, null, false);
                }
                $typed[] = $v;
            }
            return array(true, $typed, false);
        }
        list($ok, $v) = $this->scalar($def, $value);
        return array($ok, $v, false);
    }

    /**
     * One value of a param's type (for a list: of its items), within its options and min/max
     */
    protected function scalar($def, $value)
    {
        $type = static::typeOf($def);
        if (is_array($value) && $type !== "dateRange") {
            return array(false, null);
        }
        $options = isset($def["options"]) && is_array($def["options"]) && !isset($def["options"]["data"]) ? $def["options"] : null;
        if ($options !== null) {
            // Literal options: the value must be one of them (compared as text, as a URL gives it)
            $values = array();
            foreach ($options as $option) {
                $optionValue = is_array($option) ? (isset($option["value"]) ? $option["value"] : null) : $option;
                if (!is_array($optionValue)) {
                    $values[] = $optionValue;
                }
            }
            $at = static::matchChoice(is_bool($value) ? (int)$value : $value, array_map("strval", $values));
            return $at === null ? array(false, null) : array(true, $values[$at]);
        }
        switch ($type) {
        case "integer":
        case "number":
            if (is_bool($value) || !is_numeric(is_string($value) ? trim($value) : $value)) {
                return array(false, null);
            }
            $n = $value + 0;
            if ($type === "integer") {
                if ((float)$n != floor((float)$n)) {
                    return array(false, null);
                }
                $n = (int)$n;
            }
            if ((isset($def["min"]) && is_numeric($def["min"]) && $n < $def["min"]) || (isset($def["max"]) && is_numeric($def["max"]) && $n > $def["max"])) {
                return array(false, null);
            }
            return array(true, $n);
        case "boolean":
            if (is_bool($value)) {
                return array(true, $value);
            }
            $s = strtolower(trim((string)$value));
            if (in_array($s, array("1", "true", "yes", "on"), true)) {
                return array(true, true);
            }
            if (in_array($s, array("0", "false", "no", "off"), true)) {
                return array(true, false);
            }
            return array(false, null);
        case "date":
            $day = RelativeDate::day($value, $this->today, $this->weekStart);
            if ($day === null || !$this->withinDates($def, $day, $day)) {
                return array(false, null);
            }
            return array(true, $day);
        case "dateRange":
            $range = RelativeDate::range($value, $this->today, $this->weekStart);
            if ($range === null || !$this->withinDates($def, $range["start"], $range["end"])) {
                return array(false, null);
            }
            return array(true, $range);
        default:
            if (!is_scalar($value)) {
                return array(false, null);
            }
            return array(true, is_bool($value) ? ($value ? "1" : "0") : (string)$value);
        }
    }

    /**
     * An input's type ("string" when it names none)
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function typeOf($def)
    {
        return is_array($def) && isset($def["type"]) ? $def["type"] : "string";
    }

    /**
     * The day a date input's "min" or "max" means today ("YYYY-MM-DD"), or null
     *
     * A range means its first day as "min" ("min": "last 12 months") and its last as "max". The input form's
     * date pickers use the same days.
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function dateLimit($def, $bound)
    {
        if (!isset($def[$bound])) {
            return null;
        }
        $day = RelativeDate::day($def[$bound], $this->today, $this->weekStart);
        if ($day === null) {
            $range = RelativeDate::range($def[$bound], $this->today, $this->weekStart);
            $day = $range === null ? null : $range[$bound === "min" ? "start" : "end"];
        }
        return $day;
    }

    protected function withinDates($def, $start, $end)
    {
        foreach (array("min", "max") as $bound) {
            $limit = $this->dateLimit($def, $bound);
            if ($limit !== null && ($bound === "min" ? $start < $limit : $end > $limit)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Which choice a value names: the one equal to it, else the only one equal to it ignoring case
     * ("on hold" for "On Hold"); null when none, or when several differ only in case
     *
     * @param mixed $value   The value, as the request gives it
     * @param array $choices The choices, as text
     *
     * @return int|null The index of the choice
     */
    protected static function matchChoice($value, $choices)
    {
        if (!is_scalar($value)) {
            return null;
        }
        $at = array_search((string)$value, $choices, true);
        if ($at !== false) {
            return $at;
        }
        $lower = static::lower((string)$value);
        $found = array();
        foreach ($choices as $i => $choice) {
            if (static::lower($choice) === $lower) {
                $found[] = $i;
            }
        }
        return count($found) === 1 ? $found[0] : null;
    }

    protected static function lower($text)
    {
        return function_exists("mb_strtolower") ? mb_strtolower($text, "UTF-8") : strtolower($text);
    }

    protected static function isAllWord($value)
    {
        return is_string($value) && strtolower(trim($value)) === "all";
    }

    protected function emptyValue($def)
    {
        $type = static::typeOf($def);
        return $type === "list" ? array() : ($type === "string" ? "" : null);
    }

    /**
     * Limit a param to choices taken from data (options {"data": ...}). A value that is not among
     * them, such as a city left over after its country changed, becomes the default when that is
     * a choice, else "all" when allowed, else the first choice (a list: nothing).
     *
     * @param string $name    The param
     * @param array  $choices List of array(value, label)
     *
     * @return void
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function restrict($name, $choices)
    {
        $def = $this->defs[$name];
        $plain = $def;
        unset($plain["options"], $plain["min"], $plain["max"]);
        $typed = array();
        foreach ($choices as $choice) {
            list($ok, $v) = $this->scalar($plain, $choice[0]);
            if ($ok && !isset($typed[(string)$v])) {
                $typed[(string)$v] = array($v, (string)$choice[1]);
            }
        }
        $this->choices[$name] = array_values($typed);
        if ($this->isAll($name)) {
            return;
        }
        $keys = array_map("strval", array_keys($typed));
        $one = function ($v) use ($typed, $keys) {
            $at = is_array($v) ? null : static::matchChoice($v, $keys);
            return $at === null ? null : $typed[$keys[$at]][0];
        };
        $pick = function ($value) use ($one, $def) {
            if (isset($def["type"]) && $def["type"] === "list") {
                $kept = array();
                foreach ((array)$value as $v) {
                    if (($match = $one($v)) !== null) {
                        $kept[] = $match;
                    }
                }
                return $kept ? $kept : null;
            }
            return $value === null ? null : $one($value);
        };
        $value = $pick($this->values[$name]);
        if ($value === null && isset($def["default"]) && $def["default"] !== "all") {
            $value = $pick($def["default"]);
        }
        if ($value === null && !empty($def["allowAll"])) {
            $this->all[$name] = true;
            $this->values[$name] = $this->emptyValue($def);
            return;
        }
        if ($value === null) {
            $first = reset($typed);
            $value = isset($def["type"]) && $def["type"] === "list" ? array() : ($first ? $first[0] : $this->emptyValue($def));
        }
        $this->values[$name] = $value;
    }

    /**
     * The choices of a param, for its control: list of array(value, label); null when it has none
     *
     * @param string $name The param
     *
     * @return array|null
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function choices($name)
    {
        if (isset($this->choices[$name])) {
            return $this->choices[$name];
        }
        $def = $this->defs[$name];
        if (!isset($def["options"]) || !is_array($def["options"]) || isset($def["options"]["data"])) {
            return null;
        }
        $choices = array();
        foreach ($def["options"] as $option) {
            $choices[] = is_array($option)
                ? array($option["value"], isset($option["label"]) ? (string)$option["label"] : (string)$option["value"])
                : array($option, (string)$option);
        }
        return $choices;
    }

    /**
     * The declarations, name => definition
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function defs()
    {
        return $this->defs;
    }

    /**
     * Typed values, name => value
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function values()
    {
        return $this->values;
    }

    /**
     * Whether a param is set to "all"
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function isAll($name)
    {
        return !empty($this->all[$name]);
    }

    /**
     * Whether a param is "all" or empty, so that a filter on it should be dropped
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function isUnset($name)
    {
        $value = isset($this->values[$name]) ? $this->values[$name] : null;
        return $this->isAll($name) || $value === null || $value === "" || $value === array();
    }

    /**
     * Values that were not valid and were replaced by the default: name => message
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function notices()
    {
        return $this->notices;
    }

    /**
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function today()
    {
        return $this->today;
    }

    /**
     * The inputs as JSON Schema, for an assistant that fills them in from a person's words
     * (SpecReport::describeInputs(), the MCP tool koolreport_spec_inputs). From the spec alone, choices
     * taken from data are named by their source; with a report's params they are listed, and the values
     * in effect are given. The report checks every value as always: the schema only says what is valid.
     *
     * @param array       $spec   The spec
     * @param Params|null $params The params of a report built from the spec, or null
     *
     * @return array JSON Schema (draft 2020-12); "x-koolreport" holds what JSON Schema cannot say
     */
    public static function schema($spec, $params = null)
    {
        $defs = isset($spec["params"]) && is_array($spec["params"]) ? $spec["params"] : array();
        $properties = array();
        foreach ($defs as $name => $def) {
            $properties[$name] = static::inputSchema($name, is_array($def) ? $def : array(), $params);
        }
        $schema = array("\$schema" => "https://json-schema.org/draft/2020-12/schema");
        if (isset($spec["title"]) && is_string($spec["title"])) {
            $schema["title"] = $spec["title"];
        }
        $purpose = isset($spec["about"]["purpose"]) && is_string($spec["about"]["purpose"]) ? rtrim($spec["about"]["purpose"]) : "";
        $purpose = $purpose === "" ? "" : $purpose . (preg_match('/[.!?]$/', $purpose) ? " " : ". ");
        $schema["description"] = $purpose . "The report reads these inputs from its URL query string; an input left out takes its"
            . " default, and a value that is not valid is replaced by the default with a notice on the page. Lists: name[]=a&name[]=b."
            . " Date ranges: name=START..END (dates as YYYY-MM-DD) or a relative period such as \"last quarter\"."
            . " An input that allows All takes the value all. Inputs whose choices depend on another input go in the same URL"
            . " as that input. Each input's description ends with an example of how it is written in the URL.";
        $schema["type"] = "object";
        $schema["properties"] = $properties ? $properties : new \stdClass();
        $schema["additionalProperties"] = false;
        return $schema;
    }

    protected static function inputSchema($name, $def, $params)
    {
        $type = static::typeOf($def);
        $notes = isset($def["note"]) && is_string($def["note"]) ? array($def["note"]) : array();
        $x = array("type" => $type);

        // One value (for a list: one item)
        switch ($type) {
        case "integer":
        case "number":
            $value = array("type" => $type);
            foreach (array("min" => "minimum", "max" => "maximum") as $key => $keyword) {
                if (isset($def[$key]) && is_numeric($def[$key])) {
                    $value[$keyword] = $def[$key] + 0;
                }
            }
            break;
        case "boolean":
            $value = array("type" => "boolean");
            $notes[] = "In the URL: 1 or 0 (true/false, yes/no and on/off also work).";
            break;
        case "date":
            $value = array("type" => "string", "examples" => array("2024-03-31", "yesterday", "3 days ago", "end of last month"));
            $notes[] = "A day as YYYY-MM-DD, or relative: today, yesterday, N days/weeks/months/years ago, start or end of a period (\"end of last month\").";
            break;
        case "dateRange":
            $day = array("type" => "string", "format" => "date");
            $value = array("oneOf" => array(
                array("type" => "string", "examples" => array("2024-01-01..2024-03-31", "last quarter", "last 12 months", "year to date")),
                array("type" => "object", "properties" => array("start" => $day, "end" => $day), "required" => array("start", "end")),
            ));
            $notes[] = "START..END with both days included, or a relative period: current|last|next day/week/month/quarter/year,"
                . " last|next N days/weeks/months/quarters/years, year|quarter|month|week to date; or one day.";
            break;
        default:
            $value = array("type" => "string");
        }
        foreach (array("min", "max") as $key) {
            if (in_array($type, array("date", "dateRange"), true) && isset($def[$key])) {
                $x[$key] = $def[$key];
            }
        }

        // Choices: listed from the spec's options or the report's data; else named by their source
        $choices = null;
        if ($params !== null && array_key_exists($name, $params->defs())) {
            $choices = $params->choices($name);
        } elseif (!isset($def["options"]["data"])) {
            $only = new static(array($name => $def));
            $choices = $only->choices($name);
        }
        if (isset($def["options"]["data"]) && is_string($def["options"]["data"])) {
            $x["choicesFrom"] = $def["options"]["data"] . (isset($def["options"]["value"]) && is_string($def["options"]["value"]) ? "." . $def["options"]["value"] : "");
            if ($choices === null) {
                $notes[] = "Its choices come from the data ({$x["choicesFrom"]}); a running report lists them (SpecReport::describeInputs()).";
            }
        }
        if ($choices !== null) {
            $base = $value;
            $value = array("oneOf" => array());
            foreach ($choices as $choice) {
                $value["oneOf"][] = array("const" => $choice[0], "title" => $choice[1]);
            }
            if (!$value["oneOf"]) {
                $value = $base;
                $notes[] = "It has no choices for the values in effect.";
            }
        }
        if (!empty($def["dependsOn"])) {
            $x["dependsOn"] = array_values((array)$def["dependsOn"]);
            $notes[] = "Its choices depend on " . implode(", ", $x["dependsOn"]) . ($params !== null ? "; they are listed for the values in effect." : ".");
        }

        $schema = array("title" => isset($def["label"]) && is_string($def["label"]) ? $def["label"] : $name);
        $schema += $type === "list" ? array("type" => "array", "items" => $value, "uniqueItems" => true) : $value;
        if (!empty($def["allowAll"])) {
            $x["allowAll"] = true;
            $all = array("const" => "all", "title" => "All");
            if (isset($schema["oneOf"])) {
                $schema["oneOf"][] = $all;
            } else {
                $schema = array("title" => $schema["title"], "anyOf" => array(array_diff_key($schema, array("title" => 1)), $all));
            }
        }
        if (array_key_exists("default", $def)) {
            $schema["default"] = $def["default"];
        }
        if ($params !== null && array_key_exists($name, $params->defs())) {
            $values = $params->values();
            $x["value"] = $params->isAll($name) ? "all" : $values[$name];
        }
        // How it is written in the URL, with real choices or the default: assistants copy examples
        $x["url"] = static::urlExample($name, $type, $def, $choices);
        if ($choices) {
            $notes[] = "Use a choice's value as listed (another letter case is accepted when only one choice matches).";
        }
        $notes[] = "In the URL: " . $x["url"] . ".";
        $schema["description"] = implode(" ", $notes);
        $schema["x-koolreport"] = $x;
        return $schema;
    }

    protected static function urlExample($name, $type, $def, $choices)
    {
        $default = isset($def["default"]) && $def["default"] !== "all" ? $def["default"] : null;
        $pick = array();
        foreach ((array)$choices as $choice) {
            if (count($pick) < 2 && !is_array($choice[0])) {
                $pick[] = is_bool($choice[0]) ? (int)$choice[0] : $choice[0];
            }
        }
        $q = function ($value) use ($name) {
            return $name . "=" . str_replace(array("%20", "%2F"), array("+", "/"), rawurlencode((string)$value));
        };
        switch ($type) {
        case "list":
            $items = $pick ? $pick : array("a", "b");
            $example = implode("&", array_map(function ($v) use ($name) { return $name . "[]=" . str_replace("%20", "+", rawurlencode((string)$v)); }, $items));
            break;
        case "dateRange":
            $example = $q(is_string($default) && strpos($default, "..") !== false ? $default : "2024-01-01..2024-03-31") . " or " . $q("last quarter");
            break;
        case "date":
            $example = $q(is_string($default) ? $default : "2024-03-31");
            break;
        case "boolean":
            $example = $q(1) . " or " . $q(0);
            break;
        case "integer":
        case "number":
            $example = $q($pick ? $pick[0] : (is_numeric($default) ? $default : (isset($def["min"]) && is_numeric($def["min"]) ? $def["min"] : 10)));
            break;
        default:
            $example = $q($pick ? $pick[0] : (is_string($default) && $default !== "" ? $default : "text"));
        }
        return !empty($def["allowAll"]) ? "$example, or $name=all" : $example;
    }

    /**
     * Whether a string is a param reference "@name", "@name.start", "@name.end" or "@name.all"
     *
     * @param mixed $value The value
     *
     * @return array|null array(name, part or null), null when it is not a reference
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function reference($value)
    {
        if (is_string($value) && preg_match('/^@([A-Za-z_][A-Za-z0-9_]*)(?:\.(start|end|all))?$/', $value, $m)) {
            return array($m[1], isset($m[2]) ? $m[2] : null);
        }
        return null;
    }

    /**
     * The value of "name", "name.start", "name.end" or "name.all"
     *
     * @param string $ref   The reference, without "@"
     * @param bool   $forSql True when binding into SQL: "all" binds '' (a list: array("") so that
     *                      "IN (:x)" stays valid SQL), and a range end is the end of its day
     *
     * @return mixed
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function get($ref, $forSql = false)
    {
        $parts = explode(".", $ref, 2);
        $name = $parts[0];
        $value = isset($this->values[$name]) ? $this->values[$name] : null;
        if (!isset($parts[1])) {
            if ($forSql && $this->isAll($name) && !is_array($value)) {
                // "All" binds '' whatever the type, so (:x = '' OR column = :x) works for numbers too
                return "";
            }
            if ($forSql && is_array($value) && ($value === array() || isset($value[0]))) {
                return $value === array() ? array("") : $value;
            }
            return $value;
        }
        switch ($parts[1]) {
        case "all":
            return $this->isAll($name) ? 1 : 0;
        case "start":
            return is_array($value) && isset($value["start"]) ? $value["start"] : null;
        case "end":
            if (!is_array($value) || !isset($value["end"])) {
                return null;
            }
            return $forSql ? $value["end"] . " 23:59:59" : $value["end"];
        }
        return null;
    }

    /**
     * The value of a param as text, for headings and texts: "{period}" in "Sales {period}"
     *
     * @param string $name The param
     *
     * @return string
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function display($name)
    {
        if ($this->isAll($name)) {
            return "All";
        }
        $value = isset($this->values[$name]) ? $this->values[$name] : null;
        $choices = $this->choices($name);
        $label = function ($v) use ($choices) {
            foreach ((array)$choices as $choice) {
                if ((string)$choice[0] === (string)$v) {
                    return $choice[1];
                }
            }
            return is_bool($v) ? ($v ? "Yes" : "No") : (string)$v;
        };
        if (is_array($value) && isset($value["start"])) {
            return $value["start"] === $value["end"] ? $value["start"] : $value["start"] . " – " . $value["end"];
        }
        if (is_array($value)) {
            return implode(", ", array_map($label, $value));
        }
        return $label($value);
    }

    /**
     * Replace "{name}" in a text with the display value of each declared param
     *
     * @param string $text The text
     *
     * @return string
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public function interpolate($text, $html = false)
    {
        // $html: the text is printed as HTML, so the values put in are escaped (the text around them is the spec's)
        return preg_replace_callback('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', function ($m) use ($html) {
            if (!array_key_exists($m[1], $this->values)) {
                return $m[0];
            }
            return $html ? htmlspecialchars((string)$this->display($m[1]), ENT_QUOTES, "UTF-8") : $this->display($m[1]);
        }, $text);
    }
}
