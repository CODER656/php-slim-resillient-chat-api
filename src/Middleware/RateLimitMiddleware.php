<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Database\Connection;
use App\Models\User;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

/**
 * Sliding-window rate limiter — max 60 authenticated requests per user per minute.
 *
 * Why does a chat API need rate limiting?
 * A robust API enforces rate limits on every endpoint. Without them a single
 * misbehaving client (bug loop, denial-of-service attempt) can saturate the
 * database and degrade the service for every other user. Rate limiting is one
 * of the first lines of defence for any public API.
 *
 * Algorithm — sliding window counter backed by SQLite:
 *   1. Load the list of request timestamps for this user from the last 60 s.
 *   2. Drop timestamps older than the window.
 *   3. If the remaining count >= LIMIT, reject with 429 and tell the client
 *      how many seconds to wait (Retry-After header).
 *   4. Otherwise append the current timestamp, persist, and proceed.
 *
 * Why SQLite instead of Redis?
 * This is a single-process PHP application. Adding a Redis dependency would
 * be over-engineering. The SQLite store is wrapped in a transaction with the
 * same busy_timeout already configured for the rest of the app, so concurrent
 * writes are safe. In a multi-instance deployment you'd swap the store for
 * Redis; the MiddlewareInterface contract stays identical — no other code
 * would change.
 *
 * Fail-open policy: if anything goes wrong reading/writing the rate-limit
 * table, we let the request through rather than blocking a legitimate user.
 * A rate-limiter outage must never cause a service outage.
 */
class RateLimitMiddleware implements MiddlewareInterface
{
    /** Maximum requests allowed within the window. */
    private const LIMIT = 60;

    /** Sliding window duration in seconds. */
    private const WINDOW = 60;

    public function __construct(
        private readonly Connection   $connection,
        private readonly Psr17Factory $factory,
    ) {}

    public function process(Request $request, Handler $handler): Response
    {
        /** @var User|null $user */
        $user = $request->getAttribute('user');

        // Rate limiting only applies to authenticated requests — anonymous
        // callers are not tracked (public routes already have no token).
        if ($user === null) {
            return $handler->handle($request);
        }

        $pdo = $this->connection->getPdo();
        $now = time();
        $key = 'rate:user:' . $user->id;

        // Ensure the rate_limits table exists.
        // CREATE IF NOT EXISTS is idempotent — safe to call on every request.
        // We keep this table in the same SQLite file to avoid a separate store.
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS rate_limits (
                key        TEXT    PRIMARY KEY,
                timestamps TEXT    NOT NULL DEFAULT "[]",
                updated_at INTEGER NOT NULL DEFAULT 0
            )'
        );

        $timestamps = [];

        try {
            // Exclusive transaction: read-modify-write must be atomic so two
            // concurrent requests from the same user cannot both slip through
            // when the counter is at LIMIT - 1.
            $pdo->beginTransaction();

            $stmt = $pdo->prepare('SELECT timestamps FROM rate_limits WHERE key = ? LIMIT 1');
            $stmt->execute([$key]);
            $row = $stmt->fetch();

            $timestamps = $row ? (array) json_decode($row['timestamps'], true) : [];

            $timestamps = array_values(
                array_filter($timestamps, fn(int $t) => $t > $now - self::WINDOW)
            );

            if (count($timestamps) >= self::LIMIT) {
                $pdo->rollBack();
                $retryAfter = (int) (min($timestamps) + self::WINDOW - $now);
                return $this->tooManyRequests(max(1, $retryAfter));
            }

            $timestamps[] = $now;

            $pdo->prepare(
                'INSERT INTO rate_limits (key, timestamps, updated_at)
                 VALUES (?, ?, ?)
                 ON CONFLICT(key) DO UPDATE
                     SET timestamps = excluded.timestamps,
                         updated_at = excluded.updated_at'
            )->execute([$key, json_encode($timestamps), $now]);

            $pdo->commit();
        } catch (\Throwable) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }

        $response  = $handler->handle($request);
        $remaining = max(0, self::LIMIT - count($timestamps));

        return $response
            ->withHeader('X-RateLimit-Limit',     (string) self::LIMIT)
            ->withHeader('X-RateLimit-Remaining', (string) $remaining)
            ->withHeader('X-RateLimit-Window',    self::WINDOW . 's');
    }

    private function tooManyRequests(int $retryAfter): Response
    {
        $body = json_encode([
            'error'       => 'Too many requests. Please slow down.',
            'retry_after' => $retryAfter,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $response = $this->factory->createResponse(429);
        $response->getBody()->write($body);

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Retry-After',  (string) $retryAfter);
    }
}
