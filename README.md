<p align="center"><a href="https://sukarix.com" target="_blank"><img src="https://raw.githubusercontent.com/sukarix/docs/main/src/images/sukarix-logo.svg" width="400" alt="Sukarix"></a></p>

[![CI](https://github.com/sukarix/sukarix/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/sukarix/sukarix/actions/workflows/ci.yml)
[![Latest stable version](https://img.shields.io/packagist/v/sukarix/sukarix)](https://packagist.org/packages/sukarix/sukarix)
[![Total downloads](https://img.shields.io/packagist/dt/sukarix/sukarix)](https://packagist.org/packages/sukarix/sukarix)
[![License](https://img.shields.io/packagist/l/sukarix/sukarix)](https://packagist.org/packages/sukarix/sukarix)
[![PHP](https://img.shields.io/packagist/php-v/sukarix/sukarix)](https://packagist.org/packages/sukarix/sukarix)

# Sukarix

Build server-rendered sites, JSON APIs and command-line workers with PHP 8.4+ and the Fat-Free Framework. Sukarix provides application bootstrapping, dependency injection, access rules, SQL models, sessions and structured logging.

## Get started

Start with the [application skeleton](https://github.com/sukarix/application).

```sh
composer create-project sukarix/application my-app
cd my-app
composer serve
```

For an existing application, run `composer require "sukarix/sukarix:^0.5.1"`.
Install `php-amqplib/php-amqplib:^3.7` separately if you use the RabbitMQ publisher.

[Documentation](https://docs.sukarix.com/) · [Release notes](https://github.com/sukarix/sukarix/releases) · [Testing with Statera](https://github.com/sukarix/statera)

## Session storage and scheduled cleanup

With `session.table = CACHE`, each write refreshes the server-side expiry.
Set `session.lifetime` in seconds. It defaults to PHP's positive
`session.gc_maxlifetime`, then 3600. Browser cookie lifetime is independent.
Older entries acquire the configured lifetime on their next write.

Schedule `Sukarix\Actions\Core\SessionsClean->execute` on a CLI route to
remove expired SQL rows, folder entries and legacy Redis entries. Redis
cleanup requires SCAN, MGET and permission to run a conditional deletion
script via EVAL. Redis TTLs continue working independently of that job.

The job uses the active cache prefix. If the CLI host and public hosts have
different cache seeds, list the additional **actual cache prefixes** owned by
the application in the F3 configuration, for example:

```ini
session.cleanup_prefixes = web1,web2
```

Use letters, digits, underscores and hyphens. Wildcards are ignored.
Only list prefixes with the same session lifetime and serializer.

For long-lived forms, applications using the built-in session may call
`keepTokenAlive()` on an authenticated page load or after a validated
request. This is opt-in. A live token keeps its value, and a new request
with an expired token must deliver the replacement to the client.

## Development

Run `composer install` with Xdebug and PDO SQLite enabled, then `composer check` for PHP lint, Statera and PHPStan. Run `composer coverage` for coverage reports.

Read the [contribution guide](.github/CONTRIBUTING.md), [code of conduct](.github/CODE_OF_CONDUCT.md) and [security policy](.github/SECURITY.md).

## License

[MIT](LICENSE)
