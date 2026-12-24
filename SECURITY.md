# Security

## Reporting a vulnerability

Report it privately through GitHub: open the **Security** tab of this repository and choose [**Report a vulnerability**](https://github.com/kobalt-digital/waakr-machine-agent/security/advisories/new). Please do not open a public issue.

Tell us which version you use, what an attacker could do and how to reproduce it. Leave out real machine keys. We tell you in the report what we found and when a fix is out.

## Supported versions

Fixes go into the newest release. Servers update themselves within a day.

## How the agent is limited

* It does not run as root and has no extra rights. The service sets `NoNewPrivileges`.
* It opens no port. It connects only to the configured Waakr address, the live host that belongs to it, and GitHub for updates.
* No answer from Waakr can run a command, read a file or change a setting. [What Waakr can answer](docs/payload.md#what-waakr-can-answer) lists all of it.
* A machine key can only report for its own server. It cannot read anything from Waakr. If a key leaks, rotate it in Waakr.

## How releases are protected

* The release workflow signs a manifest with the version and the checksums, using an Ed25519 key that only that workflow can use, and only for a release tag.
* The public key is part of the installer and of the program ([release.pub](internal/update/release.pub)). A file that does not match is never installed, wherever it was downloaded from.
* The agent never installs an older version by itself, so an old release with a known problem cannot be offered as an update.
* GitHub attests which commit and workflow built each file, and the build is reproducible. The [README](README.md#checking-a-release-yourself) shows how to check both.
