<?php
/**
 * The report on paper: a whole HTML page a PDF engine prints. Same title, notices and layout as SpecReport.view.php,
 * without what a reader of paper cannot use (download links, breadcrumbs, the folded panels); a form is
 * printed as what was chosen in it.
 */
use koolreport\spec\PrintMode;
use koolreport\spec\Registry;

$spec = $this->getSpec();
$params = $this->getSpecParams();
$title = isset($spec["title"]) ? htmlspecialchars($params->interpolate($spec["title"])) : "";
// for editors, as on the screen
$id = function ($node) {
    return isset($node["id"]) && is_string($node["id"]) ? " data-spec-id=\"" . htmlspecialchars($node["id"], ENT_QUOTES) . "\"" : "";
};
$show = function ($node) use ($params, $id) {
    echo "<div class=\"" . PrintMode::itemClass($node) . "\"" . $id($node) . ">";
    if (isset($node["heading"])) {
        echo "<h2>" . htmlspecialchars($params->interpolate($node["heading"])) . "</h2>";
    } elseif (isset($node["text"])) {
        echo "<p>" . htmlspecialchars($params->interpolate($node["text"])) . "</p>";
    } elseif (isset($node["extension"])) {
        echo $this->extensionHtml($node);
    } else {
        $class = Registry::widgetClass($node["widget"]);
        $create = "\\" . $class;
        $create::create(PrintMode::settings($class, $this->widgetParams($node)));
    }
    echo "</div>\n";
};
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title><?php echo $title; ?></title>
<style><?php echo $this->printCss(); ?></style>
</head>
<body>
<?php
if ($title !== "") {
    echo "<h1>$title</h1>\n";
}
foreach ($params->notices() as $notice) {
    echo "<p>" . htmlspecialchars($notice) . "</p>\n";
}
foreach (PrintMode::layout($spec, $this->printing["name"]) as $node) {
    if (!$this->prints($node)) {
        continue;
    }
    if (!isset($node["row"])) {
        $show($node);
        continue;
    }
    $cells = PrintMode::cells($node["row"], function ($child) {
        return $this->prints($child);
    });
    if (!$cells) {
        continue;
    }
    echo "<table class=\"print-row" . (!empty($node["pageBreak"]) ? " print-page" : "") . "\"" . $id($node) . "><tr class=\"print-row-line\">";
    foreach ($cells as $cell) {
        echo PrintMode::cellTag($cell);
        $show($cell[1]);
        echo "</td>";
    }
    echo "</tr></table>\n";
}
?>
</body>
</html>
