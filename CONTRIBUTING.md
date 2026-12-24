# Contributing

Issues and pull requests are welcome. For a larger change, open an issue first, so we can tell you whether it fits.

```bash
composer install
composer test
composer analyse
composer format
```

* Add a test for a change in behaviour.
* A change to what the Agent sends also changes [docs/payloads.md](docs/payloads.md), [docs/what-it-sends.md](docs/what-it-sends.md) and the examples in `tests/Fixtures`. Removing or renaming a key raises the payload `schema`.
* The package must never break the app it runs in: catch, log a warning and carry on.
* Never put a real key, hostname or customer name in code, tests or an issue.

This package has its own releases. The [machine agent](https://github.com/kobalt-digital/waakr-machine-agent) lives in another repository.
