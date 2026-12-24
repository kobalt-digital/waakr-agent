# Upgrading from pingpong-agent

Waakr used to be called PingPong. Both Composer packages come from this repository and hold the same code.

Applications using [`kobaltdigital/pingpong-agent`](https://packagist.org/packages/kobaltdigital/pingpong-agent)
can keep that requirement. To switch names, replace the original requirement
in `composer.json` with `"kobaltdigital/waakr-agent": "^1.13"`. Update both
names in one operation so the application keeps a single agent.

```bash
composer update kobaltdigital/pingpong-agent kobaltdigital/waakr-agent
```

Keep the existing Monitor key.

The Agent reads `WAAKR_*` first, then the original published settings in
`config/pingpong-agent.php`, then `PINGPONG_*`. It recognises the former
production defaults in the original published file. Explicit environment
URLs and custom destinations are preserved. If the application has
published `config/waakr-agent.php`, its values take precedence over the
package defaults.

For versions through `v1.12.2`, set
`PINGPONG_ENDPOINT=https://ping.waakr.com` to change only the destination.
From `v1.13.0`, use `WAAKR_ENDPOINT=https://ping.waakr.com` to override
an older published default. Use the base URL without `/api`. Refresh the
configuration cache if the application uses one and restart long running
workers so they read the new settings.

Use `KobaltDigital\Waakr` for new PHP code. Let Laravel discover the
provider automatically. The package registers `KobaltDigital\Waakr\WaakrServiceProvider`
and accepts an existing registration of the original provider. The original
`pingpong:ping` command, `->pingpong()` macro,
`KobaltDigital\PingPong\PingPong::metric()` and published signal classes
remain available. Existing servers keep their pending check-ins and
connectivity state in `storage/framework/pingpong-agent/<server>`.
