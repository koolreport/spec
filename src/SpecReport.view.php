<?php
/**
 * View of every SpecReport: the spec's title and layout, in order. Headings and texts are
 * escaped; widgets are created from their layout nodes.
 */
use koolreport\spec\Registry;

$spec = $this->getSpec();
if (isset($spec["title"])) {
    echo "<h1>" . htmlspecialchars($spec["title"]) . "</h1>\n";
}
foreach ($spec["layout"] as $node) {
    if (isset($node["heading"])) {
        echo "<h2>" . htmlspecialchars($node["heading"]) . "</h2>\n";
    } elseif (isset($node["text"])) {
        echo "<p>" . htmlspecialchars($node["text"]) . "</p>\n";
    } else {
        $class = "\\" . Registry::widgetClass($node["widget"]);
        $class::create($this->widgetParams($node));
    }
}
