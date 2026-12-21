<?php
/**
 * What an editor or an assistant may build a spec from, and what each data store holds as the spec stands:
 *
 *   Catalog::datasets($options)       the datasets a spec may read (and, outside strict mode, the data sources),
 *                                     each with its label, description and columns
 *   Catalog::stores($spec, $options)  per data store, the columns, rows and first rows after its source and after
 *                                     each step (it runs the spec), so a form can offer the columns a step sees
 *
 * Columns are array("name", "type", "label" (or null)). A dataset's columns come from its "columns" setting in
 * PHP, else from running it once with its defaults; hidden columns are never listed (nor usable, see
 * SpecReport::datasetProcesses).
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 */

namespace koolreport\spec;

class Catalog
{
    /**
     * The datasets a spec may read; outside strict mode also the names of the data sources (never their settings)
     *
     * @param array $options The SpecReport options ("datasets", "dataSources", "strict", ...)
     * @param bool  $run     Run a dataset without a "columns" setting once, with its defaults, to list its columns
     *
     * @return array array("datasets" => list of array("name", "label", "description", "columns" (list, or null when
     *               unknown)), "sources" => list of names; empty in strict mode)
     */
    public static function datasets($options = array(), $run = true)
    {
        $options = (array)$options;
        $datasets = array();
        foreach (isset($options["datasets"]) && is_array($options["datasets"]) ? $options["datasets"] : array() as $name => $ds) {
            $columns = static::declaredColumns($ds);
            if ($columns === null && $run) {
                $columns = static::runColumns((string)$name, $options);
            }
            $datasets[] = array(
                "name" => (string)$name,
                "label" => isset($ds["label"]) && is_string($ds["label"]) ? $ds["label"] : (string)$name,
                "description" => isset($ds["description"]) && is_string($ds["description"]) ? $ds["description"] : null,
                "columns" => $columns,
            );
        }
        $sources = array();
        if (empty($options["strict"]) && isset($options["dataSources"]) && is_array($options["dataSources"])) {
            $sources = array_map("strval", array_keys($options["dataSources"]));
        }
        return array("datasets" => $datasets, "sources" => $sources);
    }

    /**
     * Per data store of a valid spec: its stages (the source, then each step) with the columns, row count and first
     * rows after each, as the spec runs with the given options (and their "params")
     *
     * @param array|string $spec    The spec
     * @param array        $options The SpecReport options
     *
     * @return array store => array("columns" => the columns at the end, "rows" => the row count at the end,
     *               "stages" => list of array("step" => null for the source, else the step's index, "name" => the
     *               step name, "id" => its id or null, "rows", "columns", "sample"))
     * @throws SpecException When the spec is not valid
     */
    public static function stores($spec, $options = array())
    {
        $report = new SpecReport($spec, array("explain" => true) + (array)$options);
        $report->run();
        $out = array();
        foreach ($report->lineage() as $store => $l) {
            $stages = array(array("step" => null, "name" => null, "id" => null, "rows" => $l["rows"],
                "columns" => $l["columns"], "sample" => $l["sample"]));
            foreach ($l["steps"] as $i => $s) {
                $stages[] = array("step" => $i, "name" => Registry::stepName($s["step"]),
                    "id" => isset($s["step"]["id"]) ? $s["step"]["id"] : null,
                    "rows" => $s["rows"], "columns" => $s["columns"], "sample" => $s["sample"]);
            }
            $last = end($stages);
            $out[$store] = array("columns" => $last["columns"], "rows" => $last["rows"], "stages" => $stages);
        }
        return $out;
    }

    /**
     * The columns a dataset's "columns" setting declares (hidden ones left out), or null when it has none
     *
     * @internal Not part of the stable API: it may change in a 1.x release
     */
    public static function declaredColumns($ds)
    {
        if (!isset($ds["columns"]) || !is_array($ds["columns"]) || !$ds["columns"]) {
            return null;
        }
        $out = array();
        foreach ($ds["columns"] as $name => $c) {
            $c = is_array($c) ? $c : array();
            if (empty($c["hidden"])) {
                $out[] = array("name" => (string)$name, "type" => isset($c["type"]) ? (string)$c["type"] : "string",
                    "label" => isset($c["label"]) && is_string($c["label"]) ? $c["label"] : null);
            }
        }
        return $out;
    }

    // The columns of a dataset run once with its defaults; null when it cannot run that way
    protected static function runColumns($name, $options)
    {
        $spec = array("data" => array("probe" => array("dataset" => $name)), "layout" => array(array("text" => $name)));
        try {
            $stores = static::stores($spec, array_diff_key($options, array("params" => 1)));
            return $stores["probe"]["columns"];
        } catch (\Exception $e) {
            return null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
