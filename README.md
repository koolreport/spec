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
- Strict mode (`"strict" => true`) for specs from untrusted authors: registered datasets only, no SQL, no JavaScript.
- Works with the free core widgets; Pro widgets (chartjs, apexcharts, echarts, datagrid, pivot, ...) when installed.
- Tests: `php tests/run.php path/to/vendor/autoload.php`.

Requires PHP 7.0+ and koolreport/core 6.8+. MIT licensed.
