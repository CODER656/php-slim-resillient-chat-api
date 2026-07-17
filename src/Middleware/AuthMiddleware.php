<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Services\UserService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Nyholm\Psr7\Factory\Psr17Factory;
use RuntimeException;

/**
 * Authenticates every request that reaches a protected route.
 *
 * How it works:
 * 1. Reads the `X-Auth-Token` header from the request.
 * 2. Resolves it to a User via UserService.
 * 3. Attaches the User to the request as an attribute so controllers
 *    can access it with $request->getAttribute('user').
 * 4. If the token is missing or invalid, returns 401 immediately —
 *    the inner route handler is never called.
 *
 * Why a dedicated middleware instead of checking the token in each controller?
 * - DRY: auth logic in one place.
 * - Separation of concerns: controllers assume the request is already authenticated.
 * - Easy to apply selectively to specific route groups.
 */
class AuthMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly UserService  $userService,
        private readonly Psr17Factory $factory,
    ) {}

    public function process(Request $request, Handler $handler): Response
    {
        $token = trim($request->getHeaderLine('X-Auth-Token'));

        if ($token === '') {
            return $this->unauthorized('X-Auth-Token header is required.');
        }

        try {
            $user = $this->userService->getUserByToken($token);
        } catch (RuntimeException $e) {
            return $this->unauthorized($e->getMessage());
        }

        $request = $request->withAttribute('user', $user);

        return $handler->handle($request);
    }

    /**
     * Build a 401 JSON response without involving the route handler.
     */
    private function unauthorized(string $message): Response
    {
        $response = $this->factory->createResponse(401);
        $response->getBody()->write(json_encode(['error' => $message], JSON_THROW_ON_ERROR));
        return $response->withHeader('Content-Type', 'application/json');
    }
}
