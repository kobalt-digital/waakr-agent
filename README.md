# Waakr machine agent

[![Tests](https://github.com/kobalt-digital/waakr-machine-agent/actions/workflows/test.yml/badge.svg)](https://github.com/kobalt-digital/waakr-machine-agent/actions/workflows/test.yml)
[![Latest release](https://img.shields.io/github/v/release/kobalt-digital/waakr-machine-agent?style=flat-square)](https://github.com/kobalt-digital/waakr-machine-agent/releases/latest)

A small program that tells [Waakr](https://waakr.com) how a Linux server is doing: load, memory, disks, waiting updates and which account keeps it busy. You install it once per server.

It is one file without dependencies, for amd64 and arm64. It opens no port, takes no commands and does not run as root. You need a Waakr account to use it.

## Installation

Create a machine key in Waakr under **Servers**, **Add server**, and run:

```bash
curl -fsSL https://waakr.com/install.sh | sudo WAAKR_KEY=waakr_machine_... bash
```

Would you rather read the script first? It is [install.sh](install.sh) in this repository.

```bash
curl -fsSLO https://waakr.com/install.sh
less install.sh
sudo WAAKR_KEY=waakr_machine_... bash install.sh
```

The server shows its first readings within a minute or two. The script needs `curl` and `openssl`.

On shared hosting you leave out `sudo`. The agent then installs in your home directory and reports only what your account can see. See [operating the agent](docs/operating.md) for hosts without services, firewalls and other options.

## What it puts on your server

| What | Where |
| --- | --- |
| The program | `/usr/local/lib/waakr-machine` |
| The machine key and address, readable by root and the agent | `/etc/waakr-machine/config.json` |
| What it remembers between reports | `/var/lib/waakr-machine` |
| The service | `/etc/systemd/system/waakr-machine.service` |
| A daily update check, and the script below every minute | `/etc/cron.d/waakr-machine` |

Only the installer needs root. It adds two system users that cannot log in:

* `waakr-machine` runs the agent. It can read only what every account on the server can read.
* `waakr-machine-journal` may read the system journal. It runs one short script that copies the lines about processes the kernel killed for lack of memory. It cannot read your machine key, and the agent cannot change the script. A server without a systemd journal does not get this user.

Without root everything goes in `~/.local/lib/waakr-machine`, `~/.config/waakr-machine` and `~/.local/state/waakr-machine`, with your own crontab.

## What it sends

Once a minute, to `https://ping.waakr.com`:

* **The server:** hostname, machine id, operating system, kernel and number of processors.
* **How busy it is:** load, processor time, memory, swap, pressure, and the space on every local disk.
* **Maintenance:** uptime, whether a reboot is needed, which updates wait, and which packages were installed, updated or removed.
* **Processes per account:** how many, and their processor time and memory. Only for the busiest accounts, at most 14, and those someone follows in Waakr.
* **Processes the kernel killed** for lack of memory in the last 24 hours.

While someone has the live graph open in Waakr, it also sends one reading a second to `https://live.waakr.com`.

It does **not** send:

* file names, file contents, logs or environment variables;
* a list of the accounts on your server;
* command lines. The agent reads them to recognise groups such as `php-fpm: shop` or `node server.js`, and sends only that name.

[What a minute report contains](docs/payload.md) lists every key, with an example.

## Updates

Once a day the agent looks for a new release in this repository. It installs a release only when the signature matches the key built into the agent and the checksum matches the file. If the new version does not get three reports through, the agent goes back to the previous one.

### Checking a release yourself

Every release is built by [a public workflow](.github/workflows/release.yml) from the tagged commit. GitHub records which commit and workflow made each file:

```bash
gh attestation verify waakr-machine-linux-amd64 --repo kobalt-digital/waakr-machine-agent
```

You can also build it yourself and compare. The build gives the same file every time, with the Go version named in the workflow:

```bash
git checkout v1.2.3
bash scripts/build.sh 1.2.3 /tmp/waakr
sha256sum /tmp/waakr/waakr-machine-linux-amd64
```

## Removing it

```bash
curl -fsSL https://waakr.com/install.sh | sudo bash -s -- --uninstall
```

This stops the agent and deletes everything in the table above, including both system users. It needs no key. Leave out `sudo` if you installed without it. Then revoke the machine key in Waakr, or Waakr reports the server as silent.

## Help and security

* Waakr customers get support through Waakr.
* Found a bug? [Open an issue](https://github.com/kobalt-digital/waakr-machine-agent/issues).
* Found a vulnerability? Report it privately, as described in [SECURITY.md](SECURITY.md).
* Want to change something? Read [CONTRIBUTING.md](CONTRIBUTING.md).

Do you want to follow a Laravel app as well? The [Waakr Agent for Laravel](https://github.com/kobalt-digital/waakr-laravel-agent) reports its scheduler, queue and database.

## License

MIT. See [LICENSE.md](LICENSE.md). Built by [Kobalt Digital](https://kobaltdigital.nl).
