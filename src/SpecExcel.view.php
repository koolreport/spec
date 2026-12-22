<?php
/**
 * The report as a workbook, in the form koolreport/excel reads: a top-level <div> per sheet, a <div> per block in it.
 * What goes where is Excel::book(); the ejected view is the same page as code.
 */
use koolreport\spec\Excel;

$params = $this->getSpecParams();
$title = isset($this->getSpec()["title"]) ? $params->interpolate($this->getSpec()["title"]) : "";
$text = function ($at, $text, $style = null) {
    echo "<div $at>";
    \koolreport\excel\Text::create(array("text" => $text) + ($style === null ? array() : array("excelStyle" => $style)));
    echo "</div>\n";
};
?>
<html>
<head>
<meta charset="utf-8">
<meta name="title" content="<?php echo htmlspecialchars($title); ?>">
</head>
<body>
<?php
foreach (Excel::book($this->getSpec(), $this->excelName) as $sheet) {
    $blocks = array_values(array_filter($sheet["blocks"], function ($block) {
        return $this->visible($block["node"]) && ($block["kind"] !== "figures" || array_filter($block["node"]["figures"], array($this, "visible")));
    }));
    if (!$blocks) {
        continue;
    }
    echo "<div sheet-name=\"" . htmlspecialchars($sheet["name"]) . "\">\n";
    $sized = Excel::sizesColumns($sheet["blocks"]);
    $widths = array_fill(0, 50, array());
    $this->excelSheet();
    foreach ($blocks as $block) {
        $node = $block["node"];
        $place = $block["place"];
        $placed = function ($columns, $rows) use ($sheet, $block) {
            $from = $this->excelLast;
            $this->excelBlocks[] = array("sheet" => $sheet["name"], "path" => $block["path"], "kind" => $block["kind"],
                "range" => $this->excelLetters($from[0]) . $from[1] . ":" . $this->excelLetters($from[0] + $columns - 1) . ($from[1] + $rows - 1));
        };
        if ($block["kind"] === "text") {
            $width = isset($node["width"]) ? $node["width"] : Excel::TEXT_WIDTH;
            $text("range=\"" . $this->excelAt($place, $width, 1, true) . "\"", $params->interpolate($node["text"]), Excel::style($node));
            $placed($width, 1);
        } elseif ($block["kind"] === "inputs") {
            $this->excelAt($place, 2, count($node["inputs"]));
            list($column, $row) = $this->excelLast;
            $defs = $params->defs();
            foreach ($node["inputs"] as $i => $name) {
                $text("cell=\"" . $this->excelLetters($column) . ($row + $i) . "\"", isset($defs[$name]["label"]) ? $defs[$name]["label"] : $name);
                $text("cell=\"" . $this->excelLetters($column + 1) . ($row + $i) . "\"", $params->display($name));
            }
            $placed(2, count($node["inputs"]));
        } elseif ($block["kind"] === "figures") {
            $figures = array();
            foreach ($node["figures"] as $figure) {
                if (!$this->visible($figure)) {
                    continue;
                }
                $read = array();
                foreach (array("value", "baseValue") as $key) {
                    $v = isset($figure[$key]) ? $figure[$key] : null;
                    $read[$key] = isset($figure["data"]) && is_string($v) && !is_numeric($v) ? $this->dataStore($figure["data"])->get(0, $v) : $v;
                }
                list($value, $base) = array($read["value"], $read["baseValue"]);
                $figures[] = array(
                    "title" => Excel::text(isset($figure["title"]) ? $params->interpolate($figure["title"]) : (string)$figure["value"]),
                    "value" => $value,
                    "base" => $base,
                    "change" => is_numeric($value) && is_numeric($base) && $base != 0 ? ($value - $base) / $base : null,
                    "format" => Excel::numberCode(isset($figure["format"]) ? $figure["format"] : array()),
                );
            }
            $columns = array("title" => array("label" => "Figure", "type" => "unknown"), "value" => array("label" => "Value", "type" => "unknown"));
            if (array_filter(array_column($node["figures"], "baseValue"), "is_scalar")) {
                $columns += array("base" => array("label" => "Compared to", "type" => "unknown"), "change" => array("label" => "Change", "type" => "unknown"));
            }
            echo "<div cell=\"" . $this->excelAt($place, count($columns), count($figures) + 1) . "\">";
            \koolreport\excel\Table::create(array(
                "dataSource" => $figures,
                "columns" => $columns,
                "excelStyle" => array("cell" => function ($column, $value, $figure) {
                    return $column === "title" || !is_numeric($value) ? array() : array("formatCode" => $column === "change" ? "0.00%" : $figure["format"]);
                }),
            ) + ($sized ? array("columnAutoSize" => false) : array()));
            echo "</div>\n";
            $placed(count($columns), count($figures) + 1);
        } elseif ($block["kind"] === "table" || $block["kind"] === "pivot") {
            $store = $this->dataStore($block["store"]);
            $settings = $block["settings"];
            $meta = $store->meta();
            if ($block["kind"] === "pivot") {   // numbers, not their texts, in the format of their measure
                list($columns, $rows) = $this->excelPivotSize($store, $settings, $node["widget"] === "PivotMatrix");
                $settings["map"] = array("dataCell" => function ($value) {
                    return $value;
                });
                $settings["excelStyle"] = array("dataCell" => function ($value, $cell) use ($meta) {
                    return array("formatCode" => Excel::numberCode(isset($meta["columns"][$cell["fieldName"]]) ? $meta["columns"][$cell["fieldName"]] : array()));
                });
            } else {
                $settings["name"] = $block["name"];
                $columns = $block["columns"] !== null ? count($block["columns"]) : count(isset($meta["columns"]) ? $meta["columns"] : array());
                $rows = 1 + (isset($node["limit"]) ? min($node["limit"], $store->count()) : $store->count()) + (empty($node["showFooter"]) ? 0 : 1);
                $footers = $block["footers"];
                foreach ($footers as $key => $footer) {
                    $settings["columns"][$key]["footer"] = function ($store) use ($key, $footer) {
                        return $store->{$footer[0]}($key) ?: "0.0";   // the package leaves out a footer that is 0
                    };
                }
                if ($footers) {
                    $settings["excelStyle"]["footer"] = function ($key) use ($footers, $meta) {
                        return isset($footers[$key]) ? array("formatCode" => Excel::numberCode($footers[$key][1] + (isset($meta["columns"][$key]) ? $meta["columns"][$key] : array()))) : array();
                    };
                }
                $style = isset($node["header"]) ? Excel::style($node["header"]) : null;
                if ($style !== null) {
                    $settings["excelStyle"]["header"] = function () use ($style) {
                        return $style;
                    };
                }
            }
            $at = $this->excelAt($place, $columns, $rows);
            if ($sized) {   // done for the whole sheet, below
                $settings["columnAutoSize"] = false;
                foreach (isset($settings["columns"]) ? array_keys($settings["columns"]) : array() as $i => $key) {
                    if (isset($settings["columns"][$key]["width"])) {
                        $widths[$this->excelLast[0] - 1 + $i] = array("width" => $settings["columns"][$key]["width"]);
                        unset($settings["columns"][$key]["width"]);
                    }
                }
            }
            // a sorted table works on a copy: the charts keep the order of the data, as on the page
            $settings["dataSource"] = isset($settings["sorting"]) ? clone $store : $store;
            $table = "\\koolreport\\excel\\" . $node["widget"];
            echo "<div cell=\"$at\">";
            $table::create($settings);
            echo "</div>\n";
            $placed($columns, $rows);
        } else {
            $store = $this->dataStore($block["store"]);
            $width = isset($node["width"]) ? $node["width"] : Excel::CHART_WIDTH;
            $height = isset($node["height"]) ? $node["height"] : Excel::CHART_HEIGHT;
            $at = $this->excelAt($place, $width, $height, true);
            if (!$store->count()) {
                continue;   // nothing to draw: its place stays empty
            }
            $type = "\\koolreport\\excel\\" . $block["type"];
            echo "<div range=\"$at\">";
            $type::create(($block["own"] !== null ? array("excelDataSource" => $block["own"]) : array("dataSource" => $store) + ($block["columns"] === null ? array() : array("columns" => $block["columns"])))
                + array("title" => isset($node["title"]) ? $params->interpolate($node["title"]) : "") + Excel::chartSettings($block));
            echo "</div>\n";
            $placed($width, $height);
        }
    }
    if ($sized) {
        echo "<div>";
        \koolreport\excel\Table::create(Excel::PIVOT_WIDTHS + array("columns" => $widths));
        echo "</div>\n";
    }
    echo "</div>\n";
}
?>
</body>
</html>
