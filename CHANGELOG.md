# Changelog

## 1.0.0 — 2026-11-27

First public release.

* Engine: tasks and approvals, conditions, parallel/join, timers, waits with time limits, `close_on`, notifications,
  subprocesses, system actions with retries, reminders, pause/resume/cancel, event de-duplication, multi-tenancy.
* Designer and run view (prebuilt browser bundle in `dist/`), texts in English, Ukrainian, Polish, German, Lithuanian, Latvian, Estonian, Finnish and Crimean Tatar.
* The run view gets only what drawing needs (no step settings); the history names the started subprocess in every language.
* Storage: `PdoStore` (MySQL/MariaDB, PostgreSQL, SQLite), `MemoryStore`; `PdoTaskGateway`; locks for one or many servers.
* Laravel service provider, migration, `flow:tick`, `flow:install`, `flow:prune`.
