<?php
/**
 * A pass-through process that counts the rows flowing through it. With the "explain" option,
 * SpecReport puts one after a data store's source and after each of its steps, so the report can
 * show how many rows each stage produced.
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 */

namespace koolreport\spec;

class Counter extends \koolreport\core\Process
{
    public $rows = 0;

    protected function onInput($data)
    {
        $this->rows++;
        $this->next($data);
    }
}
