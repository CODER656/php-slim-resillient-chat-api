# 003 — Idempotency Key Design

## Status
Accepted

## Context
Mobile clients and unreliable networks create a specific failure mode: the client sends a
POST request, the server processes it successfully and writes to the database, but the response
never arrives — the connection drops, times out, or the app is killed. The client doesn't know
whether the message was delivered. The safe thing to do is retry. But a naive retry creates a
duplicate message.

This isn't hypothetical. It's one of the core problems transaction-based systems have to solve for duplicate
instructions. Sending the same transaction twice because of a network hiccup is unacceptable.
The same logic applies here.

## Decision
Clients can include an `X-Idempotency-Key` header on `POST /groups/{id}/messages`. The value
is any unique string the client generates (a UUID is conventional). The server stores it in a
`UNIQUE` column on the messages table. If a second request arrives with the same key, the
existing message is returned with HTTP 200 instead of 201 — nothing is written to the database.

If no key is provided, the request behaves as before: every call creates a new message.
Idempotency is opt-in so existing clients aren't broken.

## Consequences
**Good:** Clients can retry safely on any network failure. The `UNIQUE` constraint on
`idempotency_key` is the hard guarantee — even if two requests with the same key arrive
simultaneously, the database rejects the second insert and only one row ever exists.
The service-layer check before the insert is just an optimisation to return a nicer response
than a constraint violation.

**Bad:** The key is stored forever. There's no expiry. A mature implementation would prune
keys older than 24 hours (the conventional idempotency window used by Stripe and other APIs).
That cleanup job isn't implemented here.

**Tradeoff accepted:** For an assignment submission, storing keys indefinitely is fine — the
dataset is small and the window is irrelevant. The important thing is that the design is correct:
the uniqueness guarantee lives in the database, not in application code, so it holds even under
concurrent load.
