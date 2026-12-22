# KoolReport Spec

Describe a KoolReport report in JSON — data, pipeline, widgets — instead of PHP. The spec is validated
before anything runs, data access goes only through data sources you configure in PHP, and expressions
are evaluated without `eval()`, so a spec written by an AI assistant or an end user cannot run code.

```bash
composer require koolreport/spec
```

```php
$report = new \koolreport\spec\SpecReport(__DIR__ . "/sales.json", array(
    "dataSources" => array("shop" => array("connectionString" => "mysql:host=localhost;dbname=shop",
                                           "username" => "u", "password" => "p")),
    "params" => $_GET,
));
$report->run()->render();
```

- Format reference: [docs/SPEC.md](docs/SPEC.md). JSON Schema: [schema/report-spec.schema.json](schema/report-spec.schema.json).
- Params are the report's inputs: declare them and the input form, its controls (date ranges, choices from your
  data, dependent lists) and the binding into queries come with them. Values live in the URL, so a link
  reopens the same view. Relative dates (`last 12 months`, `year to date`) keep defaults current.
- Readable: `about` records the request, purpose, definitions and assumptions; `note` explains any part;
  `koolreport spec explain report.json` (`koolreport-spec explain` without koolreport/mcp; or `Explainer::explain()`)
  says what a report does in plain language; with `"explain" => true` each widget shows how its numbers were
  computed (query, values used, rows after each step).
- The whole of KoolReport stays reachable: anything a spec cannot say is written in PHP, registered under a name
  (`"extensions"`: processes, functions, layout sections) and used by that name; the spec itself never holds code.
- Eject: `koolreport spec eject report.json SalesReport` writes the same report as ordinary KoolReport PHP (report class
  and view) to keep developing by hand; `--framework=laravel` writes it as a Laravel report, controller and Blade view.
  `koolreport spec import SalesReport.php` reads the spec back from an ejected report (its class keeps the spec in a
  comment block), so it can be edited as a spec again.
- Convert: `koolreport spec convert SalesReport.php SalesReport.view.php` turns any KoolReport report written in PHP
  into a spec (parsed, never run) and lists what has no spec form, with its file and line (needs nikic/php-parser 5).
- Drill-down through inputs: click a bar or a row to go a level deeper (`"drill"`, `"when"`, a breadcrumb back up);
  every level is a URL.
- Export: `{"export": ["csv", "xlsx"], "data": "orders"}` adds download links (CSV free, Excel with KoolReport Pro); `exports` lists the files the whole report can be downloaded as (PDFs, pictures, workbooks), each like the page or with items of its own.
- Strict mode (`"strict" => true`) for specs from untrusted authors: registered datasets only, no SQL, no JavaScript.
- Works with the free core widgets; Pro widgets (chartjs, apexcharts, echarts, datagrid, pivot, ...) when installed.
- Tests: `php tests/run.php path/to/vendor/autoload.php`.

Requires PHP 7.0+ and koolreport/core 6.8.1+. MIT licensed.
