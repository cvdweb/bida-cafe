<?php
declare(strict_types=1);

// Khoá CÔNG KHAI dùng để xác thực mã bản quyền — an toàn khi để ở đây,
// vì chỉ dùng để KIỂM TRA chữ ký, không thể dùng để TẠO mã bản quyền mới.
// Khoá BÍ MẬT (dùng để tạo mã) không bao giờ được đặt trong thư mục này.
const LICENSE_PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAqbjzBpZfyMwh5RdUcwqb
PTEikf58G+S6FgMBoBX0y/e1Xj4JoEtpy73Vab96Dm05Kb01A0gqlPGMvwxFG+o7
dvwk5AfmzS64yBtXSAIkBTscrO6Y+lgCVIscKAV4xwqNcvjkGQ/diXJVLnknAQ52
rtOeEiMSx05v6jubWxwi7VCdFdra6JNHNCOaBGwHZzRSddVevzlYnUw559Br9JkG
w/O8UPdUdoOwKDeQpkayE41HFIPvBwB5Z3q/Osa46eqXh0kXRwOi3lzJaDC77W7C
DKUueqPd5ewYQPtm/7eVDh4XDddgytDeXYJ0RZXfmc5Nz2OTtyRgm/rVSZ/m52+q
RwIDAQAB
-----END PUBLIC KEY-----
PEM;

function license_b64url_encode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function license_b64url_decode(string $data): string {
    $pad = strlen($data) % 4;
    if ($pad) $data .= str_repeat('=', 4 - $pad);
    $decoded = base64_decode(strtr($data, '-_', '+/'), true);
    return $decoded === false ? '' : $decoded;
}

// Giải mã + xác thực chữ ký của 1 mã bản quyền. Trả về payload (mảng) nếu hợp lệ, null nếu không.
function license_parse_key(string $key): ?array {
    $key = trim($key);
    $parts = explode('.', $key);
    if (count($parts) !== 2) return null;
    [$payloadB64, $sigB64] = $parts;
    $payloadJson = license_b64url_decode($payloadB64);
    $sig = license_b64url_decode($sigB64);
    if ($payloadJson === '' || $sig === '') return null;
    $ok = openssl_verify($payloadJson, $sig, LICENSE_PUBLIC_KEY, OPENSSL_ALGO_SHA256);
    if ($ok !== 1) return null;
    $payload = json_decode($payloadJson, true);
    return is_array($payload) ? $payload : null;
}

// Lưu mã bản quyền mới (sau khi xác thực hợp lệ) làm bản quyền hiện hành của bản cài đặt này.
function license_activate(string $key): array {
    $payload = license_parse_key($key);
    if (!$payload) {
        return ['ok' => false, 'error' => 'Mã bản quyền không hợp lệ hoặc đã bị sửa đổi'];
    }
    write_json('license', ['key' => $key, 'activated_at' => now_iso()]);
    return ['ok' => true, 'status' => license_status()];
}

// Trạng thái bản quyền hiện tại của bản cài đặt này (luôn xác thực lại chữ ký, không tin file trực tiếp).
function license_status(): array {
    $lic = read_json('license', null);
    if (!$lic || empty($lic['key'])) {
        return ['state' => 'missing', 'customer' => null, 'expires_at' => null, 'days_left' => null, 'max_tables' => null];
    }
    $payload = license_parse_key($lic['key']);
    if (!$payload) {
        return ['state' => 'invalid', 'customer' => null, 'expires_at' => null, 'days_left' => null, 'max_tables' => null];
    }
    if (!empty($lic['remote_revoked'])) {
        return [
            'state' => 'revoked',
            'license_id' => $payload['license_id'] ?? null,
            'customer' => $payload['customer'] ?? null,
            'issued_at' => $payload['issued_at'] ?? null,
            'expires_at' => $payload['expires_at'] ?? null,
            'days_left' => null,
            'max_tables' => $payload['max_tables'] ?? null,
        ];
    }
    $expiresAt = $payload['expires_at'] ?? null;
    $expiresTs = $expiresAt ? strtotime($expiresAt) : null;
    $now = time();
    $expired = $expiresTs !== null && $now > $expiresTs;
    return [
        'state' => $expired ? 'expired' : 'active',
        'license_id' => $payload['license_id'] ?? null,
        'customer' => $payload['customer'] ?? null,
        'issued_at' => $payload['issued_at'] ?? null,
        'expires_at' => $expiresAt,
        'days_left' => $expiresTs !== null ? (int)floor(($expiresTs - $now) / 86400) : null,
        'max_tables' => $payload['max_tables'] ?? null,
    ];
}

// ---------- Check-in online (tuỳ chọn) ----------
// Để trống (mặc định) = tắt hẳn tính năng này, app chỉ xác thực offline bằng chữ ký — không cần mạng.
// Khi bạn đã triển khai checkin-server (xem bida-license-admin/checkin-server), điền URL vào đây để
// app tự động đồng bộ trạng thái gia hạn/thu hồi mỗi khi có Internet.
const LICENSE_CHECKIN_URL = '';

// Gọi 1 lần mỗi khi app chạy (chi phí thấp: tối đa 1 lần/giờ nhờ cache, timeout ngắn, lỗi mạng bị bỏ qua êm).
function license_remote_checkin(): void {
    if (LICENSE_CHECKIN_URL === '' || !function_exists('curl_init')) return;

    $lic = read_json('license', null);
    if (!$lic || empty($lic['key'])) return;
    $payload = license_parse_key($lic['key']);
    if (!$payload || empty($payload['license_id'])) return;

    $meta = read_json('license_checkin', ['last_checked' => null]);
    if (!empty($meta['last_checked']) && (time() - strtotime($meta['last_checked'])) < 3600) return;
    write_json('license_checkin', ['last_checked' => now_iso()]);

    $ch = curl_init(rtrim(LICENSE_CHECKIN_URL, '/') . '/?action=checkin');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['license_id' => $payload['license_id']]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 3,
    ]);
    $resp = @curl_exec($ch);
    $ok = $resp !== false && curl_errno($ch) === 0;
    curl_close($ch);
    if (!$ok) return; // mất mạng / server không phản hồi -> dùng license cục bộ, không báo lỗi

    $data = json_decode((string)$resp, true);
    if (!is_array($data)) return;
    if (($data['status'] ?? '') === 'revoked') {
        $lic['remote_revoked'] = true;
        write_json('license', $lic);
    } elseif (($data['status'] ?? '') === 'active' && !empty($lic['remote_revoked'])) {
        unset($lic['remote_revoked']);
        write_json('license', $lic);
    }
}
