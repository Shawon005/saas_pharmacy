<?php

declare(strict_types=1);

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require __DIR__ . '/src/bootstrap.php';

$route = trim((string) ($_GET['route'] ?? ''), '/');
$method = $_SERVER['REQUEST_METHOD'];
$input = json_input();

try {
    if ($route === 'health') {
        ok(['message' => 'API is running']);
    }

    if ($route === 'setup/demo' && $method === 'POST') {
        seed_demo();
    }

    if ($route === 'auth/register' && $method === 'POST') {
        register_user($input);
    }

    if ($route === 'auth/login' && $method === 'POST') {
        login_user($input);
    }

    if ($route === 'auth/me' && $method === 'GET') {
        $user = auth_user();
        ok(['user' => map_user($user)]);
    }

    if ($route === 'auth/logout' && $method === 'POST') {
        $token = bearer_token();
        if ($token) {
            remove_token($token);
        }
        ok(['message' => 'Logged out']);
    }

    if ($route === 'medicines' && $method === 'GET') {
        list_medicines();
    }

    if ($route === 'medicines' && $method === 'POST') {
        create_medicine($input);
    }

    if (preg_match('#^medicines/(\d+)$#', $route, $matches) && $method === 'PUT') {
        update_medicine((int) $matches[1], $input);
    }

    if (preg_match('#^medicines/(\d+)$#', $route, $matches) && $method === 'DELETE') {
        delete_medicine((int) $matches[1]);
    }

    if ($route === 'sales' && $method === 'GET') {
        list_sales();
    }

    if ($route === 'sales' && $method === 'POST') {
        create_sale($input);
    }

    if (preg_match('#^sales/(\d+)$#', $route, $matches) && $method === 'GET') {
        get_sale((int) $matches[1]);
    }

    if ($route === 'profile' && $method === 'PUT') {
        update_profile($input);
    }

    if ($route === 'profile/renew' && $method === 'POST') {
        renew_subscription($input);
    }

    if ($route === 'profile/change-password' && $method === 'POST') {
        change_password($input);
    }

    if ($route === 'admin/pharmacies' && $method === 'GET') {
        admin_list_pharmacies();
    }

    if (preg_match('#^admin/pharmacies/(\d+)$#', $route, $matches) && $method === 'PUT') {
        admin_update_pharmacy((int) $matches[1], $input);
    }

    fail('Route not found', 404);
} catch (Throwable $e) {
    json_response([
        'ok' => false,
        'message' => $e->getMessage(),
    ], 500);
}

function register_user(array $input): void
{
    require_fields($input, ['shop', 'name', 'email', 'password', 'paymentMethod', 'senderNumber', 'transactionId']);

    if (strlen((string) $input['password']) < 6) {
        fail('Password must be at least 6 characters');
    }

    $pdo = db();
    $exists = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
    $exists->execute(['email' => trim((string) $input['email'])]);
    if ($exists->fetchColumn()) {
        fail('Email already registered', 409);
    }

    $plan = in_array(($input['plan'] ?? 'starter'), ['starter', 'professional', 'enterprise'], true)
        ? (string) $input['plan']
        : 'starter';
    $payment = validate_subscription_payment($input, $plan);

    $pdo->beginTransaction();
    try {
        $subscriptionEnd = date('Y-m-d H:i:s', strtotime('+30 days'));
        $pharmacy = $pdo->prepare(
            'INSERT INTO pharmacies
                (pharmacy_name, owner_name, email, phone, address, timezone, subscription_plan, subscription_start, subscription_end, subscription_payment_method, subscription_sender_number, subscription_transaction_id, subscription_payment_amount, subscription_payment_status, created_at, updated_at)
             VALUES
                (:pharmacy_name, :owner_name, :email, :phone, :address, :timezone, :subscription_plan, NOW(), :subscription_end, :subscription_payment_method, :subscription_sender_number, :subscription_transaction_id, :subscription_payment_amount, :subscription_payment_status, NOW(), NOW())'
        );
        $pharmacy->execute([
            'pharmacy_name' => trim((string) $input['shop']),
            'owner_name' => trim((string) $input['name']),
            'email' => trim((string) $input['email']),
            'phone' => trim((string) ($input['phone'] ?? '')),
            'address' => '',
            'timezone' => 'Asia/Dhaka',
            'subscription_plan' => $plan,
            'subscription_end' => $subscriptionEnd,
            'subscription_payment_method' => $payment['method'],
            'subscription_sender_number' => $payment['senderNumber'],
            'subscription_transaction_id' => $payment['transactionId'],
            'subscription_payment_amount' => $payment['amount'],
            'subscription_payment_status' => 'pending',
        ]);

        $pharmacyId = (int) $pdo->lastInsertId();

        $userStmt = $pdo->prepare(
            'INSERT INTO users
                (pharmacy_id, name, email, phone, password, role, status, created_at, updated_at)
             VALUES
                (:pharmacy_id, :name, :email, :phone, :password, :role, 1, NOW(), NOW())'
        );
        $userStmt->execute([
            'pharmacy_id' => $pharmacyId,
            'name' => trim((string) $input['name']),
            'email' => trim((string) $input['email']),
            'phone' => trim((string) ($input['phone'] ?? '')),
            'password' => password_hash((string) $input['password'], PASSWORD_DEFAULT),
            'role' => 'owner',
        ]);

        $userId = (int) $pdo->lastInsertId();
        $pdo->commit();

        $select = $pdo->prepare(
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
             FROM users u
             INNER JOIN pharmacies p ON p.id = u.pharmacy_id
             WHERE u.id = :id
             LIMIT 1'
        );
        $select->execute(['id' => $userId]);
        $user = $select->fetch();

        ok([
            'user' => map_user($user ?: []),
            'token' => create_token($userId),
        ], 201);
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function login_user(array $input): void
{
    require_fields($input, ['email', 'password']);

    $stmt = db()->prepare(
        'SELECT
            u.id AS user_id,
            u.pharmacy_id,
            u.name,
            u.email,
            u.phone,
            u.password,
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
         FROM users u
         INNER JOIN pharmacies p ON p.id = u.pharmacy_id
         WHERE u.email = :email
         LIMIT 1'
    );
    $stmt->execute(['email' => trim((string) $input['email'])]);
    $user = $stmt->fetch();

    if (!$user || !password_verify((string) $input['password'], (string) $user['password'])) {
        fail('Invalid email or password', 401);
    }
    if ((int) ($user['user_status'] ?? 0) !== 1 || (int) ($user['pharmacy_status'] ?? 0) !== 1) {
        fail('Account is inactive. Please contact admin.', 403);
    }

    ok([
        'user' => map_user($user),
        'token' => create_token((int) $user['user_id']),
    ]);
}

function list_medicines(): void
{
    $user = auth_user();
    $stmt = db()->prepare(
        'SELECT
            m.id,
            m.name,
            m.sale_price,
            m.current_stock,
            m.expiry_date,
            m.box_no,
            m.company_name,
            c.name AS category_name,
            m.created_at
         FROM medicines m
         LEFT JOIN categories c ON c.id = m.category_id
         WHERE m.pharmacy_id = :pharmacy_id
         ORDER BY m.name ASC'
    );
    $stmt->execute(['pharmacy_id' => $user['pharmacy_id']]);
    $items = array_map('medicine_row', $stmt->fetchAll());

    ok(['items' => $items]);
}

function create_medicine(array $input): void
{
    $user = auth_user();
    require_fields($input, ['name', 'price', 'qty', 'expiry', 'box']);

    $categoryId = find_or_create_category((int) $user['pharmacy_id'], $input['category'] ?? 'General');
    $stmt = db()->prepare(
        'INSERT INTO medicines
            (pharmacy_id, category_id, name, company_name, sale_price, current_stock, box_no, expiry_date, min_stock_alert, created_at, updated_at)
         VALUES
            (:pharmacy_id, :category_id, :name, :company_name, :sale_price, :current_stock, :box_no, :expiry_date, 10, NOW(), NOW())'
    );
    $stmt->execute([
        'pharmacy_id' => $user['pharmacy_id'],
        'category_id' => $categoryId,
        'name' => trim((string) $input['name']),
        'company_name' => trim((string) ($input['company'] ?? '')),
        'sale_price' => (float) $input['price'],
        'current_stock' => (int) $input['qty'],
        'box_no' => trim((string) $input['box']),
        'expiry_date' => (string) $input['expiry'],
    ]);

    ok(['message' => 'Medicine added successfully']);
}

function update_medicine(int $medicineId, array $input): void
{
    $user = auth_user();
    require_fields($input, ['name', 'price', 'qty', 'expiry', 'box']);

    $categoryId = find_or_create_category((int) $user['pharmacy_id'], $input['category'] ?? 'General');
    $stmt = db()->prepare(
        'UPDATE medicines
         SET name = :name,
             category_id = :category_id,
             company_name = :company_name,
             sale_price = :sale_price,
             current_stock = :current_stock,
             box_no = :box_no,
             expiry_date = :expiry_date,
             updated_at = NOW()
         WHERE id = :id AND pharmacy_id = :pharmacy_id'
    );
    $stmt->execute([
        'id' => $medicineId,
        'pharmacy_id' => $user['pharmacy_id'],
        'name' => trim((string) $input['name']),
        'category_id' => $categoryId,
        'company_name' => trim((string) ($input['company'] ?? '')),
        'sale_price' => (float) $input['price'],
        'current_stock' => (int) $input['qty'],
        'box_no' => trim((string) $input['box']),
        'expiry_date' => (string) $input['expiry'],
    ]);

    ok(['message' => 'Medicine updated successfully']);
}

function delete_medicine(int $medicineId): void
{
    $user = auth_user();
    $stmt = db()->prepare('DELETE FROM medicines WHERE id = :id AND pharmacy_id = :pharmacy_id');
    $stmt->execute([
        'id' => $medicineId,
        'pharmacy_id' => $user['pharmacy_id'],
    ]);

    ok(['message' => 'Medicine deleted']);
}

function list_sales(): void
{
    $user = auth_user();
    $pdo = db();

    $salesStmt = $pdo->prepare(
        'SELECT
            s.id,
            s.invoice_no,
            s.sale_date,
            s.subtotal,
            s.discount_percent,
            s.discount_amount,
            s.total_amount,
            c.name AS customer_name,
            c.phone AS customer_phone
         FROM sales s
         LEFT JOIN customers c ON c.id = s.customer_id
         WHERE s.pharmacy_id = :pharmacy_id
         ORDER BY s.sale_date DESC'
    );
    $salesStmt->execute(['pharmacy_id' => $user['pharmacy_id']]);
    $sales = $salesStmt->fetchAll();

    $itemsStmt = $pdo->prepare(
        'SELECT
            si.sale_id,
            si.quantity,
            si.unit_price,
            m.id AS medicine_id,
            m.name,
            m.box_no
         FROM sale_items si
         INNER JOIN sales s ON s.id = si.sale_id
         INNER JOIN medicines m ON m.id = si.medicine_id
         WHERE s.pharmacy_id = :pharmacy_id
         ORDER BY si.id ASC'
    );
    $itemsStmt->execute(['pharmacy_id' => $user['pharmacy_id']]);
    $rawItems = $itemsStmt->fetchAll();

    $itemsBySale = [];
    foreach ($rawItems as $item) {
        $itemsBySale[$item['sale_id']][] = [
            'id' => (string) $item['medicine_id'],
            'name' => $item['name'],
            'price' => (float) $item['unit_price'],
            'qty' => (int) $item['quantity'],
            'box' => $item['box_no'],
        ];
    }

    $result = array_map(static function (array $sale) use ($itemsBySale): array {
        return [
            'dbId' => (int) $sale['id'],
            'id' => $sale['invoice_no'],
            'date' => date('c', strtotime((string) $sale['sale_date'])),
            'customer' => $sale['customer_name'] ?: 'Walk-in Customer',
            'phone' => $sale['customer_phone'] ?? '',
            'doctor' => '',
            'items' => $itemsBySale[$sale['id']] ?? [],
            'subtotal' => (float) $sale['subtotal'],
            'discountPct' => (float) $sale['discount_percent'],
            'discountAmt' => (float) $sale['discount_amount'],
            'total' => (float) $sale['total_amount'],
        ];
    }, $sales);

    ok(['items' => $result]);
}

function get_sale(int $saleId): void
{
    $user = auth_user();
    $stmt = db()->prepare('SELECT id FROM sales WHERE id = :id AND pharmacy_id = :pharmacy_id LIMIT 1');
    $stmt->execute([
        'id' => $saleId,
        'pharmacy_id' => $user['pharmacy_id'],
    ]);

    if (!$stmt->fetchColumn()) {
        fail('Sale not found', 404);
    }

    list_sales();
}

function create_sale(array $input): void
{
    $user = auth_user();
    if (empty($input['items']) || !is_array($input['items'])) {
        fail('At least one medicine is required');
    }

    $pdo = db();
    $pdo->beginTransaction();

    try {
        $customerId = null;
        $customerName = trim((string) ($input['customer'] ?? 'Walk-in Customer'));
        $customerPhone = trim((string) ($input['phone'] ?? ''));

        if ($customerName !== '' && strcasecmp($customerName, 'Walk-in Customer') !== 0) {
            $customerStmt = $pdo->prepare(
                'INSERT INTO customers (pharmacy_id, name, phone, created_at, updated_at)
                 VALUES (:pharmacy_id, :name, :phone, NOW(), NOW())'
            );
            $customerStmt->execute([
                'pharmacy_id' => $user['pharmacy_id'],
                'name' => $customerName,
                'phone' => $customerPhone,
            ]);
            $customerId = (int) $pdo->lastInsertId();
        }

        $invoiceNo = trim((string) ($input['id'] ?? ''));
        if ($invoiceNo === '') {
            $invoiceNo = 'INV-' . time();
        }

        $saleStmt = $pdo->prepare(
            'INSERT INTO sales
                (pharmacy_id, customer_id, user_id, invoice_no, sale_date, subtotal, discount_percent, discount_amount, total_amount, payment_status, notes, created_at, updated_at)
             VALUES
                (:pharmacy_id, :customer_id, :user_id, :invoice_no, :sale_date, :subtotal, :discount_percent, :discount_amount, :total_amount, :payment_status, :notes, NOW(), NOW())'
        );
        $saleStmt->execute([
            'pharmacy_id' => $user['pharmacy_id'],
            'customer_id' => $customerId,
            'user_id' => $user['user_id'],
            'invoice_no' => $invoiceNo,
            'sale_date' => date('Y-m-d H:i:s', strtotime((string) ($input['date'] ?? 'now'))),
            'subtotal' => (float) $input['subtotal'],
            'discount_percent' => (float) ($input['discountPct'] ?? 0),
            'discount_amount' => (float) ($input['discountAmt'] ?? 0),
            'total_amount' => (float) $input['total'],
            'payment_status' => 'paid',
            'notes' => trim((string) ($input['doctor'] ?? '')),
        ]);
        $saleId = (int) $pdo->lastInsertId();

        $itemStmt = $pdo->prepare(
            'INSERT INTO sale_items
                (sale_id, medicine_id, quantity, unit_price, line_total, created_at, updated_at)
             VALUES
                (:sale_id, :medicine_id, :quantity, :unit_price, :line_total, NOW(), NOW())'
        );
        $stockStmt = $pdo->prepare(
            'UPDATE medicines
             SET current_stock = current_stock - :quantity, updated_at = NOW()
             WHERE id = :id AND pharmacy_id = :pharmacy_id AND current_stock >= :quantity'
        );

        foreach ($input['items'] as $item) {
            $medicineId = (int) ($item['id'] ?? 0);
            $qty = (int) ($item['qty'] ?? 0);
            $price = (float) ($item['price'] ?? 0);

            if ($medicineId <= 0 || $qty <= 0) {
                fail('Invalid sale item');
            }

            $stockStmt->execute([
                'id' => $medicineId,
                'pharmacy_id' => $user['pharmacy_id'],
                'quantity' => $qty,
            ]);

            if ($stockStmt->rowCount() === 0) {
                fail('Not enough stock for one or more medicines');
            }

            $itemStmt->execute([
                'sale_id' => $saleId,
                'medicine_id' => $medicineId,
                'quantity' => $qty,
                'unit_price' => $price,
                'line_total' => $price * $qty,
            ]);
        }

        $pdo->commit();
        ok(['message' => 'Sale completed']);
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function update_profile(array $input): void
{
    $user = auth_user();
    require_fields($input, ['shop', 'name', 'email']);

    $pdo = db();
    $pdo->beginTransaction();

    try {
        $pharmacyStmt = $pdo->prepare(
            'UPDATE pharmacies
             SET pharmacy_name = :pharmacy_name,
                 owner_name = :owner_name,
                 email = :email,
                 phone = :phone,
                 address = :address,
                 updated_at = NOW()
             WHERE id = :id'
        );
        $pharmacyStmt->execute([
            'id' => $user['pharmacy_id'],
            'pharmacy_name' => trim((string) $input['shop']),
            'owner_name' => trim((string) $input['name']),
            'email' => trim((string) $input['email']),
            'phone' => trim((string) ($input['phone'] ?? '')),
            'address' => trim((string) ($input['address'] ?? '')),
        ]);

        $userStmt = $pdo->prepare(
            'UPDATE users
             SET name = :name,
                 email = :email,
                 phone = :phone,
                 updated_at = NOW()
             WHERE id = :id'
        );
        $userStmt->execute([
            'id' => $user['user_id'],
            'name' => trim((string) $input['name']),
            'email' => trim((string) $input['email']),
            'phone' => trim((string) ($input['phone'] ?? '')),
        ]);

        $pdo->commit();

        $fresh = auth_user();
        ok([
            'message' => 'Profile saved successfully',
            'user' => map_user($fresh),
        ]);
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function renew_subscription(array $input): void
{
    $user = auth_user();
    $plan = in_array(($input['plan'] ?? ''), ['starter', 'professional', 'enterprise'], true)
        ? (string) $input['plan']
        : 'professional';
    require_fields($input, ['paymentMethod', 'senderNumber', 'transactionId']);
    $payment = validate_subscription_payment($input, $plan);

    $stmt = db()->prepare(
        'UPDATE pharmacies
         SET subscription_plan = :subscription_plan,
             subscription_end = DATE_ADD(NOW(), INTERVAL 30 DAY),
             subscription_payment_method = :subscription_payment_method,
             subscription_sender_number = :subscription_sender_number,
             subscription_transaction_id = :subscription_transaction_id,
             subscription_payment_amount = :subscription_payment_amount,
             subscription_payment_status = :subscription_payment_status,
             updated_at = NOW()
         WHERE id = :id'
    );
    $stmt->execute([
        'subscription_plan' => $plan,
        'subscription_payment_method' => $payment['method'],
        'subscription_sender_number' => $payment['senderNumber'],
        'subscription_transaction_id' => $payment['transactionId'],
        'subscription_payment_amount' => $payment['amount'],
        'subscription_payment_status' => 'pending',
        'id' => $user['pharmacy_id'],
    ]);

    $fresh = auth_user();
    ok([
        'message' => 'Subscription renewed',
        'user' => map_user($fresh),
    ]);
}

function change_password(array $input): void
{
    $user = auth_user();
    require_fields($input, ['newPassword']);
    if (strlen((string) $input['newPassword']) < 6) {
        fail('Password must be at least 6 characters');
    }

    $stmt = db()->prepare('UPDATE users SET password = :password, updated_at = NOW() WHERE id = :id');
    $stmt->execute([
        'password' => password_hash((string) $input['newPassword'], PASSWORD_DEFAULT),
        'id' => $user['user_id'],
    ]);

    ok(['message' => 'Password updated']);
}

function require_admin_user(): array
{
    $user = auth_user();
    if (($user['role'] ?? '') !== 'admin') {
        fail('Admin access only', 403);
    }

    return $user;
}

function admin_list_pharmacies(): void
{
    require_admin_user();

    $stmt = db()->query(
        'SELECT
            p.id,
            p.pharmacy_name,
            p.owner_name,
            p.email,
            p.phone,
            p.subscription_plan,
            p.subscription_end,
            p.subscription_payment_method,
            p.subscription_sender_number,
            p.subscription_transaction_id,
            p.subscription_payment_amount,
            p.subscription_payment_status,
            p.status AS pharmacy_status,
            p.created_at
         FROM pharmacies p
         ORDER BY p.created_at DESC'
    );

    $items = array_map(static function (array $row): array {
        return [
            'id' => (int) $row['id'],
            'shop' => $row['pharmacy_name'],
            'ownerName' => $row['owner_name'],
            'email' => $row['email'],
            'phone' => $row['phone'] ?? '',
            'plan' => $row['subscription_plan'],
            'subExpiry' => $row['subscription_end'] ? date('c', strtotime((string) $row['subscription_end'])) : null,
            'paymentMethod' => $row['subscription_payment_method'] ?? '',
            'senderNumber' => $row['subscription_sender_number'] ?? '',
            'transactionId' => $row['subscription_transaction_id'] ?? '',
            'paymentAmount' => isset($row['subscription_payment_amount']) ? (float) $row['subscription_payment_amount'] : null,
            'paymentStatus' => $row['subscription_payment_status'] ?? 'pending',
            'accountStatus' => ((int) ($row['pharmacy_status'] ?? 1) === 1) ? 'active' : 'inactive',
            'createdAt' => $row['created_at'] ? date('c', strtotime((string) $row['created_at'])) : null,
        ];
    }, $stmt->fetchAll());

    ok(['items' => $items]);
}

function admin_update_pharmacy(int $pharmacyId, array $input): void
{
    require_admin_user();
    require_fields($input, ['paymentStatus', 'accountStatus']);

    $paymentStatus = in_array(($input['paymentStatus'] ?? ''), ['pending', 'verified', 'rejected'], true)
        ? (string) $input['paymentStatus']
        : fail('Invalid payment status');
    $accountStatus = in_array(($input['accountStatus'] ?? ''), ['active', 'inactive'], true)
        ? (string) $input['accountStatus']
        : fail('Invalid account status');
    $statusValue = $accountStatus === 'active' ? 1 : 0;

    $pdo = db();
    $existsStmt = $pdo->prepare('SELECT id FROM pharmacies WHERE id = :id LIMIT 1');
    $existsStmt->execute(['id' => $pharmacyId]);
    if (!$existsStmt->fetchColumn()) {
        fail('Pharmacy not found', 404);
    }

    $pdo->beginTransaction();

    try {
        $pharmacyStmt = $pdo->prepare(
            'UPDATE pharmacies
             SET subscription_payment_status = :subscription_payment_status,
                 status = :status,
                 updated_at = NOW()
             WHERE id = :id'
        );
        $pharmacyStmt->execute([
            'subscription_payment_status' => $paymentStatus,
            'status' => $statusValue,
            'id' => $pharmacyId,
        ]);

        $usersStmt = $pdo->prepare(
            'UPDATE users
             SET status = :status,
                 updated_at = NOW()
             WHERE pharmacy_id = :pharmacy_id'
        );
        $usersStmt->execute([
            'status' => $statusValue,
            'pharmacy_id' => $pharmacyId,
        ]);

        $pdo->commit();
        ok(['message' => 'Pharmacy updated successfully']);
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function validate_subscription_payment(array $input, string $plan): array
{
    $method = strtolower(trim((string) ($input['paymentMethod'] ?? '')));
    if (!in_array($method, ['bkash', 'nagad'], true)) {
        fail('Payment method must be bKash or Nagad');
    }

    $senderNumber = trim((string) ($input['senderNumber'] ?? ''));
    $transactionId = trim((string) ($input['transactionId'] ?? ''));
    if ($senderNumber === '' || $transactionId === '') {
        fail('Sender number and transaction ID are required');
    }

    return [
        'method' => $method,
        'senderNumber' => $senderNumber,
        'transactionId' => $transactionId,
        'amount' => subscription_plan_amount($plan),
    ];
}

function subscription_plan_amount(string $plan): float
{
    return match ($plan) {
        'starter' => 499.0,
        'professional' => 999.0,
        'enterprise' => 1999.0,
        default => 499.0,
    };
}

function seed_demo(): void
{
    $pdo = db();
    $exists = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
    $exists->execute(['email' => 'demo@medivault.com']);
    if ($exists->fetchColumn()) {
        $pdo->prepare("UPDATE users SET role = 'admin', status = 1, updated_at = NOW() WHERE email = :email")
            ->execute(['email' => 'demo@medivault.com']);
        $pdo->prepare("UPDATE pharmacies SET status = 1, updated_at = NOW() WHERE email = :email")
            ->execute(['email' => 'demo@medivault.com']);
        ok(['message' => 'Demo data already available']);
    }

    $pdo->beginTransaction();
    try {
        $existingPharmacyStmt = $pdo->prepare('SELECT id FROM pharmacies WHERE email = :email LIMIT 1');
        $existingPharmacyStmt->execute(['email' => 'demo@medivault.com']);
        $pharmacyId = (int) ($existingPharmacyStmt->fetchColumn() ?: 0);

        if ($pharmacyId === 0) {
            $pharmacyStmt = $pdo->prepare(
                'INSERT INTO pharmacies
                    (pharmacy_name, owner_name, email, phone, address, timezone, subscription_plan, subscription_start, subscription_end, created_at, updated_at)
                 VALUES
                    (:pharmacy_name, :owner_name, :email, :phone, :address, :timezone, :subscription_plan, NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), NOW(), NOW())'
            );
            $pharmacyStmt->execute([
                'pharmacy_name' => 'Al-Shifa Pharmacy',
                'owner_name' => 'Demo Owner',
                'email' => 'demo@medivault.com',
                'phone' => '+880 1711 000000',
                'address' => '123 Main Market, Dhaka',
                'timezone' => 'Asia/Dhaka',
                'subscription_plan' => 'professional',
            ]);
            $pharmacyId = (int) $pdo->lastInsertId();
        }

        $userStmt = $pdo->prepare(
            'INSERT INTO users
                (pharmacy_id, name, email, phone, password, role, status, created_at, updated_at)
             VALUES
                (:pharmacy_id, :name, :email, :phone, :password, :role, 1, NOW(), NOW())'
        );
        $userStmt->execute([
            'pharmacy_id' => $pharmacyId,
            'name' => 'Demo Owner',
            'email' => 'demo@medivault.com',
            'phone' => '+880 1711 000000',
            'password' => password_hash('demo123', PASSWORD_DEFAULT),
            'role' => 'admin',
        ]);

        $medicineSamples = [
            ['Napa 500mg', 2.5, 150, '2026-12-31', 'A-1', 'Beximco', 'Painkiller'],
            ['Seclo 20mg', 8, 80, '2026-08-15', 'B-3', 'Square', 'Antacid'],
            ['Ciprofloxacin 500mg', 15, 60, '2026-04-20', 'C-2', 'ACI', 'Antibiotic'],
            ['Amlodipine 5mg', 5, 8, '2026-04-14', 'D-1', 'Opsonin', 'Cardiac'],
            ['Metformin 500mg', 4, 120, '2027-03-10', 'A-4', 'Beximco', 'Diabetic'],
            ['Vitamin C 500mg', 3, 200, '2027-01-01', 'E-2', 'Square', 'Vitamin'],
        ];

        $medicineStmt = $pdo->prepare(
            'INSERT INTO medicines
                (pharmacy_id, category_id, name, company_name, sale_price, current_stock, box_no, expiry_date, min_stock_alert, created_at, updated_at)
             VALUES
                (:pharmacy_id, :category_id, :name, :company_name, :sale_price, :current_stock, :box_no, :expiry_date, 10, NOW(), NOW())'
        );

        foreach ($medicineSamples as [$name, $price, $qty, $expiry, $box, $company, $category]) {
            $medicineStmt->execute([
                'pharmacy_id' => $pharmacyId,
                'category_id' => find_or_create_category($pharmacyId, $category),
                'name' => $name,
                'company_name' => $company,
                'sale_price' => $price,
                'current_stock' => $qty,
                'box_no' => $box,
                'expiry_date' => $expiry,
            ]);
        }

        $pdo->commit();
        ok(['message' => 'Demo data created']);
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
