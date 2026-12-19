<?php
/**
 * The options a widget class reads, from the koolreport-options.json of the packages it is built from (each
 * KoolReport package ships one, generated from its widget source). The Validator uses it to warn about settings a
 * widget ignores; the MCP server passes its own lookup over the installed files instead.
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 */

namespace koolreport\spec;

/**
 * @internal Not part of the stable API: it may change in a 1.x release
 */
class WidgetOptions
{
    /**
     * Loaded files: package directory => lower class name => entry (false when the package has no file)
     */
    protected static $files = array();

    /**
     * The options of a class with those of its parents and traits
     *
     * @param string $class A widget class
     *
     * @return array|null array(option names, open, verified types: name => array(type, note or null)); null when
     *                    the class, or a class it is built from, is not described (then nothing is checked)
     */
    public static function of($class)
    {
        if (!class_exists($class)) {
            return null;
        }
        $names = array();
        $open = false;
        $types = array();
        $queue = array(new \ReflectionClass($class));
        $seen = array();
        while ($queue) {
            $r = array_shift($queue);
            if (isset($seen[$r->getName()])) {
                continue;
            }
            $seen[$r->getName()] = true;
            $entry = static::entry($r);
            if ($entry === null) {
                return null;
            }
            $names = array_merge($names, array_keys((array) $entry["options"]));
            foreach ((array) $entry["options"] as $name => $o) {
                if (isset($o["verifiedType"]) && !isset($types[$name])) {
                    $types[$name] = array($o["verifiedType"], isset($o["typeNote"]) ? $o["typeNote"] : null);
                }
            }
            $open = $open || !empty($entry["open"]);
            if ($r->getParentClass()) {
                $queue[] = $r->getParentClass();
            }
            foreach ($r->getTraits() as $trait) {
                $queue[] = $trait;
            }
        }
        return array(array_values(array_unique($names)), $open, $types);
    }

    /**
     * What each option of a class does, with its parents and traits (the class's own text first)
     *
     * @param string $class A widget class
     *
     * @return array option name => description (options without one are left out)
     */
    public static function descriptions($class)
    {
        if (!class_exists($class)) {
            return array();
        }
        $out = array();
        $queue = array(new \ReflectionClass($class));
        $seen = array();
        while ($queue) {
            $r = array_shift($queue);
            if (isset($seen[$r->getName()])) {
                continue;
            }
            $seen[$r->getName()] = true;
            $entry = static::entry($r);
            foreach ($entry !== null ? (array) $entry["options"] : array() as $name => $o) {
                if (!isset($out[$name]) && isset($o["description"]) && is_string($o["description"]) && $o["description"] !== "") {
                    $out[$name] = $o["description"];
                }
            }
            if ($r->getParentClass()) {
                $queue[] = $r->getParentClass();
            }
            foreach ($r->getTraits() as $trait) {
                $queue[] = $trait;
            }
        }
        return $out;
    }

    /**
     * A class's own entry in its package's koolreport-options.json
     */
    protected static function entry(\ReflectionClass $r)
    {
        $file = $r->getFileName();
        if ($file === false) {
            return null;
        }
        // The package directory: the nearest folder above the class file with a composer.json
        for ($dir = dirname($file); $dir !== dirname($dir) && !is_file("$dir/composer.json"); $dir = dirname($dir)) {
        }
        if (!isset(static::$files[$dir])) {
            static::$files[$dir] = false;
            if (is_file("$dir/koolreport-options.json")) {
                $data = json_decode(file_get_contents("$dir/koolreport-options.json"), true);
                if (isset($data["classes"]) && is_array($data["classes"])) {
                    static::$files[$dir] = array_change_key_case($data["classes"], CASE_LOWER);
                }
            }
        }
        $lower = strtolower($r->getName());
        return static::$files[$dir] !== false && isset(static::$files[$dir][$lower]) ? static::$files[$dir][$lower] : null;
    }
}
