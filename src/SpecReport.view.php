<?php
/**
 * View of every SpecReport: the spec's title and layout, in order. Headings and texts are
 * escaped, with {param} replaced by the param's value; widgets are created from their layout
 * nodes. Params given with invalid values are listed as notices.
 */
use koolreport\spec\Registry;

$spec = $this->getSpec();
$params = $this->getSpecParams();
if (isset($spec["title"])) {
    echo "<h1>" . htmlspecialchars($params->interpolate($spec["title"])) . "</h1>\n";
}
foreach ($params->notices() as $notice) {
    echo "<p class=\"koolreport-spec-notice\">" . htmlspecialchars($notice) . "</p>\n";
}
foreach ($spec["layout"] as $node) {
    if (isset($node["heading"])) {
        echo "<h2>" . htmlspecialchars($params->interpolate($node["heading"])) . "</h2>\n";
    } elseif (isset($node["text"])) {
        echo "<p>" . htmlspecialchars($params->interpolate($node["text"])) . "</p>\n";
    } else {
        $class = "\\" . Registry::widgetClass($node["widget"]);
        $class::create($this->widgetParams($node));
    }
}
