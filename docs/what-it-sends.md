# What the Agent sends

Every report goes to one address, `https://ping.waakr.com`, over HTTPS. This page explains each report and what it costs your app. [payloads.md](payloads.md) lists every key with its type and an example.

The Agent never sends the contents of your database, requests, sessions, logs or `.env`. When a check or a scheduled task fails, it does send the message of that error, at most 255 characters. Such a message can name a host or a table. The arguments of scheduled tasks and of the app's own Supervisor processes are sent as they are written. Nothing in a message or an argument is masked, only cut off, so keep passwords and tokens out of both.

A response from Waakr can ask for one thing: to send the task list or the package list again with the next tick. It cannot run code or change a setting in your app.

## Handshake

On the first boot with a key set, the Agent posts its version, the PHP version, the Laravel version, the OS family (`os`) and the number of CPU cores (`cores`) to Waakr. It sends from `app()->terminating()`, after the response has gone out, so no visitor waits on it. A deploy boots the app anyway (`package:discover`, `migrate`), so the handshake usually lands during the deploy. The Agent refreshes the handshake hourly. A new server, endpoint, key or version of the Agent, PHP or Laravel triggers a fresh handshake. After a failure it retries on the first boot at least ten minutes later.

## Tick

`waakr:ping` is added to the app's schedule by the package itself. It runs every minute (or every `WAAKR_TICK_MINUTES`) in the foreground with `withoutOverlapping`, and posts a tick. The tick keeps running while the app is down for maintenance (`php artisan down`), and says so in `app.maintenance`. Queue workers pause while the app is down, so the canary of such a tick does not come back; Waakr should read `app.maintenance` before judging the canary. The tick carries when it was built (`sent_at`, by the app's clock), so Waakr can tell a server whose clock is off. It names the account the app runs as (`unix_user`), and no other account on the server, so Waakr can say which site keeps a machine busy. It proves the scheduler is alive and carries health signals measured on the server that sent it:

- **Database.** Whether the default connection connects, with a 2 second connect timeout, and answers a `select 1`, and how long the query took.
- **Cache.** Whether the default cache store writes, reads and removes a probe key, and how long that took.
- **Failed jobs.** How many jobs landed in the `failed_jobs` table since the previous tick.
- **Queue.** Unless the default queue runs jobs without a worker (`sync`, `deferred`, `background`, `null`), every tick dispatches a small canary job to it. The worker that runs the canary reports it back to Waakr, so Waakr knows the workers are alive and how long a job waited. This is the only report that goes through the queue. On the `database` driver the tick also counts how many jobs wait per queue and how long the oldest due one has waited.
- **The machine, inside an ECS task only.** Load, memory, CPU, pressure, the disk and the host facts below describe the machine, not the app, so on a machine of its own the [machine agent](https://github.com/kobalt-digital/waakr-machine-agent) sends them, once for every app on it, and this Agent leaves them out. A container of an ECS task cannot run the machine agent, so there (where `ECS_CONTAINER_METADATA_URI_V4` is set) the tick still carries them. A Kubernetes pod leaves them out as well: its node runs the pods of other apps too, so its load and memory say little about this one.
  - **Load.** The system load average over 1, 5 and 15 minutes.
  - **Memory.** Total and available memory, swap in use, and since boot the OOM kills and pages swapped in and out.
  - **CPU.** CPU time since boot per state (user, system, idle, iowait, steal and so on), so Waakr can tell busy from waiting.
  - **Pressure.** How much of the last minute tasks waited on CPU, memory or IO (Linux pressure stall information). Left out on kernels without it.
  - **Disk.** Free and total bytes, and total and free inodes, of the disk that holds the app.
  - **Host.** How long the machine has been up, whether it waits for a reboot and which packages asked for it (Debian and Ubuntu), and how many package updates and security updates wait (Ubuntu's update-notifier, read in English only, else `apt list --upgradable` on Debian and a minimal Ubuntu). Left out where none of it can be read.
- **App.** The app's environment (`APP_ENV`), and whether it is in maintenance or debug mode.
- **PM2.** Every process PM2 runs for the scheduler's user, with its status, restarts, uptime and memory. Left out when PM2 is not installed. No PM2 command runs while no daemon does, so the Agent never starts one; the list is then empty. The environment PM2 keeps per process is never sent.
- **Supervisor.** The processes Supervisor runs for this app, with their name, status and uptime, and what they run: the Artisan command with its arguments, or else only the name of the program. Processes of other apps on the server are only counted. When Supervisor's configuration cannot tell whose a process is, for example because the scheduler's user may not read it, its name, status and uptime are sent without what it runs, so the name of another app's process can be among them. Left out when `supervisorctl` is not installed.
- **Metrics.** The app's own numbers, registered with `Waakr::metric()` (see [Metrics](../README.md#metrics)). Left out while the app registered none.
- **Flare.** Whether an exception would reach Flare: which client is installed (`spatie/laravel-flare` or `spatie/laravel-ignition`), whether it has a key, whether reporting is on and the exception handler or log stack hands exceptions to it, and whether the Flare daemon answers when the app sends through it. Once an hour, and right away after the key changes, the Agent asks Flare whether it accepts the key by posting an empty report, which Flare drops without creating an error. Only the first 8 characters of a hash of the key are sent. Left out when no Flare client is installed.

These are raw numbers. Waakr decides what counts as a problem. A check that fails, for example because the database is down, is reported in the tick as a fact rather than thrown into the app. A signal the server cannot provide (memory on macOS, queue backlog on Redis) is simply left out.

The signals are cheap: a few syscalls, a few file reads, one `df -iP` with a 2 second timeout, a few small queries, one `pm2 jlist` on a server that runs PM2, one `supervisorctl status` with a 3 second timeout on a server that runs Supervisor and, once an hour on an app with Flare, an empty report to Flare with a 3 second timeout. The backlog count reads at most 10000 jobs, so a large backlog does not make it slower. The database signals share one connection to the default database, opened once per tick with a 2 second connect timeout that Laravel retries once. An unreachable default database costs the tick about 4 seconds, and no canary is dispatched to a `database` queue on it. Not bounded: a `select 1` that hangs after connecting, connections other than the default, and the cache signal and overlap lock when the cache store is `database`. Collecting them costs less than booting the scheduler that runs them.

Inside a container, load, memory, CPU, pressure, host and cores describe the host machine, not the container's limits.

## Every request

Every request carries the Agent key as a bearer token, the payload `schema`, the hostname of the sending server, its machine id (`/etc/machine-id`), its operating system (`PRETTY_NAME` from `/etc/os-release`) and its kernel release. Requests time out after 5 seconds. Connecting, including DNS resolution, times out after 2 seconds. A DNS failure is retried once within the original 5 second budget, with the same payload. A timeout after connecting is not retried, since Waakr may already have received the report. When Waakr is down, slow or answers with an error, the Agent logs a warning and carries on; it never throws into the app. A `429` means Waakr asked the Agent to slow down, so that tick is skipped rather than retried. The Agent remembers when requests stopped getting through and why (DNS, connect, timeout, TLS, a `5xx` or a `429`), in `storage/framework/waakr-agent/<server>` on new installations, and the first tick that gets through tells Waakr. Waakr can then tell a server that lost its network from a task that went missing. A Check-in that does not get through is kept on disk (at most 750, none older than a day) and sent again, unchanged, right after the next tick that does. Every tick tells Waakr how many still wait. After two requests in a row that got no answer (DNS, connect or timeout), a scheduler process stops trying its Check-ins for at most 60 seconds and keeps them right away, so an outage of Waakr does not hold up the app's own tasks. The tick is always tried. A scheduler that runs in a fresh container every minute has no storage to keep them in, so it goes on trying.

## Check-ins

Every scheduled task the app defines checks in with Waakr when it starts and when it succeeds, fails or is skipped, straight from the scheduler process. Waakr learns the task's cron expression and timezone from the Check-in, so there is nothing to set up per task. The scheduler waits for each of these requests, so a task that runs every minute or two and whose last run succeeded within 5 seconds leaves out the Check-in of its start: its finish says when the run began. Every rarer task, every background task and every run after a slow or failed one sends both. A tick carries a hash of the schedule, and the full task list whenever that hash changes or Waakr asks for it again, so a task removed from the code can be archived in Waakr. A task limited to other environments with `->environments()` is left out of that list, so Waakr does not wait for a run that never comes.

When a task whose start was left out hangs or its process is killed, Waakr hears that it started a little later than it used to, mostly 1 to 2 minutes: the next time the scheduler runs or skips the task, the Agent sends the start that was left out. Only when that scheduler no longer runs either does Waakr report the run as missed instead of as never finished.

A task can set its own limits where it is scheduled, in minutes:

```php
Schedule::command('backup:run --only-db')
    ->dailyAt('03:00')
    ->waakr(maxRuntime: 240, grace: 10);
```

A task is known by its command and arguments, or by the name of a closure or job. Closures need a name (`->name('prune-exports')`); without one they are skipped with a log line. Tasks that run more than once a minute are ignored.

## Inventory

The first tick, and every tick after the PHP version, the Laravel version or `composer.lock` changed, carries the versions and every package the lock pins. Waakr keeps that list per server. When nothing changed, a tick carries only a hash of it.
