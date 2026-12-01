<?php
declare(strict_types=1);

define('ROOT', dirname(__DIR__));

if (!is_file(ROOT . '/vendor/autoload.php')) {
    http_response_code(500);
    exit("Dependências ausentes. Rode: composer install\n");
}
require ROOT . '/vendor/autoload.php';

/** Lê o arquivo .env (KEY=valor) sem sobrescrever variáveis já definidas no ambiente. */
function load_env(string $file): void
{
    if (!is_file($file)) {
        return;
    }
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v);
        if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) {
            $v = substr($v, 1, -1);
        }
        if (getenv($k) === false) {
            putenv("$k=$v");
            $_ENV[$k] = $v;
        }
    }
}

function env(string $key, mixed $default = null): mixed
{
    $v = $_ENV[$key] ?? getenv($key);
    return ($v === false || $v === null || $v === '') ? $default : $v;
}

load_env(ROOT . '/.env');

date_default_timezone_set((string) env('APP_TZ', 'America/Sao_Paulo'));
error_reporting(E_ALL);
ini_set('display_errors', env('APP_DEBUG', '0') === '1' ? '1' : '0');
ini_set('log_errors', '1');

foreach (['storage', 'storage/logs', 'storage/sessions', 'storage/backups', 'public/uploads', 'public/uploads/meds', 'public/uploads/pets'] as $dir) {
    if (!is_dir(ROOT . '/' . $dir)) {
        @mkdir(ROOT . '/' . $dir, 0775, true);
    }
}
ini_set('error_log', ROOT . '/storage/logs/php-error.log');

require ROOT . '/src/db.php';
require ROOT . '/src/helpers.php';
require ROOT . '/src/auth.php';
require ROOT . '/src/scheduler.php';
require ROOT . '/src/push.php';
require ROOT . '/src/homeassistant.php';
require ROOT . '/src/notifier.php';
require ROOT . '/src/dashboard.php';
require ROOT . '/src/layout.php';

if (PHP_SAPI !== 'cli') {
    // HTTPS obrigatório em produção (o nginx também redireciona)
    if (env('FORCE_HTTPS', '0') === '1' && !is_https()) {
        header('Location: https://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
        exit;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(self), geolocation=()');
    start_session();
}
