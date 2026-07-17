<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\MessageService;
use App\Models\User;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use RuntimeException;

/**
 * Handles HTTP requests about messages within a group.
 */
class MessageController
{
    public function __construct(private readonly MessageService $messageService) {}

    /**
     * GET /groups/{id}/messages
     *
     * Optional query params:
     *   ?limit=50        How many messages to return (1–200, default 50).
     *   ?before_id=123   Cursor: return messages with id < 123 (for paging backwards).
     *
     * Requires authentication (so we know who is asking),
     * but membership is NOT required to read.
     *
     * @param array<string, string> $args Route placeholders (e.g. ['id' => '42']).
     */
    public function index(Request $request, Response $response, array $args): Response
    {
        $groupId  = (int) $args['id'];
        $params   = $request->getQueryParams();
        $limit    = min(200, max(1, (int) ($params['limit'] ?? 50)));
        $beforeId = isset($params['before_id']) && $params['before_id'] !== ''
            ? (int) $params['before_id']
            : null;

        try {
            $messages = $this->messageService->getMessages($groupId, $limit, $beforeId);
        } catch (RuntimeException $e) {
            return $this->json($response, ['error' => $e->getMessage()], 404);
        }

        $items = array_map(fn($m) => $m->toArray(), $messages);

        return $this->json($response, [
            'messages'   => $items,
            'pagination' => [
                'limit'          => $limit,
                'count'          => count($items),
                // Pass this value as ?before_id to fetch the page preceding this one.
                'next_before_id' => count($items) > 0 ? $items[0]['id'] : null,
            ],
        ]);
    }

    /**
     * POST /groups/{id}/messages
     *
     * Body (JSON): { "content": "Hello!" }
     *
     * Optional header: X-Idempotency-Key: <client-generated UUID or token>
     *   If provided and a message with that key already exists, the existing
     *   message is returned with HTTP 200 (not 201 — nothing was created).
     *   This allows clients to safely retry on network failure without
     *   sending the same message twice.
     *
     * Requires authentication and group membership.
     *
     * @param array<string, string> $args Route placeholders (e.g. ['id' => '42']).
     */
    public function store(Request $request, Response $response, array $args): Response
    {
        /** @var User $user */
        $user           = $request->getAttribute('user');
        $groupId        = (int) $args['id'];
        $body           = (array) $request->getParsedBody();
        $content        = trim((string) ($body['content'] ?? ''));
        $idempotencyKey = trim($request->getHeaderLine('X-Idempotency-Key')) ?: null;

        if ($content === '') {
            return $this->json($response, ['error' => 'content is required'], 400);
        }

        $created = true;
        try {
            $message = $this->messageService->postMessage(
                $groupId,
                $user->id,
                $content,
                $idempotencyKey,
                $created,
            );
        } catch (RuntimeException $e) {
            $status = str_contains($e->getMessage(), 'does not exist') ? 404 : 403;
            return $this->json($response, ['error' => $e->getMessage()], $status);
        }

        // 201 Created for new messages; 200 OK on idempotent retry (nothing written).
        return $this->json($response, ['message' => $message->toArray()], $created ? 201 : 200);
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
