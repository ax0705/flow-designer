# Changelog

## 1.2.0 — 2026-11-27

Security hardening after an independent review:

* Links in tasks and notifications: backslashes, spaces and control characters are refused, also after `{placeholders}` are
  filled — `/\evil.com` or `/<tab>/evil.com` no longer lead off your site (`Support\Urls::safe()`).
* `Contracts\UserFilter` — optional, on your Directory: "who → specific people" keeps only the people of the tenant.
* A selector with declared options takes only one of them; a select parameter of a system action takes only the options
  `params()` returns for the tenant (otherwise the action fails without running).
* `Config::$maxSubprocessesPerCall` (100): one call of the engine cannot fan out into thousands of subprocesses.
* Event ids are per tenant and processed once even when delivered twice at the same moment (under a lock; stored as a hash).
* The engine accepts only the results a step offers from a person (`done`; `approved` / `returned` / `rejected`; `cancelled`).
* `cancel()`, `pause()`, `resume()`, `retryAction()` take an optional `tenant:` — an id of another tenant is ignored.
* `Laravel\CacheLocker` holds a lock for 600 s by default (system actions run inside the lock).

Also: tests run on MySQL / PostgreSQL when `FLOW_TEST_DSN` is set; GitHub Actions for PHP 8.1 – 8.5, Laravel 12 / 13,
MySQL, PostgreSQL, SQLite and for the browser bundle; Laravel 13 supported.

## 1.1.0 — 2026-11-27

* `Designer\Describe` — the schema in words: steps in the order a run passes them, translated facts of every step
  (who, deadlines, reminders, waits, conditions, notifications, actions, subprocesses, results) and where each result leads;
  `text()` gives the same as plain text. Registered in the Laravel container.
* `Translator::choice()` — plural forms with the rules of each language.

## 1.0.0 — 2026-11-27

First public release.

* Engine: tasks and approvals, conditions, parallel/join, timers, waits with time limits, `close_on`, notifications,
  subprocesses, system actions with retries, reminders, pause/resume/cancel, event de-duplication, multi-tenancy.
* Designer and run view (prebuilt browser bundle in `dist/`), texts in English, Ukrainian, Polish, German, Lithuanian, Latvian, Estonian, Finnish and Crimean Tatar.
* The run view gets only what drawing needs (no step settings); the history names the started subprocess in every language.
* Storage: `PdoStore` (MySQL/MariaDB, PostgreSQL, SQLite), `MemoryStore`; `PdoTaskGateway`; locks for one or many servers.
* Laravel service provider, migration, `flow:tick`, `flow:install`, `flow:prune`.
