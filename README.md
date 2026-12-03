# friendsofmago/mago-mockery

[![ci](https://github.com/FriendsOfMago/mago-mockery/actions/workflows/ci.yml/badge.svg)](https://github.com/FriendsOfMago/mago-mockery/actions/workflows/ci.yml)
[![CodSpeed](https://img.shields.io/endpoint?url=https://codspeed.io/badge.json)](https://app.codspeed.io/FriendsOfMago/mago-mockery?utm_source=badge)
[![Packagist version](https://img.shields.io/packagist/v/friendsofmago/mago-mockery.svg)](https://packagist.org/packages/friendsofmago/mago-mockery)
[![Packagist downloads](https://img.shields.io/packagist/dt/friendsofmago/mago-mockery.svg)](https://packagist.org/packages/friendsofmago/mago-mockery)
![PHP](https://img.shields.io/badge/php-%5E8.1-777BB4)
[![Mago](https://img.shields.io/badge/mago-%5E1.60.2-blue)](https://github.com/carthage-software/mago)
[![Mockery](https://img.shields.io/badge/mockery-%5E1.6-red)](https://github.com/mockery/mockery)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

Mockery 1.6 static analysis extension for [Mago](https://github.com/carthage-software/mago). It types mocks as the mocked class intersected with `Mockery\MockInterface`, so `mago analyze` checks calls on a mock like calls on the real class.

Read the full documentation at [friendsofmago.github.io/mago-mockery](https://friendsofmago.github.io/mago-mockery/).

## Install

You need PHP 8.1 or newer, Mago `^1.60.2`, and Mockery `^1.6`.

```shell
composer require --dev friendsofmago/mago-mockery
```

Register Mockery's library path and the bundled worker in `mago.toml`:

```toml
[source]
includes = ["vendor/mockery/mockery/library"]

[extension-hosts.mockery]
command = ["php", "-d", "xdebug.mode=off", "-d", "pcov.enabled=0", "-d", "memory_limit=512M", "vendor/bin/mago-mockery-worker"]
workers = 1
# Optional. Default is off. Set to "1" to report unknown mocked method names.
# environment = { MAGO_MOCKERY_STRICT_METHODS = "1" }
```

Validate the worker and run the analyzer:

```shell
vendor/bin/mago extension validate
vendor/bin/mago analyze
```

## Documentation

- [Install](https://friendsofmago.github.io/mago-mockery/setup/install/) and [Configuration](https://friendsofmago.github.io/mago-mockery/setup/configuration/)
- [The worker](https://friendsofmago.github.io/mago-mockery/setup/worker/) and [Composition](https://friendsofmago.github.io/mago-mockery/setup/composition/)
- [Mocks and spies](https://friendsofmago.github.io/mago-mockery/analyzer/mocks-and-spies/), [Expectations](https://friendsofmago.github.io/mago-mockery/analyzer/expectations/), and [Named mocks](https://friendsofmago.github.io/mago-mockery/analyzer/named-mocks/)
- [Strict mode](https://friendsofmago.github.io/mago-mockery/analyzer/strict-mode/) and [Diagnostics](https://friendsofmago.github.io/mago-mockery/analyzer/diagnostics/)
- [Development](https://friendsofmago.github.io/mago-mockery/development/) and [Limitations](https://friendsofmago.github.io/mago-mockery/limitations/)

## License

MIT. See [LICENSE](LICENSE).
