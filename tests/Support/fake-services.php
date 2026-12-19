<?php

/**
 * Stand-in for the login, scale and SMS services, run with PHP's built-in web
 * server by FakesExternalServices. Nothing here leaves this computer.
 */
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode(file_get_contents('php://input'), true);
header('Content-Type: application/json');

if ($path === '/ready') {
    echo 'ok';
} elseif ($path === '/login') {
    if (($body['password'] ?? '') === 'garbage') {
        echo '<html>Service error</html>';
    } else {
        echo json_encode(['success' => $body === ['username' => 'FARMERSCHOICE\\jdoe', 'password' => 'right']]);
    }
} elseif ($path === '/scale/COM3') {
    echo json_encode(['success' => true, 'response' => '125.40']);
} elseif ($path === '/sms') {
    echo json_encode(['ErrorCode' => 0, 'received' => $body, 'method' => $_SERVER['REQUEST_METHOD']]);
} else {
    http_response_code(404);
}
