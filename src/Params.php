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
    public static $types = array("string", "number", "integer", "boolean", "date", "dateRange", "list");
    public static $keys = array("type", "label", "default", "options", "allowAll", "dependsOn", "min", "max", "control", "note");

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
     */
    public function coerce($def, $value)
    {
        $type = isset($def["type"]) ? $def["type"] : "string";
        $allowAll = !empty($def["allowAll"]);
        if ($value === null) {
            // No default: string params start empty, others need a value
            return array($type === "string" || $type === "list", $this->emptyValue($def), false);
        }
        if ($allowAll && ($value === "all" || $value === "" || $value === array() || $value === array("all"))) {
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
        $type = isset($def["type"]) ? $def["type"] : "string";
        if (is_array($value) && $type !== "dateRange") {
            return array(false, null);
        }
        $options = isset($def["options"]) && is_array($def["options"]) && !isset($def["options"]["data"]) ? $def["options"] : null;
        if ($options !== null) {
            // Literal options: the value must be one of them (compared as text, as a URL gives it)
            foreach ($options as $option) {
                $optionValue = is_array($option) ? (isset($option["value"]) ? $option["value"] : null) : $option;
                if (!is_array($optionValue) && (string)$optionValue === (string)(is_bool($value) ? (int)$value : $value)) {
                    return array(true, $optionValue);
                }
            }
            return array(false, null);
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

    protected function withinDates($def, $start, $end)
    {
        foreach (array("min", "max") as $bound) {
            if (!isset($def[$bound])) {
                continue;
            }
            $limit = RelativeDate::day($def[$bound], $this->today, $this->weekStart);
            if ($limit === null) {
                // "min": "last 12 months" means its first day; "max" its last
                $range = RelativeDate::range($def[$bound], $this->today, $this->weekStart);
                $limit = $range === null ? null : $range[$bound === "min" ? "start" : "end"];
            }
            if ($limit !== null && ($bound === "min" ? $start < $limit : $end > $limit)) {
                return false;
            }
        }
        return true;
    }

    protected function emptyValue($def)
    {
        $type = isset($def["type"]) ? $def["type"] : "string";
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
        $pick = function ($value) use ($typed, $def) {
            if (isset($def["type"]) && $def["type"] === "list") {
                $kept = array();
                foreach ((array)$value as $v) {
                    if (!is_array($v) && isset($typed[(string)$v])) {
                        $kept[] = $typed[(string)$v][0];
                    }
                }
                return $kept ? $kept : null;
            }
            return $value !== null && !is_array($value) && isset($typed[(string)$value]) ? $typed[(string)$value][0] : null;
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
     */
    public function defs()
    {
        return $this->defs;
    }

    /**
     * Typed values, name => value
     */
    public function values()
    {
        return $this->values;
    }

    /**
     * Whether a param is set to "all"
     */
    public function isAll($name)
    {
        return !empty($this->all[$name]);
    }

    /**
     * Whether a param is "all" or empty, so that a filter on it should be dropped
     */
    public function isUnset($name)
    {
        $value = isset($this->values[$name]) ? $this->values[$name] : null;
        return $this->isAll($name) || $value === null || $value === "" || $value === array();
    }

    /**
     * Values that were not valid and were replaced by the default: name => message
     */
    public function notices()
    {
        return $this->notices;
    }

    public function today()
    {
        return $this->today;
    }

    /**
     * Whether a string is a param reference "@name", "@name.start", "@name.end" or "@name.all"
     *
     * @param mixed $value The value
     *
     * @return array|null array(name, part or null), null when it is not a reference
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
     */
    public function interpolate($text)
    {
        return preg_replace_callback('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', function ($m) {
            return array_key_exists($m[1], $this->values) ? $this->display($m[1]) : $m[0];
        }, $text);
    }
}
