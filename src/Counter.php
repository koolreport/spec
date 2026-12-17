<?php
/**
 * A pass-through process that counts the rows flowing through it and keeps the columns it sees and the first
 * rows. With the "explain" option, SpecReport puts one after a data store's source and after each of its steps,
 * so the report can show how many rows each stage produced, and Catalog the columns after each stage.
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
class Counter extends \koolreport\core\Process
{
    public $rows = 0;
    /** The first rows (at most SAMPLE) */
    public $sample = array();
    /** The meta data received: its "columns" name => settings ("type", "label", ...) */
    public $meta = array();

    const SAMPLE = 5;

    protected function onMetaReceived($metaData)
    {
        $this->meta = is_array($metaData) ? $metaData : array();
        return $metaData;
    }

    protected function onInput($data)
    {
        $this->rows++;
        if (count($this->sample) < static::SAMPLE) {
            $this->sample[] = $data;
        }
        $this->next($data);
    }

    /**
     * The columns at this stage: those of the first row (else those the meta data names), each with its type and
     * label from the meta data when it has them
     *
     * @return array list of array("name", "type", "label" (or null))
     */
    public function columns()
    {
        $meta = isset($this->meta["columns"]) && is_array($this->meta["columns"]) ? $this->meta["columns"] : array();
        $names = $this->sample ? array_keys($this->sample[0]) : array_keys($meta);
        $out = array();
        foreach ($names as $name) {
            $m = isset($meta[$name]) && is_array($meta[$name]) ? $meta[$name] : array();
            $type = isset($m["type"]) && $m["type"] !== "unknown" ? $m["type"] : null;
            if ($type === null && $this->sample) {
                $v = $this->sample[0][$name];
                $type = is_int($v) || is_float($v) || (is_string($v) && is_numeric($v)) ? "number" : "string";
            }
            $out[] = array("name" => (string)$name, "type" => $type === null ? "string" : $type,
                "label" => isset($m["label"]) && is_string($m["label"]) ? $m["label"] : null);
        }
        return $out;
    }
}
