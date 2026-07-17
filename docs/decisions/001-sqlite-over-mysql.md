# 001 — SQLite over MySQL (or Postgres)

## Status
Accepted

## Context
The assignment asks for a working chat API backend. It doesn't specify a database engine.
The two obvious choices are a traditional client-server database (MySQL, Postgres) or SQLite,
which is a file on disk with no server process.

For a submitted coding assignment the tradeoffs are different from a real production service.
There's no existing infrastructure, no DBA, no docker-compose requirement. The reviewer clones
the repo, runs `composer install`, and expects something that works immediately.

## Decision
Use SQLite via PDO.

The database file lives at `data/chat.sqlite`. The schema is created automatically on every
boot via `Migration::run()`, which is idempotent — safe to call repeatedly, never drops data.
`PRAGMA foreign_keys = ON` is set at connection time so referential integrity is enforced.
`PRAGMA busy_timeout = 5000` gives concurrent writers a 5-second grace window before failing,
which handles the simultaneous-message scenario without extra infrastructure.

## Consequences
**Good:** Zero setup. Clone, install, run. No Docker, no credentials, no port conflicts.
The entire database travels with the repo in a single file, which also makes integration tests
trivial — every test gets a fresh `':memory:'` database in microseconds.

**Bad:** SQLite doesn't scale horizontally. You can't run two PHP processes writing to the same
file on different machines. Write throughput is bounded by a single exclusive lock.

**Tradeoff accepted:** This is a backend engineering assessment, not a production deployment.
The right call here is to remove all friction from the reviewer's path. If this were going to
production, the `Connection` class is the only thing that changes — every repository,
service, and controller above it stays identical because they all speak PDO.
