<?php
declare(strict_types=1);

function auth_boot_session(): void {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
        session_name('bcs_session');
        session_start();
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
