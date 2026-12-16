# Scale benchmarks

Status: living document. The budgets are the constants of
[`tests/Benchmark/ScaleBenchmarkTest.php`](../../tests/Benchmark/ScaleBenchmarkTest.php);
change them there and here together.

The integration suite proves that grids and exports are correct on a few hundred
rows. This suite measures what they cost on the tables they were built for:
a grid over **2,000,000 rows** and a queued export of **500,000 rows**, on
PostgreSQL 16.

## Running it

```bash
composer benchmark   # provisions PostgreSQL through Docker, like composer test-integration
```

It also runs every Monday in GitHub Actions
([`benchmarks.yml`](../../.github/workflows/benchmarks.yml)) and on demand from
the Actions tab. Each run publishes its figures in the job summary. It is not
part of the checks on a pull request: seeding millions of rows takes longer than
a push should wait.

## Budgets

A run fails when a measurement exceeds its budget. Requests are timed five times
after a warm-up and the median is compared.

| Measurement | Budget | Measured (2026-12-16, Apple M-series, PHP 8.5) |
| --- | ---: | ---: |
| Cursor grid, first page | 250 ms | 2 ms |
| Cursor grid, page from the middle of the table | 250 ms | 2 ms |
| Cursor grid, filter that matches a fifth of the rows | 250 ms | 2 ms |
| Cursor grid, filter on an unindexed column that matches nothing | 2,000 ms | 27 ms |
| Cursor grid, global search that matches nothing | 2,000 ms | 75 ms |
| Offset grid with exact count and summary, first page | 2,000 ms | 77 ms |
| Offset grid with exact count and summary, page 1,000 | 3,000 ms | 84 ms |
| Queued XLSX export of 500,000 rows, time | 180 s | 9.7 s |
| Queued XLSX export of 500,000 rows, peak memory growth | 32 MB | 5.0 MB |

The budgets are ceilings for a regression, not performance claims. They sit well
above the measured figures so that a run fails when a path changes shape (a
count that became exact, a writer that started buffering) and not when a shared
runner is slow. Times are measured inside the PHP process, from the kernel
receiving the request to the response being built; they exclude the network and
the web server.

## What the figures say

- **A cursor page costs the same anywhere in the table.** That is what
  `#[GridScale(cursorField: …)]` buys, and why the first page and a page from
  the middle share a budget.
- **A filter or search that matches nothing reads the whole table** when the
  column has no index. The fixture's columns have none on purpose, so the figure
  is the worst case. Index the columns a large grid filters by.
- **An offset grid counts the table and sums its summary columns on every page.**
  It works at two million rows; it is the cost `exactCount: false` removes.
- **The queued export's memory does not grow with the rows.** Half a million rows
  cost what fifty thousand do, because the writer appends each row as it
  arrives.

## What is not measured

- Rows as wide as a real ERP document. The fixtures have three to seven columns;
  a forty-column resource costs more per row to hydrate and serialize.
- Concurrent requests. Each measurement runs alone.
- The inline export. It is bounded by `nubit_admin.export.inline_limit` rather
  than benchmarked: past the limit the request is refused, which
  `tests/Integration/Scale/InlineExportTest.php` covers.
