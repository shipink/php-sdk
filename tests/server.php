<?php

// The router of the local server CurlSenderTest talks to: it answers with what it received.

declare(strict_types=1);

if (isset($_GET['sleep'])) {
    usleep((int) ((float) $_GET['sleep'] * 1_000_000));
}

http_response_code((int) ($_GET['status'] ?? 200));
header('Content-Type: application/json');
echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $_SERVER['REQUEST_URI'],
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
    'content_type' => $_SERVER['CONTENT_TYPE'] ?? ($_SERVER['HTTP_CONTENT_TYPE'] ?? null),
    'body' => file_get_contents('php://input'),
]);
