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

## Top level

| key | required | what |
|---|---|---|
| `version` | no | `0` |
| `title` | no | shown as the page heading |
| `params` | no | name => `{"type": "string"\|"number"\|"integer"\|"boolean"\|"date"\|"list", "default": ...}`. Values come from PHP (e.g. the URL); undeclared values are ignored |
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
| a join of two other stores | `{"join": {"left": "targets", "right": "actuals", "on": {"productLine": "productLine"}, "type": "inner"}}` (`type`: `inner` or `left`) |

- Put values into SQL only through `params`: `":name"` => a literal, or `"@param"` for a declared param.
  Lists work with `IN (:name)`. Never write values inside the SQL string.
- Any store can add `"steps"`: a list applied in order. Each step is an object with one key.

## Steps

| step | shape |
|---|---|
| `filter` | `[["qty", ">", 0], ["line", "in", ["Ships", "Trains"]]]`; operators `= != > >= < <= contain notContain startWith notStartWith endWith notEndWith between notBetween in notIn` |
| `group` | `{"by": "country" or ["country", "city"], "sum": ["amount"], "count": ["id"], "avg": [...], "min": [...], "max": [...]}`; aggregated columns keep their names |
| `sort` | `{"amount": "desc", "name": "asc"}` |
| `limit` | `10`, or `[10, 20]` for 10 rows after skipping 20 |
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

## Layout

| node | example |
|---|---|
| heading | `{"heading": "Sales"}` |
| text | `{"text": "Figures in USD."}` |
| widget | `{"widget": "google.PieChart", "data": "sales", "title": "...", "columns": {...}, "options": {...}}` |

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
- `Card`: `{"widget": "Card", "data": "totals", "title": "Revenue", "value": "revenue", "baseValue": "lastYear"}`.
  `value` and `baseValue` name columns of the store; the first row is shown.

## Expressions

Used by `calculate` and column `format`. Columns by name (`price`), or any name in brackets (`[unit price]`).

- `+ - * / %`, text join `&`, comparisons `== != < <= > >=`, `and or not`, `cond ? a : b`
- Functions: `round(x, decimals)` `floor` `ceil` `abs` `min(...)` `max(...)` `if(cond, a, b)` `coalesce(a, b, ...)`
  `concat(...)` `upper` `lower` `trim` `length` `substr(s, start, length)` `year(date)` `month(date)` `day(date)`
  `date(date, "d/m/Y")` `number(x, decimals)` (thousands separators)
- Division by zero and arithmetic on null give null. Nothing else can be called.

## Strict mode

`"strict" => true` in the PHP options, for specs written by end users or generated from their questions:
only `dataset`, `rows` and `join` stores (no data sources or SQL), and no JavaScript anywhere (no
`clientEvents`, no `function`/`=>` strings in `options`).

## Errors

An invalid spec raises `\koolreport\spec\SpecException` listing every problem with its path, e.g.
`data.sales.steps[1].group: needs at least one aggregate, e.g. "sum": ["amount"]`.
