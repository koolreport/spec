<?php
/**
 * View of every SpecReport: the spec's title and layout, in order. Headings and texts are
 * escaped, with {param} replaced by the param's value; widgets are created from their layout
 * nodes, each followed, with the "explain" option, by its "how was this computed?" panel.
 * After the title: "about" (folded), notices for params given invalid values, then the
 * input form.
 */
use koolreport\spec\Registry;

$spec = $this->getSpec();
$params = $this->getSpecParams();
if (isset($spec["title"])) {
    echo "<h1>" . htmlspecialchars($params->interpolate($spec["title"])) . "</h1>\n";
}
if (isset($spec["about"])) {
    echo \koolreport\spec\SpecReport::aboutHtml($spec["about"]);
}
if (!empty($this->specOptions["explain"])) {
    // Developer mode: what the report does, from the spec itself
    echo "<details class=\"koolreport-spec-explain-block\"><summary>How this report works</summary>"
        . \koolreport\spec\Explainer::html((new \koolreport\spec\Explainer($spec))->sections()) . "</details>\n";
}
foreach ($params->notices() as $notice) {
    echo "<p class=\"koolreport-spec-notice\">" . htmlspecialchars($notice) . "</p>\n";
}
// The input form: where a {"form": [...]} node puts it, else at the top with every labelled param
$nodes = Registry::layoutNodes($spec["layout"]);
$placed = false;
$drills = false;
foreach ($nodes as $node) {
    $placed = $placed || array_key_exists("form", $node);
    $drills = $drills || isset($node["drill"]);
}
if (!$placed) {
    echo $this->formHtml();
}
if ($drills) {
    echo \koolreport\spec\SpecReport::drillScript();
}
foreach ($spec["layout"] as $node) {
    if (isset($node["row"])) {
        echo \koolreport\spec\SpecReport::rowStyle();
        break;
    }
}
$show = function ($node) use ($params) {
    if (isset($node["extension"])) {
        echo $this->extensionHtml($node);
    } elseif (isset($node["export"])) {
        echo $this->exportHtml($node);
    } elseif (isset($node["breadcrumb"])) {
        echo $this->breadcrumbHtml($node);
    } elseif (array_key_exists("form", $node)) {
        echo $this->formHtml($node["form"], isset($node["submit"]) ? $node["submit"] : "Apply");
    } elseif (isset($node["heading"])) {
        echo "<h2>" . htmlspecialchars($params->interpolate($node["heading"])) . "</h2>\n";
    } elseif (isset($node["text"])) {
        echo "<p>" . htmlspecialchars($params->interpolate($node["text"])) . "</p>\n";
    } else {
        $class = "\\" . Registry::widgetClass($node["widget"]);
        $class::create($this->widgetParams($node));
        if (!empty($this->specOptions["explain"]) && isset($node["data"])) {
            echo $this->computedHtml($node["data"]);
        }
    }
};
foreach ($spec["layout"] as $node) {
    if (!$this->visible($node) || (isset($node["only"]) && $node["only"] === "print")) {
        continue;
    }
    // A node with an id is marked, so an editor showing the page can find it
    $id = isset($node["id"]) && is_string($node["id"]) ? $node["id"] : null;
    if (isset($node["row"])) {
        echo "<div class=\"koolreport-spec-row\"" . ($id !== null ? " data-spec-id=\"" . htmlspecialchars($id, ENT_QUOTES) . "\"" : "") . ">";
        $spans = Registry::rowSpans($node["row"]);
        foreach ($node["row"] as $j => $child) {
            if ($this->visible($child) && (!isset($child["only"]) || $child["only"] === "screen")) {
                echo \koolreport\spec\SpecReport::cellTag($spans[$j], isset($child["id"]) ? $child["id"] : null);
                $show($child);
                echo "</div>";
            }
        }
        echo "</div>\n";
        continue;
    }
    if ($id !== null) {
        echo "<div data-spec-id=\"" . htmlspecialchars($id, ENT_QUOTES) . "\">";
    }
    $show($node);
    if ($id !== null) {
        echo "</div>\n";
    }
}
