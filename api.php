<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/license.php';
ensure_seed_data();
maybe_auto_backup();
license_remote_checkin();

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];
$body = $method === 'POST' ? input_json() : [];

// Các hành động không cần đăng nhập trước (đăng nhập, thiết lập lần đầu, khu vực admin tự xác thực riêng)
$PUBLIC_ACTIONS = [
    'auth_state', 'auth_setup', 'auth_login', 'auth_logout',
    'admin_state', 'admin_setup', 'admin_login', 'admin_logout',
];

if (!in_array($action, $PUBLIC_ACTIONS, true)) {
    if (strpos($action, 'admin_') === 0) {
        admin_require();
    } else {
        auth_require();
        if ($method === 'POST' && $action !== 'license_activate') {
            $lic = license_status();
            if (in_array($lic['state'], ['missing', 'invalid', 'expired', 'revoked'], true)) {
                json_error('Bản quyền đã hết hạn hoặc không hợp lệ. Vui lòng liên hệ nhà cung cấp để gia hạn.', 402);
            }
        }
    }
}

try {
    switch ($action) {

        // ---------- AUTH (tài khoản cửa hàng) ----------
        case 'auth_state':
            json_response([
                'ok' => true,
                'needs_setup' => auth_needs_setup(),
                'logged_in' => auth_logged_in(),
                'license' => license_status(),
            ]);
            break;

        case 'auth_setup':
            $ok = auth_setup_first_user((string)($body['username'] ?? ''), (string)($body['password'] ?? ''));
            if (!$ok) json_error('Không thể tạo tài khoản (tên đăng nhập ≥ 3 ký tự, mật khẩu ≥ 6 ký tự, hoặc đã có tài khoản)');
            auth_login((string)$body['username'], (string)$body['password']);
            json_response(['ok' => true]);
            break;

        case 'auth_login':
            $username = (string)($body['username'] ?? '');
            $lockKey = 'shop:' . strtolower(trim($username));
            $wait = auth_login_lock_wait($lockKey);
            if ($wait !== null) json_error('Đăng nhập sai quá nhiều lần. Vui lòng thử lại sau ' . ceil($wait / 60) . ' phút.', 429);
            $ok = auth_login($username, (string)($body['password'] ?? ''));
            if (!$ok) {
                auth_login_record_fail($lockKey);
                json_error('Sai tên đăng nhập hoặc mật khẩu', 401);
            }
            auth_login_record_success($lockKey);
            json_response(['ok' => true]);
            break;

        case 'auth_logout':
            auth_logout();
            json_response(['ok' => true]);
            break;

        case 'auth_change_password':
            $ok = auth_change_password((string)($body['old_password'] ?? ''), (string)($body['new_password'] ?? ''));
            if (!$ok) json_error('Mật khẩu cũ không đúng hoặc mật khẩu mới quá ngắn (≥ 6 ký tự)');
            json_response(['ok' => true]);
            break;

        // ---------- LICENSE (kích hoạt bản quyền, cần đã đăng nhập) ----------
        case 'license_activate':
            $result = license_activate((string)($body['key'] ?? ''));
            if (!$result['ok']) json_error($result['error']);
            json_response(['ok' => true, 'status' => $result['status']]);
            break;

        // ---------- ADMIN (khu vực quản trị nhà cung cấp) ----------
        case 'admin_state':
            json_response([
                'ok' => true,
                'needs_setup' => admin_needs_setup(),
                'logged_in' => admin_logged_in(),
            ]);
            break;

        case 'admin_setup':
            $ok = admin_setup((string)($body['password'] ?? ''));
            if (!$ok) json_error('Không thể tạo mật khẩu quản trị (≥ 8 ký tự, hoặc đã thiết lập rồi)');
            admin_login((string)$body['password']);
            json_response(['ok' => true]);
            break;

        case 'admin_login':
            $wait = auth_login_lock_wait('admin');
            if ($wait !== null) json_error('Đăng nhập sai quá nhiều lần. Vui lòng thử lại sau ' . ceil($wait / 60) . ' phút.', 429);
            $ok = admin_login((string)($body['password'] ?? ''));
            if (!$ok) {
                auth_login_record_fail('admin');
                json_error('Sai mật khẩu quản trị', 401);
            }
            auth_login_record_success('admin');
            json_response(['ok' => true]);
            break;

        case 'admin_logout':
            admin_logout();
            json_response(['ok' => true]);
            break;

        case 'admin_license_info':
            json_response(['ok' => true, 'status' => license_status(), 'shop_name' => read_json('settings')['shop_name'] ?? null]);
            break;

        case 'admin_license_apply':
            $result = license_activate((string)($body['key'] ?? ''));
            if (!$result['ok']) json_error($result['error']);
            json_response(['ok' => true, 'status' => $result['status']]);
            break;

        case 'admin_backup_download':
            $files = glob(DATA_DIR . '/*.json');
            $zipPath = sys_get_temp_dir() . '/bidacafe_backup_' . date('Ymd_His') . '.zip';
            $zip = new ZipArchive();
            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                json_error('Không tạo được file sao lưu', 500);
            }
            foreach ($files as $f) $zip->addFile($f, 'data/' . basename($f));
            $zip->close();
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="bidacafe_backup_' . date('Ymd_His') . '.zip"');
            header('Content-Length: ' . filesize($zipPath));
            readfile($zipPath);
            unlink($zipPath);
            exit;

        // ---------- STATE ----------
        case 'get_state':
            json_response([
                'ok' => true,
                'settings' => read_json('settings'),
                'tables' => read_json('tables'),
                'products' => read_json('products'),
                'customers' => read_json('customers'),
            ]);
            break;

        // ---------- SETTINGS ----------
        case 'update_settings':
            $settings = read_json('settings');
            foreach (['shop_name', 'address', 'phone', 'point_rate', 'round_to', 'low_stock_default', 'bank_id', 'bank_account_no', 'bank_account_name'] as $key) {
                if (array_key_exists($key, $body)) $settings[$key] = $body[$key];
            }
            write_json('settings', $settings);
            json_response(['ok' => true, 'settings' => $settings]);
            break;

        // ---------- TABLES (management) ----------
        case 'table_create':
            $tables = read_json('tables');
            $lic = license_status();
            if (!empty($lic['max_tables']) && count($tables) >= $lic['max_tables']) {
                json_error('Đã đạt giới hạn ' . $lic['max_tables'] . ' bàn theo gói bản quyền hiện tại. Liên hệ nhà cung cấp để nâng cấp.');
            }
            $color = (string)($body['color'] ?? '');
            $tables[] = [
                'id' => gen_id('T'),
                'name' => trim((string)($body['name'] ?? 'Bàn mới')),
                'type' => $body['type'] ?? 'bida',
                'hourly_rate' => (float)($body['hourly_rate'] ?? 0),
                'icon' => mb_substr(trim((string)($body['icon'] ?? '')), 0, 4) ?: null,
                'color' => preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? $color : null,
                'status' => 'trong',
                'session_start' => null,
                'customer_id' => null,
                'customer_name' => null,
                'items' => [],
                'bet_note' => null,
            ];
            write_json('tables', $tables);
            json_response(['ok' => true, 'tables' => $tables]);
            break;

        case 'table_update':
            $tables = read_json('tables');
            $idx = find_index($tables, (string)($body['id'] ?? ''));
            if ($idx < 0) json_error('Không tìm thấy bàn');
            if ($tables[$idx]['status'] !== 'trong') json_error('Chỉ sửa được bàn đang trống');
            foreach (['name', 'type', 'hourly_rate'] as $key) {
                if (array_key_exists($key, $body)) $tables[$idx][$key] = $body[$key];
            }
            if (array_key_exists('icon', $body)) $tables[$idx]['icon'] = mb_substr(trim((string)$body['icon']), 0, 4) ?: null;
            if (array_key_exists('color', $body)) {
                $color = (string)$body['color'];
                $tables[$idx]['color'] = preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? $color : null;
            }
            write_json('tables', $tables);
            json_response(['ok' => true, 'tables' => $tables]);
            break;

        case 'table_delete':
            $tables = read_json('tables');
            $idx = find_index($tables, (string)($body['id'] ?? ''));
            if ($idx < 0) json_error('Không tìm thấy bàn');
            if ($tables[$idx]['status'] !== 'trong') json_error('Không thể xoá bàn đang sử dụng');
            array_splice($tables, $idx, 1);
            write_json('tables', $tables);
            json_response(['ok' => true, 'tables' => $tables]);
            break;

        // ---------- TABLE SESSION ----------
        case 'table_start':
            $tables = read_json('tables');
            $idx = find_index($tables, (string)($body['id'] ?? ''));
            if ($idx < 0) json_error('Không tìm thấy bàn');
            if ($tables[$idx]['status'] !== 'trong') json_error('Bàn đang được sử dụng');
            $customerId = $body['customer_id'] ?? null;
            $customerName = null;
            if ($customerId) {
                $customers = read_json('customers');
                $ci = find_index($customers, (string)$customerId);
                if ($ci >= 0) $customerName = $customers[$ci]['name'];
            }
            $tables[$idx]['status'] = 'dang_choi';
            $tables[$idx]['session_start'] = now_iso();
            $tables[$idx]['customer_id'] = $customerId;
            $tables[$idx]['customer_name'] = $customerName;
            $tables[$idx]['items'] = [];
            $tables[$idx]['bet_note'] = null;
            write_json('tables', $tables);
            json_response(['ok' => true, 'tables' => $tables]);
            break;

        case 'table_set_bet':
            $tables = read_json('tables');
            $idx = find_index($tables, (string)($body['id'] ?? ''));
            if ($idx < 0) json_error('Không tìm thấy bàn');
            if ($tables[$idx]['status'] !== 'dang_choi') json_error('Bàn chưa mở phiên');
            $note = trim((string)($body['note'] ?? ''));
            $tables[$idx]['bet_note'] = $note === '' ? null : $note;
            write_json('tables', $tables);
            json_response(['ok' => true, 'tables' => $tables]);
            break;

        case 'table_set_customer':
            $tables = read_json('tables');
            $idx = find_index($tables, (string)($body['id'] ?? ''));
            if ($idx < 0) json_error('Không tìm thấy bàn');
            $customerId = $body['customer_id'] ?? null;
            $customerName = null;
            if ($customerId) {
                $customers = read_json('customers');
                $ci = find_index($customers, (string)$customerId);
                if ($ci >= 0) $customerName = $customers[$ci]['name'];
            }
            $tables[$idx]['customer_id'] = $customerId;
            $tables[$idx]['customer_name'] = $customerName;
            write_json('tables', $tables);
            json_response(['ok' => true, 'tables' => $tables]);
            break;

        case 'table_add_item':
            $tables = read_json('tables');
            $products = read_json('products');
            $tIdx = find_index($tables, (string)($body['table_id'] ?? ''));
            $pIdx = find_index($products, (string)($body['product_id'] ?? ''));
            if ($tIdx < 0) json_error('Không tìm thấy bàn');
            if ($pIdx < 0) json_error('Không tìm thấy sản phẩm');
            if ($tables[$tIdx]['status'] !== 'dang_choi') json_error('Bàn chưa mở phiên');
            $qty = max(1, (int)($body['qty'] ?? 1));
            if ($products[$pIdx]['stock'] < $qty) json_error('Sản phẩm không đủ tồn kho');

            $items = $tables[$tIdx]['items'];
            $found = false;
            foreach ($items as &$it) {
                if ($it['product_id'] === $products[$pIdx]['id']) {
                    $it['qty'] += $qty;
                    $found = true;
                    break;
                }
            }
            unset($it);
            if (!$found) {
                $items[] = [
                    'product_id' => $products[$pIdx]['id'],
                    'name' => $products[$pIdx]['name'],
                    'price' => $products[$pIdx]['price'],
                    'qty' => $qty,
                ];
            }
            $tables[$tIdx]['items'] = $items;
            $products[$pIdx]['stock'] -= $qty;

            write_json('tables', $tables);
            write_json('products', $products);
            json_response(['ok' => true, 'tables' => $tables, 'products' => $products]);
            break;

        case 'table_remove_item':
            $tables = read_json('tables');
            $products = read_json('products');
            $tIdx = find_index($tables, (string)($body['table_id'] ?? ''));
            if ($tIdx < 0) json_error('Không tìm thấy bàn');
            $productId = (string)($body['product_id'] ?? '');
            $items = $tables[$tIdx]['items'];
            $newItems = [];
            foreach ($items as $it) {
                if ($it['product_id'] === $productId) {
                    $pIdx = find_index($products, $productId);
                    if ($pIdx >= 0) $products[$pIdx]['stock'] += $it['qty'];
                    continue;
                }
                $newItems[] = $it;
            }
            $tables[$tIdx]['items'] = $newItems;
            write_json('tables', $tables);
            write_json('products', $products);
            json_response(['ok' => true, 'tables' => $tables, 'products' => $products]);
            break;

        case 'table_cancel':
            // Huỷ phiên, hoàn lại tồn kho, không tạo hoá đơn
            $tables = read_json('tables');
            $products = read_json('products');
            $tIdx = find_index($tables, (string)($body['id'] ?? ''));
            if ($tIdx < 0) json_error('Không tìm thấy bàn');
            foreach ($tables[$tIdx]['items'] as $it) {
                $pIdx = find_index($products, $it['product_id']);
                if ($pIdx >= 0) $products[$pIdx]['stock'] += $it['qty'];
            }
            $tables[$tIdx]['status'] = 'trong';
            $tables[$tIdx]['session_start'] = null;
            $tables[$tIdx]['customer_id'] = null;
            $tables[$tIdx]['customer_name'] = null;
            $tables[$tIdx]['items'] = [];
            $tables[$tIdx]['bet_note'] = null;
            write_json('tables', $tables);
            write_json('products', $products);
            json_response(['ok' => true, 'tables' => $tables, 'products' => $products]);
            break;

        case 'table_quote':
            // Tính tạm thời để hiển thị, không ghi gì cả
            $tables = read_json('tables');
            $settings = read_json('settings');
            $tIdx = find_index($tables, (string)($body['id'] ?? $_GET['id'] ?? ''));
            if ($tIdx < 0) json_error('Không tìm thấy bàn');
            $t = $tables[$tIdx];
            $minutes = 0;
            $timeCost = 0;
            if ($t['status'] === 'dang_choi' && $t['session_start']) {
                $minutes = max(0, (strtotime('now') - strtotime($t['session_start'])) / 60);
                $timeCost = round_to(($minutes / 60.0) * (float)$t['hourly_rate'], (int)($settings['round_to'] ?? 500));
            }
            $itemsCost = 0;
            foreach ($t['items'] as $it) $itemsCost += $it['price'] * $it['qty'];
            json_response([
                'ok' => true,
                'minutes' => round($minutes, 1),
                'time_cost' => $timeCost,
                'items_cost' => $itemsCost,
                'total' => $timeCost + $itemsCost,
            ]);
            break;

        case 'table_checkout':
            $tables = read_json('tables');
            $settings = read_json('settings');
            $customers = read_json('customers');
            $invoices = read_json('invoices');

            $tIdx = find_index($tables, (string)($body['id'] ?? ''));
            if ($tIdx < 0) json_error('Không tìm thấy bàn');
            $t = $tables[$tIdx];
            if ($t['status'] !== 'dang_choi') json_error('Bàn chưa mở phiên');

            $endTime = now_iso();
            $minutes = 0;
            $timeCost = 0;
            if ($t['session_start']) {
                $minutes = max(0, (strtotime($endTime) - strtotime($t['session_start'])) / 60);
                $timeCost = round_to(($minutes / 60.0) * (float)$t['hourly_rate'], (int)($settings['round_to'] ?? 500));
            }
            $itemsCost = 0;
            foreach ($t['items'] as $it) $itemsCost += $it['price'] * $it['qty'];

            $subtotal = $timeCost + $itemsCost;
            $discount = max(0, (float)($body['discount'] ?? 0));
            $total = max(0, $subtotal - $discount);
            $paymentMethod = $body['payment_method'] ?? 'cash'; // cash | debt
            $customerId = $body['customer_id'] ?? $t['customer_id'] ?? null;

            $customerName = 'Khách lẻ';
            $pointsEarned = 0;
            $debtAdded = 0;

            if ($customerId) {
                $cIdx = find_index($customers, (string)$customerId);
                if ($cIdx >= 0) {
                    $customerName = $customers[$cIdx]['name'];
                    $rate = max(1, (int)($settings['point_rate'] ?? 10000));
                    $pointsEarned = (int)floor($total / $rate);
                    $customers[$cIdx]['points'] += $pointsEarned;
                    $customers[$cIdx]['total_spent'] += $total;
                    if ($paymentMethod === 'debt') {
                        $customers[$cIdx]['debt'] += $total;
                        $debtAdded = $total;
                    }
                }
            }

            $invoiceId = next_invoice_no();
            $invoice = [
                'id' => $invoiceId,
                'table_id' => $t['id'],
                'table_name' => $t['name'],
                'customer_id' => $customerId,
                'customer_name' => $customerName,
                'start_time' => $t['session_start'],
                'end_time' => $endTime,
                'duration_minutes' => round($minutes, 1),
                'time_cost' => $timeCost,
                'items' => $t['items'],
                'items_cost' => $itemsCost,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'total' => $total,
                'payment_method' => $paymentMethod,
                'points_earned' => $pointsEarned,
                'debt_added' => $debtAdded,
                'created_at' => now_iso(),
            ];
            $invoices[] = $invoice;

            $tables[$tIdx]['status'] = 'trong';
            $tables[$tIdx]['session_start'] = null;
            $tables[$tIdx]['customer_id'] = null;
            $tables[$tIdx]['customer_name'] = null;
            $tables[$tIdx]['items'] = [];
            $tables[$tIdx]['bet_note'] = null;

            write_json('tables', $tables);
            write_json('customers', $customers);
            write_json('invoices', $invoices);

            if ($debtAdded > 0 && $customerId) {
                $cIdx = find_index($customers, (string)$customerId);
                add_debt_ledger_entry('charge', (string)$customerId, $customerName, $debtAdded, $cIdx >= 0 ? $customers[$cIdx]['debt'] : $debtAdded, $invoiceId, 'Ghi nợ từ hoá đơn ' . $invoiceId);
            }

            json_response(['ok' => true, 'invoice' => $invoice, 'tables' => $tables, 'customers' => $customers]);
            break;

        case 'table_transfer':
            // Chốt tiền giờ bàn hiện tại, chuyển khách + tiền nước sang bàn mới, đồng hồ bàn mới chạy lại từ 0
            $tables = read_json('tables');
            $settings = read_json('settings');
            $customers = read_json('customers');
            $invoices = read_json('invoices');

            $fromIdx = find_index($tables, (string)($body['id'] ?? ''));
            if ($fromIdx < 0) json_error('Không tìm thấy bàn nguồn');
            $toIdx = find_index($tables, (string)($body['target_id'] ?? ''));
            if ($toIdx < 0) json_error('Không tìm thấy bàn đích');
            if ($fromIdx === $toIdx) json_error('Bàn đích phải khác bàn hiện tại');

            $from = $tables[$fromIdx];
            if ($from['status'] !== 'dang_choi') json_error('Bàn chưa mở phiên');
            if ($tables[$toIdx]['status'] !== 'trong') json_error('Bàn đích đang được sử dụng');

            $endTime = now_iso();
            $minutes = 0;
            $timeCost = 0;
            if ($from['session_start']) {
                $minutes = max(0, (strtotime($endTime) - strtotime($from['session_start'])) / 60);
                $timeCost = round_to(($minutes / 60.0) * (float)$from['hourly_rate'], (int)($settings['round_to'] ?? 500));
            }
            $total = $timeCost;
            $paymentMethod = $body['payment_method'] ?? 'cash'; // cash | debt
            $customerId = $body['customer_id'] ?? $from['customer_id'] ?? null;

            $customerName = 'Khách lẻ';
            $pointsEarned = 0;
            $debtAdded = 0;

            if ($customerId) {
                $cIdx = find_index($customers, (string)$customerId);
                if ($cIdx >= 0) {
                    $customerName = $customers[$cIdx]['name'];
                    $rate = max(1, (int)($settings['point_rate'] ?? 10000));
                    $pointsEarned = (int)floor($total / $rate);
                    $customers[$cIdx]['points'] += $pointsEarned;
                    $customers[$cIdx]['total_spent'] += $total;
                    if ($paymentMethod === 'debt') {
                        $customers[$cIdx]['debt'] += $total;
                        $debtAdded = $total;
                    }
                }
            }

            $invoiceId = next_invoice_no();
            $invoice = [
                'id' => $invoiceId,
                'table_id' => $from['id'],
                'table_name' => $from['name'],
                'customer_id' => $customerId,
                'customer_name' => $customerName,
                'start_time' => $from['session_start'],
                'end_time' => $endTime,
                'duration_minutes' => round($minutes, 1),
                'time_cost' => $timeCost,
                'items' => [],
                'items_cost' => 0,
                'subtotal' => $timeCost,
                'discount' => 0,
                'total' => $total,
                'payment_method' => $paymentMethod,
                'points_earned' => $pointsEarned,
                'debt_added' => $debtAdded,
                'note' => 'Chuyển bàn: ' . $from['name'] . ' → ' . $tables[$toIdx]['name'],
                'created_at' => now_iso(),
            ];
            $invoices[] = $invoice;

            // Chuyển khách, tiền nước, giao kèo sang bàn mới; đồng hồ bắt đầu lại từ 0
            $tables[$toIdx]['status'] = 'dang_choi';
            $tables[$toIdx]['session_start'] = $endTime;
            $tables[$toIdx]['customer_id'] = $from['customer_id'];
            $tables[$toIdx]['customer_name'] = $from['customer_name'];
            $tables[$toIdx]['items'] = $from['items'];
            $tables[$toIdx]['bet_note'] = $from['bet_note'] ?? null;

            // Bàn cũ trống lại
            $tables[$fromIdx]['status'] = 'trong';
            $tables[$fromIdx]['session_start'] = null;
            $tables[$fromIdx]['customer_id'] = null;
            $tables[$fromIdx]['customer_name'] = null;
            $tables[$fromIdx]['items'] = [];
            $tables[$fromIdx]['bet_note'] = null;

            write_json('tables', $tables);
            write_json('customers', $customers);
            write_json('invoices', $invoices);

            if ($debtAdded > 0 && $customerId) {
                $cIdx = find_index($customers, (string)$customerId);
                add_debt_ledger_entry('charge', (string)$customerId, $customerName, $debtAdded, $cIdx >= 0 ? $customers[$cIdx]['debt'] : $debtAdded, $invoiceId, 'Ghi nợ từ hoá đơn ' . $invoiceId);
            }

            json_response(['ok' => true, 'invoice' => $invoice, 'tables' => $tables, 'customers' => $customers]);
            break;

        // ---------- PRODUCTS ----------
        case 'product_create':
            $products = read_json('products');
            $products[] = [
                'id' => gen_id('P'),
                'name' => trim((string)($body['name'] ?? '')),
                'category' => trim((string)($body['category'] ?? 'Khác')),
                'price' => (float)($body['price'] ?? 0),
                'cost' => (float)($body['cost'] ?? 0),
                'stock' => (int)($body['stock'] ?? 0),
                'unit' => trim((string)($body['unit'] ?? 'cái')),
                'low_stock' => (int)($body['low_stock'] ?? 10),
            ];
            write_json('products', $products);
            json_response(['ok' => true, 'products' => $products]);
            break;

        case 'product_update':
            $products = read_json('products');
            $idx = find_index($products, (string)($body['id'] ?? ''));
            if ($idx < 0) json_error('Không tìm thấy sản phẩm');
            foreach (['name', 'category', 'price', 'cost', 'unit', 'low_stock'] as $key) {
                if (array_key_exists($key, $body)) $products[$idx][$key] = $body[$key];
            }
            write_json('products', $products);
            json_response(['ok' => true, 'products' => $products]);
            break;

        case 'product_adjust_stock':
            $products = read_json('products');
            $idx = find_index($products, (string)($body['id'] ?? ''));
            if ($idx < 0) json_error('Không tìm thấy sản phẩm');
            $delta = (int)($body['delta'] ?? 0);
            $products[$idx]['stock'] = max(0, $products[$idx]['stock'] + $delta);
            write_json('products', $products);
            json_response(['ok' => true, 'products' => $products]);
            break;

        case 'product_delete':
            $products = read_json('products');
            $idx = find_index($products, (string)($body['id'] ?? ''));
            if ($idx < 0) json_error('Không tìm thấy sản phẩm');
            array_splice($products, $idx, 1);
            write_json('products', $products);
            json_response(['ok' => true, 'products' => $products]);
            break;

        // ---------- CUSTOMERS ----------
        case 'customer_create':
            $customers = read_json('customers');
            $customers[] = [
                'id' => gen_id('C'),
                'name' => trim((string)($body['name'] ?? '')),
                'phone' => trim((string)($body['phone'] ?? '')),
                'card_code' => trim((string)($body['card_code'] ?? '')),
                'points' => 0,
                'debt' => 0,
                'total_spent' => 0,
                'created_at' => now_iso(),
            ];
            write_json('customers', $customers);
            json_response(['ok' => true, 'customers' => $customers]);
            break;

        case 'customer_update':
            $customers = read_json('customers');
            $idx = find_index($customers, (string)($body['id'] ?? ''));
            if ($idx < 0) json_error('Không tìm thấy khách hàng');
            foreach (['name', 'phone', 'card_code'] as $key) {
                if (array_key_exists($key, $body)) $customers[$idx][$key] = $body[$key];
            }
            write_json('customers', $customers);
            json_response(['ok' => true, 'customers' => $customers]);
            break;

        case 'customer_delete':
            $customers = read_json('customers');
            $idx = find_index($customers, (string)($body['id'] ?? ''));
            if ($idx < 0) json_error('Không tìm thấy khách hàng');
            array_splice($customers, $idx, 1);
            write_json('customers', $customers);
            json_response(['ok' => true, 'customers' => $customers]);
            break;

        case 'customer_pay_debt':
            $customers = read_json('customers');
            $idx = find_index($customers, (string)($body['id'] ?? ''));
            if ($idx < 0) json_error('Không tìm thấy khách hàng');
            $amount = max(0, (float)($body['amount'] ?? 0));
            if ($amount <= 0) json_error('Số tiền thu nợ phải lớn hơn 0');
            $customers[$idx]['debt'] = max(0, $customers[$idx]['debt'] - $amount);
            write_json('customers', $customers);
            add_debt_ledger_entry('payment', $customers[$idx]['id'], $customers[$idx]['name'], $amount, $customers[$idx]['debt'], null, trim((string)($body['note'] ?? '')) ?: 'Thu nợ');
            json_response(['ok' => true, 'customers' => $customers]);
            break;

        case 'debt_manual_charge':
            $customers = read_json('customers');
            $idx = find_index($customers, (string)($body['customer_id'] ?? ''));
            if ($idx < 0) json_error('Vui lòng chọn khách hàng cụ thể để ghi nợ');
            $amount = max(0, (float)($body['amount'] ?? 0));
            if ($amount <= 0) json_error('Số tiền ghi nợ phải lớn hơn 0');
            $customers[$idx]['debt'] += $amount;
            write_json('customers', $customers);
            add_debt_ledger_entry('charge', $customers[$idx]['id'], $customers[$idx]['name'], $amount, $customers[$idx]['debt'], null, trim((string)($body['note'] ?? '')) ?: 'Ghi nợ thủ công');
            json_response(['ok' => true, 'customers' => $customers]);
            break;

        case 'debt_ledger_list':
            $ledger = read_json('debt_ledger');
            $customerId = $_GET['customer_id'] ?? null;
            if ($customerId) {
                $ledger = array_values(array_filter($ledger, fn($e) => $e['customer_id'] === $customerId));
            }
            json_response(['ok' => true, 'ledger' => $ledger]);
            break;

        // ---------- INVOICES / REPORTS ----------
        case 'invoices_list':
            $invoices = read_json('invoices');
            $from = $_GET['from'] ?? null;
            $to = $_GET['to'] ?? null;
            if ($from) {
                $invoices = array_values(array_filter($invoices, fn($i) => $i['created_at'] >= $from));
            }
            if ($to) {
                $invoices = array_values(array_filter($invoices, fn($i) => $i['created_at'] <= $to . 'T23:59:59+00:00'));
            }
            json_response(['ok' => true, 'invoices' => $invoices]);
            break;

        case 'invoice_get':
            $invoices = read_json('invoices');
            $id = $_GET['id'] ?? '';
            $idx = find_index($invoices, $id);
            if ($idx < 0) json_error('Không tìm thấy hoá đơn', 404);
            $settings = read_json('settings');
            $settings['license_customer'] = license_status()['customer'] ?? null;
            json_response(['ok' => true, 'invoice' => $invoices[$idx], 'settings' => $settings]);
            break;

        case 'invoice_convert_to_debt':
            // Chuyển một hoá đơn đã thanh toán tiền mặt sang ghi công nợ (khách xin khất sau khi tính tiền)
            $invoices = read_json('invoices');
            $customers = read_json('customers');

            $invId = (string)($body['id'] ?? '');
            $iIdx = find_index($invoices, $invId);
            if ($iIdx < 0) json_error('Không tìm thấy hoá đơn');
            if ($invoices[$iIdx]['payment_method'] === 'debt') json_error('Hoá đơn này đã được ghi nợ');

            $customerId = (string)($body['customer_id'] ?? $invoices[$iIdx]['customer_id'] ?? '');
            if (!$customerId) json_error('Vui lòng chọn khách hàng cụ thể để ghi nợ');
            $cIdx = find_index($customers, $customerId);
            if ($cIdx < 0) json_error('Không tìm thấy khách hàng');

            $amount = (float)$invoices[$iIdx]['total'];
            $customers[$cIdx]['debt'] += $amount;

            $invoices[$iIdx]['payment_method'] = 'debt';
            $invoices[$iIdx]['debt_added'] = $amount;
            $invoices[$iIdx]['customer_id'] = $customerId;
            $invoices[$iIdx]['customer_name'] = $customers[$cIdx]['name'];

            write_json('invoices', $invoices);
            write_json('customers', $customers);

            add_debt_ledger_entry('charge', $customerId, $customers[$cIdx]['name'], $amount, $customers[$cIdx]['debt'], $invId, 'Chuyển hoá đơn ' . $invId . ' sang ghi nợ');

            json_response(['ok' => true, 'invoice' => $invoices[$iIdx], 'customers' => $customers]);
            break;

        default:
            json_error('Hành động không hợp lệ: ' . $action, 404);
    }
} catch (Throwable $e) {
    json_error('Lỗi máy chủ: ' . $e->getMessage(), 500);
}
