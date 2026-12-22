<?php
/**
 * The files a report can be downloaded as: the spec's "exports", name => {"type": "pdf" | "png" | "jpg" | "xlsx" | "ods" | "xls" | "csv" |
 * "json", ...}. A PDF, picture or workbook follows the page or, with "layout" or "sheets", has its own content; a data file (csv,
 * json) is the rows of one data store. An export node links to them
 * by name; the runtime (SpecReport::exportFile()) and the Ejector make them.
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 *
 * @internal Not part of the stable API (SpecReport::exportFile() is): it may change in a 1.x release
 */

namespace koolreport\spec;

class Exports
{
    /**
     * @param array $spec The spec
     *
     * @return array name => export
     */
    public static function all($spec)
    {
        return isset($spec["exports"]) && is_array($spec["exports"]) ? array_filter($spec["exports"], "is_array") : array();
    }

    /**
     * One export; without a name, what one is that says nothing of its own: it follows the page
     *
     * @param array       $spec The spec
     * @param string|null $name Its name in "exports"
     *
     * @return array
     * @throws SpecException When the spec has no such export
     */
    public static function get($spec, $name)
    {
        if ($name === null) {
            return array();
        }
        $all = static::all($spec);
        if (!isset($all[$name])) {
            throw new SpecException("The spec has no export \"$name\"" . ($all ? "; it has: " . implode(", ", array_keys($all)) : " (it has no \"exports\")"));
        }
        return $all[$name];
    }

    /** Whether an export is a PDF or a picture: made from the print page */
    public static function onPaper($export)
    {
        return isset($export["type"]) && in_array($export["type"], Pdf::FORMATS, true);
    }

    /** Whether an export is a workbook */
    public static function isBook($export)
    {
        return isset($export["type"]) && isset(Excel::TYPES[$export["type"]]);
    }

    /** Whether an export is the rows of a data store */
    public static function isData($export)
    {
        return isset($export["type"]) && isset(DataFile::TYPES[$export["type"]]);
    }

    /** The media type of an export's file */
    public static function mediaType($type)
    {
        $types = Pdf::TYPES + Excel::TYPES + DataFile::TYPES;
        return $types[$type];
    }

    /**
     * The columns a data file says it has
     *
     * @param array $export The export
     *
     * @return array|null key => label; null: those the data is shown with
     */
    public static function columns($export)
    {
        if (!isset($export["columns"])) {
            return null;
        }
        $columns = array();
        foreach ($export["columns"] as $key => $settings) {
            $columns[is_int($key) && is_string($settings) ? $settings : $key] = isset($settings["label"]) && is_array($settings) ? $settings["label"] : (is_int($key) && is_string($settings) ? $settings : (string)$key);
        }
        return $columns;
    }

    /**
     * The layouts in a spec: the page's, and those of the exports that have their own
     *
     * @param array $spec The spec
     *
     * @return array path ("layout", "exports.pdf-1.layout") => layout, as written
     */
    public static function layouts($spec)
    {
        $layouts = array("layout" => isset($spec["layout"]) ? $spec["layout"] : null);
        foreach (static::all($spec) as $name => $export) {
            if (isset($export["layout"])) {
                $layouts["exports.$name.layout"] = $export["layout"];
            }
        }
        return $layouts;
    }

    /**
     * The sheets of the exports that have their own
     *
     * @param array $spec The spec
     *
     * @return array path ("exports.excel-1.sheets[0]") => sheet, as written
     */
    public static function sheets($spec)
    {
        $sheets = array();
        foreach (static::all($spec) as $name => $export) {
            foreach (isset($export["sheets"]) && is_array($export["sheets"]) ? $export["sheets"] : array() as $i => $sheet) {
                $sheets["exports.$name.sheets[$i]"] = $sheet;
            }
        }
        return $sheets;
    }

    /**
     * The exports the page links to
     *
     * @param array $nodes Registry::layoutNodes()
     *
     * @return array list of names
     */
    public static function linked($nodes)
    {
        $names = array();
        foreach ($nodes as $node) {
            if (isset($node["export"]) && !isset($node["data"])) {
                $names = array_merge($names, (array)$node["export"]);
            }
        }
        return array_values(array_unique($names));
    }

    /**
     * A download link's text: the node's "label", else "Download"; what tells it from the node's other links (the store, or
     * the export's title, or its name when another export makes the same type of file); the file type ("Download orders (CSV)")
     *
     * @param array       $spec  The spec
     * @param array       $node  The export node
     * @param string      $name  A format, or with no store the name of an export
     * @param string|null $store The data store
     *
     * @return string
     */
    public static function text($spec, $node, $name, $store)
    {
        $what = "";
        if ($store !== null) {
            $type = Vocabulary::EXPORT_FORMATS[$name];
            $what = !isset($node["label"]) && count((array)$node["data"]) > 1 ? $store : "";
        } else {
            $export = static::get($spec, $name);
            $type = Vocabulary::EXPORT_TYPES[$export["type"]];
            if (!isset($node["label"]) || count((array)$node["export"]) > 1) {
                $same = array_keys(array_column(array_values(static::all($spec)), "type"), $export["type"], true);
                $what = isset($export["title"]) && $export["title"] !== "" ? $export["title"] : (count($same) > 1 ? $name : "");
            }
        }
        return (isset($node["label"]) ? $node["label"] : "Download") . ($what === "" ? "" : " $what") . " ($type)";
    }

    /**
     * The name of an export's file, without day and extension: the report's title and the export's
     *
     * @param array  $export The export
     * @param string $title  The report's title, its inputs filled in
     *
     * @return string
     */
    public static function fileName($export, $title)
    {
        return SpecReport::fileName($title . (isset($export["title"]) ? " " . $export["title"] : ""));
    }

    /**
     * The names of the exports in ejected code: "pdf-1" is Pdf1 (SalesReportPdf1.view.php, makePdf1()), no two alike
     *
     * @param array $spec The spec
     *
     * @return array name => name in code
     */
    public static function codeNames($spec)
    {
        $names = array();
        $used = array();
        foreach (array_keys(static::all($spec)) as $name) {
            $code = $first = str_replace(" ", "", ucwords(preg_replace('/[^A-Za-z0-9]+/', " ", $name)));
            for ($i = 2; isset($used[strtolower($code)]); $i++) {
                $code = "{$first}_$i";
            }
            $used[strtolower($code)] = true;
            $names[$name] = $code;
        }
        return $names;
    }
}
