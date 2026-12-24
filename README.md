# Waakr Agent for Laravel

[![Latest version](https://img.shields.io/packagist/v/kobaltdigital/waakr-agent.svg?style=flat-square)](https://packagist.org/packages/kobaltdigital/waakr-agent)
[![Tests](https://img.shields.io/github/actions/workflow/status/kobalt-digital/waakr-laravel-agent/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/kobalt-digital/waakr-laravel-agent/actions/workflows/run-tests.yml)
[![Total downloads](https://img.shields.io/packagist/dt/kobaltdigital/waakr-agent.svg?style=flat-square)](https://packagist.org/packages/kobaltdigital/waakr-agent)

[Waakr](https://waakr.com) watches websites, servers and scheduled tasks, and tells you when something breaks. This package reports what Waakr cannot see from the outside: whether your scheduler and queue workers still run, whether the database and cache answer, and whether each scheduled task finished.

You need a Waakr account to use it. Without a key the package sends nothing and schedules nothing.

## Installation

You need PHP 8.2 or higher, Laravel 12 or 13, and the scheduler in cron:

```
* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
```

1. Install the package.

   ```bash
   composer require kobaltdigital/waakr-agent
   ```

2. Open your app's Monitor in Waakr, switch on **App health** and create an Agent key. Put it in `.env`.

   ```dotenv
   WAAKR_KEY=waakr_agent_...
   ```

3. Deploy. The Monitor shows the first report within a minute or two.

Give each environment its own Monitor and its own key. Are you using `kobaltdigital/pingpong-agent`? It keeps working. See [upgrading from pingpong-agent](docs/upgrading-from-pingpong.md).

## What it sends

The Agent only sends. It opens no port, takes no commands from Waakr and never throws into your app.

| Report | When | What is in it |
| --- | --- | --- |
| Handshake | On the first boot, then hourly | Versions of the Agent, PHP and Laravel, the operating system and the number of cores |
| Tick | Every minute, from your scheduler | Whether the database, cache and queue answer and how fast, failed jobs, PM2 and Supervisor processes, environment, debug and maintenance mode, whether Flare accepts errors, the account the app runs as, and your own metrics |
| Check-in | When a scheduled task starts, finishes, fails or is skipped | The task, its schedule and how the run went |
| Inventory | When `composer.lock`, PHP or Laravel changes | The packages in your lock file and their versions, so Waakr can warn about vulnerable ones |

Every report also names the server: its hostname, machine id, operating system and kernel.

It never sends the contents of your database, requests, sessions, logs or `.env`. When a check or a scheduled task fails, it sends the message of that error, at most 255 characters. Such a message can name a host or a table. The arguments of scheduled tasks and of the app's own Supervisor processes are sent as they are written. Nothing in a message or an argument is masked, only cut off, so keep passwords and tokens out of both. Of a Flare key it sends the first 8 characters of a hash.

[What the Agent sends](docs/what-it-sends.md) explains every report and what it costs your app. [Payloads](docs/payloads.md) lists every key.

Load, memory and disk belong to the server, not to one app. The [machine agent](https://github.com/kobalt-digital/waakr-machine-agent) reports those, once for every app on the machine. Only inside an ECS task does this package report them itself.

## Configuration

| Variable | Default | Meaning |
| --- | --- | --- |
| `WAAKR_KEY` | none | The Agent key of the Monitor |
| `WAAKR_ENABLED` | `true` | Set to `false` to silence the Agent and keep the key, for example on a laptop with a copy of the production `.env` |
| `WAAKR_TICK_MINUTES` | `1` | Minutes between ticks. It must divide 60: 1, 2, 3, 4, 5, 6, 10, 12, 15, 20 or 30 |
| `WAAKR_FLEET` | automatic | One name for containers that replace each other, so Waakr keeps them as one server. Found automatically on ECS and for a Kubernetes Deployment |
| `WAAKR_ENDPOINT` | `https://ping.waakr.com` | Where the Agent reports to |

The Agent is always silent while your tests run (`APP_ENV=testing`).

To choose which signals a tick carries, publish the [configuration file](config/waakr-agent.php) and remove a class from `signals`.

```bash
php artisan vendor:publish --tag="waakr-agent-config"
```

A published file keeps the list it was published with. Add new signals to it yourself after an update. The scheduler's user must be able to run `supervisorctl status` for `Signals\Supervisor`.

## Scheduled tasks

Every task in your schedule reports by itself. A task can set its own limits, in minutes:

```php
Schedule::command('backup:run --only-db')
    ->dailyAt('03:00')
    ->waakr(maxRuntime: 240, grace: 10);
```

Give a closure a name (`->name('prune-exports')`), or the Agent skips it. Tasks that run more than once a minute are not reported.

## Metrics

An app can report numbers of its own, such as orders waiting or how far an import lags behind. Register each one once, in a service provider, with a closure that reads it:

```php
use KobaltDigital\Waakr\Waakr;

public function boot(): void
{
    Waakr::metric('orders.pending', fn () => Order::pending()->count());
    Waakr::metric('import.lag', fn () => Import::lagInSeconds(), unit: 'seconds');
}
```

The Agent reads every metric once per tick, on the server that ticks, and Waakr charts it on the Monitor. Nothing in a request or a job sends a metric, so the closure runs as often as the tick does, no matter how busy the app is. Keep it as cheap as the other signals: a count on an indexed column, not a report.

The rules keep the data clean:

- A name is lower case words split by dots, at most 64 characters: `orders.pending`, `queue.import_wait`. A name is a series, so put no ids or customers in it.
- A unit is `count` (the default), `percent`, `ms`, `seconds` or `bytes`.
- An app reports at most 20 metrics. Registering a name again replaces it.
- A value is an integer or a float, finite and at most `1e15` either side of zero.

A name, unit or registration outside these rules is ignored with a warning in the log. A closure that throws or reads anything else is left out of that tick with a warning. Neither ever breaks the app or the tick. Waakr checks the same rules again, and keeps at most 50 different names per Monitor.

## Removing it

```bash
composer remove kobaltdigital/waakr-agent
```

Delete `WAAKR_KEY` from `.env`, `config/waakr-agent.php` if you published it, and the folder `storage/framework/waakr-agent`. Then revoke the key in Waakr.

## Help and security

* Waakr customers get support through Waakr.
* Found a bug in the package? [Open an issue](https://github.com/kobalt-digital/waakr-laravel-agent/issues).
* Found a vulnerability? Report it privately, as described in [SECURITY.md](SECURITY.md).
* Want to change something? Read [CONTRIBUTING.md](CONTRIBUTING.md).

Releases are listed in the [changelog](CHANGELOG.md).

## License

MIT. See [LICENSE.md](LICENSE.md). Built by [Kobalt Digital](https://kobaltdigital.nl).
