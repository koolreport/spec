<?php
/**
 * A workbook (.xlsx) as another type of file: OpenDocument (.ods) or Excel 97-2003 (.xls). Neither has the charts. Ejected
 * reports carry a copy of the methods below, so they use nothing else of this package.
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 *
 * @internal Not part of the stable API: it may change in a 1.x release
 */

namespace koolreport\spec;

class ExcelAs
{
    /**
     * Rewrite an .xlsx file as "ods" or "xls"
     */
    public static function workbookAs($path, $type)
    {
        $book = \PhpOffice\PhpSpreadsheet\IOFactory::createReader("Xlsx")->load($path);
        $data = $book->getSheetByName("chart_data");   // koolreport/excel's own, hidden, for charts
        if ($data !== null && $book->getSheetCount() > 1) {
            $book->removeSheetByIndex($book->getIndex($data));
        }
        foreach ($type === "xls" ? $book->getAllSheets() : array() as $sheet) {
            if ($sheet->getHighestDataRow() > 65536 || \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn()) > 256) {
                throw new \Exception("The sheet \"" . $sheet->getTitle() . "\" is too big for an .xls file (65,536 rows, 256 columns): use .xlsx or .ods");
            }
        }
        \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($book, ucfirst($type))->save($path);
        if ($type === "ods") {   // PhpSpreadsheet leaves the number formats out: a date would be shown as 45322
            $zip = new \ZipArchive();
            $zip->open($path);
            $xml = $zip->getFromName("content.xml");
            $formats = "";
            foreach ($book->getCellXfCollection() as $i => $style) {
                $format = static::odsFormat("N$i", $style->getNumberFormat()->getFormatCode());
                if ($format !== "") {
                    $formats .= $format;
                    $xml = str_replace(" style:name=\"ce$i\"", " style:name=\"ce$i\" style:data-style-name=\"N$i\"", $xml);
                }
            }
            $zip->addFromString("content.xml", str_replace("<office:automatic-styles>", "<office:automatic-styles>$formats", $xml));
            $zip->close();
        }
        $book->disconnectWorksheets();
    }

    /**
     * An Excel number format, such as "$"#,##0.00 or yyyy-mm-dd, as an OpenDocument style; "" for none
     */
    protected static function odsFormat($name, $code)
    {
        if ($code === "General" || $code === "@") {
            return "";
        }
        preg_match_all('/"([^"]*)"|\\\\(.)|\[[^\]]*\]|[_*].|AM\/PM|[#0?][#0?,]*(?:\.[0#?]+)?|y+|m+|d+|h+|s+|./isu', $code, $tokens, PREG_SET_ORDER);
        $parts = "";
        $kind = "number";
        $last = "";
        foreach ($tokens as $i => $token) {
            $t = strtolower($token[0]);
            $long = strlen($t) > 1 ? " number:style=\"long\"" : "";
            if ($t === ";") {   // how negative numbers look: the same with a minus
                break;
            } elseif ($t[0] === "[" || $t[0] === "_" || $t[0] === "*") {
                continue;
            } elseif (isset($token[1])) {
                $text = isset($token[2]) ? $token[2] : $token[1];
                $parts .= $text === "" ? "" : "<number:text>" . htmlspecialchars($text, ENT_XML1) . "</number:text>";
                continue;
            } elseif (strpos("#0?", $t[0]) !== false) {
                $digits = explode(".", $t . ".");
                $parts .= "<number:number number:decimal-places=\"" . strlen($digits[1]) . "\" number:min-decimal-places=\"" . substr_count($digits[1], "0")
                    . "\" number:min-integer-digits=\"" . substr_count($digits[0], "0") . "\"" . (strpos($digits[0], ",") ? " number:grouping=\"true\"" : "") . "/>";
                continue;
            } elseif ($t === "am/pm") {
                $parts .= "<number:am-pm/>";
            } elseif ($t[0] === "y") {
                $parts .= "<number:year" . (strlen($t) > 2 ? $long : "") . "/>";
            } elseif ($t[0] === "m") {
                $next = isset($tokens[$i + 2][0]) ? strtolower($tokens[$i + 2][0][0]) : "";
                $parts .= $last === "h" || $next === "s" ? "<number:minutes$long/>"
                    : "<number:month" . (strlen($t) === 2 || strlen($t) > 3 ? $long : "") . (strlen($t) > 2 ? " number:textual=\"true\"" : "") . "/>";
            } elseif ($t[0] === "d") {
                $parts .= strlen($t) > 2 ? "<number:day-of-week" . (strlen($t) > 3 ? $long : "") . "/>" : "<number:day$long/>";
            } elseif ($t[0] === "h" || $t[0] === "s") {
                $parts .= ($t[0] === "h" ? "<number:hours" : "<number:seconds") . "$long/>";
            } else {
                $kind = $t === "%" && $kind === "number" ? "percentage" : $kind;
                $parts .= "<number:text>" . htmlspecialchars($token[0], ENT_XML1) . "</number:text>";
                continue;
            }
            $kind = "date";
            $last = $t[0];
        }
        return $parts === "" ? "" : "<number:$kind-style style:name=\"$name\">$parts</number:$kind-style>";
    }
}
