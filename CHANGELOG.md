# Changelog

All notable changes to `perfbase/laravel` will be documented in this file.

## 1.9.1 (2026-12-29)

- Installs beside Guzzle 8, which new Laravel apps come with. Before, Composer fell back to an old version of this package there.

## 1.9.0 (2026-12-29)

- Traces can be kept and sent in bulk: set `PERFBASE_SENDING` to `database` or `file`. `sync` stays the default.
- New commands `perfbase:sync` and `perfbase:clear`. In the two new modes `perfbase:sync` is scheduled for you.
- New command `perfbase:show` prints what a trace holds without sending it.
- Requires `perfbase/php-sdk` 1.11 and follows its default flags: the list of running programs is only recorded if you add `TrackProcessList`, and the new flag `TrackHost`, a description of the server, is on.
- The package now requires `guzzlehttp/guzzle`, which Laravel's Http client uses.
- The trace is now cleared after a failed upload or a profiling error, so it no longer carries into the next job.
- The `exception` attribute now holds the exception class name only, not the message.
- `AbstractProfiler::setException()` now takes the `Throwable` instead of a message string.
- A profile nested in another of a different kind (such as a `sync` job inside a request) is now sent with the outer trace instead of on its own.
- A `sync` job run inside another `sync` job no longer leaves the outer job's trace open.
- A profile started during a queue job (such as an `Artisan::call()` that throws) is now dropped with the job if it is still open.
