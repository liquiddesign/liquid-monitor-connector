# Changelog

All notable changes to this project will be documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [4.2.3] — 2026-11-30

### Security
- DB query API: the read-only check could still be bypassed (LQDeck security review 2026-W49, DK-2220). Each of these
  passed the check and ran on a real MySQL 8.4 / MariaDB 11.4 / PostgreSQL 17:
  - server-side functions were not checked at all — `select load_file(…)`, `pg_read_file(…)`, `dblink_exec(…)`, and the
    same under a quoted name (`` `load_file`(…) ``, `"pg_read_file"(…)`);
  - MySQL `1.5e-- 1` — MySQL reads `--` as a minus, so what the check took for a comment ran;
  - a `--` comment ended by `\r`, nested `/* */` comments, `name'\'` taken for an `E'…'` string and non-ASCII
    dollar-quote tags (PostgreSQL);
  - a literal whose end depends on `NO_BACKSLASH_ESCAPES`, `ANSI_QUOTES` or `standard_conforming_strings`;
  - a query passed as a string to `query_to_xml` / `ts_stat`.

  The check now denies file, OS, remote-server, session and lock functions and a quoted name called as a function, and
  refuses optimizer hints (`/*+ … */`), nested comments, a number with an incomplete exponent and a backslash before a
  quote inside a string (double the quote instead: `'it''s'`). A line comment ends at `\r` or `\n`. Same rules as
  LQDeck's guard, which checks every query before it reaches the connector.

## [4.2.2] — 2026-11-24

### Security
- DB query API (PostgreSQL): a quote inside a dollar-quoted string (`$$…$$`, `$tag$…$tag$`) opened a literal the
  read-only check saw but the server did not, hiding the code after it — `select $$"$$ x; delete from users; -- "`
  passed the check. Dollar-quoted strings are now masked like other literals; an unterminated one is refused. The
  read-only session and the prepared statement from 4.2.0 already kept such a query from writing.

## [4.2.1] — 2026-11-19

### Fixed
- DB query API: the statement timeout now applies on MariaDB (`max_statement_time`). MariaDB rejected MySQL's
  `max_execution_time`, the error was swallowed and every query there ran uncapped.

## [4.2.0] — 2026-11-09

### Security
- DB query API: the read-only check could be bypassed. It inspected a copy of the SQL with `#…` / `--…` stripped
  even inside string literals and ignored MySQL / MariaDB executable comments (`/*! … */`), while the database ran
  the original text — `select '#' ) as t; drop table x; …` passed and ran as several statements under the
  credentials the monitor sends. Now:
  - the check masks literals and comments the way the server lexes them and refuses executable comments and
    unterminated literals / comments;
  - MySQL connections run with `MULTI_STATEMENTS` off, PostgreSQL queries always as a prepared statement — one
    statement per request even if a query slips past the check;
  - the session is switched to `READ ONLY` before the query (fail closed when the server cannot);
  - the wrapper ends a trailing line comment of the query, so it cannot swallow the `LIMIT`.
- DB query API connects only to hosts in the new `liquidMonitorDbQuery.allowedHosts` (default loopback
  `127.0.0.1`, `localhost`, `::1` — what the monitor's proxy mode sends); before, a caller from a trusted IP could
  make the server open a database connection to any host. Other hosts answer `422`.

### Changed
- A literal containing `;` or a keyword (`where status = 'delete'`) no longer fails the read-only check.
- PostgreSQL: a query without bindings runs as a prepared statement too, so a literal `?` operator needs `??`.

## [4.1.0] — 2026-11-03

### Added
- DB query API (`POST /{urlPrefix}/api/query`) accepts optional `bindings` — positional values for `?`
  placeholders, executed as a prepared statement. Before, the field was ignored and the `?` reached the
  database unreplaced, so LQDeck `query_project_db` with bindings ended in `500 Database query failed.`
  Invalid bindings (an object, a nested array, a count that does not match the placeholders) answer `422`.

### Fixed
- `liquidMonitorLogger.levels` schema passes PHPStan with newer `nette/schema`; `levels` items must be strings.

## [4.0.0] — 2026-10-16

Upgrade: [`UPGRADE-4.0.md`](UPGRADE-4.0.md). Design: `docs/v4-local-scheduler.md`, data contract: `docs/v4-contract.md`.
Requires LQDeck accepting connector major 4 (`supported_versions` [2, 3, 4]) **before** any project moves to `^4`.

### Added
- Local cron scheduler `lqcron` (Rust, `scheduler/`, `bin/lqcron` wrapper): `tick` every minute from crontab, one
  supervisor process per run (`run-job`, process group, timeout, SIGTERM → SIGKILL), SQLite in WAL mode in
  `scheduler.stateDir`, port of LQDeck's concurrency rules plus `maxParallel`, `resources` and a starvation barrier,
  retries, `after` dependencies, `missed` occurrences, DST rules, lost-run detection, watched services
  (watchdog / keepalive), deploy pause with TTL and `wait-slot`, shadow mode, remote commands from LQDeck,
  and an outbox delivered by `lqcron deliver` with guaranteed delivery. LQDeck being down no longer affects
  whether crons run.
- `#[PullCron]`: `schedules` (per environment), `environments`, `resources`, `after`, `missed`,
  `missedGraceMinutes`. The attribute is the only source of a cron's schedule.
- `monitor-worker enqueue-due` — enqueues crons whose attribute schedule is due (replaces crunz tasks with
  schedules, works without `lqcron`); `monitor-worker plan` — effective schedule per environment.
- `monitor-worker export-definitions`, `redact-log`, `execute --local` (PHP side of `lqcron`).
- `liquidMonitorConnector.scheduler` NEON section; `Cron::isCronDefined()`; `SchedulerHealth` health checks;
  `LogRedactor`; `InterruptibleCronJobHandler`; `SchedulingFailedException` (implements `GuzzleException`) with
  `QueueFullException`, `SchedulerUnavailableException`, `UnknownCronHandlerException`.
- PHP side of the scheduler works with either `pdo_sqlite` or `sqlite3`.

### Changed
- **PHP >= 8.0** (was 8.1); symfony `^5.4` allowed. Real minimums found by the PHP 8.0 `--prefer-lowest` CI job:
  `nette/security ^3.1`, `liquiddesign/nette-log-viewer ^1.2.4` (loads on PHP 8.0).
- **Breaking:** `ConcurrencyModeType` and `HealthCheckStatusEnum` are classes with constants instead of enums
  (see UPGRADE-4.0.md for replacements of `->value`, `->name`, `from()`, `cases()`).
- With `scheduler.enabled`, `schedulePullJob()` / `scheduleJob()` (pull crons), `isCronRunning()`,
  `progressJob()` / `finishJob()` / `failJob()` in a local run use the local scheduler; `getLastCronJobLog()`
  falls back to the last local run while LQDeck is unreachable.
- `cronTiming` sent to LQDeck is the effective schedule for `scheduler.environment`.

- `UPGRADE-4.0.md` is a project-independent v3 → v4 guide (also in LQDeck help and MCP `get_connector_upgrade_guide`).

### Deprecated
- `crunz/MonitorWorkerTasks.php` — use the crontab lines from the README; removed in the next major version.

### Fixed
- Native constant types (`const string`, PHP 8.3) in `src/Orchestrator/` broke loading on PHP 8.1 / 8.2.

## [3.2.4] — 2026-10-02

### Fixed
- Recorder overhead grew with the length of the SQL text: every distinct query key was normalized (4 regexes) and
  hashed in full at flush. StORM product queries in ABEL / Ráj tiskáren are ~183 kB (a ~153 kB column list with price
  expressions) and differ only by their `:__varNNN` bind names, so a product list pushed ~290 keys / 7.4 MB of SQL
  through it — 4–8 ms per request in production. Queries over 4 kB now enter the recorder as their first 1 kB + last
  3 kB (`StormBridge::key()`), so the per-key cost is constant; measured on the same pages the product list went from
  15 to 1.2 ms of overhead, the product detail from 6–8.6 to 0.8 ms.
- `StormBridge::normalizeSql()` folds StORM bind parameters `:__varNNN` into `?` (lists into `(?+)`). StORM numbers
  them per request, so the same query used to arrive under a new key for every call.

## [3.2.3] — 2026-10-01

### Fixed
- Long SQL keys (over 200 characters, sent as `h:<crc32>`) are normalized in the recorder **before** hashing and
  their variants merged within the request. Until now the hash came from the raw SQL and the agent could normalize
  only the ~10 most expensive keys whose text the datagram carried, so every inlined value produced its own hash —
  about 80 % of the operation keys on a StORM shop. Costs ~3 µs per distinct long query, once at flush.
- The agent sends a long key to LQDeck always as `h:<crc32>` of the normalized SQL (text in `texts`), whether the
  datagram carried its text or not. The same query used to arrive once as its full text and once as a hash — two
  rows in LQDeck. A text truncated at 4000 characters keeps the recorder's hash.

## [3.2.2] — 2026-09-30

### Changed
- The agent normalizes operation keys (SQL literals → `?`, `IN (?, ?)` → `(?+)`) before aggregating, outside the
  request. Queries with inlined values (`… WHERE id = 'x'`) used to arrive in LQDeck as one row per value; they now
  merge, and variants within one request are summed first, so `max_per_request` shows the N+1. A long key
  (`h:<crc32>`) is normalized only when the datagram carries its text. The recorder keeps normalizing only on
  overflow, to stay out of `_other`.

## [3.2.1] — 2026-09-30

### Fixed
- The telemetry agent never started when it had an API key: `nohup LQDECK_API_KEY=… php …` made nohup try to execute
  the variable assignment. The assignment now precedes `nohup` (`AgentLauncher::detachedCommand()`).
- The agent lives for the whole worker run that started it plus a 70 s overlap. With `runNetteAuto(290)` the 65 s
  default left minutes without a listening agent, because the launcher only runs when a worker run starts.

## [3.2.0] — 2026-09-30

### Added
- `Telemetry\Agent\MonitorSink` — the agent posts its minute buckets to LQDeck (`POST {connector url}/perf`).
  URL and key come from `liquidMonitorConnector` or from `liquidMonitorTelemetry: url / apiKey`. When LQDeck does
  not answer, minutes are spooled in `agent.outDir` (50 MB cap) and resent after the next successful post; 4xx other
  than 408/429 is not retried. Without URL and key the agent keeps writing JSONL as in 3.1.0.
- The API key reaches the agent through the `LQDECK_API_KEY` environment variable instead of the command line,
  which is readable by every user on the host via `ps`.
- `Recorder::setKeyNormalizer()`; `StormBridge` registers `normalizeSql()` (literals → `?`, `IN (?, ?)` → `(?+)`).
  It runs only after a request overflows `maxKeysPerType`, so variants of one query with inlined values merge into
  one key instead of `_other`, while ordinary requests pay nothing.

### Fixed
- `sampleRate`, `slowRequestMs` and `slowSpanMs` accept integers from NEON. In 3.1.0 `slowSpanMs: 20` threw
  `InvalidConfigurationException` and took the whole DI container down.

## [3.1.0] — 2026-09-30

Performance telemetry in the spirit of Laravel Nightwatch — built so that it cannot slow the host down.
Off by default; nothing changes for a host until it sets `liquidMonitorTelemetry: enabled: true`.

### Added
- `LiquidMonitorTelemetryDI` — hooks `Nette\Application` events (route, status, phases `boot` / `startup` /
  `presenter` / `send`, peak memory) and, when the host has StORM 2.1+, `StORM\Connection::setQueryObserver()`
  (SQL count, time, N+1, slow queries with backtraces). Older StORM is skipped silently.
- `Telemetry\Recorder` — writes only to capped in-memory arrays (`hrtime()` + array append) and sends one
  fire-and-forget UDP datagram at the end of the request; transport errors are swallowed. Cold requests are
  detected from the opcache `misses` delta (userland state does not survive FastCGI requests).
  Public API for host-specific operations: `measure()`, `begin()` / `end()`, `record()`, `tag()`.
- `Telemetry\GuzzleMiddleware` for outgoing HTTP (key = host).
- `bin/monitor-telemetry-agent` — local agent aggregating datagrams into minute buckets with mergeable log
  histograms; writes daily JSONL (200 MB/day cap) for now. Lives ~65 s and binds with `SO_REUSEPORT`, so the
  agent spawned every minute by `MonitorWorkerLauncher` overlaps the previous one and never runs stale code.
- `tests/bench/telemetry-overhead.php` — measured on PHP 8.5: ~0.16 ms per request with 200 SQL, ~0.38 ms with
  1000 SQL (including the UDP send); inactive recorder ~50 ns per call.

## [3.0.7] — 2026-09-25

Connector 3.x installs on older Nette stacks (StORM 1.x, nette/utils 3.x, Symfony 6.x — e.g. Levior B2B)
without upgrading anything else in the host.

### Removed
- Dependency on `liquiddesign/base`. It was used only for `BaseAction::getLocalCachedOutput()` in
  `GetCronService`, but `base ^2.0.33` requires `liquiddesign/storm ^2`, which blocked every host on StORM 1.x.
  `GetCronService` keeps its API (`execute()`, `__invoke()`) and caching (found service is remembered, `null` is not).
  **Upgrade note:** a host that used `Base\…` classes without requiring `liquiddesign/base` itself (getting it only
  transitively through the connector) must now require it explicitly.

### Changed
- `symfony/console`, `symfony/process`, `symfony/dotenv` widened to `^6.3 || ^7.0 || ^8.0`.
- `bin/monitor-worker` and `bin/orchestrator-run` register commands through `LiquidMonitorConnector\Console\ConsoleCompat`:
  `Application::addCommand()` exists only since symfony/console 7.4 and `add()` was removed in 8.0, so the previous
  direct `addCommand()` call crashed on 6.x and 7.0–7.3 even though `^7.0` was allowed.
- Works with `liquiddesign/nette-log-viewer` 1.2.3+, which accepts `nette/utils ^3.2 || ^4.0`.

### Fixed
- nette/utils 3.x (allowed by `^3.0 || ^4.0` all along, but never tested): `Json::decode()` is
  `decode(string, int $flags)` there, so `forceArrays: true` (named parameter exists only in 4.x) threw
  `Unknown named parameter` and a positional `true` threw `TypeError` under `strict_types`. Hit
  `Cron::getArguments()`, `getLastCronJobLog()`, `getCronOverview()`, `getCronJobLogsStats()`,
  `monitor-worker execute` (job arguments) and the worker run loop (child result). All use `Json::FORCE_ARRAY`
  now; `tests/NetteUtils3Compat.phpt` guards against the pattern coming back.

## [Unreleased] — 3.0.0-alpha

### Added
- `#[PullCron]` attribute (`LiquidMonitorConnector\Worker\PullCron`) for declaring code-managed pull-model crons on handler classes — schedule (cron expression), name, description, repeatCount, concurrencyMode, timeout and maxQueueSize live in code and are synced to the monitor on every schedule call.
- `Cron::schedulePullJob(string $handlerClass, ?array $arguments = null)` — schedules a pull-model job from a handler class carrying `#[PullCron]`; sends `executionMode=pull` + `cronTiming`, no `cronUrl` and no client-side execution timeout. Throws when the handler class lacks the attribute.
- `ConcurrencyModeType` enum (`exclusive` / `parallel` / `fully_parallel` / `independent`) mirroring the monitor's cron concurrency modes.
