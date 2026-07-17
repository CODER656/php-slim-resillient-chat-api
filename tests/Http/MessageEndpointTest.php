<?php

declare(strict_types=1);

namespace Tests\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;

/**
 * HTTP integration tests — boots the real Slim application against an
 * in-memory SQLite database and fires requests through the full stack.
 *
 * Why this is different from the service-layer tests:
 *
 * The service tests prove that business rules are correct in isolation.
 * They don't prove that routing works, that middleware is wired in the right
 * order, that JSON parsing happens, or that the correct HTTP status codes are
 * returned. This suite proves all of those things by exercising the actual
 * HTTP layer end-to-end — the same path a real client would take.
 *
 * If the service tests are green but an HTTP test fails, the bug is in the
 * wiring (routes, middleware, controllers), not the business logic.
 */
class MessageEndpointTest extends TestCase
{
    private App $app;

    protected function setUp(): void
    {
        // Tell the DI container to use an in-memory database instead of the
        // on-disk file. Every test gets its own app instance (and therefore
        // its own fresh :memory: connection) because setUp() runs before each test.
        putenv('APP_DB=:memory:');

        // Boot the real application. `require` (not `require_once`) re-executes
        // the file each time so we get a genuinely fresh container and app.
        $this->app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    }

    protected function tearDown(): void
    {
        // Remove the override so other test suites aren't affected.
        putenv('APP_DB');
    }

    // =========================================================================
    // Full flow tests
    // =========================================================================

    /**
     * Exercises the complete happy path end-to-end:
     * register → create group → post message → read it back.
     *
     * If any of these fail, the core user journey is broken.
     */
    public function test_full_message_flow(): void
    {
        // Register a user and receive a token.
        $response = $this->app->handle(
            $this->post('/users', ['username' => 'alice'])
        );
        $this->assertSame(201, $response->getStatusCode());
        $body  = $this->decode($response);
        $token = $body['token'];
        $this->assertNotEmpty($token);

        // Create a group — token required.
        $response = $this->app->handle(
            $this->post('/groups', ['name' => 'general'], $token)
        );
        $this->assertSame(201, $response->getStatusCode());
        $groupId = $this->decode($response)['group']['id'];

        // Post a message to the group.
        $response = $this->app->handle(
            $this->post("/groups/{$groupId}/messages", ['content' => 'Hello!'], $token)
        );
        $this->assertSame(201, $response->getStatusCode());

        // Read the messages back.
        $response = $this->app->handle(
            $this->get("/groups/{$groupId}/messages", $token)
        );
        $this->assertSame(200, $response->getStatusCode());
        $messages = $this->decode($response)['messages'];
        $this->assertCount(1, $messages);
        $this->assertSame('Hello!', $messages[0]['content']);
        $this->assertSame('alice', $messages[0]['username']);
    }

    /**
     * Authenticated routes must reject requests that have no token.
     */
    public function test_protected_route_without_token_returns_401(): void
    {
        $response = $this->app->handle(
            $this->post('/groups', ['name' => 'x'])
        );
        $this->assertSame(401, $response->getStatusCode());
        $this->assertArrayHasKey('error', $this->decode($response));
    }

    /**
     * Sending an identical X-Idempotency-Key twice must return the same
     * message with 201 on the first call and 200 on the retry.
     *
     * This is the HTTP-level proof that the idempotency mechanism is wired
     * all the way from the header through the controller, service, and
     * repository down to the UNIQUE constraint — and back.
     */
    public function test_idempotency_key_deduplicates_at_http_layer(): void
    {
        ['token' => $token, 'groupId' => $groupId] = $this->bootstrapUserAndGroup('bob', 'payments');

        $key = bin2hex(random_bytes(8));

        $first = $this->app->handle(
            $this->post("/groups/{$groupId}/messages", ['content' => 'Pay €100'], $token, $key)
        );
        $second = $this->app->handle(
            $this->post("/groups/{$groupId}/messages", ['content' => 'Pay €100'], $token, $key)
        );

        $this->assertSame(201, $first->getStatusCode(),  '1st call must be 201 Created.');
        $this->assertSame(200, $second->getStatusCode(), 'Retry with same key must be 200 OK.');

        // Both responses must describe the same message.
        $this->assertSame(
            $this->decode($first)['message']['id'],
            $this->decode($second)['message']['id'],
            'Both responses must return the same message id.'
        );
    }

    /**
     * The idempotency deduplication must not produce extra rows in the DB.
     */
    public function test_idempotency_key_does_not_duplicate_row(): void
    {
        ['token' => $token, 'groupId' => $groupId] = $this->bootstrapUserAndGroup('carol', 'dedup');

        $key = bin2hex(random_bytes(8));

        $this->app->handle($this->post("/groups/{$groupId}/messages", ['content' => 'Once'], $token, $key));
        $this->app->handle($this->post("/groups/{$groupId}/messages", ['content' => 'Once'], $token, $key));

        $response = $this->app->handle($this->get("/groups/{$groupId}/messages", $token));
        $this->assertCount(1, $this->decode($response)['messages']);
    }

    /**
     * GET /health must return 200 with status "ok" when the DB is reachable.
     */
    public function test_health_endpoint_returns_ok(): void
    {
        $response = $this->app->handle($this->get('/health'));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', $this->decode($response)['status']);
    }

    /**
     * The response must carry an X-Request-Id header on every request,
     * including unauthenticated ones — correlation IDs must be present on
     * error responses too, which is why RequestIdMiddleware is the outermost layer.
     */
    public function test_request_id_header_present_on_success_and_error(): void
    {
        // Success path.
        $ok = $this->app->handle($this->get('/health'));
        $this->assertNotEmpty($ok->getHeaderLine('X-Request-Id'));

        // Error path — 401 from a missing token on a protected route.
        $err = $this->app->handle($this->post('/groups', ['name' => 'x']));
        $this->assertSame(401, $err->getStatusCode());
        $this->assertNotEmpty($err->getHeaderLine('X-Request-Id'),
            'X-Request-Id must be present even on error responses.');
    }

    /**
     * A client-supplied X-Request-Id must be echoed back unchanged.
     */
    public function test_client_supplied_request_id_is_echoed(): void
    {
        $myId    = 'my-trace-' . bin2hex(random_bytes(4));
        $request = $this->get('/health')->withHeader('X-Request-Id', $myId);
        $response = $this->app->handle($request);
        $this->assertSame($myId, $response->getHeaderLine('X-Request-Id'));
    }

    /**
     * Only group members may post messages — non-members must get 403.
     */
    public function test_non_member_cannot_post_message(): void
    {
        // alice creates a group.
        ['token' => $aliceToken, 'groupId' => $groupId] = $this->bootstrapUserAndGroup('alice2', 'alices-room');

        // bob registers but never joins the group.
        $bobToken = $this->registerUser('bob2');

        $response = $this->app->handle(
            $this->post("/groups/{$groupId}/messages", ['content' => 'Intruder!'], $bobToken)
        );
        $this->assertSame(403, $response->getStatusCode());
    }

    /**
     * Pagination: ?limit controls how many messages are returned.
     */
    public function test_pagination_limit_is_respected(): void
    {
        ['token' => $token, 'groupId' => $groupId] = $this->bootstrapUserAndGroup('dave', 'paginated');

        for ($i = 1; $i <= 10; $i++) {
            $this->app->handle(
                $this->post("/groups/{$groupId}/messages", ['content' => "Msg $i"], $token)
            );
        }

        $response = $this->app->handle(
            $this->get("/groups/{$groupId}/messages?limit=3", $token)
        );
        $body = $this->decode($response);
        $this->assertCount(3, $body['messages']);
        $this->assertSame(3, $body['pagination']['count']);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Create a POST request with a JSON body.
     *
     * @param array<string, mixed> $body
     */
    private function post(
        string  $uri,
        array   $body    = [],
        ?string $token   = null,
        ?string $idemKey = null,
    ): ServerRequestInterface {
        $factory = new Psr17Factory();
        $stream  = $factory->createStream(json_encode($body, JSON_THROW_ON_ERROR));

        $request = $factory->createServerRequest('POST', $uri)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($stream);

        if ($token   !== null) $request = $request->withHeader('X-Auth-Token',       $token);
        if ($idemKey !== null) $request = $request->withHeader('X-Idempotency-Key',  $idemKey);

        return $request;
    }

    /**
     * Create a GET request.
     */
    private function get(string $uri, ?string $token = null): ServerRequestInterface
    {
        $factory = new Psr17Factory();
        $request = $factory->createServerRequest('GET', $uri);
        if ($token !== null) {
            $request = $request->withHeader('X-Auth-Token', $token);
        }
        return $request;
    }

    /**
     * Register a user and return their token.
     */
    private function registerUser(string $username): string
    {
        $response = $this->app->handle($this->post('/users', ['username' => $username]));
        return $this->decode($response)['token'];
    }

    /**
     * Register a user, create a group, and return both the token and group id.
     *
     * @return array{token: string, groupId: int}
     */
    private function bootstrapUserAndGroup(string $username, string $groupName): array
    {
        $token    = $this->registerUser($username);
        $response = $this->app->handle($this->post('/groups', ['name' => $groupName], $token));
        $groupId  = $this->decode($response)['group']['id'];
        return ['token' => $token, 'groupId' => $groupId];
    }

    /**
     * Decode a JSON response body into an array.
     *
     * @return array<string, mixed>
     */
    private function decode(\Psr\Http\Message\ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}
