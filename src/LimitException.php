<?php
/**
 * A spec report stopped because it went over its "limits" (rows or seconds): see the "limits" option
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolreport.com
 */

namespace koolreport\spec;

class LimitException extends SpecException
{
    /**
     * @param array $errors List of array("path" => ..., "message" => ...)
     */
    public function __construct($errors)
    {
        parent::__construct($errors);
        $this->message = "Report stopped:" . substr($this->message, strlen("Invalid report spec:"));
    }
}
