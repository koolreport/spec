<?php
/**
 * Strict mode: no column name or label that a page would run. They can come from anywhere: the spec, a query, an uploaded file, a value that
 * became a column (transpose, cube). Widgets print a label as HTML, and charts write "function(){...}" and "js:..." as code
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolreport.com
 *
 * @internal Not part of the stable API
 */

namespace koolreport\spec;

class Names extends \koolreport\core\Process
{
    /** The widgets that show the data as text when they are told to ("escapeHtml") */
    const TABLES = array("koolreport\\widgets\\koolphp\\Table", "koolreport\\datagrid\\DataTables");

    protected $renamed = array();

    /**
     * A column's name or label that may come from the data: the same to read, but no tag, no JavaScript, and no attribute ("' onclick=" in
     * the name of a column whose name a table puts in an attribute); "Men's wear" stays. $tags: false: only no JavaScript, for a title that
     * a chart draws as text
     */
    public static function safeName($name, $tags = true)
    {
        if (!is_string($name)) {
            return $name;
        }
        $name = $tags ? strtr($name, array("<" => "‹", ">" => "›")) : $name;
        if ($tags && preg_match('/[\'"].*=/s', $name)) {
            $name = strtr($name, array("'" => "’", "\"" => "”"));
        }
        return preg_match(Validator::SCRIPT, $name) ? "“" . $name . "”" : $name;
    }

    protected function onMetaReceived($metaData)
    {
        $columns = array();
        foreach (isset($metaData["columns"]) ? $metaData["columns"] : array() as $name => $settings) {
            if (is_array($settings) && isset($settings["label"])) {
                $settings["label"] = static::safeName($settings["label"]);
            }
            $safe = static::safeName($name);
            if ($safe !== $name) {
                $this->renamed[$name] = $safe;
            }
            $columns[$safe] = $settings;
        }
        return array("columns" => $columns) + $metaData;
    }

    protected function onInput($row)
    {
        if ($this->renamed) {
            $out = array();
            foreach ($row as $name => $value) {
                $out[isset($this->renamed[$name]) ? $this->renamed[$name] : $name] = $value;
            }
            $row = $out;
        }
        $this->next($row);
    }

    /** A value of the data without the beginning of a tag; "< 18" stays */
    public static function plain($value)
    {
        return is_string($value) ? preg_replace('/<(?=[a-z!\/?])/i', "‹", $value) : $value;
    }

    /**
     * The data for a widget that prints text as HTML, as chart libraries do in tooltips and legends: "<b" would begin a tag there and
     * becomes "‹b", "< 18" stays. The store itself keeps what it has.
     *
     * @param \koolreport\core\DataStore $store
     * @param bool                       $names The names of columns too: a cube, a pivot or "SELECT *" makes them from the data
     * @param bool                       $tags  false: only "<!--", for a widget that escapes tags itself and has the rows in a script,
     *                                          where "<!--<script" makes the page after it part of the script
     *
     * @return \koolreport\core\DataStore The same one when there is nothing to change
     */
    public static function textOnly($store, $names = false, $tags = true)
    {
        $changed = false;
        $text = function ($v, $safe) use (&$text, &$changed, $names, $tags) {
            if (is_array($v)) {
                $out = array();
                foreach ($v as $k => $x) {
                    $key = $names ? static::safeName($k) : $k;
                    $changed = $changed || $key !== $k;
                    $out[$key] = $text($x, $safe);
                }
                return $out;
            }
            $new = $safe ? static::safeName($v) : (is_string($v) ? preg_replace($tags ? '/<(?=[a-z!\/?])/i' : '/<(?=!--)/', "‹", $v) : $v);
            $changed = $changed || $new !== $v;
            return $new;
        };
        $rows = $text($store->data(), false);
        $meta = $names ? $text($store->meta(), true) : $store->meta();
        if (!$changed) {
            return $store;
        }
        $copy = clone $store;
        return $copy->data($rows)->meta($meta);
    }
}
