# KoolReport report spec (version 0)

A report spec is a JSON document describing a KoolReport report: where the data comes from, how it is
transformed, and which widgets show it. `koolreport/spec` validates it, then runs it. No PHP code is
written and none is executed from the spec.

```json
{
  "version": 0,
  "title": "Sales by product line",
  "params": {"year": {"type": "integer", "default": 2004}},
  "data": {
    "sales": {
      "source": "shop",
      "query": "SELECT productLine, amount FROM sales WHERE YEAR(soldAt) = :year",
      "params": {":year": "@year"},
      "steps": [
        {"group": {"by": "productLine", "sum": ["amount"]}},
        {"sort": {"amount": "desc"}}
      ]
    }
  },
  "layout": [
    {"heading": "Sales"},
    {"widget": "google.ColumnChart", "data": "sales", "columns": {"productLine": {}, "amount": {"type": "number"}}},
    {"widget": "Table", "data": "sales", "columns": {"productLine": {"label": "Line"}, "amount": {"type": "number", "format": "'$' & number(value, 2)"}}}
  ]
}
```

Run it from PHP. Data sources and their credentials are configured here, never in the spec:

```php
$report = new \koolreport\spec\SpecReport(__DIR__ . "/sales.json", array(
    "dataSources" => array("shop" => array("connectionString" => "mysql:host=localhost;dbname=shop",
                                           "username" => "u", "password" => "p")),
    "params" => $_GET,
));
$report->run()->render();
```

**In a framework:** data sources a report adds itself are usable by name too. In Laravel,
`class Report extends \koolreport\spec\SpecReport { use \koolreport\laravel\Friendship; }` makes the app's
database connections (`"source": "mysql"`) available, and puts assets under `public/`. Source names are checked once the
report's settings are final, with the same error message.

Other PHP options: `"strict" => true` (below), `"datasets"` (named SQL defined in PHP), `"today" => "2005-05-31"`
(pins today for relative dates, e.g. for sample data), `"timezone"`, `"weekStart" => "sunday"` (default monday),
`"query"` (the URL values the input form keeps; default `$_GET`), `"explain" => true` (see Reading a report).

## Top level

| key | required | what |
|---|---|---|
| `version` | no | `0` |
| `title` | no | shown as the page heading; `{param}` is replaced by the param's value |
| `about` | no | `{"purpose": ..., "request": ..., "definitions": {"term": "meaning"}, "assumptions": [...]}`, shown folded under the title |
| `params` | no | the report's inputs (below) |
| `data` | yes | data store name => definition (below) |
| `layout` | yes | list of nodes, rendered in order (below) |

## Data stores

Each store is exactly one of:

| form | example |
|---|---|
| a data source, piped as is (CSV, array sources) | `{"source": "sales_csv"}` |
| a query on a data source | `{"source": "shop", "query": "SELECT ... WHERE year = :year", "params": {":year": "@year"}}` |
| a registered dataset (SQL defined in PHP) | `{"dataset": "sales_by_line", "params": {":year": "@year"}}` |
| inline rows | `{"rows": [{"region": "North", "sales": 120500}, {"region": "South", "sales": 98750}]}` |
| a join of two other stores | `{"join": {"left": "targets", "right": "actuals", "on": {"productLine": "productLine"}, "type": "inner"}}` (`type`: `inner`, `left` (every left row), `right` (every right row) or `full` (every row of both)) |

- Put values into SQL only through `params`: `":name"` => a literal, or a param reference (see Params).
  Lists work with `IN (:name)`. Never write values inside the SQL string.
- Any store can add `"steps"`: a list applied in order. Each step is an object with one key.

## Steps

| step | shape |
|---|---|
| `filter` | `[["qty", ">", 0], ["line", "in", ["Ships", "Trains"]]]`; operators `= != > >= < <= contain notContain startWith notStartWith endWith notEndWith between notBetween in notIn` |
| `group` | `{"by": "country" or ["country", "city"], "sum": ["amount"], "count": ["id"], "avg": [...], "min": [...], "max": [...]}`; aggregated columns keep their names |
| `sort` | `{"amount": "desc", "name": "asc"}` |
| `limit` | `10`, `[10, 20]` for 10 rows after skipping 20, or `"@top"` (an integer param) |
| `calculate` | `{"margin": "MSRP - buyPrice", "label": "first & ' ' & last"}`: expressions (below) |
| `meta` | `{"amount": {"type": "number", "prefix": "$", "decimals": 2}}`: column settings |
| `rename` | `{"customerName": "Customer"}` |
| `only` / `remove` | `["name", "amount"]` |
| `timeBucket` | `{"orderDate": "month"}`; `date week month quarter year hourofday dayofweek dayofmonth monthofyear hour` |
| `numberRange` | `{"creditLimit": {"low": [null, 50000], "high": [50000, null]}}`: `[from, to)`, `null` = open end |
| `valueMap` | `{"status": {"Shipped": "Delivered"}}` |
| `accumulate` | `{"runningTotal": "sales"}`: running total |
| `difference` | `{"change": "sales"}`: change from the previous row |
| `pivot` | `{"rows": ["year"], "columns": ["productLine"], "aggregates": {"sum": ["sales"]}}` (koolreport/pivot) |
| `cube` | `{"row": "country", "column": "status", "count": "orderNumber"}` (koolreport/cube) |
| `copy` | `{"original": "amount"}`: a new column with the values of another |
| `rowNumber` | `{"rank": 1}`: the row number, starting at 1 |
| `textCase` | `{"upper": ["code"], "first-cap": ["name"]}`; cases `upper` `lower` `first-cap` `all-cap` |
| `trim` | `["name", "city"]`: removes spaces around the values |
| `dateFormat` | `{"orderDate": "d/m/Y"}` or `{"orderDate": {"from": "Y-m-d H:i:s", "to": "d/m/Y"}}` (PHP date formats) |
| `numberBucket` | `{"amount": {"step": 1000, "formatString": "{from} - {to}", "prefix": "$"}}`: values into ranges of a fixed step |
| `aggregate` | `{"share": ["sum", "amount"]}`: a column holding an aggregate over all rows (e.g. to compute a share) |
| `appendRows` | `{"region": "Total", "amount": 0}` or a list of rows, added at the end |

Any other process, including processes of your own, can be registered in PHP and used by name (see Extensions).

## Params

The report's inputs. Each one has a value on every run: what the URL or PHP gives, if valid, else its default.
A param with a `label` gets a control in the input form, so people can change it.

```json
"params": {
  "period":  {"type": "dateRange", "label": "Period", "default": "last 12 months"},
  "status":  {"type": "list", "label": "Status", "options": ["Shipped", "On Hold", "Cancelled"], "allowAll": true, "default": ["Shipped"]},
  "country": {"type": "string", "label": "Country", "options": {"data": "countries", "value": "country"}, "allowAll": true, "default": "all"},
  "city":    {"type": "list", "label": "City", "options": {"data": "cities", "value": "city"}, "dependsOn": ["country"], "allowAll": true, "default": "all"},
  "top":     {"type": "integer", "label": "Show", "options": [5, 10, 20], "default": 10},
  "minimum": {"type": "number", "label": "Minimum amount", "default": 0, "min": 0}
}
```

| key | what |
|---|---|
| `type` | `string` `number` `integer` `boolean` `date` (`"YYYY-MM-DD"`) `dateRange` (start and end dates) `list` (several values) |
| `label` | shown on its control; params without a label are not in the form (set from the URL or PHP only) |
| `default` | a value of the type; a relative date for `date`/`dateRange`; `"all"` with `allowAll`. Give every param a default, so the report shows something before anyone chooses |
| `options` | the allowed values: `[5, 10, 20]`, `[{"value": "S", "label": "Small"}]`, or from a data store: `{"data": "countries", "value": "country", "label": "countryName"}` |
| `allowAll` | adds "All": the param then means "no restriction" (see below) |
| `dependsOn` | params the `options` store reads, e.g. a city list that follows the country. Changing them reloads the choices; a value no longer among them goes back to the default |
| `min`, `max` | for numbers, and for dates (relative dates work) |
| `control` | instead of the automatic one: `text` `number` `select` `radio` `checkboxes` (`select`/`radio`/`checkboxes` need `options`) |

**Relative dates.** Days: `today` `yesterday` `tomorrow` `3 days ago` `in 2 weeks` `start of current month`
`end of last quarter`. Ranges: `current|last|next day|week|month|quarter|year` (whole periods, e.g. `last month`),
`last N days|weeks|months|quarters|years` (rolling, ending today), `year|quarter|month|week to date`,
`"2024-01-01..2024-03-31"` or `["2024-01-01", "2024-03-31"]`. They work in the URL too: `?period=last+month`.

**Using params.**
- In SQL, through `params` only: `"@status"`, `"@period.start"` and `"@period.end"` for a date range (the end
  runs to 23:59:59, so `BETWEEN :start AND :end` includes the whole last day).
- In steps: `{"filter": [["amount", ">=", "@minimum"], ["orderDate", "between", "@period"]]}` (a range
  includes both ends), `{"limit": "@top"}`.
- In expressions: `param('minimum')`, `param('period.start')`.
- In the title, headings and texts: `{"heading": "Orders {period}, {status}"}`.

**"All" and empty values.** A `filter` condition whose param is All or empty is left out. In SQL, write the
condition so All works:
- a single value binds `''` for All: `(:country = '' OR country = :country)`;
- a list: `"@status.all"` is 1 for All, so `(:all_status = 1 OR status IN (:status))` with
  `":status": "@status", ":all_status": "@status.all"`.
  Name the flag `:all_status`, not `:status_all`: a bound name must not start with the name of a list param.

**Request values** are checked against the type, `options` and `min`/`max`. An invalid value is replaced by the
default, and the page says so. Values reach SQL only as bound values, never as SQL text.

A value for an input with choices must be one of them. Another letter case is accepted when exactly one
choice matches (`?country=france` is France, `ALL` is All); the choice's own spelling is then used, in queries
too. A value that is not valid is replaced by the default, with a notice on the page.

## Input form

Every param with a `label` gets a control, in one form at the top of the report:

| param | control |
|---|---|
| `dateRange` | two date fields; KoolReport Pro's DateRangePicker (with preset ranges) when installed |
| `date` | a date field |
| with up to 5 `options` | radio buttons (`list`: checkboxes) |
| with more `options`, or `options` from data | a dropdown (`list`: multiple choice); Pro's Select2 (with search) when installed |
| `string`, `number`, `integer` | a text or number field |
| `boolean` | a checkbox |

The form submits with GET, so the chosen values are in the URL: a link reopens the report with the same choices,
and other values in the URL (such as which report to show) are kept. To place the form, or show some params
only, put `{"form": ["period", "status"], "submit": "Show"}` in the layout; `{"form": []}` hides it.

## Layout

| node | example |
|---|---|
| heading | `{"heading": "Sales {period}"}` |
| text | `{"text": "Figures in USD."}` |
| form | `{"form": ["period", "status"], "submit": "Show"}` |
| widget | `{"widget": "google.PieChart", "data": "sales", "title": "...", "columns": {...}, "options": {...}}` |
| extension | `{"extension": "orgChart", "data": "staff"}`: a section rendered by PHP the developer registered (see Extensions) |
| breadcrumb | `{"breadcrumb": ["year", "month"], "root": "All years"}`: the path down a drill, with links back up |
| export | `{"export": ["csv", "xlsx"], "data": "orders", "label": "Download"}`: download links (see Export) |

Any node may carry `"when"`: it is shown only if every condition holds. A condition is `"set"` (the param has a
value, not All or empty), `"unset"`, a value, or a list of values: `{"year": "set", "month": "unset"}`,
`{"level": "month"}`, `{"region": ["North", "South"]}`.

Widget names: `Table`, `Card`, `DataTables`, `PivotTable`, or `prefix.ClassName` with the prefixes
`google`, `koolphp`, `chartjs`, `apexcharts`, `echarts`, `d3`, `morris`, `sparklines`, `datagrid`, `pivot`,
`amazing` (e.g. `google.ColumnChart`, `chartjs.LineChart`, `apexcharts.DonutChart`, `datagrid.DataTables`,
`pivot.PivotTable`). A full `koolreport\...` class name also works. Pro widgets need their package installed.

- `"data"` names the store to show. All other keys are the widget's own settings (`title`, `columns`,
  `options`, `showFooter`, `height`, ...), as in KoolReport.
- In `columns`, the first column is the category axis of a chart and each further column is a series.
  Column settings: `label`, `type`, `prefix`, `suffix`, `decimals`, `footer` (`sum` `avg` `min` `max` `count`,
  with `"showFooter": true` on the widget), `footerText`, and `format`: an expression where `value` is the
  cell (e.g. `"'$' & number(value, 2)"`). `formatValue` is not accepted in a spec.
- A total row: a column `footer` on a Table, not SQL `WITH ROLLUP` (MySQL and MariaDB refuse `WITH ROLLUP`
  together with `ORDER BY`).
- `Card`: `{"widget": "Card", "data": "totals", "title": "Revenue", "value": "revenue", "baseValue": "lastYear"}`.
  `value` and `baseValue` name columns of the store; the first row is shown.

## Drill-down

Clicking an item of a widget sets inputs from its row, and the page reloads with them in the URL; `when` then shows
the next level. Every level is a link (back button, bookmarks and shared links work), and the spec still holds no
JavaScript: the runtime writes the click handler.

```json
"params": {
  "year": {"type": "integer", "allowAll": true, "default": "all"},
  "month": {"type": "integer", "allowAll": true, "default": "all"}
},
"layout": [
  {"breadcrumb": ["year", "month"], "root": "All years"},
  {"widget": "google.ColumnChart", "data": "byYear", "when": {"year": "unset"},
   "drill": {"set": {"year": "year"}, "clear": ["month"]}},
  {"widget": "google.ColumnChart", "data": "byMonth", "when": {"year": "set", "month": "unset"},
   "drill": {"set": {"month": "month"}}},
  {"widget": "Table", "data": "orders", "when": {"year": "set", "month": "set"}}
]
```

- `"set"`: input => column of the clicked row (the column need not be shown); `"clear"`: inputs to reset, usually the
  deeper levels.
- Works on `Table` (row click) and every `google.*` chart (item click). A Table with drill shows its rows in data
  order, so sort with a `sort` step rather than the Table's `sorting`.
- The queries of a deeper level use the inputs as usual (`WHERE YEAR(orderDate) = :year`); a store shown only when
  its input is set is not warned about All.

## Export

`{"export": ["csv", "xlsx"], "data": "orders"}` shows download links for a data store (or a list of them), with the
inputs currently chosen. The file has the columns and labels of the first widget that shows the store (else every
column).

- `csv` is built in: UTF-8 with a byte order mark (spreadsheet programs read accents right), and a text that a
  spreadsheet would run as a formula (`=`, `+`, `-`, `@`) is written as text.
- `xlsx` needs KoolReport Pro (koolreport/excel).
- Only stores that a shown export node offers can be downloaded.
- `$report->run()->render()` sends the file itself. A page that prints HTML before the report calls
  `if ($report->run()->sendExport()) { exit; }` before any output (else it shows a notice saying so).
  `exportFile($format, $store)` returns the file instead of sending it.

## Expressions

Used by `calculate` and column `format`. Columns by name (`price`), or any name in brackets (`[unit price]`).

- `+ - * / %`, text join `&`, comparisons `== != < <= > >=`, `and or not`, `cond ? a : b`
- `param('name')` reads a report param (`param('period.start')` for a range).
- Functions: `round(x, decimals)` `floor` `ceil` `abs` `min(...)` `max(...)` `if(cond, a, b)` `coalesce(a, b, ...)`
  `concat(...)` `upper` `lower` `trim` `length` `substr(s, start, length)` `year(date)` `month(date)` `day(date)`
  `date(date, "d/m/Y")` `number(x, decimals)` (thousands separators)
- Division by zero and arithmetic on null give null. Nothing else can be called, except functions the developer
  registered in PHP (see Extensions).

## Extensions

A spec never contains code. What it cannot say is written in PHP by the developer, registered under a name, and
used by that name in the spec. This is how a spec reaches any KoolReport process (including Pro packages and your
own), any calculation and any custom rendering:

```php
<?php
$report = new \koolreport\spec\SpecReport(__DIR__ . "/sales.json", array(
    "dataSources" => array("shop" => array("connectionString" => "mysql:host=localhost;dbname=shop", "username" => "u", "password" => "p")),
    "extensions" => array(
        // steps: a Process class (given the step's settings), or a function returning a Process
        "steps" => array(
            "fillNull" => "koolreport\\cleandata\\FillNull",
            "bigOrders" => function ($settings, $report) {
                return new \koolreport\processes\Filter(array(array("amount", ">", $settings["over"])));
            },
        ),
        // functions: usable in calculate and in column formats
        "functions" => array("vat" => function ($amount) { return $amount * 0.1; }),
        // layout: given the report and the node; returns or prints HTML
        "layout" => array("notice" => function ($report, $node) { return "<p class='notice'>" . htmlspecialchars($node["message"]) . "</p>"; }),
    ),
));
```

```json
{"steps": [{"fillNull": {"targetValue": 0}}, {"bigOrders": {"over": 1000}}, {"calculate": {"tax": "vat(amount)"}}]}
```

- A registered step gets exactly the settings written in the spec; checking them is the registered code's job.
- Names may not reuse a built-in step or function. A name that is not registered is an error, so a spec cannot
  call a PHP function by naming it.
- Extensions are allowed in strict mode: they are code the developer chose to offer.
- Validate with the same options (`Validator::check($spec, $options)`) so the validator knows the registered names.

## Strict mode

`"strict" => true` in the PHP options, for specs written by end users or generated from their questions:
only `dataset`, `rows` and `join` stores (no data sources or SQL), and no JavaScript anywhere (no
`clientEvents`, no `function`/`=>` strings in `options`). Params are allowed: they are the safe way to let
people vary a report.

## About this report

`"about"` tells readers what the report is for, what its terms mean and what it assumes. It is shown folded
under the title. Use it to write down the choices made when the request was not exact:

```json
"about": {
  "purpose": "Monthly order intake for the operations team",
  "definitions": {"Revenue": "quantity × unit price, cancelled orders excluded"},
  "assumptions": ["Months are by order date, not ship date"]
}
```

## Reading a report

A spec should say what it is for and why each part is there, and a reader should be able to check a number.

- `about.request`: the request the report was made from, in its author's words, next to `purpose`, `definitions`
  and `assumptions`.
- `note`: one line on any data store, step, input or layout node, saying why it is there:
  `{"filter": [["status", "!=", "Cancelled"]], "note": "cancelled orders are not revenue"}`.
- **Explanation:** `Explainer::explain($spec)` (Markdown) or `Explainer::explain($spec, "html")` says what the report
  does in plain language: inputs, where each data store's rows come from (with its SQL), every step as a sentence,
  what is shown, definitions and notes. It is generated from the spec, so it always matches what runs. On the
  command line: `vendor/bin/koolreport spec explain report.json` (the `koolreport` command comes with koolreport/mcp,
  part of KoolReport Pro; with koolreport/spec alone the same commands are `vendor/bin/koolreport-spec explain`,
  `inputs` and `eject`).
- **How was this computed:** with `"explain" => true` in the PHP options (developer mode; off by default), the page
  starts with a folded "How this report works" (the explanation), and each widget is followed by a folded
  "How was this computed?": the inputs in effect, the query with the values actually bound, and the number of rows
  after the source and after each step. `SpecReport::lineage()` returns the same after `run()`.

## Eject to PHP

A spec can become an ordinary KoolReport report that a developer reads and keeps working on, with every
KoolReport feature available and no dependency on koolreport/spec:

```bash
vendor/bin/koolreport spec eject sales.json SalesReport [dir]
```

or `\koolreport\spec\Ejector::eject($spec, "SalesReport", $options)` with the SpecReport options (then data source
settings and registered extensions are carried over). It writes `SalesReport.php` (settings and setup: the same
sources, queries, bound values and processes, notes as comments, expressions as PHP closures, registered closures
copied from their source file), `SalesReport.view.php` (the widgets and, for inputs, a form with koolreport/inputs
bound to the URL by GETBinding) and `index.php`.

- Data source credentials are never copied: fill them in.
- A relative date default ("last 12 months") becomes the dates it meant on the day of ejection.
- Request values are cast to their types; they are no longer checked against their choices.
- Arithmetic on a missing value follows PHP (null counts as 0) instead of giving null.
- The data is checked to be the same: the tests eject reports and compare every data store with the spec's, for the
  default inputs and for others in the URL.

**Laravel:** `vendor/bin/koolreport spec eject sales.json SalesReport --framework=laravel` (run in the app; or the
option `"framework" => "laravel"`, with `"namespace"`, default `App\Reports`) writes `app/Reports/SalesReport.php`
(using `\koolreport\laravel\Friendship`, so the app's database connections are the data sources: none are written
in the class unless their settings name a `class`, such as a CSV file) and its view, a controller
`app/Http/Controllers/SalesReportController.php` (downloads with `response()->download()` / `response()`), a Blade view
`resources/views/reports/sales-report.blade.php`, and prints the route to add to `routes/web.php`.

## Inputs for assistants

A person can ask their assistant for "France, last quarter" instead of filling in the form. The assistant needs
to know the report's inputs, and `SpecReport::describeInputs()` gives them as JSON Schema (draft 2020-12):

```php
$report = new \koolreport\spec\SpecReport("orders.json", array("dataSources" => $sources, "params" => $_GET));
header("Content-Type: application/json");
echo json_encode($report->describeInputs());
```

For each input: its label (`title`), type, `note`, the choices with their labels (also those taken from data, for
the values in effect: a city list follows the chosen country), the default, limits, and under `x-koolreport` the
value in effect, `dependsOn`, where data choices come from, and an example of how the input is written in the
URL (`status[]=Shipped&status[]=Resolved, or status=all`; `period=2024-01-01..2024-03-31 or period=last+quarter`).
The assistant builds the URL; the report checks every value as it always does (an invalid value falls back to
the default with a notice), so the schema adds no way in that the form does not have.

`Params::schema($spec)` gives the same from the spec alone (choices from data are then named by their source,
not listed); `vendor/bin/koolreport spec inputs report.json` prints it, and the MCP tool `koolreport_spec_inputs`
returns it.

Measured (`ai-eval/bin/inputs-eval.php`, Haiku, requests such as "shipped or resolved orders in January 2004"
on four reports): with the schema 45 of 48 answers over three runs became the URL values meant; with only the
input names, 7 of 16.

## With an assistant (MCP)

The koolreport/mcp server gives assistants these tools for specs, each named after its command
(`koolreport spec check` is `koolreport_spec_check`): `koolreport_spec_check` (every problem with its path), `koolreport_spec_explain` (the explanation above, to show the person before they rely on the numbers),
`koolreport_spec_inputs` (the inputs as JSON Schema), `koolreport_spec_eject` (the spec as KoolReport PHP, also
for Laravel), and the prompt `koolreport_plan_report`: from a request it asks only what a spec cannot default
(measure, grain, scope, comparison, audience) and records the answers in `about`.

## Errors

An invalid spec raises `\koolreport\spec\SpecException` listing every problem with its path, e.g.
`data.sales.steps[1].group: needs at least one aggregate, e.g. "sum": ["amount"]`.

`\koolreport\spec\Validator::check($spec, $options)` returns `errors` and also `warnings`: things that run
but are probably not meant, e.g. an `allowAll` param bound in SQL without handling All (All would match
nothing), a param without a default, or an options store that reads a param missing from `dependsOn`.
