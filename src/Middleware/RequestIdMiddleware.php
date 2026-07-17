<?php

declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

/**
 * Assigns a unique correlation ID to every request.
 *
 * Why does this matter for a financial backend?
 *
 * When a payment fails at 2 am and a support engineer is paging through logs
 * across multiple services, the only way to reconstruct the full chain of
 * events is a shared ID that was stamped on every log line from the moment
 * the HTTP request arrived. Without it, debugging production incidents is
 * guesswork.
 *
 * Protocol:
 *  - If the client sends X-Request-Id we honour it — this allows upstream
 *    services (API gateway, mobile app) to carry a trace ID end-to-end.
 *  - Otherwise we generate a cryptographically random 32-char hex ID.
 *  - The ID is attached to the request as the 'request_id' attribute so any
 *    downstream middleware or controller can include it in log output.
 *  - The ID is echoed back in the response header so clients can match their
 *    own records to server-side logs when filing a support ticket.
 */
class RequestIdMiddleware implements MiddlewareInterface
{
    public function process(Request $request, Handler $handler): Response
    {
        // Honour a client-supplied ID for distributed tracing, or generate a new one.
        $requestId = $request->getHeaderLine('X-Request-Id') ?: bin2hex(random_bytes(16));

        $request  = $request->withAttribute('request_id', $requestId);
        $response = $handler->handle($request);

        return $response->withHeader('X-Request-Id', $requestId);
    }
}
