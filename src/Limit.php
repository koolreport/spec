<?php
/**
 * A guard in a spec report's pipeline: it counts the rows going by and checks the time since the report started,
 * and stops the run with a LimitException when either goes over the "limits" option (on by default in strict mode).
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolreport.com
 *
 * @internal Not part of the stable API: the "limits" option is
 */

namespace koolreport\spec;

class Limit extends \koolreport\core\Process
{
    /** The rows seen so far */
    public $rows = 0;
    protected $path;
    protected $what;
    protected $maxRows;
    protected $seconds;
    protected $started;

    /**
     * @param string     $path    Where it is in the spec ("data.orders")
     * @param string     $what    What the rows are, in words ("reads", "the join makes", "holds")
     * @param int|null   $maxRows The most rows, or null for no row limit
     * @param float|null $seconds The most seconds since $started, or null for no time limit
     * @param float      $started microtime(true) when the report started
     */
    public function __construct($path, $what, $maxRows, $seconds, $started)
    {
        parent::__construct();
        $this->path = $path;
        $this->what = $what;
        $this->maxRows = $maxRows;
        $this->seconds = $seconds;
        $this->started = $started;
    }

    protected function onInput($data)
    {
        $this->rows++;
        if ($this->maxRows !== null && $this->rows > $this->maxRows) {
            throw new LimitException(array(array("path" => $this->path, "message" => sprintf(
                "%s more than %s rows, the limit for this report: filter the rows in the dataset, or raise \"limits\" in PHP",
                $this->what, number_format($this->maxRows)))));
        }
        // the clock: on every row would cost little, but every 256th is enough
        if ($this->seconds !== null && ($this->rows & 255) === 1 && microtime(true) - $this->started > $this->seconds) {
            throw new LimitException(array(array("path" => $this->path, "message" => sprintf(
                "the report ran longer than %s seconds, the limit for this report: filter the rows in the dataset, or raise \"limits\" in PHP",
                $this->seconds + 0))));
        }
        $this->next($data);
    }
}
