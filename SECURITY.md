# Security

## Reporting a vulnerability

Report it privately through GitHub: open the **Security** tab of this repository and choose [**Report a vulnerability**](https://github.com/kobalt-digital/waakr-laravel-agent/security/advisories/new). Please do not open a public issue.

Tell us which version you use, what an attacker could do and how to reproduce it. Leave out real Agent keys. We tell you in the report what we found and when a fix is out.

## Supported versions

Fixes go into the newest release. Update with `composer update kobaltdigital/waakr-agent`.

## What the package can do in your app

* It sends reports to `https://ping.waakr.com`, or to `WAAKR_ENDPOINT` when you set it. An app that uses Flare also asks Flare once an hour whether it accepts the key. Inside an ECS task it reads the task's own metadata address.
* It opens no port and no route. Waakr's answer can only ask for the task list or the package list again.
* It runs a few local commands to read a status: `df`, `pm2 jlist` and `supervisorctl status`, and inside an ECS task `apt list --upgradable`.
* It writes to `storage/framework/waakr-agent` and to your app's cache.
* An Agent key can only report for its own Monitor. It cannot read anything from Waakr. If a key leaks, rotate it in Waakr.
