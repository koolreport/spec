<?php
/**
 * The input form of a spec report: one control per param, chosen from its type and choices,
 * submitted with GET so the values live in the URL (shareable, bookmarkable).
 *
 * Controls are plain HTML, escaped here. When KoolReport Pro's inputs package is installed, a
 * date range uses its DateRangePicker (with preset ranges) and a long list of choices its Select2
 * (with search), as long as every value and label is plain text; those widgets print values
 * without escaping, so anything else stays plain HTML.
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 */

namespace koolreport\spec;

class Form
{
    /**
     * Controls a param may ask for with "control", by type
     */
    public static $controls = array(
        "string" => array("text", "select", "radio"),
        "number" => array("number", "select", "radio"),
        "integer" => array("number", "select", "radio"),
        "list" => array("select", "checkboxes"),
        "boolean" => array("checkbox"),
        "date" => array("date"),
        "dateRange" => array("dateRange"),
    );

    /**
     * Up to this many choices show as radios or checkboxes, more as a dropdown
     */
    public static $inlineChoices = 5;

    /**
     * Use KoolReport Pro's inputs widgets when installed; false: plain HTML only
     */
    public static $proInputs = true;

    /**
     * The form's HTML
     *
     * @param SpecReport $report The report
     * @param array      $names  The params to show, in order
     * @param string     $submit The button text
     * @param array      $query  The current URL query ($_GET): values of other params and of
     *                           the page itself (e.g. ?spec=sales) are kept as hidden fields
     *
     * @return string
     */
    public static function render($report, $names, $submit = "Apply", $query = array())
    {
        $params = $report->getSpecParams();
        $defs = $params->defs();
        // With every form, not once per process: persistent PHP workers (RoadRunner, Swoole,
        // FrankenPHP) keep static state between requests. The block is small and repeating it is harmless.
        $html = static::assets();
        $html .= "<form method=\"get\" class=\"koolreport-spec-form\" onsubmit=\"koolreportSpecPrepare(this)\">\n";
        $html .= static::hiddenFields($query, $names);
        $parents = array();
        foreach ($defs as $def) {
            if (isset($def["dependsOn"]) && is_array($def["dependsOn"])) {
                $parents = array_merge($parents, $def["dependsOn"]);
            }
        }
        foreach ($names as $name) {
            $html .= static::field($report, $name, $defs[$name], in_array($name, $parents, true));
        }
        $html .= "<div class=\"koolreport-spec-field koolreport-spec-submit\"><button type=\"submit\">" . static::e($submit) . "</button></div>\n";
        return $html . "</form>\n";
    }

    /**
     * The control a param gets: its "control", else from its type and number of choices
     *
     * @param array      $def     The param's declaration
     * @param array|null $choices Its choices
     *
     * @return string One of the names in static::$controls
     */
    public static function controlOf($def, $choices)
    {
        $type = isset($def["type"]) ? $def["type"] : "string";
        if (isset($def["control"])) {
            return $def["control"];
        }
        if ($choices !== null) {
            $inline = count($choices) <= static::$inlineChoices && !isset($def["options"]["data"]);
            if ($type === "list") {
                return $inline ? "checkboxes" : "select";
            }
            return $inline ? "radio" : "select";
        }
        $defaults = array("string" => "text", "number" => "number", "integer" => "number", "list" => "select",
            "boolean" => "checkbox", "date" => "date", "dateRange" => "dateRange");
        return $defaults[$type];
    }

    protected static function field($report, $name, $def, $isParent)
    {
        $params = $report->getSpecParams();
        $type = isset($def["type"]) ? $def["type"] : "string";
        $label = isset($def["label"]) ? $def["label"] : $name;
        $choices = $params->choices($name);
        $control = static::controlOf($def, $choices);
        $value = $params->values();
        $value = $value[$name];
        $all = $params->isAll($name);
        $id = "ksp_" . $name;
        // a parent of cascading params submits on change, so its children's choices follow
        $onchange = $isParent ? " onchange=\"koolreportSpecSubmit(this.form)\"" : "";
        $inner = null;
        $grouped = in_array($control, array("radio", "checkboxes", "dateRange"), true);

        if ($control === "dateRange" && static::pro("DateRangePicker")) {
            $inner = \koolreport\inputs\DateRangePicker::html(array(
                "report" => $report,
                "name" => $id,
                "value" => array($value["start"] . " 00:00:00", $value["end"] . " 23:59:59"),
                "format" => "YYYY-MM-DD",
            ));
            $grouped = false;
        } elseif ($control === "select" && $choices !== null && static::pro("Select2") && static::plainChoices($choices)) {
            $data = array();
            if (!empty($def["allowAll"]) && $type !== "list") {
                $data["All"] = "all";
            }
            foreach ($choices as $choice) {
                $data[$choice[1]] = (string)$choice[0];
            }
            $settings = array(
                "report" => $report,
                "name" => $id,
                "data" => $data,
                "multiple" => $type === "list",
                "value" => $type === "list" ? array_map("strval", $value) : ($all ? "all" : (string)$value),
                "attributes" => array("style" => "min-width:200px"),
            );
            if ($type === "list" && !empty($def["allowAll"])) {
                $settings["placeholder"] = "All";
            }
            if ($isParent) {
                $settings["clientEvents"] = array("change" => "function(){ koolreportSpecSubmit(this.form); }");
            }
            $inner = ($type === "list" ? static::marker($name) : "") . \koolreport\inputs\Select2::html($settings);
        }

        if ($inner === null) {
            switch ($control) {
            case "dateRange":
                $inner = "<input type=\"date\" id=\"$id\" name=\"{$name}[start]\" value=\"" . static::e($value["start"]) . "\"" . static::dateLimits($params, $def) . " aria-label=\"" . static::e($label) . " from\">"
                    . " – <input type=\"date\" name=\"{$name}[end]\" value=\"" . static::e($value["end"]) . "\"" . static::dateLimits($params, $def) . " aria-label=\"" . static::e($label) . " to\">";
                break;
            case "date":
                $inner = "<input type=\"date\" id=\"$id\" name=\"$name\" value=\"" . static::e((string)$value) . "\"" . static::dateLimits($params, $def) . "$onchange>";
                break;
            case "checkbox":
                $inner = "<input type=\"hidden\" name=\"$name\" value=\"0\"><input type=\"checkbox\" id=\"$id\" name=\"$name\" value=\"1\"" . ($value ? " checked" : "") . "$onchange>";
                break;
            case "number":
                $step = $type === "integer" ? "1" : "any";
                $limits = (isset($def["min"]) ? " min=\"" . static::e($def["min"]) . "\"" : "") . (isset($def["max"]) ? " max=\"" . static::e($def["max"]) . "\"" : "");
                $inner = "<input type=\"number\" id=\"$id\" name=\"$name\" step=\"$step\"$limits value=\"" . static::e((string)$value) . "\"$onchange>";
                break;
            case "radio":
            case "checkboxes":
                $multiple = $control === "checkboxes";
                $inner = $multiple ? static::marker($name) : "";
                $items = (array)$choices;
                if (!$multiple && !empty($def["allowAll"])) {
                    array_unshift($items, array("all", "All"));
                }
                foreach ($items as $i => $choice) {
                    if ($multiple) {
                        $checked = in_array((string)$choice[0], array_map("strval", (array)$value), true);
                    } elseif ($i === 0 && !empty($def["allowAll"])) {
                        $checked = $all;
                    } else {
                        $checked = !$all && (string)$choice[0] === (string)$value;
                    }
                    $inner .= "<label><input type=\"" . ($multiple ? "checkbox" : "radio") . "\" name=\"$name" . ($multiple ? "[]" : "") . "\" value=\"" . static::e((string)$choice[0]) . "\""
                        . ($checked ? " checked" : "") . "$onchange> " . static::e($choice[1]) . "</label> ";
                }
                break;
            case "select":
                $multiple = $type === "list";
                $inner = ($multiple ? static::marker($name) : "") . "<select id=\"$id\" name=\"$name" . ($multiple ? "[]\" multiple size=\"" . min(6, max(2, count((array)$choices))) . "\"" : "\"") . "$onchange>";
                if (!empty($def["allowAll"]) && !$multiple) {
                    $inner .= "<option value=\"all\"" . ($all ? " selected" : "") . ">All</option>";
                }
                foreach ((array)$choices as $choice) {
                    $selected = $multiple ? in_array((string)$choice[0], array_map("strval", (array)$value), true) : !$all && (string)$choice[0] === (string)$value;
                    $inner .= "<option value=\"" . static::e((string)$choice[0]) . "\"" . ($selected ? " selected" : "") . ">" . static::e($choice[1]) . "</option>";
                }
                $inner .= "</select>";
                break;
            default:
                $inner = "<input type=\"text\" id=\"$id\" name=\"$name\" value=\"" . static::e((string)$value) . "\"$onchange>";
            }
        }
        if ($grouped) {
            return "<fieldset class=\"koolreport-spec-field\"><legend>" . static::e($label) . "</legend><div class=\"koolreport-spec-choices\">$inner</div></fieldset>\n";
        }
        return "<div class=\"koolreport-spec-field\"><label for=\"$id\">" . static::e($label) . "</label>$inner</div>\n";
    }

    /**
     * An empty item sent with every list, so that choosing nothing is told apart from a URL
     * that does not mention the param (which means its default)
     */
    protected static function marker($name)
    {
        return "<input type=\"hidden\" name=\"{$name}[]\" value=\"\">";
    }

    protected static function dateLimits($params, $def)
    {
        $html = "";
        foreach (array("min", "max") as $bound) {
            if (isset($def[$bound])) {
                $day = RelativeDate::day($def[$bound], $params->today());
                if ($day === null) {
                    $range = RelativeDate::range($def[$bound], $params->today());
                    $day = $range === null ? null : $range[$bound === "min" ? "start" : "end"];
                }
                if ($day !== null) {
                    $html .= " $bound=\"$day\"";
                }
            }
        }
        return $html;
    }

    /**
     * Hidden fields for the query values that are not this form's params, so submitting keeps them
     */
    protected static function hiddenFields($query, $names)
    {
        $html = "";
        $add = function ($key, $value) use (&$add, &$html) {
            if (is_array($value)) {
                foreach ($value as $k => $v) {
                    $add($key . "[" . (is_int($k) ? "" : $k) . "]", $v);
                }
            } elseif (is_scalar($value)) {
                $html .= "<input type=\"hidden\" name=\"" . static::e($key) . "\" value=\"" . static::e((string)$value) . "\">";
            }
        };
        foreach ((array)$query as $key => $value) {
            if (!in_array((string)$key, $names, true) && strpos((string)$key, "__") !== 0) {
                $add((string)$key, $value);
            }
        }
        return $html === "" ? "" : $html . "\n";
    }

    protected static function pro($widget)
    {
        return static::$proInputs && class_exists("koolreport\\inputs\\" . $widget);
    }

    /**
     * Whether choices can go into Pro widgets: no characters HTML or JavaScript treat specially,
     * and labels that tell the choices apart
     */
    protected static function plainChoices($choices)
    {
        $labels = array();
        foreach ($choices as $choice) {
            foreach (array((string)$choice[0], (string)$choice[1]) as $text) {
                if (preg_match('/[<>&\'"\\\\]/', $text)) {
                    return false;
                }
            }
            if (isset($labels[$choice[1]]) || $choice[1] === "All") {
                return false;
            }
            $labels[$choice[1]] = true;
        }
        return true;
    }

    protected static function e($text)
    {
        return htmlspecialchars((string)$text, ENT_QUOTES, "UTF-8");
    }

    /**
     * Styles and the submit helpers, once per page. On submit, the Pro widgets' "ksp_" field
     * names become the param names, and their helper fields (named "__...") are left out.
     */
    protected static function assets()
    {
        return <<<'HTML'
<style>
.koolreport-spec-form{display:flex;flex-wrap:wrap;gap:12px 20px;align-items:flex-end;margin:0 0 20px}
.koolreport-spec-field{display:flex;flex-direction:column;gap:4px;min-width:140px;margin:0;padding:0;border:0}
.koolreport-spec-field>label,.koolreport-spec-field>legend{font-weight:600;font-size:.9em;padding:0;margin-bottom:4px}
.koolreport-spec-choices{display:flex;flex-wrap:wrap;align-items:center;gap:4px 12px;min-height:28px}
.koolreport-spec-choices label{font-weight:normal;white-space:nowrap}
.koolreport-spec-notice{color:#8a4b00;background:#fff6e5;border-left:3px solid #e09b2d;padding:6px 10px}
</style>
<script>
function koolreportSpecPrepare(form) {
    for (var i = 0; i < form.elements.length; i++) {
        var el = form.elements[i];
        if (!el.name) continue;
        if (el.name.indexOf("__") === 0) { el.disabled = true; }
        else if (el.name.indexOf("ksp_") === 0) { el.name = el.name.substring(4); }
    }
}
function koolreportSpecSubmit(form) {
    koolreportSpecPrepare(form);
    HTMLFormElement.prototype.submit.call(form);
}
</script>

HTML;
    }
}
