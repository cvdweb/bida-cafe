<?php
declare(strict_types=1);

define('DATA_DIR', __DIR__ . '/../data');

function data_path(string $name): string {
    return DATA_DIR . '/' . $name . '.json';
}

function read_json(string $name, $default = []) {
    $path = data_path($name);
    if (!file_exists($path)) {
        return $default;
    }
    $fh = fopen($path, 'r');
    if (!$fh) return $default;
    flock($fh, LOCK_SH);
    $content = stream_get_contents($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    if ($content === '' || $content === false) return $default;
    $data = json_decode($content, true);
    return $data === null ? $default : $data;
}

function write_json(string $name, $data): void {
    $path = data_path($name);
    $fh = fopen($path, 'c+');
    if (!$fh) throw new RuntimeException("Khong the mo file $name");
    flock($fh, LOCK_EX);
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
}

function gen_id(string $prefix): string {
    return $prefix . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6)) . dechex(time() % 0xFFFF);
}

function now_iso(): string {
    return date('c');
}

function json_response($data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

function json_error(string $message, int $status = 400): void {
    json_response(['ok' => false, 'error' => $message], $status);
}

function input_json(): array {
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) return [];
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function ensure_seed_data(): void {
    if (!is_dir(DATA_DIR)) {
        mkdir(DATA_DIR, 0777, true);
    }

    if (!file_exists(data_path('settings'))) {
        write_json('settings', [
            'shop_name' => 'BIDA & CAFE CLUB',
            'address' => '123 Đường ABC, Quận XYZ, TP.HCM',
            'phone' => '0909 123 456',
            'point_rate' => 10000, // 1 điểm mỗi 10,000đ chi tiêu
            'round_to' => 500,     // làm tròn tiền giờ chơi tới bội số 500đ
            'low_stock_default' => 10,
        ]);
    }

    if (!file_exists(data_path('tables'))) {
        $tables = [];
        for ($i = 1; $i <= 6; $i++) {
            $tables[] = [
                'id' => 'TBL' . $i,
                'name' => 'Bàn Bida ' . $i,
                'type' => 'bida',
                'hourly_rate' => 60000,
                'status' => 'trong',
                'session_start' => null,
                'customer_id' => null,
                'customer_name' => null,
                'items' => [],
                'bet_note' => null,
            ];
        }
        for ($i = 1; $i <= 4; $i++) {
            $tables[] = [
                'id' => 'CAF' . $i,
                'name' => 'Bàn Cafe ' . $i,
                'type' => 'cafe',
                'hourly_rate' => 0,
                'status' => 'trong',
                'session_start' => null,
                'customer_id' => null,
                'customer_name' => null,
                'items' => [],
                'bet_note' => null,
            ];
        }
        write_json('tables', $tables);
    }

    if (!file_exists(data_path('products'))) {
        $products = [
            ['id' => 'P001', 'name' => 'Cà phê đen', 'category' => 'Cà phê', 'price' => 20000, 'cost' => 8000, 'stock' => 100, 'unit' => 'ly', 'low_stock' => 15],
            ['id' => 'P002', 'name' => 'Cà phê sữa', 'category' => 'Cà phê', 'price' => 22000, 'cost' => 9000, 'stock' => 100, 'unit' => 'ly', 'low_stock' => 15],
            ['id' => 'P003', 'name' => 'Trà đào', 'category' => 'Trà', 'price' => 25000, 'cost' => 10000, 'stock' => 60, 'unit' => 'ly', 'low_stock' => 10],
            ['id' => 'P004', 'name' => 'Coca Cola', 'category' => 'Nước ngọt', 'price' => 15000, 'cost' => 8000, 'stock' => 48, 'unit' => 'lon', 'low_stock' => 12],
            ['id' => 'P005', 'name' => 'Nước suối', 'category' => 'Nước ngọt', 'price' => 10000, 'cost' => 4000, 'stock' => 60, 'unit' => 'chai', 'low_stock' => 15],
            ['id' => 'P006', 'name' => 'Mì ly', 'category' => 'Đồ ăn', 'price' => 20000, 'cost' => 9000, 'stock' => 30, 'unit' => 'ly', 'low_stock' => 10],
            ['id' => 'P007', 'name' => 'Hướng dương', 'category' => 'Ăn vặt', 'price' => 15000, 'cost' => 6000, 'stock' => 25, 'unit' => 'gói', 'low_stock' => 8],
            ['id' => 'P008', 'name' => 'Phấn bida', 'category' => 'Phụ kiện', 'price' => 5000, 'cost' => 2000, 'stock' => 50, 'unit' => 'viên', 'low_stock' => 10],
        ];
        write_json('products', $products);
    }

    if (!file_exists(data_path('customers'))) {
        write_json('customers', [
            ['id' => 'C001', 'name' => 'Khách lẻ', 'phone' => '', 'card_code' => '', 'points' => 0, 'debt' => 0, 'total_spent' => 0, 'created_at' => now_iso()],
        ]);
    }

    if (!file_exists(data_path('invoices'))) {
        write_json('invoices', []);
    }

    if (!file_exists(data_path('debt_ledger'))) {
        write_json('debt_ledger', []);
    }

    if (!file_exists(data_path('counters'))) {
        write_json('counters', ['invoice' => 0, 'debt' => 0]);
    }
}

function next_invoice_no(): string {
    $counters = read_json('counters', ['invoice' => 0, 'debt' => 0]);
    $counters['invoice'] = ($counters['invoice'] ?? 0) + 1;
    write_json('counters', $counters);
    return 'HD' . str_pad((string)$counters['invoice'], 6, '0', STR_PAD_LEFT);
}

function next_debt_entry_id(): string {
    $counters = read_json('counters', ['invoice' => 0, 'debt' => 0]);
    $counters['debt'] = ($counters['debt'] ?? 0) + 1;
    write_json('counters', $counters);
    return 'SN' . str_pad((string)$counters['debt'], 6, '0', STR_PAD_LEFT);
}

function add_debt_ledger_entry(string $type, string $customerId, string $customerName, float $amount, float $balanceAfter, ?string $invoiceId, string $note): void {
    $ledger = read_json('debt_ledger');
    $ledger[] = [
        'id' => next_debt_entry_id(),
        'type' => $type, // 'charge' | 'payment'
        'customer_id' => $customerId,
        'customer_name' => $customerName,
        'amount' => $amount,
        'balance_after' => $balanceAfter,
        'invoice_id' => $invoiceId,
        'note' => $note,
        'created_at' => now_iso(),
    ];
    write_json('debt_ledger', $ledger);
}

function round_to(float $value, int $step): float {
    if ($step <= 0) return round($value);
    return round($value / $step) * $step;
}

function find_index(array $items, string $id): int {
    foreach ($items as $i => $item) {
        if ($item['id'] === $id) return $i;
    }
    return -1;
}

// Tự động sao lưu dữ liệu 1 lần/24h (gọi mỗi khi app chạy, tự bỏ qua nếu đã sao lưu gần đây).
// Giữ tối đa 30 bản gần nhất, các bản cũ hơn sẽ bị xoá.
function maybe_auto_backup(): void {
    $dir = __DIR__ . '/../backups';
    if (!is_dir($dir)) mkdir($dir, 0777, true);
    $marker = $dir . '/.last_backup';
    if (file_exists($marker) && (time() - filemtime($marker)) < 86400) return;

    $files = glob(DATA_DIR . '/*.json');
    if (!$files) return;
    if (!class_exists('ZipArchive')) return;

    $zipPath = $dir . '/backup_' . date('Ymd_His') . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) return;
    foreach ($files as $f) $zip->addFile($f, 'data/' . basename($f));
    $zip->close();
    touch($marker);

    $backups = glob($dir . '/backup_*.zip');
    sort($backups);
    while (count($backups) > 30) {
        @unlink(array_shift($backups));
    }
}
