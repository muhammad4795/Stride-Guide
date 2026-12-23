<?php
declare(strict_types=1);

final class ApiError extends RuntimeException
{
    public function __construct(public int $status, public string $errorCode, string $message, public array $fields = [])
    { parent::__construct($message); }
}

function respond(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    echo json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    exit;
}

function jsonBody(): array
{
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        throw new ApiError(415, 'unsupported_media_type', 'Send application/json.');
    }
    $raw = file_get_contents('php://input', false, null, 0, 8193);
    if ($raw === false || strlen($raw) > 8192) throw new ApiError(413, 'body_too_large', 'Request body is too large.');
    try { $value = json_decode($raw, false, 16, JSON_THROW_ON_ERROR); }
    catch (JsonException) { throw new ApiError(400, 'invalid_json', 'Send a valid JSON object.'); }
    if (!$value instanceof stdClass) throw new ApiError(400, 'invalid_json', 'Send a JSON object.');
    return (array)$value;
}
