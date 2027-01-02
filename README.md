<p align="center"><a href="https://sukarix.com" target="_blank"><img src="https://raw.githubusercontent.com/sukarix/docs/main/src/images/sukarix-logo.svg" width="400"></a></p>

[Sukarix][1] is an open-source **PHP framework** built on top of the Fat-Free Framework (F3) designed to create
enterprise-grade web and server/CLI applications. It brings the right amount of sweetness and efficiency to the robust
and lightweight Fat-Free Framework.

## Contributing

--

## Code of Conduct

--

## Security Vulnerabilities

--

## License

The Sukarix framework is open-sourced software licensed under the [MIT license](LICENSE.md).

[1]: https://sukarix.com

### Session storage and scheduled cleanup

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
