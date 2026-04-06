<?php

declare(strict_types=1);

function app_config(): array
{
    return [
        'db_host' => getenv('PHARMACY_DB_HOST') ?: '127.0.0.1',
        'db_port' => getenv('PHARMACY_DB_PORT') ?: '3306',
        'db_name' => getenv('PHARMACY_DB_NAME') ?: 'pharmacy_saas',
        'db_user' => getenv('PHARMACY_DB_USER') ?: 'root',
        'db_pass' => getenv('PHARMACY_DB_PASS') ?: '',
    ];
}

function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $config = app_config();
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $config['db_host'],
        $config['db_port'],
        $config['db_name']
    );

    $pdo = new PDO($dsn, $config['db_user'], $config['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    return $pdo;
}

function json_input(): array
{
    $raw = file_get_contents('php://input');
    if (!$raw) {
        return [];
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function json_response(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $message, int $status = 422): void
{
    json_response(['ok' => false, 'message' => $message], $status);
}

function ok(array $data = [], int $status = 200): void
{
    json_response(['ok' => true] + $data, $status);
}

function bearer_token(): ?string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!$header && function_exists('getallheaders')) {
        $headers = getallheaders();
        $header = $headers['Authorization'] ?? $headers['authorization'] ?? '';
    }

    if (preg_match('/Bearer\s+(.+)/i', $header, $matches)) {
        return trim($matches[1]);
    }

    return null;
}

function create_token(int $userId): string
{
    $token = bin2hex(random_bytes(32));

    $stmt = db()->prepare(
        'INSERT INTO api_tokens (user_id, token, created_at, updated_at) VALUES (:user_id, :token, NOW(), NOW())'
    );
    $stmt->execute([
        'user_id' => $userId,
        'token' => hash('sha256', $token),
    ]);

    return $token;
}

function remove_token(string $plainToken): void
{
    $stmt = db()->prepare('DELETE FROM api_tokens WHERE token = :token');
    $stmt->execute(['token' => hash('sha256', $plainToken)]);
}

function auth_user(): array
{
    $token = bearer_token();
    if (!$token) {
        fail('Unauthorized', 401);
    }

    $stmt = db()->prepare(
        'SELECT
            u.id AS user_id,
            u.pharmacy_id,
            u.name,
            u.email,
            u.phone,
            u.role,
            u.status AS user_status,
            p.pharmacy_name,
            p.address,
            p.subscription_plan,
            p.subscription_end,
            p.subscription_payment_method,
            p.subscription_sender_number,
            p.subscription_transaction_id,
            p.subscription_payment_amount,
            p.subscription_payment_status,
            p.status AS pharmacy_status,
            p.created_at
        FROM api_tokens t
        INNER JOIN users u ON u.id = t.user_id
        INNER JOIN pharmacies p ON p.id = u.pharmacy_id
        WHERE t.token = :token
        LIMIT 1'
    );
    $stmt->execute(['token' => hash('sha256', $token)]);
    $user = $stmt->fetch();

    if (!$user) {
        fail('Unauthorized', 401);
    }
    if ((int) ($user['user_status'] ?? 0) !== 1 || (int) ($user['pharmacy_status'] ?? 0) !== 1) {
        fail('Account is inactive. Please contact admin.', 403);
    }

    $user['access_token'] = $token;
    return $user;
}

function map_user(array $row): array
{
    return [
        'id' => (int) $row['user_id'],
        'pharmacyId' => (int) $row['pharmacy_id'],
        'shop' => $row['pharmacy_name'],
        'name' => $row['name'],
        'email' => $row['email'],
        'phone' => $row['phone'] ?? '',
        'address' => $row['address'] ?? '',
        'plan' => $row['subscription_plan'],
        'subExpiry' => $row['subscription_end']
            ? date('c', strtotime((string) $row['subscription_end']))
            : null,
        'paymentMethod' => $row['subscription_payment_method'] ?? null,
        'senderNumber' => $row['subscription_sender_number'] ?? '',
        'transactionId' => $row['subscription_transaction_id'] ?? '',
        'paymentAmount' => isset($row['subscription_payment_amount']) ? (float) $row['subscription_payment_amount'] : null,
        'paymentStatus' => $row['subscription_payment_status'] ?? null,
        'accountStatus' => ((int) ($row['pharmacy_status'] ?? 1) === 1 && (int) ($row['user_status'] ?? 1) === 1) ? 'active' : 'inactive',
        'createdAt' => $row['created_at'] ? date('c', strtotime((string) $row['created_at'])) : null,
        'role' => $row['role'] ?? 'owner',
    ];
}

function require_fields(array $input, array $fields): void
{
    foreach ($fields as $field) {
        if (!isset($input[$field]) || trim((string) $input[$field]) === '') {
            fail(sprintf('%s is required', $field));
        }
    }
}

function find_or_create_category(int $pharmacyId, ?string $name): ?int
{
    $name = trim((string) $name);
    if ($name === '') {
        return null;
    }

    $pdo = db();
    $find = $pdo->prepare('SELECT id FROM categories WHERE pharmacy_id = :pharmacy_id AND name = :name LIMIT 1');
    $find->execute([
        'pharmacy_id' => $pharmacyId,
        'name' => $name,
    ]);
    $existing = $find->fetchColumn();
    if ($existing) {
        return (int) $existing;
    }

    $insert = $pdo->prepare(
        'INSERT INTO categories (pharmacy_id, name, created_at, updated_at) VALUES (:pharmacy_id, :name, NOW(), NOW())'
    );
    $insert->execute([
        'pharmacy_id' => $pharmacyId,
        'name' => $name,
    ]);

    return (int) $pdo->lastInsertId();
}

function medicine_row(array $row): array
{
    return [
        'id' => (string) $row['id'],
        'name' => $row['name'],
        'price' => (float) $row['sale_price'],
        'qty' => (int) $row['current_stock'],
        'expiry' => $row['expiry_date'],
        'box' => $row['box_no'] ?? '',
        'company' => $row['company_name'] ?? '',
        'category' => $row['category_name'] ?? 'General',
        'addedAt' => $row['created_at'] ? date('c', strtotime((string) $row['created_at'])) : null,
    ];
}
