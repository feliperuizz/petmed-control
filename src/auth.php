<?php
declare(strict_types=1);

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    // Sessões ficam na pasta do app: o cron de limpeza do Ubuntu não as apaga antes da hora
    $life = 60 * 60 * 24 * 30; // 30 dias: o celular continua logado
    session_save_path(ROOT . '/storage/sessions');
    ini_set('session.gc_maxlifetime', (string) $life);
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('petmed_sid');
    session_set_cookie_params([
        'lifetime' => $life,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function current_user(): ?array
{
    static $user = false;
    if ($user === false) {
        $user = null;
        if (!empty($_SESSION['uid'])) {
            $user = q('SELECT id, name, email FROM users WHERE id = ?', [$_SESSION['uid']])->fetch() ?: null;
        }
    }
    return $user;
}

function users_exist(): bool
{
    return (int) q('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        if (is_api()) {
            json_out(['ok' => false, 'error' => 'Faça login novamente.'], 401);
        }
        if (!users_exist()) {
            redirect('setup.php');
        }
        redirect('login.php?r=' . urlencode($_SERVER['REQUEST_URI'] ?? ''));
    }
    return $u;
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}

/** Bloqueia força bruta: no máximo 8 tentativas erradas por IP a cada 15 minutos. */
function login_blocked(): bool
{
    $n = (int) q('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at > NOW() - INTERVAL 15 MINUTE', [client_ip()])->fetchColumn();
    return $n >= 8;
}

function attempt_login(string $email, string $password): bool
{
    $u = q('SELECT * FROM users WHERE email = ?', [mb_strtolower($email)])->fetch();
    if (!$u || !password_verify($password, $u['password_hash'])) {
        q('INSERT INTO login_attempts (ip) VALUES (?)', [client_ip()]);
        usleep(400000);
        return false;
    }
    if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
        q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $u['id']]);
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int) $u['id'];
    q('UPDATE users SET last_login_at = NOW() WHERE id = ?', [$u['id']]);
    q('DELETE FROM login_attempts WHERE ip = ?', [client_ip()]);
    return true;
}

function logout(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

function create_user(string $name, string $email, string $password): int
{
    q('INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)', [
        $name, mb_strtolower($email), password_hash($password, PASSWORD_DEFAULT),
    ]);
    return (int) db()->lastInsertId();
}

/** Destino seguro após login (somente caminhos locais). */
function safe_return(string $r): string
{
    if ($r === '' || !str_starts_with($r, '/') || str_starts_with($r, '//') || str_contains($r, '\\')) {
        return 'index.php';
    }
    return $r;
}
