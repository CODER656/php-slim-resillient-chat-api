# Chat API


A RESTful JSON chat application backend built with PHP + Slim 4.

## Stack

| Layer | Technology |
|---|---|
| Routing | Slim 4 |
| DI Container | PHP-DI 7 |
| Database | SQLite (via PDO) |
| PSR-7 | Nyholm PSR-7 |
| Tests | PHPUnit 13 |
| Static Analysis | PHPStan level 8 |
| Containerisation | Docker + Compose |
| CI | GitHub Actions (PHP 8.2 / 8.3 / 8.4 matrix |

## Project Structure

```
bootstrap/
  app.php           # Creates & configures the Slim app (used by web + tests)
config/
  container.php     # PHP-DI definitions (wires the whole dependency graph)
  routes.php        # All route definitions
data/
  chat.sqlite       # Created automatically on first run (git-ignored)
public/
  index.php         # Only file exposed to the web server
src/
  Database/
    Connection.php  # Opens the SQLite file, configures PDO options + pragmas
    Migration.php   # Creates tables and indexes (idempotent, runs on every boot)
  Models/           # Typed, immutable representations of DB rows
  Repositories/     # All SQL lives here; return Model objects
  Services/         # Business rules (validation, auth, constraints)
  Controllers/      # Parse HTTP input → call Service → write HTTP response
  Middleware/
    AuthMiddleware.php      # Reads X-Auth-Token, rejects unknown tokens with 401
    RateLimitMiddleware.php # Sliding-window rate limiter (60 req/user/min, SQLite-backed)
    RequestIdMiddleware.php # Stamps every request/response with X-Request-Id
  Support/
    Sanitizer.php           # Strips control characters from input before persistence
tests/
  bootstrap.php             # PHPUnit autoloader setup
  DatabaseTestCase.php      # Base class: in-memory SQLite + fresh migration per test
  Http/                     # HTTP integration tests (boots the real Slim app end-to-end)
  Services/                 # Unit tests for every service, incl. resilience and idempotency cases
  Scenarios/                # Concurrent messaging and conversation-flow scenario tests
  Resilience/               # Connection failure and recovery tests
docs/
  decisions/                # Architecture Decision Records (ADRs)
    001-sqlite-over-mysql.md
    002-cursor-pagination-over-offset.md
    003-idempotency-key-design.md
.github/
  workflows/
    ci.yml              # GitHub Actions: test matrix (8.2/8.3/8.4) + PHPStan
Dockerfile              # php:8.3-cli-alpine, installs pdo_sqlite, runs built-in server
docker-compose.yml      # Single-command local run with persistent named volume
```

## Running with Docker

```bash
docker compose up --build
```

The API starts at `http://localhost:8080`. The SQLite file is stored in a named volume (`chat-data`) and survives container restarts.

```bash
docker compose down          # stop
docker compose down -v       # stop + wipe the database volume
```

## Running Locally

### Requirements
- PHP 8.2+
- Composer

### Install dependencies

```bash
composer install
```

### Start the development server

```bash
php -S localhost:8080 -t public
```

The API is now available at `http://localhost:8080`.

## Running Tests

```bash
composer test
```

Run static analysis (PHPStan level 8):

```bash
composer analyse
```

Tests use an in-memory SQLite database — completely isolated from the live
`data/chat.sqlite` file and require no setup. The suite covers unit tests,
scenario tests, resilience tests, and HTTP integration tests that boot the real
Slim application.

## Authentication

Register a user to receive a token:

```
POST /users  {"username": "alice"}
→ {"user": {...}, "token": "abc123..."}
```

Include the token in every subsequent request:

```
X-Auth-Token: abc123...
```

## API Reference

All request and response bodies are JSON. Every response includes an
`X-Request-Id` header for log correlation.

### Health

| Method | Path | Auth | Description |
|---|---|---|---|
| `GET` | `/health` | No | Liveness + readiness probe |

**GET /health**
```json
// Response 200 — database reachable
{ "status": "ok", "db": "connected" }

// Response 503 — database unavailable
{ "status": "degraded", "db": "unavailable", "error": "..." }
```

---

### Users

| Method | Path | Auth | Description |
|---|---|---|---|
| `POST` | `/users` | No | Register a new user |

**POST /users**
```json
// Request
{ "username": "alice" }

// Response 201
{ "user": { "id": 1, "username": "alice", "created_at": "..." }, "token": "..." }
```

---

### Groups

| Method | Path | Auth | Description |
|---|---|---|---|
| `GET` | `/groups` | No | List all groups |
| `POST` | `/groups` | Yes | Create a group (creator is auto-joined) |
| `POST` | `/groups/{id}/join` | Yes | Join a group |

**POST /groups**
```json
// Request
{ "name": "general" }

// Response 201
{ "group": { "id": 1, "name": "general", "created_by": 1, "created_at": "..." } }
```

---

### Messages

| Method | Path | Auth | Description |
|---|---|---|---|
| `GET` | `/groups/{id}/messages` | Yes | Paginated message history |
| `POST` | `/groups/{id}/messages` | Yes | Post a message (must be a member) |

**GET /groups/{id}/messages**

Supports cursor-based pagination:

| Query param | Default | Description |
|---|---|---|
| `limit` | `50` | Number of messages to return (max 200) |
| `before_id` | — | Return messages with `id` < this value (cursor) |

```json
// Response 200
{
  "messages": [
    { "id": 1, "group_id": 1, "user_id": 1, "username": "alice",
      "content": "Hello!", "created_at": "..." }
  ],
  "pagination": { "limit": 50, "count": 1, "next_before_id": 1 }
}
```

**POST /groups/{id}/messages**

Supports idempotency via the `X-Idempotency-Key` request header. If a message
with that key already exists, the original is returned with `200 OK` instead of
`201 Created` — no duplicate is written. Safe to retry on network failure.

```json
// Request
{ "content": "Hello everyone!" }

// Headers (optional)
X-Idempotency-Key: <client-generated unique string>

// Response 201 (new message) or 200 (idempotent retry)
{
  "message": {
    "id": 1, "group_id": 1, "user_id": 1,
    "username": "alice", "content": "Hello everyone!", "created_at": "..."
  }
}
```

---

## Rate Limiting

Authenticated endpoints are limited to **60 requests per user per minute**.
Exceeded requests receive `429 Too Many Requests` with a `Retry-After` header.

```
X-RateLimit-Limit: 60
X-RateLimit-Remaining: 42
X-RateLimit-Window: 60s
```

---

## Error Responses

All errors follow this shape:

```json
{ "error": "Human-readable description." }
```

| Status | Meaning |
|---|---|
| 400 | Missing or invalid input |
| 401 | Missing or invalid `X-Auth-Token` |
| 403 | Action not permitted (e.g. posting without membership) |
| 404 | Resource not found |
| 409 | Conflict (duplicate username, duplicate group name, already a member) |
| 429 | Rate limit exceeded |
| 503 | Service unavailable (database unreachable) |

## Design Decisions

See [`docs/decisions/`](docs/decisions/) for full Architecture Decision Records. Short version:

- **SQLite over MySQL** — zero setup for the reviewer; the only code that changes in production is the `Connection` factory.
- **Cursor pagination over OFFSET** — `WHERE id < :cursor` uses the primary key index in O(log n); OFFSET scans and discards rows in O(n), which becomes unusable at scale.
- **Idempotency keys** — modelled after how APIs handle duplicate instructions. The UNIQUE constraint in the database is the hard guarantee; the service-layer check is an optimisation for a nicer response.
- **Layered architecture** — Database → Repository → Service → Controller. Each layer has one responsibility and depends only on the layer below it.
- **Atomic group creation** — group INSERT and creator membership INSERT are wrapped in a single transaction. Partial writes are impossible.
- **PDO exception firewall** — every repository catches `PDOException` and re-raises it as `RuntimeException`, preventing raw SQL state from leaking into HTTP responses.
- **In-memory test DB** — every test gets a fresh schema-correct SQLite database in RAM; no fixtures, no cleanup, no disk I/O.
