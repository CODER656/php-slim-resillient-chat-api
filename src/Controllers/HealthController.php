<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database\Connection;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Lightweight liveness + readiness probe.
 *
 * Production systems must expose a health endpoint so load balancers,
 * container orchestrators (Kubernetes), and monitoring tools can
 * continuously verify that the service is alive and capable of handling
 * traffic. Without this, a silently broken database connection would go
 * unnoticed until a real user hit the error.
 *
 * GET /health
 *   200 { "status": "ok",       "db": "connected" }
 *   503 { "status": "degraded", "db": "unavailable", "error": "..." }
 */
class HealthController
{
    public function __construct(private readonly Connection $connection) {}

    public function check(Request $request, Response $response): Response
    {
        try {
            // A trivial query that succeeds only if the DB file exists,
            // is accessible, and the PDO connection is alive.
            $this->connection->getPdo()->query('SELECT 1');

            return $this->json($response, [
                'status' => 'ok',
                'db'     => 'connected',
            ], 200);
        } catch (\Throwable $e) {
            // Return 503 Service Unavailable so load balancers stop routing
            // traffic to this instance. Never expose the raw exception message
            // to the public — it might contain file paths or credentials.
            return $this->json($response, [
                'status' => 'degraded',
                'db'     => 'unavailable',
                // In production you'd log $e and omit this field entirely.
                // We include it here for local debugging convenience.
                'error'  => $e->getMessage(),
            ], 503);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(Response $response, array $data, int $status = 200): Response
    {
        $response->getBody()->write(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($status);
    }
}
