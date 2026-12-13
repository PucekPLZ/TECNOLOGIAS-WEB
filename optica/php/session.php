<?php
// Apply the same cookie and cross-origin policy to every session endpoint.
ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'httponly' => true, 'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'
]);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && !in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'none', ['same-origin','none'], true)) {
    http_response_code(403);
    header('Content-Type: application/json');
    exit(json_encode(['success'=>false,'message'=>'Please submit this form from Optica.']));
}
session_start();
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
