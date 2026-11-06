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
$placed = false;
foreach ($spec["layout"] as $node) {
    $placed = $placed || array_key_exists("form", $node);
}
if (!$placed) {
    echo $this->formHtml();
}
$drills = false;
foreach ($spec["layout"] as $node) {
    $drills = $drills || isset($node["drill"]);
}
if ($drills) {
    echo \koolreport\spec\SpecReport::drillScript();
}
foreach ($spec["layout"] as $node) {
    if (!$this->visible($node)) {
        continue;
    }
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
}
