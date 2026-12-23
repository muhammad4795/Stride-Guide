# Stride Guide

A full-stack running journal that helps amateur runners compare their next run with a completed workout. Select a manual or Polar run, enter sleep and perceived stress, and see a suggested adjustment to duration or effort with an explanation.

![Stride Guide dashboard showing weekly running statistics with fictional data](docs/dashboard.png)

## Try the interface

With Node.js 22 or 24 installed, run this from the repository root.

```sh
node web/tests/polar_preview.cjs
```

Open the [local demo](http://127.0.0.1:8196/?training=full#dashboard). Explore the calendar, choose a reference run and open Analytics. The preview uses fictional fixtures, runs on loopback and needs no account, watch, database or API key. Different views use independent sample periods. Stop it with Ctrl+C.

## Engineering highlights

- **Workout ingestion** through Polar AccessLink OAuth and manual entry, with duplicate prevention, review and revision checks.
- **Recommendation workflow** with a PHP JSON API, a private Python inference service and an explicit rules-only fallback when the model cannot be verified.
- **History** with saved assessment snapshots, retry protection and owner-scoped MariaDB queries.
- **Personal analytics** with calendar shortcuts, weekly comparisons and a median heart rate comparison for similar recorded runs. Missing measurements remain visible as gaps.

## How a recommendation works

1. PHP validates the account, selected workout revision and current assessment.
2. A scikit-learn pipeline encodes sleep and stress thresholds and the recorded effort category. A Random Forest classifies the direction as Increase, Maintain or Reduce.
3. PHP checks the direction against the seven-rule policy, resolves duration and effort changes, and saves the result with its decision source.
4. A separate heart rate comparison uses at least three earlier matching runs within 90 days and ±20% of the selected duration. It has no effect on classification.

The model learned project-generated policy labels on synthetic data. It reproduced all 13,236 labels in the reused test partition. A small decision tree achieved the same agreement. This evaluates policy reproduction only. The project does not establish that a suggested workout is safe, optimal or effective.

## Code map

| Component | Implementation |
|---|---|
| Browser | [HTML, CSS and vanilla JavaScript](web/public) |
| API | [PHP controllers, services, repositories and validation](web/src) |
| Storage | [MariaDB schema migrations](database/migrations) |
| Inference | [Versioned model, worker and checks](ml/deployment/flags_rf_v1) |
| Research | [Python experiments](ml) |
| Tests | [Browser fixtures and regression suites](web/tests) |

## Run focused checks

```sh
node web/tests/training_ui.cjs
node web/tests/insights_ui.cjs
php web/tests/heuristic_v04.php
```

These checks require no live account. Other integration scripts assume a dedicated development environment and may write test data. Run them only in an isolated installation.

## Local development

The full application was developed with PHP 8.2, PDO MySQL, cURL, MariaDB 10.4 and Python 3.12.16 on Windows. For a clean installation use a separate empty database and apply [migrations](database/migrations) 001 through 006 in numerical order. Copy .env.example to .env, set your own restricted database credentials and enable recommendation history. Keep Polar disabled unless you supply your own developer credentials and token encryption key.

Start the private site from the project root with `php tools/serve_private.php`. Open [the local app](http://127.0.0.1:8085/). Use the public directory as the only document root. The local launcher assumes XAMPP at `C:\xamp` and MariaDB on port 3308.

For optional RF inference, open a separate Windows terminal in `ml/deployment/flags_rf_v1`, run `setup.cmd "C:\path\to\python.exe"` with the pinned Python version, then `start.cmd`. Run `check.cmd` in another terminal before setting RF_ENABLED=true in the private .env. The worker creates its own local key. Only load trusted model files. The bundled model, transformer and manifest are integrity checked.

## Public portfolio edition

This snapshot uses original illustrations and synthetic examples. Personal records, credentials, private academic documents, photographs, datasets and previous experiment outputs are excluded. Research scripts referencing external datasets or prior experiment outputs require those inputs separately. The included inference service uses the packaged classifier without retraining.
