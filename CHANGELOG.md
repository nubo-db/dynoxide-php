# Changelog

The package is versioned in step with Dynoxide: version 1.9.1 of this package
runs Dynoxide 1.9.1.

## [Unreleased]

## [1.9.1] - 2026-12-09

### Security

- **Runs Dynoxide 1.9.1, which stops one crafted request crashing the HTTP
  server**
  ([GHSA-6qwp-pf5q-m4x4](https://github.com/nubo-db/dynoxide/security/advisories/GHSA-6qwp-pf5q-m4x4),
  Moderate). Every earlier version of this package runs a Dynoxide built with
  a `serde_json` that could overflow the stack on a request body built to get
  round its nesting limit, so a single request to the server aborted it and
  lost any data held only in memory. This package starts the server on
  `127.0.0.1`, so only a process on the same machine could send it.
  Dynoxide 1.9.1 answers that request with `400` and keeps running. Tests need
  no change. Dynoxide's
  [changelog](https://github.com/nubo-db/dynoxide/blob/main/CHANGELOG.md#191---2026-12-09)
  has the rest.

### Changed

- **Runs Dynoxide 1.9.1**, up from 1.9.0, with that release's checksums.

## [1.9.0.1] - 2026-12-08

Still runs Dynoxide 1.9.0.

### Added

- **`Server::emptyTables()` deletes every item from a server's tables** and
  leaves the tables, their indexes and their settings in place. Given a list
  of names it empties only those. It returns the tables it passed over
  because they didn't exist, were being deleted or disappeared partway
  through.
- **The PHPUnit extension takes a `reset` parameter.** Set to `true`, it
  empties every table on the extension's server when the run starts and after
  each test, including a test whose `setUp()` threw or called
  `markTestSkipped()` or `markTestIncomplete()`. A failed reset is a
  PHPUnit warning, and a server that has died or stopped answering is
  reported once rather than after every test.
- **`start()` takes a `snapshot` option, and the extension a `snapshot`
  parameter.** Each start runs on its own copy of a seed database file, so
  the seed is never written and every ParaTest worker gets a copy. It can't
  be used with `dbPath`, or in the extension with `reset`.
- **The extension takes `strict-timing` and `log` parameters.**
  `strict-timing` passes `strictTiming` to `start()`. `log` sends the
  extension's lines to `stderr`, the default, to nowhere with `off`, or to a
  file, each line starting with the worker's number under ParaTest.

### Changed

- **The extension's `true` or `false` parameters name themselves** in the
  error for a value that's neither.

## [1.9.0] - 2026-12-04

### Added

- **`start()` takes a `strictTiming` option**, which passes Dynoxide's
  `--strict-timing`. Tables and indexes then pass through DynamoDB's
  `CREATING`, `UPDATING` and `DELETING` states, each ending once the table
  has been described, as an SDK waiter does. It's off by default and needs
  Dynoxide 1.9.0 or later. The PHPUnit extension has no parameter for it:
  set `DYNOXIDE_STRICT_TIMING` in `phpunit.xml`, which the server reads
  itself.

### Changed

- **Runs Dynoxide 1.9.0**, up from 1.8.2, with that release's checksums.
- **A server upgrading its database is waited for past the start timeout.**
  The first time Dynoxide 1.9.0 or later opens a database file an older
  version wrote, it upgrades the file before it's ready, which on a large
  file can take a minute or more. It says so on stderr first, and from that
  line `start()` and the extension wait for the ready line or for the
  server to exit, however long either takes. An older binary never prints
  the line, so nothing changes with one.

## [1.8.2] - 2026-12-03

### Security

- **Runs Dynoxide 1.8.2, which stops a web page reading and changing the
  database through the HTTP server**
  ([GHSA-9hqg-j4p2-jj98](https://github.com/nubo-db/dynoxide/security/advisories/GHSA-9hqg-j4p2-jj98),
  High). Every earlier version of this package runs a Dynoxide that answered
  a browser request from any origin, so while a server was running, a page
  open in the same browser could list, read, write and delete its tables.
  Dynoxide 1.8.2 serves a request that carries an `Origin` header only when
  the origin is on `localhost`, `127.0.0.1` or `[::1]`, and refuses any other
  with `403`. The AWS SDK for PHP sends no `Origin`, so tests need no change.
  Dynoxide's
  [changelog](https://github.com/nubo-db/dynoxide/blob/main/CHANGELOG.md#182---2026-12-03)
  has the rest.

### Changed

- **Runs Dynoxide 1.8.2**, up from 1.8.1, with that release's checksums.

### Fixed

- **`exportEnv()` and the PHPUnit extension also set
  `AWS_ENDPOINT_URL_DYNAMODB_STREAMS`.** The AWS SDK for PHP treats DynamoDB
  Streams as a separate service with its own variable, so a
  `DynamoDbStreamsClient` created with no endpoint went to AWS and failed
  with `UnrecognizedClientException`. A failed start in the extension points
  it at the same unused port as the DynamoDB endpoint.

## [1.8.1] - 2026-11-27

### Changed

- **Runs Dynoxide 1.8.1**, up from 1.8.0, with that release's checksums. Its
  stream `ShardId` now has DynamoDB's shape, so the AWS SDK for PHP no longer
  refuses it before sending GetShardIterator when the table name is under 11
  characters. A refused CreateTable no longer leaves a half-created table
  behind. Dynoxide's
  [changelog](https://github.com/nubo-db/dynoxide/blob/main/CHANGELOG.md#181---2026-11-26)
  has the rest.

## [1.8.0] - 2026-11-20

### Added

- **`start()` takes a `port` option.** It defaults to 0, so the operating
  system still picks a free port. A fixed port is for dev setups where
  something needs the endpoint in advance. If the port is taken, `start()`
  throws the new `PortInUseException`, which extends `StartException` and
  holds the port in its `port` property. That needs Dynoxide 1.8.0, which
  gives a taken port its own exit status; with an older binary a taken port
  is a plain `StartException`, and its stderr lines name the port. A port
  outside 0 to 65535 throws a `DynoxideException` before anything starts, and
  so does a fixed port with a binary older than 1.7.0. The PHPUnit extension
  stays on port 0.

### Fixed

- **Stopping a server reaches every process its wrapper started.** The walk
  over a server's process tree stopped at 256 processes, so a wrapper that
  had started more than that left the rest running after `stop()`. There's no
  limit on the count now. The walk reads the process table once for each
  level of the tree, where on macOS it used to run `ps` several times for
  every process, so a tree of 301 processes there takes 0.15 s rather than
  about 11. It stops after ten seconds, so a tree that forks faster than that
  can't hold up `stop()`, and whatever it has found by then is still killed.
- **Stopping a server no longer misses a child started at that moment.** A
  stop signal that reached a wrapper in the middle of starting a child let
  that child appear after the wrapper's children had been read, so it was
  left running. `stop()` now waits for each process to stop before reading
  its children.
- **Pest no longer reports warnings from the leftover sweep.** A
  `dynoxide-*` directory in the temp directory without an `owner.json` made
  Pest report a warning on every run that started Dynoxide. On Linux a record
  whose processes had gone did the same, and so did two runs sweeping the
  same leftover at once. Those reads were silenced with `@`, which hides them
  from PHPUnit but not from Pest's error handler. They now don't reach the
  handler at all.
  ([#8](https://github.com/nubo-db/dynoxide-php/issues/8))
- **Stopping a server checks each process is still the one it recorded.**
  A process ID the operating system had reused, in the moment between one
  process in the tree being killed and the next, could be stopped and killed
  along with everything under it, though it wasn't Dynoxide's. Each kill now
  compares the start time recorded with the ID against the process table
  first, which narrows that window to the instant between the check and the
  signal. PHP has no way to signal a process by anything steadier than its
  ID, so it can't be closed entirely.
  ([#12](https://github.com/nubo-db/dynoxide-php/issues/12))
- **A server that exits at once no longer leaves a stranger in the leftovers
  record.** Its process tree was read after PHP had collected the exited
  process, when its ID was free for another, so that process could be
  recorded and later stopped by a sweep. The tree is now read only while the
  server is still running.
  ([#13](https://github.com/nubo-db/dynoxide-php/issues/13))
- **On Windows, a parallel test worker can start its server again.** About
  one ParaTest or Pest worker in fifty inherits an environment variable whose
  name is all digits, because Symfony Process names the variables it makes
  with random hex. PHP keeps such a name as an integer key, and `proc_open()`
  passed that variable without its name, so every start in that worker failed
  with "CreateProcess failed: The parameter is incorrect". The environment now
  goes to `proc_open()` as `name=value` strings. On Linux and macOS the server
  started but didn't get that variable; now it does.
  ([#17](https://github.com/nubo-db/dynoxide-php/issues/17))

### Changed

- **Runs Dynoxide 1.8.0**, up from 1.7.0, with that release's checksums.
- `StartException` is no longer `final`, so `PortInUseException` can extend
  it.

## [1.7.0.1] - 2026-11-17

Still runs Dynoxide 1.7.0. A fourth version part marks a fix to the package
alone.

### Fixed

- Starting a server on Windows no longer writes "The system cannot find the
  path specified." to stderr, which failed any test run in a separate
  process.

## [1.7.0] - 2026-11-17

- First release: start Dynoxide from PHP tests, with a PHPUnit extension.
- `Dynoxide::locate()`, `Parallel::workerDatabase()` and
  `Extension::server()`, for framework integrations that build on the
  package rather than copy it.
- `Download\Url::isLoopback()` is public API too, for the same
  integrations to tell whether a server is bound to this machine only.
