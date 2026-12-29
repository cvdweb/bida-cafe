<?php
declare(strict_types=1);

function auth_boot_session(): void {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        // Ghi nhớ đăng nhập lâu dài (1 năm): chỉ đăng xuất khi chủ quán bấm nút Đăng xuất,
        // không tự hết phiên dù đóng trình duyệt hay để yên lâu không thao tác.
        $lifetime = 60 * 60 * 24 * 365;
        ini_set('session.gc_maxlifetime', (string)$lifetime);
        session_set_cookie_params(['lifetime' => $lifetime, 'httponly' => true, 'samesite' => 'Lax']);
        session_name('bcs_session');
        session_start();
    }
}

// ---------- Chống dò mật khẩu: khoá tạm sau nhiều lần đăng nhập sai liên tiếp ----------
const LOGIN_MAX_FAILS = 5;
const LOGIN_LOCK_SECONDS = 120; // khoá 2 phút

function auth_login_lock_wait(string $key): ?int {
    $attempts = read_json('login_attempts', []);
    $rec = $attempts[$key] ?? null;
    if ($rec && !empty($rec['locked_until'])) {
        $secondsLeft = strtotime($rec['locked_until']) - time();
        if ($secondsLeft > 0) return $secondsLeft;
    }
    return null;
}

function auth_login_record_fail(string $key): void {
    $attempts = read_json('login_attempts', []);
    $rec = $attempts[$key] ?? ['fails' => 0, 'locked_until' => null];
    if (!empty($rec['locked_until']) && strtotime($rec['locked_until']) <= time()) {
        $rec = ['fails' => 0, 'locked_until' => null];
    }
    $rec['fails'] = (int)($rec['fails'] ?? 0) + 1;
    if ($rec['fails'] >= LOGIN_MAX_FAILS) {
        $rec['locked_until'] = date('c', time() + LOGIN_LOCK_SECONDS);
    }
    $attempts[$key] = $rec;
    write_json('login_attempts', $attempts);
}

function auth_login_record_success(string $key): void {
    $attempts = read_json('login_attempts', []);
    if (isset($attempts[$key])) {
        unset($attempts[$key]);
        write_json('login_attempts', $attempts);
    }
}

// ---------- Tài khoản cửa hàng (khách hàng dùng hằng ngày) ----------

function auth_needs_setup(): bool {
    return empty(read_json('users', []));
}

function auth_setup_first_user(string $username, string $password): bool {
    if (!auth_needs_setup()) return false;
    $username = trim($username);
    if (strlen($username) < 3 || strlen($password) < 6) return false;
    write_json('users', [[
        'username' => $username,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'created_at' => now_iso(),
    ]]);
    return true;
}

function auth_login(string $username, string $password): bool {
    $users = read_json('users', []);
    foreach ($users as $u) {
        if (hash_equals($u['username'], $username) && password_verify($password, $u['password_hash'])) {
            auth_boot_session();
            session_regenerate_id(true);
            $_SESSION['shop_user'] = $u['username'];
            return true;
        }
    }
    return false;
}

function auth_logged_in(): bool {
    auth_boot_session();
    return !empty($_SESSION['shop_user']);
}

function auth_logout(): void {
    auth_boot_session();
    unset($_SESSION['shop_user']);
}

function auth_change_password(string $oldPassword, string $newPassword): bool {
    auth_boot_session();
    if (empty($_SESSION['shop_user'])) return false;
    if (strlen($newPassword) < 6) return false;
    $users = read_json('users', []);
    foreach ($users as &$u) {
        if ($u['username'] === $_SESSION['shop_user']) {
            if (!password_verify($oldPassword, $u['password_hash'])) return false;
            $u['password_hash'] = password_hash($newPassword, PASSWORD_DEFAULT);
            write_json('users', $users);
            return true;
        }
    }
    return false;
}

function auth_require(): void {
    if (!auth_logged_in()) {
        json_error('Chưa đăng nhập', 401);
    }
}

// ---------- Khu vực quản trị nhà cung cấp (Admin) ----------

function admin_needs_setup(): bool {
    return read_json('admin_pass', null) === null;
}

function admin_setup(string $password): bool {
    if (!admin_needs_setup()) return false;
    if (strlen($password) < 8) return false;
    write_json('admin_pass', [
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'created_at' => now_iso(),
    ]);
    return true;
}

function admin_login(string $password): bool {
    $rec = read_json('admin_pass', null);
    if (!$rec) return false;
    if (password_verify($password, $rec['password_hash'])) {
        auth_boot_session();
        session_regenerate_id(true);
        $_SESSION['admin_user'] = true;
        return true;
    }
    return false;
}

function admin_logged_in(): bool {
    auth_boot_session();
    return !empty($_SESSION['admin_user']);
}

function admin_logout(): void {
    auth_boot_session();
    unset($_SESSION['admin_user']);
}

function admin_require(): void {
    if (!admin_logged_in()) {
        json_error('Chưa đăng nhập khu vực quản trị', 401);
    }
}
