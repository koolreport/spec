# Change Log

## Version 0.2.0
1. Params as the report's inputs: types `dateRange` and `date` with relative dates (`last 12 months`,
   `current quarter`, `year to date`, `3 days ago`), `label`, `options` (a list, or from a data store),
   `allowAll`, `dependsOn` (cascading choices), `min`/`max`, `control`. Invalid request values fall back to the
   default with a notice.
2. References `@range.start`, `@range.end` and `@param.all` in query params; `"@param"` in `filter` and `limit`
   steps (a filter on All or an empty value is left out); `param('name')` in expressions; `{param}` in the
   title, headings and texts.
3. An input form for every param with a label, submitted with GET: plain HTML controls, KoolReport Pro's
   DateRangePicker and Select2 when installed. `{"form": [...]}` in the layout places it.
4. `about`: purpose, definitions and assumptions, shown folded under the title.
5. `Validator::check()` returns warnings as well as errors.

## Version 0.1.0
1. First release: SpecReport (JSON specs, YAML with symfony/yaml), the validator, safe expressions, strict mode.
