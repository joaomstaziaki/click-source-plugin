# PHPUnit

In-repo tests for Click Source (installed as `click-source`). They live in this git repo and are **export-ignore** from the WordPress upload zip.

## wp-env (Docker)

```
npm install
npx wp-env start
npx wp-env run tests-cli --env-cwd=wp-content/plugins/click-source composer install --no-interaction
npx wp-env run tests-cli --env-cwd=wp-content/plugins/click-source vendor/bin/phpunit
```

PHP 8.1, plugin + WooCommerce. This is the documented runner.

## Local WP on Windows (no Docker)

`tests/bin/run-tests.ps1` uses Local's PHP (mysqli/mbstring) and a dedicated MySQL database `click_source_plugin_tests` (never the site `local` database). To include the WooCommerce-dependent tests, set `WC_PLUGIN_FILE` to a local site's `woocommerce.php` first.

```
powershell -File tests/bin/run-tests.ps1
```

Requires Local's MySQL running (ports 10010 or 10005).

## What is covered

Include-time `/go/` handling, schema-not-on-storefront, fail-closed aggregates + Throwable rollback, checkout/`wc-api` defer, touch normalization, `click_source_dest_targets_go`, audience purge done-flag.
