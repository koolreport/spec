<?php
/**
 * How a report changes on paper: the settings its widgets print with, the paper, the page's style, the header and
 * footer line. The runtime's print page (SpecPrint.view.php) and the ejected one use the same methods.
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

class PrintMode
{
    /** What {name} in a header or footer is replaced with, besides the report's params */
    const TOKENS = array("page", "pages", "date");

    /** Paper sizes in mm, portrait */
    const SIZES = array("A3" => array(297, 420), "A4" => array(210, 297), "A5" => array(148, 210),
        "Letter" => array(215.9, 279.4), "Legal" => array(215.9, 355.6));

    /** Widgets that are plain HTML: they print with an engine that runs no JavaScript, and may run over pages */
    const TABLES = array("koolreport\\widgets\\koolphp\\Table", "koolreport\\datagrid\\DataTables", "koolreport\\pivot\\widgets\\PivotTable");

    /**
     * The paper of an export, every key filled in
     *
     * @param array $print The export (Exports::get())
     *
     * @return array array("paper", "orientation", "margin" (mm), "width", "height" (mm, as turned), "header", "footer" (text or null))
     */
    public static function paper($print = array())
    {
        $paper = isset($print["paper"]) ? $print["paper"] : "A4";
        $orientation = isset($print["orientation"]) ? $print["orientation"] : "portrait";
        $size = static::SIZES[$paper];
        $units = array("cm" => 10, "mm" => 1, "in" => 25.4);
        $margin = isset($print["margin"]) ? $print["margin"] : "1cm";
        return array(
            "paper" => $paper,
            "orientation" => $orientation,
            "margin" => (float)$margin * $units[substr($margin, -2)],
            "width" => $size[$orientation === "landscape" ? 1 : 0],
            "height" => $size[$orientation === "landscape" ? 0 : 1],
            "header" => isset($print["header"]) && $print["header"] !== "" ? $print["header"] : null,
            "footer" => isset($print["footer"]) && $print["footer"] !== "" ? $print["footer"] : null,
        );
    }

    /**
     * What is on paper: the export's own layout, else the page's
     *
     * @param array       $spec The spec
     * @param string|null $name The export; null: one that follows the page
     *
     * @return array list of layout nodes
     */
    public static function layout($spec, $name = null)
    {
        $export = Exports::get($spec, $name);
        if (isset($export["layout"])) {
            return is_array($export["layout"]) ? $export["layout"] : array();
        }
        return static::page($spec);
    }

    /**
     * The page's layout for paper: where the page has its form, paper says what was chosen ("Year: 2026"), or a figure
     * would be printed without the year it is of. The other nodes keep their keys.
     */
    protected static function page($spec)
    {
        $layout = isset($spec["layout"]) && is_array($spec["layout"]) ? $spec["layout"] : array();
        $params = isset($spec["params"]) && is_array($spec["params"]) ? $spec["params"] : array();
        $chosen = function ($names) use ($params) {
            $texts = array();
            foreach (array_filter((array)$names, "is_scalar") as $name) {
                if (isset($params[$name])) {
                    $texts[] = (isset($params[$name]["label"]) && is_string($params[$name]["label"]) ? $params[$name]["label"] : $name) . ": {" . $name . "}";
                }
            }
            return implode(" \u{00B7} ", $texts);
        };
        $placed = false;
        $put = function ($node) use ($chosen, &$placed) {
            if (!is_array($node) || !array_key_exists("form", $node)) {
                return $node;
            }
            $placed = true;
            $text = $chosen($node["form"]);
            return $text === "" ? $node : array_diff_key($node, array("form" => 1, "submit" => 1)) + array("text" => $text);
        };
        foreach ($layout as $i => $node) {
            $layout[$i] = $put($node);
            if (is_array($node) && isset($node["row"]) && is_array($node["row"])) {
                $layout[$i]["row"] = array_map($put, $node["row"]);
            }
        }
        // no form in the layout: the page shows one at its top, with every labelled input
        $text = $placed ? "" : $chosen(array_keys(array_filter($params, function ($def) { return isset($def["label"]); })));
        return $text === "" ? $layout : array("chosen" => array("text" => $text)) + $layout;
    }

    /**
     * The page on paper as a layout of an export's own: what prints, without ids (they are unique in a spec) and what
     * only the screen has. It prints what the page does.
     *
     * @param array $spec The spec
     *
     * @return array array("layout" => list of nodes); empty when nothing on the page prints
     */
    public static function draft($spec)
    {
        $layout = array();
        $copy = function ($node) {
            return array_diff_key($node, array("id" => 1, "only" => 1, "drill" => 1));
        };
        foreach (static::page($spec) as $node) {
            if (!static::onPaper($node, "chrome")) {
                continue;
            }
            $draft = $copy($node);
            if (isset($node["row"])) {
                $prints = function ($child) { return static::onPaper($child, "chrome"); };
                $row = array_values(array_filter($node["row"], $prints));
                if (!$row) {
                    continue;
                }
                $draft["row"] = array_map($copy, $row);
                if (count($row) < count($node["row"])) {
                    // the others share the width of those left out, in whole twelfths
                    $end = 0;
                    $used = 0;
                    foreach (static::cells($node["row"], $prints) as $j => $cell) {
                        $end += $cell[0] * 12 / 100;
                        $draft["row"][$j]["span"] = max(1, (int)round($end) - $used);
                        $used += $draft["row"][$j]["span"];
                    }
                }
            }
            $layout[] = $draft;
        }
        return array("layout" => $layout);
    }

    /**
     * The widgets of the page whose data an export with its own layout shows nowhere, as nodes to add to it
     *
     * @param array  $spec The spec
     * @param string $name The export
     *
     * @return array list of nodes
     */
    public static function missing($spec, $name)
    {
        $used = array_column(Registry::layoutNodes(static::layout($spec, $name)), "data");
        return array_values(array_filter(Registry::layoutNodes(static::draft($spec)["layout"]), function ($node) use ($used) {
            return isset($node["widget"], $node["data"]) && !in_array($node["data"], $used, true);
        }));
    }

    /**
     * Whether an engine draws a widget. mPDF runs no JavaScript, so no charts; PhantomJS is a 2016 browser that
     * ApexCharts no longer runs in.
     *
     * @param string $engine An engine of Pdf::ENGINES
     * @param string $class  The widget's class
     *
     * @return bool
     */
    public static function draws($engine, $class)
    {
        if ($engine === "mpdf") {
            return in_array($class, static::TABLES, true) || $class === "koolreport\\widgets\\koolphp\\Card";
        }
        return $engine !== "phantomjs" || strpos((string)$class, "koolreport\\apexcharts\\") !== 0;
    }

    /**
     * Whether a node belongs on paper: not a form (page() puts what was chosen there) or links, not for the screen only, and drawn by the engine
     *
     * @param array  $node   A layout node (or row)
     * @param string $engine An engine of Pdf::ENGINES
     *
     * @return bool
     */
    public static function onPaper($node, $engine)
    {
        foreach (array("form", "export", "breadcrumb") as $key) {
            if (array_key_exists($key, $node)) {
                return false;
            }
        }
        return (!isset($node["only"]) || $node["only"] === "print")
            && (!isset($node["widget"]) || static::draws($engine, Registry::widgetClass($node["widget"])));
    }

    /**
     * The cells of a row that print, sharing the width of those that do not
     *
     * @param array    $row    The row's nodes
     * @param callable $prints Whether a node prints
     *
     * @return array list of array(width in percent, node)
     */
    public static function cells($row, $prints)
    {
        $spans = Registry::rowSpans($row);
        $cells = array();
        foreach (array_values($row) as $j => $node) {
            if (call_user_func($prints, $node)) {
                $cells[] = array($spans[$j], $node);
            }
        }
        $total = count($cells) === count($row) ? 12 : array_sum(array_column($cells, 0));
        foreach ($cells as $j => $cell) {
            $cells[$j][0] = round($cell[0] * 100 / $total, 2);
        }
        return $cells;
    }

    /**
     * The opening tag of a cell of cells()
     */
    public static function cellTag($cell)
    {
        $card = isset($cell[1]["widget"]) && Registry::widgetClass($cell[1]["widget"]) === "koolreport\\widgets\\koolphp\\Card";
        return "<td class=\"print-cell" . ($card ? " print-card" : "") . "\" style=\"width:" . $cell[0] . "%\">";
    }

    /**
     * The class of the box around a node: a table may run over pages; a chart or a card stays whole
     */
    public static function itemClass($node)
    {
        return "print-item" . (!empty($node["pageBreak"]) ? " print-page" : "")
            . (isset($node["widget"]) && !in_array(Registry::widgetClass($node["widget"]), static::TABLES, true) ? " print-whole" : "");
    }

    /**
     * A widget's settings on paper: every row, no paging or tools, charts drawn at once (an engine takes its picture
     * while a chart is still growing), nothing to click
     *
     * @param string $class    The widget's class
     * @param array  $settings Its settings
     *
     * @return array
     */
    public static function settings($class, $settings)
    {
        unset($settings["clientEvents"]);
        $options = isset($settings["options"]) && is_array($settings["options"]) ? $settings["options"] : array();
        $given = $options;
        if ($class === "koolreport\\widgets\\koolphp\\Table" || strpos($class, "koolreport\\pivot\\") === 0) {
            unset($settings["paging"]);
        } elseif ($class === "koolreport\\datagrid\\DataTables") {
            foreach (array("dom", "layout", "buttons", "lengthMenu", "scrollX", "scrollY", "scrollCollapse", "scroller", "responsive", "select") as $key) {
                unset($options[$key]);
            }
            $options = array_merge($options, array("paging" => false, "searching" => false, "info" => false));
            if (isset($settings["plugins"]) && is_array($settings["plugins"])) {
                $settings["plugins"] = array_values(array_intersect($settings["plugins"], array("RowGroup", "RowsGroup")));
            }
        } elseif (strpos($class, "koolreport\\widgets\\google\\") === 0) {
            unset($options["animation"]);
        } elseif (strpos($class, "koolreport\\chartjs\\") === 0) {
            $options["animation"] = false;
        } elseif (strpos($class, "koolreport\\echarts\\") === 0) {
            $options["animation"] = false;
            unset($options["toolbox"]);
        } elseif (strpos($class, "koolreport\\apexcharts\\") === 0) {
            $chart = isset($options["chart"]) && is_array($options["chart"]) ? $options["chart"] : array();
            $options["chart"] = array_merge($chart, array("animations" => array("enabled" => false), "toolbar" => array("show" => false)));
        } elseif (strpos($class, "koolreport\\d3\\") === 0) {
            $options["transition"] = array("duration" => 0);
        }
        if ($options) {
            $settings["options"] = $options;
        } elseif ($given) {
            unset($settings["options"]);
        }
        return $settings;
    }

    /** Keeps the page's height on <html> while its charts are drawn, for Chrome's first run (see Pdf) */
    const HEIGHT_SCRIPT = "<script>setInterval(function () { document.documentElement.setAttribute('data-height', Math.ceil(document.body.getBoundingClientRect().height)); }, 100);</script>";

    /** A page with more in its <head> */
    public static function withHead($html, $more)
    {
        $at = strpos($html, "</head>");
        return substr($html, 0, $at) . $more . substr($html, $at);
    }

    /**
     * What a picture of the print page adds to its style: the sheet's width and margin, as one long page
     *
     * @param array  $paper  paper()
     * @param string $engine The engine
     *
     * @return string CSS
     */
    public static function imageCss($paper, $engine)
    {
        list($width, $margin) = static::imageSize($paper, $engine);
        return "html, body { background: #fff; } body { box-sizing: border-box; width: {$width}px; margin: 0; padding: {$margin}px; }";
    }

    /** The width and margin of that picture in pixels of the page (PhantomJS: 144 to the inch, see css()) */
    public static function imageSize($paper, $engine)
    {
        $inch = $engine === "phantomjs" ? 144 : 96;
        return array((int)round($paper["width"] / 25.4 * $inch), (int)round($paper["margin"] / 25.4 * $inch));
    }

    /**
     * The style of the print page. No CSS grid: PhantomJS and mPDF have none, so rows are tables.
     *
     * @param array $paper       paper()
     * @param array $marginBoxes With Chrome: "header" and "footer" as CSS content values, which it prints itself
     *
     * @param string $engine      The engine
     *
     * @return string CSS
     */
    public static function css($paper, $marginBoxes = array(), $engine = "chrome")
    {
        // PhantomJS loads the page in a window of 400 pixels: charts measure the paper's width instead. It prints two
        // pixels to the point, so text is set a third larger to come out the size it has in the other engines.
        $phantom = $engine !== "phantomjs" ? "" : "@media screen { body { width: " . (int)round(($paper["width"] - 2 * $paper["margin"]) / 25.4 * 144) . "px; } }\n"
            . "body { font-size: 13pt; } h1 { font-size: 24pt; } h2 { font-size: 17pt; } .card-value { font-size: 24pt; }\n";
        $boxes = "";
        foreach (array("header" => "@top-center", "footer" => "@bottom-center") as $key => $box) {
            if (isset($marginBoxes[$key])) {
                $boxes .= " $box { content: " . $marginBoxes[$key] . "; font: 9pt Helvetica, Arial, sans-serif; color: #555; }";
            }
        }
        // mPDF takes the paper from its own settings (an @page rule would cancel its header and footer), and inside a
        // table's cells it reads only plain tag and class rules and draws no boxes
        $mpdf = $engine !== "mpdf" ? "" : "table { width: 100%; border-collapse: collapse; } td, th { padding: 3pt 5pt; border-bottom: 1px solid #ccc; text-align: left; vertical-align: top; }\n"
            . "th { border-bottom: 2px solid #555; } .print-cell { border: 0; padding: 0 6pt 6pt 0; } .print-card { border: 1px solid #ccc; padding: 8pt; } .koolphp-card { border: 0; padding: 0; }\n";
        return ($engine === "mpdf" ? "" : "@page { size: {$paper["width"]}mm {$paper["height"]}mm; margin: {$paper["margin"]}mm;$boxes }\n")
            . "body { margin: 0; font-family: Helvetica, Arial, sans-serif; font-size: 10pt; color: #222; background: #fff; }\n"
            . "h1 { font-size: 18pt; margin: 0 0 12pt; } h2 { font-size: 13pt; margin: 12pt 0 6pt; page-break-after: avoid; }\n"
            . ".print-row { width: 100%; table-layout: fixed; border-collapse: collapse; } .print-row > tbody > tr > td, .print-cell { vertical-align: top; padding: 0 6pt 0 0; }\n"
            . ".print-item, .print-row { margin-bottom: 10pt; } h2 { margin-bottom: 0; } .print-cell .print-item { margin-bottom: 0; } .print-whole { page-break-inside: avoid; } .print-page { page-break-before: always; }\n"
            . ".print-item table.table, .print-item table.dataTable, .pivot-table { width: 100%; border-collapse: collapse; }\n"
            . ".print-item table.table th, .print-item table.table td, .print-item table.dataTable th, .print-item table.dataTable td, .pivot-table td, .pivot-table th"
            . " { padding: 3pt 5pt; border-bottom: 1px solid #ccc; text-align: left; vertical-align: top; }\n"
            . ".print-item table.table th, .print-item table.dataTable th { border-bottom: 2px solid #555; }\n"
            . "tr { page-break-inside: avoid; } .print-row > tbody > tr, .print-row-line { page-break-inside: auto; } thead { display: table-header-group; } tfoot { display: table-row-group; font-weight: bold; }\n"
            . ".koolphp-card { border: 1px solid #ccc; padding: 8pt; } .card-value { font-size: 18pt; font-weight: bold; } .card-title { color: #555; }\n"
            . "table.dataTable thead th:before, table.dataTable thead th:after, .dt-column-order, .pivot-exp-col, .pivot-collapse, .fa-minus-square-o, .fa-plus-square-o { display: none !important; }\n"
            . "table.dataTable thead th { background-image: none !important; }\n" . $phantom . $mpdf;
    }

    /**
     * The print page as mPDF can read it: no scripts (it runs none), and without a PivotTable's hidden chart row, whose
     * 9999 columns it would lay out one by one (220 MB)
     *
     * @param string $html The page
     *
     * @return string
     */
    public static function forMpdf($html)
    {
        return preg_replace(array('~<script\b.*?</script>~is', '~<tr class=.pivot-chart.*?</tr>~is'), "", $html);
    }

    /**
     * A header or footer line for an engine: the text escaped, its tokens as that engine writes them
     *
     * @param string $text   The line, params already filled in where they are not tokens (see split())
     * @param array  $parts  Token => what the engine writes for it
     * @param callable $escape Escapes the text between the tokens
     *
     * @return string
     */
    public static function line($text, $parts, $escape)
    {
        $out = "";
        foreach (preg_split('/(\{(?:' . implode("|", static::TOKENS) . ')\})/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $piece) {
            $out .= $i % 2 ? $parts[substr($piece, 1, -1)] : call_user_func($escape, $piece);
        }
        return $out;
    }

    /**
     * Text as a CSS string: every character that is not a letter, digit or space as its code, so a value from the
     * URL can end neither the string nor the style block
     *
     * @param string $text The text
     *
     * @return string With its quotes
     */
    public static function cssString($text)
    {
        return "\"" . preg_replace_callback('/[^A-Za-z0-9 ]/u', function ($m) {
            $bytes = unpack("N", mb_convert_encoding($m[0], "UTF-32BE", "UTF-8"));
            return "\\" . dechex($bytes[1]) . " ";
        }, mb_convert_encoding($text, "UTF-8", "UTF-8")) . "\"";
    }
}
