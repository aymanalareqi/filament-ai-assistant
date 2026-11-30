# Development and tests

[Documentation home](../README.md)

```sh
composer install
composer test
node --test tests/*.test.mjs
```

These tests use SQLite and fake AI. Also run the [host smoke test](installation.md#verify-your-panel) for your application.

## Test attachment previews in Chromium

With the Composer development dependencies, Python Playwright and Chromium installed, run `python3 tests/browser/attachment_preview.py`. Set `PHP_BINARY` or `CHROMIUM_EXECUTABLE` when those executables are outside the defaults. The check starts a loopback Testbench host with a synthetic admin, SQLite database and fake AI responses. It selects a generated PNG in the chat’s Filament picker, follows the review redirect and verifies the native thumbnail’s filename and pixels and a generic document’s filename and binary response before Save.
