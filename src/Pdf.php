<?php
/**
 * Makes the PDFs of a report from its print page, with the engine set in PHP (never in the spec):
 *
 *   new SpecReport($spec, array("export" => array("pdf" => array("engine" => "chrome", "binary" => "/usr/bin/google-chrome"))));
 *
 * - "phantomjs" (default): KoolReport Pro koolreport/export with its PhantomJS binary ("binary" to use another);
 * - "chrome": Chrome or Chromium on this machine ("binary"; "arguments" for extra ones, such as "--no-sandbox");
 * - "mpdf": KoolReport Pro koolreport/printpdf; tables and cards, no charts;
 * - "cloud": KoolReport Pro koolreport/cloudexport ("token", "host"): the page is sent to that service.
 *
 * The same engines, but mPDF, make a picture of a print page, as one long page (png, jpg): with "export" =>
 * "image", or the settings of "pdf" when it is not given.
 *
 * "wait" is how long charts may load, in milliseconds; "timeout" when to give up, in seconds.
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 *
 * @internal Not part of the stable API (the "export" option and SpecReport::exportFile() are): it may change in a 1.x release
 */

namespace koolreport\spec;

class Pdf
{
    const ENGINES = array("phantomjs", "chrome", "mpdf", "cloud");
    const OPTIONS = array("engine", "binary", "arguments", "token", "host", "wait", "timeout");

    /** The types of export made from the print page */
    const FORMATS = array("pdf", "png", "jpg");
    const TYPES = array("pdf" => "application/pdf", "png" => "image/png", "jpg" => "image/jpeg");

    /** The tallest picture Chrome draws right, in pixels */
    const TALLEST = 16000;

    protected $report;
    protected $name;
    protected $options;
    protected $paper;
    protected $dir;

    /**
     * The checked "export" => "pdf" option, with its engine filled in; for a picture, "export" => "image" when given
     *
     * @param array  $options The report's options
     * @param string $format  One of FORMATS
     *
     * @return array
     * @throws SpecException When it is not one an engine can use
     */
    public static function options($options, $format = "pdf")
    {
        $key = $format !== "pdf" && isset($options["export"]["image"]) ? "image" : "pdf";
        $pdf = isset($options["export"][$key]) ? $options["export"][$key] : array();
        $fail = function ($message) use ($key) {
            throw new SpecException(array(array("path" => "", "message" => "the option \"export\" => \"$key\": $message")));
        };
        if (!is_array($pdf)) {
            $fail("must be an array with \"engine\"");
        }
        foreach (array_diff(array_keys($pdf), static::OPTIONS) as $key) {
            $fail("unknown key \"$key\"; it takes " . implode(", ", static::OPTIONS));
        }
        $pdf += array("engine" => "phantomjs", "timeout" => 60);
        if (!in_array($pdf["engine"], static::ENGINES, true)) {
            $fail("\"engine\" must be one of: " . implode(", ", static::ENGINES));
        }
        if ($format !== "pdf" && $pdf["engine"] === "mpdf") {
            $fail("mPDF makes no images: name another engine in \"export\" => \"image\"");
        }
        if ($pdf["engine"] === "chrome" && empty($pdf["binary"])) {
            $fail("the engine \"chrome\" needs \"binary\", the path of Chrome or Chromium");
        }
        if ($pdf["engine"] === "cloud" && empty($pdf["token"])) {
            $fail("the engine \"cloud\" needs \"token\"");
        }
        return $pdf;
    }

    /**
     * What an engine leaves out of a PDF or picture: for the developer who picks it
     *
     * @param array       $spec   The spec
     * @param string      $engine The engine
     * @param string|null $name   The export; null: one that follows the page
     *
     * @return array list of array("path", "message", "id" (when the node has one))
     */
    public static function warnings($spec, $engine, $name = null)
    {
        $out = array();
        foreach (Registry::layoutNodes(PrintMode::layout($spec, $name), isset(Exports::get($spec, $name)["layout"]) ? "exports.$name.layout" : "layout") as $path => $node) {
            if (!isset($node["widget"]) || (isset($node["only"]) && $node["only"] === "screen")
                || PrintMode::draws($engine, Registry::widgetClass($node["widget"]))
            ) {
                continue;
            }
            $w = array("path" => $path, "message" => $node["widget"] . " is left out of the PDF: "
                . ($engine === "mpdf" ? "mPDF draws no charts, only tables and cards" : "PhantomJS cannot run ApexCharts") . ". Another PDF engine prints it.");
            $out[] = $w + (isset($node["id"]) ? array("id" => $node["id"]) : array());
        }
        return $out;
    }

    /**
     * A PDF or picture of a report that has run
     *
     * @param SpecReport $report  The report
     * @param string     $name    The export
     * @param array      $options options() for its type
     *
     * @return string The file's bytes
     * @throws SpecException When the engine is missing or fails
     */
    public static function make($report, $name, $options)
    {
        $export = Exports::get($report->getSpec(), $name);
        $format = $export["type"];
        $pdf = new static();
        $pdf->report = $report;
        $pdf->name = $name;
        $pdf->options = $options;
        $pdf->paper = PrintMode::paper($export);
        // the page, its assets and the PDF: in one folder of their own, removed after
        $pdf->dir = str_replace("\\", "/", realpath(sys_get_temp_dir())) . "/krspec-pdf-" . bin2hex(random_bytes(8));
        if (!mkdir($pdf->dir, 0700)) {
            throw new SpecException("PDF: cannot write to the temporary folder");
        }
        // also when PHP stops on the way (out of memory, out of time): the page holds the report's data
        register_shutdown_function(function ($dir) {
            static::remove($dir);
        }, $pdf->dir);
        try {
            $bytes = $format === "pdf" ? $pdf->{$options["engine"]}() : $pdf->{$options["engine"] . "Image"}($format);
        } finally {
            static::remove($pdf->dir);
        }
        $starts = array("pdf" => "%PDF", "png" => "\x89PNG", "jpg" => "\xFF\xD8\xFF");
        if (strpos((string)$bytes, $starts[$format]) !== 0) {
            throw new SpecException("PDF: the engine \"{$options["engine"]}\" returned no " . strtoupper($format));
        }
        return $bytes;
    }

    protected static function remove($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (is_link($dir) ? array() : array_diff((array)@scandir($dir), array(".", "..")) as $name) {
            $path = "$dir/$name";
            is_dir($path) && !is_link($path) ? static::remove($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    /**
     * Assets in the PDF's own folder: the engine reads them from disk, so it needs no web server (a server with one
     * worker would wait for itself) and no login
     */
    protected function localAssets()
    {
        mkdir($this->dir . "/assets");
        return array("path" => $this->dir . "/assets", "url" => ($this->dir[0] === "/" ? "" : "/") . $this->dir . "/assets");
    }

    /**
     * In strict mode the page may load no picture and open no connection but its own files (and Google's, for its charts): a
     * second lock behind the validator, because this browser runs inside the server's network
     */
    protected function closed($html)
    {
        if (!$this->report->isStrict()) {
            return $html;
        }
        $google = "https://*.gstatic.com https://*.googleapis.com https://*.google.com";
        $own = "file: data: blob: $google";
        return preg_replace('/<head>/', "<head>\n<meta http-equiv=\"Content-Security-Policy\" content=\"img-src $own; font-src $own; media-src 'none'; object-src 'none'; frame-src 'none'; connect-src $own; form-action 'none'\">", $html, 1);
    }

    protected function fileUrl($name)
    {
        return "file://" . ($this->dir[0] === "/" ? "" : "/") . $this->dir . "/$name";
    }

    // A header or footer line: params in, then the engine's page numbers
    protected function line($key, $page, $pages, $escape)
    {
        if ($this->paper[$key] === null) {
            return null;
        }
        $params = $this->report->getSpecParams();
        return PrintMode::line($this->paper[$key], array("page" => $page, "pages" => $pages, "date" => call_user_func($escape, date("Y-m-d"))), function ($text) use ($params, $escape) {
            return call_user_func($escape, $params->interpolate($text));
        });
    }

    protected function htmlLine($key, $page, $pages, $size = "9pt")
    {
        $line = $this->line($key, $page, $pages, "htmlspecialchars");
        return $line === null ? null : "<div style=\"width:100%;text-align:center;font-family:Helvetica,Arial,sans-serif;font-size:$size;color:#555\">$line</div>";
    }

    protected function chrome()
    {
        // each piece is a CSS value, side by side: "Page " counter(page) " of " counter(pages)
        $boxes = array();
        foreach (array("header", "footer") as $key) {
            $line = $this->line($key, " counter(page) ", " counter(pages) ", array("koolreport\\spec\\PrintMode", "cssString"));
            if ($line !== null) {
                $boxes[$key] = $line;
            }
        }
        file_put_contents($this->dir . "/page.html", $this->closed($this->report->printHtml($this->name, "chrome", $this->localAssets(), $boxes)));
        $wait = isset($this->options["wait"]) ? (int)$this->options["wait"] : 10000;
        // charts measure the window: as wide as the paper between its margins (96 pixels to the inch)
        $width = (int)round(($this->paper["width"] - 2 * $this->paper["margin"]) / 25.4 * 96);
        $args = array_merge(array("--headless", "--disable-gpu", "--no-first-run", "--disable-extensions", "--hide-scrollbars", "--no-pdf-header-footer",
            "--run-all-compositor-stages-before-draw", "--virtual-time-budget=$wait", "--window-size=$width,1000",
            "--user-data-dir=" . $this->dir . "/profile", "--print-to-pdf=" . $this->dir . "/out.pdf"),
            isset($this->options["arguments"]) ? array_values((array)$this->options["arguments"]) : array(), array($this->fileUrl("page.html")));
        $this->execute($this->options["binary"], $args, $this->dir . "/out.pdf");
        return (string)@file_get_contents($this->dir . "/out.pdf");
    }

    // Run a program, stopped at the timeout
    protected function execute($binary, $args, $made)
    {
        if (!is_file($binary)) {
            throw new SpecException("PDF: no program at the engine's \"binary\"");
        }
        $command = (DIRECTORY_SEPARATOR === "/" ? "exec " : "") . implode(" ", array_map("escapeshellarg", array_merge(array($binary), $args)));
        $log = $this->dir . "/log.txt";
        $process = proc_open($command, array(array("pipe", "r"), array("file", $log, "w"), array("file", $log, "a")), $pipes, $this->dir);
        if (!is_resource($process)) {
            throw new SpecException("PDF: the engine could not be started");
        }
        fclose($pipes[0]);
        $end = microtime(true) + $this->options["timeout"];
        do {
            usleep(50000);
            $status = proc_get_status($process);
            $late = microtime(true) > $end;
        } while ($status["running"] && !$late);
        if ($status["running"]) {
            proc_terminate($process, 9);
        }
        proc_close($process);
        if ($late && $status["running"]) {
            throw new SpecException("PDF: the engine did not finish in " . $this->options["timeout"] . " seconds");
        }
        if (!is_file($made)) {
            throw new SpecException("PDF: the engine stopped without a PDF (exit code " . $status["exitcode"] . ")");
        }
    }

    /** koolreport/export on the print page */
    protected function phantomHandler($html)
    {
        if (!class_exists("koolreport\\export\\Handler")) {
            throw new SpecException("PDF with PhantomJS needs KoolReport Pro (package koolreport/export): https://www.koolreport.com/pro");
        }
        $page = new class($html) {
            protected $html;
            public $viewDir;
            public function __construct($html)
            {
                $this->html = $html;
            }
            public function render()
            {
                return $this->html;
            }
        };
        $handler = new \koolreport\export\Handler($page, null);
        return $handler->settings(array_filter(array(
            "phantomjs" => isset($this->options["binary"]) ? $this->options["binary"] : null,
            "resourceWaiting" => isset($this->options["wait"]) ? (int)$this->options["wait"] : null,
            "useLocalTempFolder" => $this->dir,
            "reportUrl" => $this->fileUrl("page.html"),
        )));
    }

    protected function phantomjs()
    {
        $handler = $this->phantomHandler($this->report->printHtml($this->name, "phantomjs", $this->localAssets()));
        $settings = array("format" => $this->paper["paper"], "orientation" => $this->paper["orientation"], "margin" => ($this->paper["margin"] / 10) . "cm", "zoom" => 0.5);
        foreach (array("header", "footer") as $key) {
            $line = $this->htmlLine($key, "{pageNum}", "{numPages}", "6pt");
            if ($line !== null) {
                $settings[$key] = array("height" => "0.6cm", "contents" => $line);
            }
        }
        try {
            $handler->pdf($settings);
        } catch (\Exception $e) {
            throw new SpecException("PDF: PhantomJS failed: " . $e->getMessage());
        }
        $files = glob($this->dir . "/*.pdf");
        return $files ? file_get_contents($files[0]) : "";
    }

    /** The print page as a picture's: as wide as the paper, with its margin */
    protected function imageHtml($engine, $script = "")
    {
        $html = $this->report->printHtml($this->name, $engine, $engine === "cloud" ? null : $this->localAssets());
        return PrintMode::withHead($html, "<style>" . PrintMode::imageCss($this->paper, $engine) . "</style>" . $script);
    }

    // Chrome pictures its window: a first run says how tall the page is
    protected function chromeImage($format)
    {
        file_put_contents($this->dir . "/page.html", $this->closed($this->imageHtml("chrome", PrintMode::HEIGHT_SCRIPT)));
        $wait = isset($this->options["wait"]) ? (int)$this->options["wait"] : 10000;
        list($width) = PrintMode::imageSize($this->paper, "chrome");
        $run = function ($height, $args, $made) use ($wait, $width) {
            $this->execute($this->options["binary"], array_merge(array("--headless", "--disable-gpu", "--no-first-run", "--disable-extensions", "--hide-scrollbars",
                "--run-all-compositor-stages-before-draw", "--virtual-time-budget=$wait", "--window-size=$width,$height", "--user-data-dir=" . $this->dir . "/profile"), $args,
                isset($this->options["arguments"]) ? array_values((array)$this->options["arguments"]) : array(), array($this->fileUrl("page.html"))), $made);
        };
        $run(1000, array("--dump-dom"), $this->dir . "/log.txt");
        $height = preg_match('/<html[^>]* data-height="(\d+)"/', file_get_contents($this->dir . "/log.txt"), $m) ? (int)$m[1] : 0;
        if (!$height) {
            throw new SpecException("Image: Chrome did not lay out the page for the image");
        }
        if ($height > static::TALLEST) {
            throw new SpecException("Image: the report is too long ($height pixels tall; the most is " . static::TALLEST . "): download it as a PDF, or show fewer rows");
        }
        $run($height, array("--force-device-scale-factor=" . (2 * $height > static::TALLEST ? 1 : 2), "--screenshot=" . $this->dir . "/out.$format"), $this->dir . "/out.$format");
        return $this->asFormat((string)@file_get_contents($this->dir . "/out.$format"), $format);
    }

    // An older Chrome writes a PNG whatever the file's name
    protected function asFormat($bytes, $format)
    {
        if ($format !== "jpg" || strpos($bytes, "\x89PNG") !== 0 || !function_exists("imagecreatefromstring")) {
            return $bytes;
        }
        ob_start();
        imagejpeg(imagecreatefromstring($bytes), null, 90);
        return ob_get_clean();
    }

    protected function phantomjsImage($format)
    {
        list($width) = PrintMode::imageSize($this->paper, "phantomjs");
        $handler = $this->phantomHandler($this->imageHtml("phantomjs"));
        try {
            $handler->$format(array("width" => $width));
        } catch (\Exception $e) {
            throw new SpecException("Image: PhantomJS failed: " . $e->getMessage());
        }
        $files = glob($this->dir . "/*.$format");
        return $files ? file_get_contents($files[0]) : "";
    }

    protected function cloudImage($format)
    {
        $service = $this->cloudService($this->imageHtml("cloud"));
        try {
            return base64_decode($service->settings(array("pageWaiting" => "networkidle0"))->$format(array("fullPage" => true))->toBase64());
        } catch (\Exception $e) {
            throw new SpecException("Image: the cloud service failed: " . $e->getMessage());
        }
    }

    protected function cloudService($html)
    {
        if (!class_exists("koolreport\\cloudexport\\ServiceHub")) {
            throw new SpecException("PDF in the cloud needs KoolReport Pro (package koolreport/cloudexport): https://www.koolreport.com/pro");
        }
        $hub = new \koolreport\cloudexport\ServiceHub($html);
        return $hub->chromeHeadlessio($this->options["token"], isset($this->options["host"]) ? $this->options["host"] : null);
    }

    protected function mpdf()
    {
        if (!class_exists("Mpdf\\Mpdf")) {
            throw new SpecException("PDF with mPDF needs KoolReport Pro (package koolreport/printpdf): https://www.koolreport.com/pro");
        }
        $html = $this->report->printHtml($this->name, "mpdf", $this->localAssets());
        // it reads the page with regular expressions, which stop at this limit
        $limit = ini_get("pcre.backtrack_limit");
        ini_set("pcre.backtrack_limit", (string)max((int)$limit, 5 * strlen($html)));
        $html = PrintMode::forMpdf($html);
        $line = array("header" => $this->htmlLine("header", "{PAGENO}", "{nbpg}"), "footer" => $this->htmlLine("footer", "{PAGENO}", "{nbpg}"));
        $margin = $this->paper["margin"];
        try {
            $mpdf = new \Mpdf\Mpdf(array("format" => $this->paper["paper"] . ($this->paper["orientation"] === "landscape" ? "-L" : ""), "tempDir" => $this->dir,
                "margin_left" => $margin, "margin_right" => $margin, "margin_top" => $margin + ($line["header"] === null ? 0 : 6), "margin_bottom" => $margin + ($line["footer"] === null ? 0 : 6),
                "margin_header" => $margin / 2, "margin_footer" => $margin / 2, "autoScriptToLang" => true, "autoLangToFont" => true));
            if ($line["header"] !== null) {
                $mpdf->SetHTMLHeader($line["header"]);
            }
            if ($line["footer"] !== null) {
                $mpdf->SetHTMLFooter($line["footer"]);
            }
            $mpdf->WriteHTML($html);
            return $mpdf->Output("", "S");
        } catch (\Mpdf\MpdfException $e) {
            throw new SpecException("PDF: mPDF failed: " . $e->getMessage());
        } finally {
            ini_set("pcre.backtrack_limit", $limit);
        }
    }

    protected function cloud()
    {
        $service = $this->cloudService($this->report->printHtml($this->name, "cloud"));
        $settings = array("format" => $this->paper["paper"], "landscape" => $this->paper["orientation"] === "landscape",
            "margin" => array_fill_keys(array("top", "right", "bottom", "left"), $this->paper["margin"] . "mm"));
        foreach (array("header", "footer") as $key) {
            $line = $this->htmlLine($key, "<span class=\"pageNumber\"></span>", "<span class=\"totalPages\"></span>");
            $settings[$key . "Template"] = $line === null ? "<span></span>" : $line;
        }
        $settings["displayHeaderFooter"] = $this->paper["header"] !== null || $this->paper["footer"] !== null;
        try {
            return base64_decode($service->settings(array("pageWaiting" => "networkidle0"))->pdf($settings)->toBase64());
        } catch (\Exception $e) {
            throw new SpecException("PDF: the cloud service failed: " . $e->getMessage());
        }
    }
}
