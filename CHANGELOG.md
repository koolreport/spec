# Change Log

## Version 0.3.0 (in progress)
1. Format version 1 (spec 1.0): new specs, the examples and the guide write `"version": 1`; a spec with
   `"version": 0`, or without `version`, is read the same.
2. One source for the spec language: the JSON Schema (`schema/report-spec.schema.json`). The names the code uses
   (`src/Vocabulary.php`: steps and their processes, operators, buckets, keys, ...) and the reference tables of
   `docs/SPEC.md` are generated from it (`php generate.php`). `commands.php` defines the `koolreport-spec` commands,
   also read by koolreport/mcp for `koolreport spec ...` and its spec tools.
3. Readable reports: `about.request`; `note` on data stores, steps, inputs and layout nodes; `Explainer` (plain-language
   explanation generated from the spec, Markdown or HTML) and `koolreport-spec explain`; the `"explain"` option shows
   "How this report works" and, per widget, "How was this computed?" (inputs in effect, query and values used, rows
   after each stage); `SpecReport::lineage()`.
4. Full features without code in the spec: steps `copy`, `rowNumber`, `textCase`, `trim`, `dateFormat`, `numberBucket`,
   `aggregate`, `appendRows`; joins `right` and `full`; extensions registered in PHP (option `"extensions"`: steps as a
   Process class or a function returning one, functions for expressions, layout sections), used by name in the spec,
   allowed in strict mode. A name that is not registered is an error, so a spec cannot call PHP by naming it.
   Requires koolreport/core 6.8.1.
5. Eject: `Ejector::eject()` and `koolreport-spec eject` write a spec as an ordinary KoolReport report (class, view
   with a koolreport/inputs form, index.php), with notes as comments, expressions as PHP closures and registered
   closures copied; credentials are left to fill in. Round-trip checked: same data as the spec report.
6. Conditional layout and drill-down: `"when"` on any layout node; `"drill"` on Table and google.* widgets (a click
   sets inputs from the clicked row and clears deeper ones; every level is a URL); `{"breadcrumb": [...]}`. The
   explanation and ejection cover all three. The "All matches nothing" warning is not given for a store shown only
   when its input is set.
7. Data sources added by a report subclass (its `settings()` or traits such as `koolreport\laravel\Friendship`) can
   be named in a spec: source names are checked once the settings are final. Choices from data are computed with the
   same class.
8. Export: `{"export": ["csv", "xlsx"], "data": ...}` download links with the current inputs; CSV built in (byte order
   mark, formula-like text written as text), Excel through KoolReport Pro koolreport/excel; only offered stores;
   `sendExport()` / `exportFile()`; ejected reports export too (Excel with ExcelExportable, CSV with the same writer).
9. Laravel: eject with `--framework=laravel` (option `"framework"`) writes the report under `App\Reports` with
   `koolreport\laravel\Friendship`, a controller, a Blade view and the route; app connections are not copied into the
   class. Checked in a Laravel 13 app: same data as the spec report for every example, exports and drill work.
10. Inputs for assistants: `SpecReport::describeInputs()` and `Params::schema()` give the inputs as JSON Schema
   (labels, types, choices also from data, defaults, limits, the values in effect, a URL example per input);
   every value the schema offers is one the report accepts (tested). For the MCP tools `koolreport_spec_inputs`,
   `koolreport_spec_explain` and `koolreport_spec_eject`. The validator no longer needs koolreport/core loaded.
11. A choice given in another letter case is taken when exactly one choice matches (`?status[]=on+hold` is
   "On Hold"; `ALL` is All); the choice's own spelling is used. An exact match wins; several matches are refused.
12. Consistency: the JSON Schema and the validator agree on all 127 valid specs at hand (examples, eval references,
    model-written specs, `tests/fixtures/all-features.json` using every feature); a `"note"` must be text on inputs
    and layout nodes too (was accepted as a number); the schema says why any step name passes it (registered steps).
13. `koolreport-spec inputs report.json` prints the inputs as JSON Schema. With koolreport/mcp installed, the commands
    are also `koolreport spec explain|inputs|eject|check` (one `koolreport` command for every KoolReport tool);
    `koolreport-spec` stays for koolreport/spec on its own.
14. Widget settings are checked against the options the widget reads (each package's `koolreport-options.json`,
    `WidgetOptions`): a setting it does not read, and a value of a kind it does not work with (for options whose
    type is verified, e.g. Table `"paging": false` turns paging on), are warnings.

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
