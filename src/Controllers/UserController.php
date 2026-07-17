<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\UserService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use RuntimeException;

/**
 * Handles HTTP requests about users.
 *
 * The controller's only jobs are:
 *  1. Pull values out of the HTTP request.
 *  2. Call the Service.
 *  3. Write an HTTP response.
 *
 * It never contains business rules or SQL.
 */
class UserController
{
    public function __construct(private readonly UserService $userService) {}

    /**
     * POST /users
     *
     * Body (JSON): { "username": "alice" }
     *
     * Response 201: { "user": {...}, "token": "abc123..." }
     *
     * The token is returned ONLY on registration — it's the client's
     * responsibility to store it. It is never returned again.
     */
    public function register(Request $request, Response $response): Response
    {
        $body     = (array) $request->getParsedBody();
        $username = trim((string) ($body['username'] ?? ''));

        if ($username === '') {
            return $this->json($response, ['error' => 'username is required'], 400);
        }

        try {
            $user = $this->userService->register($username);
        } catch (RuntimeException $e) {
            return $this->json($response, ['error' => $e->getMessage()], 409);
        }

        return $this->json($response, [
            'user'  => $user->toArray(),
            'token' => $user->token,
        ], 201);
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
