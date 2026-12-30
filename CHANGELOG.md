# Change Log

## Version 1.0.3
1. The Excel workbook that follows the page has the row of totals whenever the page's table shows one; before, only with `"showFooter": true`
2. The explanation says "is empty" and "is not empty" for the conditions `= ""` and `!= ""`
3. A Table shows an empty cell for a value the database does not know (NULL), no longer 0; number columns need core 6.8.4 for it
4. The change on a Card with a `baseValue` is grey, no longer green or red: more is not always better (costs). Your own `cssStyle` stays as it is
5. `cube` takes `"emptyValue"`: what a cell without rows holds, such as `null` for an empty one; it is 0 as before when not given
6. Eject: a list to choose from is wide enough to read what is chosen

## Version 1.0.2
1. Security: the value of a param in the title of a chart (`"title": "{country}"`) is always shown as text, in the page and in ejected PHP
2. Security, strict mode: every form of JavaScript that a widget would run is refused in its settings

## Version 1.0.1
1. A PDF or picture that follows the page says what was chosen in the page's form ("Year: 2026"), at the form's place, as the Excel workbook does; before, a printed amount came without the year it was of. Ejected print views too
2. Security, strict mode: a column's name or label can no longer carry HTML or JavaScript into the page, whether it is written in the spec (an error) or comes with the data, as from `transpose` or `cube` (shown as text)
3. Security, strict mode: a text of the data that begins a tag is shown as text by charts and pivot tables too, in tooltips, legends and headers (`<b` is shown as `‹b`); before, only Table and DataTables did
4. Eject: line breaks and `?>` in notes, column names and formulas stay inside their comments
5. Eject with `"strict" => true`: the PHP shows data as text as well (`escapeHtml`, and a small method `textOnly()` for charts). Without it, ejected code is as before
6. CSV: a column's name that a spreadsheet would run as a formula is written as text, as values are; a quote after a backslash no longer ends the text. A negative amount that the database gives as text (`"-12.50"`) is a number again, before it was written `'-12.50`
7. Security, strict mode: the settings of a widget may hold no address (`http://...`, `file://...`, `url(...)`, `../a.png`), and pages printed by Chrome load only their own files; `images/a.png`, `path://...` and base64 pictures stay allowed

## Version 1.0.0
1. Datasets: values set in PHP (`params`) are fixed; a spec may replace only the new `defaults`. A spec that binds a fixed value is an error
2. Strict mode: no HTML in widget settings, options and inline rows; Tables show data as text; only a list of widget and column settings, with values of the kind each takes
3. Keys starting with `x-` hold data for editors and other tools; the runtime, the validator, the explanation and eject ignore them
4. Optional `"id"` on layout nodes and steps, unique in the spec: errors and warnings carry it, the explanation names it, the page marks the node with `data-spec-id`
5. `{"row": [nodes]}` puts nodes side by side on a 12-column grid, each with an optional `"span"`; stacked on narrow screens
6. The JSON Schema gives every property a title and a description, for editor forms and AI assistants
7. `Catalog`: the datasets a spec may read with their columns, and the columns, rows and first rows after each step of a store. Datasets take `label`, `description` and `columns` (labels, types, hidden columns removed after the query)
8. The PHP option `"query"` (the URL values the form keeps) is now `"request"`; `"query"` is still read. The stable PHP API is listed in docs/SPEC.md; the rest is marked `@internal`
9. `group` keeps only its `by` and aggregated columns (before 1.0 the other columns stayed, holding each group's first value)
10. New steps `shuffle`, `transpose` (`true`, or `"firstColumn"` to name the columns from the first column), `typeAssure`, `columnsSort` (`"asc"`/`"desc"`) and `jsonSpread`; `cube` takes `row` and `column` each optionally, and needs an aggregate
11. Strict mode allows Table `removeDuplicate` and `headers`, DataTables `plugins` (by name) and `rowspan`, the ApexCharts column setting `combination` (one series of several columns), and `series` on Chart.js `BubbleChart` and `ScatterChart` (with Chart.js `scale`) and D3 `ScatterChart`. The bare word `"function"` (Google's `curveType` for smooth lines) is not taken for JavaScript
12. A step given as an empty object (`"group": {}`) is reported as "is empty: it needs ...", and the schema requires at least one key in object steps
13. A `PivotTable` on a store that does not end with a `pivot` step is an error (before, the page failed in PHP), and so is any other widget on a store with a `pivot` step (its result is an index only a PivotTable reads); the guide says so and points to `cube` for one column per value
14. Eject writes the spec into a comment block at the end of the report class, and `Ejector::import()` / `koolreport spec import` read it back (saying which files were changed since); `"embedSpec" => false` leaves it out. `SpecReport::read()` (the spec as written, `x-` keys included) is public
15. A `between` or `notBetween` filter needs two ends (`["amount", "between", 100, 500]`) or a dateRange input (`["orderDate", "between", "@period"]`); before, other forms (such as both ends in one list) were accepted and kept no rows
16. `Converter::convert()` and `koolreport spec convert <ReportName.php> [ReportName.view.php]`: a report written in PHP becomes a spec (data sources by name, queries, processes, params and inputs, widgets, layout), parsed and never run; what has no spec form is listed with its file, line, code and kind. Needs nikic/php-parser 5 and PHP 7.4+ (suggested, not required: running specs still needs PHP 7.0)
17. The MCP tool `koolreport_spec_convert` (with koolreport/mcp) returns the converted spec and the not-converted list; data source settings are never returned
18. `{param}` in a widget's `"title"` shows the param's value, as in headings (escaped where the widget prints its title as HTML: Card, amazing cards, drill-down)
19. Expression functions `daysBetween(from, to)` (whole days) and `today()` (the report's today, the option `"today"`)
20. A `calculate` column whose expression gives text (`&`, `concat`, `date`, `if` with text branches, ...) is typed as text; before, every calculated column was a number, so a Table formatted a text column as 0
21. Strict mode allows the PivotTable setting `headerMap` as an object of text to text, so a header reads "Revenue" instead of "amount - sum"
22. A data store can take another store's rows: `{"from": "orders", "steps": [...]}` goes on from the rows of `orders` after its steps, so stores that share their first steps write them once and the source is read once (also in strict mode, in eject and in the explanation). Stores read each other in a chain, never in a cycle (through `from` or `join`)
23. `Converter`: stores that branch from one pipeline (`->saveTo($node)`, `$node = ...`, a chain going on after a data store, `$this->dataStore("x")->filter(...)` in the view) become `from` stores instead of repeating the source and its steps
24. `Columns`: the columns a step reads and makes, and the columns after each step. The validator warns about a step that reads a column the store does not have at that point (with the columns it has, and a hint when a `copy` is written the wrong way round) and about a Google or Chart.js chart given one column (it draws no values), wherever the columns are known without running (inline rows, datasets with declared columns, the stores those feed)
25. `Converter`: a view variable that PHP code changes after it is set (`$cols[] = ...`, `array_push($cols, ...)` in a loop) is listed as not converted instead of being taken at its first value (a chart got only its first column)
26. The option `"limits"`: in strict mode, by default, a report stops with a `LimitException` naming the store when a source, a join or a data store has more than 100,000 rows or the report runs longer than 20 seconds (`"limits" => array("rows" => ..., "seconds" => ...)` to change them, `false` for none; none outside strict mode unless given). docs/SPEC.md has a Security model section: what a spec cannot do in strict mode, and what stays the developer's job
27. `exports`: the files the whole report can be downloaded as, by name, as many of each type as you like: `"exports": {"pdf-1": {"type": "pdf"}, "excel-1": {"type": "xlsx"}}`. An export node without `data` links to them (`{"export": ["pdf-1", "excel-1"]}`), `exportFile("pdf-1")` makes one in PHP. Each follows the page, or shows items of its own. Eject writes a view (`ReportNamePdf1.view.php`) and a method (`makePdf1()`) for each. `{"export": ["csv", "xlsx"], "data": "orders"}` works as before
28. Exports of the type `pdf`: `paper`, `orientation`, `margin`, `header`, `footer`, and a `layout` of its own instead of the page on paper; `"pageBreak"` and `"only": "screen"/"print"` on items. The PHP option `"export" => array("pdf" => ...)` picks the engine: PhantomJS (default), Chrome, mPDF or the cloud; `Pdf::warnings()` lists what an engine leaves out
29. Ejected code: an input filled from a data store, or a column with a `format`, no longer gets a double comma (invalid PHP) when its settings take several lines
30. Exports of the type `xlsx` (KoolReport Pro: koolreport/excel): one sheet per table, the charts of its data beside it as Excel charts, cards on a "Summary" sheet (`Excel::warnings()` lists what Excel does not draw); or `sheets` of its own, with texts, inputs, figures, tables (columns, number formats, widths, totals, order, first rows, header colors), pivot tables and Excel charts, each below, right of or under the others, wherever the rows end
31. Fixed in every Excel download, ejected ones too: a text from the data such as `=1+1` was written as a formula (and `1e5`, `+84...` as numbers), a value of the form `{"excelWidget": true, ...}` was run as an instruction of koolreport/excel, and numbers and dates lost the format of their column
32. Exports of the types `png` and `jpg`: what a PDF would show as one long picture, as wide as its `paper`. PhantomJS, Chrome and the cloud make them, mPDF does not: the PHP option `"export" => array("image" => ...)` can name another engine than the PDF's
33. Exports of the types `ods` (OpenDocument) and `xls` (Excel 97-2003): the same workbook without its charts, with the number and date formats (which PhpSpreadsheet leaves out of an `.ods`)
34. Exports of the types `csv` and `json`: the rows of one data store, built in. `columns` picks and orders them; a CSV also takes labels, a `delimiter` and `"header": false`
35. `koolreport-spec convert` also takes the views a report exports and its export script: each PDF, picture and Excel view becomes an export of its own (`pdf-1`, `pdf-2`, `excel-1`, ...) with its script's paper, and `exportToODS()`, `exportToCSV()` and `exportToJSON()` become exports too
36. An input written where a column is named (`"group": {"by": "@dim"}`, a sort, a join, a widget's `columns`, ...) is an error that says so; before, the report ran on a column that is not there. A column the data is known to have under that very name still works; any other `"@name"` is taken as a column's name, with a warning where the columns are not known
37. A `PivotTable` whose `measures` name one its `pivot` step does not make, or whose `rowDimension` or `columnDimension` is not `row` or `column`, is an error that lists the measures there are; before, the page showed "-" in every cell, or the total alone

## Version 0.1.0
1. First release: describe a report in JSON (data, pipeline, widgets, layout), validated before it runs; expressions without `eval()`; strict mode for specs from untrusted authors
2. Inputs: date ranges with relative dates, choices from data, dependent lists, an input form; values in the URL
3. Readable reports: `about`, `note`, `koolreport-spec explain` and the `"explain"` option
4. Eject a spec as ordinary KoolReport PHP, or as a Laravel report with `--framework=laravel`
5. Drill-down (`"drill"`, `"when"`, breadcrumb) and export (CSV; Excel with KoolReport Pro)
6. Extensions registered in PHP (steps, functions, layout sections), used by name in a spec
7. `koolreport-spec inputs` gives a report's inputs as JSON Schema
8. Widget settings are checked against the options each widget reads
9. Requires PHP >= 7.0 and koolreport/core >= 6.8.1
