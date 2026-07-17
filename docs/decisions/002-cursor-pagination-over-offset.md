# 002 — Cursor Pagination over OFFSET

## Status
Accepted

## Context
The messages endpoint needs pagination. Without it a group with ten thousand messages would
dump everything into a single response, which is unusable for clients and dangerous for the
database. Two standard approaches exist.

OFFSET-based: `SELECT ... ORDER BY id ASC LIMIT 50 OFFSET 200`. Simple to implement and
lets clients jump to any page by number.

Cursor-based: `SELECT ... WHERE id < :before_id ORDER BY id ASC LIMIT 50`. The client gets
a cursor (the smallest `id` in the current page) and uses it to fetch the previous page.

## Decision
Cursor-based pagination using the message `id` as the cursor, exposed as `?before_id` in
the query string. Default page size is 50, hard maximum is 200.

## Consequences
**Good:** `O(log n)` per query via the primary key index, regardless of how deep into the
history the client is. OFFSET forces the database to scan and discard rows it will never
return — at scale, with millions of messages per active group, a request for page 500
would scan 25,000 rows just to throw them away. The cursor approach costs the same whether
you're on page 1 or page 50,000.

**Bad:** Clients can't jump to an arbitrary page number. You can only move backwards through
history one page at a time, following the cursor.

**Tradeoff accepted:** Chat UIs don't have page numbers. Users scroll up to read older messages.
The access pattern is always "give me the messages before this one", which maps exactly onto
cursor pagination. Random-access page seeking would be the wrong abstraction for this problem
even if it were free to implement.
