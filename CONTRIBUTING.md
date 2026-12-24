# Contributing

Issues and pull requests are welcome. For a larger change, open an issue first, so we can tell you whether it fits.

You need Linux and the Go version in `go.mod`.

```bash
go vet ./...
go test -race ./...
bash tests/install.sh
```

`tests/install.sh` installs in temporary folders with a test key and a pretend service manager. It changes nothing on your machine. Set `WAAKR_TEST_SYSTEM_IMAGE` to a local Debian image with Go to test an installation as root in a container without network. `WAAKR_TEST_JOURNAL=1` does change the machine it runs on, so only use it on one you can throw away.

* Add a test for a change in behaviour.
* A change to a report also changes [docs/payload.md](docs/payload.md) and [contract/tick-v1.json](contract/tick-v1.json).
* Think twice before sending something new. What the agent sends has to be needed by something in Waakr.
* Never put a real key, hostname or customer name in code, tests or an issue.

| Folder | What is in it |
| --- | --- |
| `cmd/waakr-machine` | The commands |
| `internal/agent` | Reading the machine and reporting |
| `internal/update` | Checking and switching releases |
| `contract` | Example data the tests compare with |
| `tests` | Tests of the installer |

## Releasing

Publish a GitHub release with a tag such as `v1.2.3`. The [release workflow](.github/workflows/release.yml) tests, builds, signs and attaches the files. Servers install it the following night, so release only what may reach every server.
