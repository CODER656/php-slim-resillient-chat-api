<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\GroupService;
use App\Models\User;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use RuntimeException;

/**
 * Handles HTTP requests about groups.
 *
 * The authenticated User model is attached to the request by AuthMiddleware
 * and retrieved via $request->getAttribute('user').
 */
class GroupController
{
    public function __construct(private readonly GroupService $groupService) {}

    /**
     * GET /groups
     *
     * Returns all groups. No auth required — groups are public.
     */
    public function index(Request $request, Response $response): Response
    {
        $groups = $this->groupService->listGroups();

        return $this->json($response, [
            'groups' => array_map(fn($g) => $g->toArray(), $groups),
        ]);
    }

    /**
     * POST /groups
     *
     * Body (JSON): { "name": "general" }
     *
     * Requires authentication. Creator is automatically joined.
     */
    public function store(Request $request, Response $response): Response
    {
        /** @var User $user */
        $user = $request->getAttribute('user');
        $body = (array) $request->getParsedBody();
        $name = trim((string) ($body['name'] ?? ''));

        if ($name === '') {
            return $this->json($response, ['error' => 'name is required'], 400);
        }

        try {
            $group = $this->groupService->createGroup($name, $user->id);
        } catch (RuntimeException $e) {
            return $this->json($response, ['error' => $e->getMessage()], 409);
        }

        return $this->json($response, ['group' => $group->toArray()], 201);
    }

    /**
     * POST /groups/{id}/join
     *
     * No body needed. The authenticated user joins the group.
     *
     * @param array<string, string> $args Route placeholders (e.g. ['id' => '42']).
     */
    public function join(Request $request, Response $response, array $args): Response
    {
        /** @var User $user */
        $user    = $request->getAttribute('user');
        $groupId = (int) $args['id'];

        try {
            $this->groupService->joinGroup($groupId, $user->id);
        } catch (RuntimeException $e) {
            // 404 if group not found, 409 if already a member.
            $status = str_contains($e->getMessage(), 'does not exist') ? 404 : 409;
            return $this->json($response, ['error' => $e->getMessage()], $status);
        }

        return $this->json($response, ['message' => 'Successfully joined the group.']);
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