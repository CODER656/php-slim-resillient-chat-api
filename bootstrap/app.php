<?php

declare(strict_types=1);

use App\Middleware\RequestIdMiddleware;
use Slim\Factory\AppFactory;
use Slim\Middleware\ContentLengthMiddleware;

/**
 * Bootstrap file — creates and configures the Slim application.
 *
 * This file is required by two consumers:
 *  1. public/index.php  — the live HTTP entry point.
 *  2. tests/            — tests bootstrap the app directly, bypassing HTTP.
 *
 * Keeping app creation here means both consumers always get an identical,
 * fully configured application.
 */

// Pull in Composer's autoloader so all classes are resolvable.
require_once dirname(__DIR__) . '/vendor/autoload.php';

// Build the DI container and hand it to Slim.
$container = require dirname(__DIR__) . '/config/container.php';

AppFactory::setContainer($container);
$app = AppFactory::create();

// -------------------------------------------------------------------------
// Global middleware
// -------------------------------------------------------------------------

// Parses an incoming JSON body and makes it available via
// $request->getParsedBody(). Without this, POST body would be null.
$app->addBodyParsingMiddleware();

// Automatically sets the Content-Length response header.
$app->add(new ContentLengthMiddleware());

// Slim's built-in error handler. In production you'd configure this to
// hide stack traces; false = don't display full error details.
$app->addErrorMiddleware(
    displayErrorDetails: (bool) ($_ENV['APP_DEBUG'] ?? false),
    logErrors: true,
    logErrorDetails: true,
);

// Stamps every request/response with a unique correlation ID.
// MUST be added last (outermost layer) so it runs first on the way in
// and last on the way out — meaning even 4xx/5xx responses produced by
// the error middleware get the X-Request-Id header. Without this,
// error responses (the ones you most want to correlate) lose the header.

// -------------------------------------------------------------------------
// Routes
// -------------------------------------------------------------------------

$routes = require dirname(__DIR__) . '/config/routes.php';
$routes($app);

$app->add(RequestIdMiddleware::class);

return $app;
