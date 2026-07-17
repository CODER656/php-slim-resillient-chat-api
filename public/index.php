<?php

declare(strict_types=1);

/**
 * Public entry point — the only file exposed to the web server.
 *
 * The web server (Apache/Nginx/PHP built-in) should point its document root
 * at this directory so that:
 *   - All requests for PHP files are handled here.
 *   - The rest of the project (src/, config/, data/) is never publicly accessible.
 *
 * This file has one job: boot the app and run it.
 */

$app = require dirname(__DIR__) . '/bootstrap/app.php';

$app->run();
