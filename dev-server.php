<?php

declare(strict_types=1);

// Router script for PHP's built-in server, for local development only.
// Production serves the site from an Apache vhost whose DocumentRoot is
// public/ (see deploy/apache-vhost.conf); the app assumes it lives at a
// domain root, so serving it from a subdirectory under htdocs/ breaks every
// url()/asset() path and sends Router::dispatch() the wrong path.
//
//   php -S localhost:8000 -t public dev-server.php
//
// `php -S` runs this file for every request, including ones for real files,
// so static assets have to be handed back to the server with `return false`.
// Everything else goes to the front controller, which is what the live
// RewriteRule does.

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = is_string($path) ? rawurldecode($path) : '/';

$root = realpath(__DIR__ . '/public');
$file = realpath(__DIR__ . '/public' . $path);

// Let the server deliver real files under public/, but never anything a
// "../" in the URL resolved to outside it.
if ($root !== false
    && $file !== false
    && is_file($file)
    && str_starts_with($file, $root . DIRECTORY_SEPARATOR)
) {
    return false;
}

require __DIR__ . '/public/index.php';
