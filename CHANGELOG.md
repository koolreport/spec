# Change Log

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
