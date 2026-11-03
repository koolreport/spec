<?php
/**
 * Thrown when a report spec is not valid. getErrors() lists every problem found, each with the
 * path in the spec where it is (e.g. "data.sales.steps[2].group").
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 */

namespace koolreport\spec;

class SpecException extends \InvalidArgumentException
{
    protected $errors = array();

    /**
     * @param string|array $errors One message, or a list of array("path" => ..., "message" => ...)
     */
    public function __construct($errors)
    {
        if (is_string($errors)) {
            $errors = array(array("path" => "", "message" => $errors));
        }
        $this->errors = $errors;
        $lines = array();
        foreach ($errors as $e) {
            $lines[] = ($e["path"] !== "" ? $e["path"] . ": " : "") . $e["message"];
        }
        parent::__construct("Invalid report spec:\n- " . implode("\n- ", $lines));
    }

    /**
     * @return array List of array("path" => ..., "message" => ...)
     */
    public function getErrors()
    {
        return $this->errors;
    }
}
