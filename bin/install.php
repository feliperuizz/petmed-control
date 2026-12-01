<?php
/**
 * Prepara o ambiente: cria o .env (com APP_KEY e chaves VAPID) se não existir e aplica o schema no banco.
 * Uso: php bin/install.php
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$envFile = "$root/.env";
if (!is_file($envFile)) {
    $env = file_get_contents("$root/.env.example");
    $keys = Minishlink\WebPush\VAPID::createVapidKeys();
    $env = preg_replace('/^APP_KEY=.*$/m', 'APP_KEY=' . bin2hex(random_bytes(32)), $env);
    $env = preg_replace('/^VAPID_PUBLIC_KEY=.*$/m', 'VAPID_PUBLIC_KEY=' . $keys['publicKey'], $env);
    $env = preg_replace('/^VAPID_PRIVATE_KEY=.*$/m', 'VAPID_PRIVATE_KEY=' . $keys['privateKey'], $env);
    foreach (['APP_URL', 'DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'VAPID_SUBJECT'] as $k) {
        if (($v = getenv('INSTALL_' . $k)) !== false) {
            $env = preg_replace('/^' . $k . '=.*$/m', $k . '=' . $v, $env);
        }
    }
    file_put_contents($envFile, $env);
    @chmod($envFile, 0640);
    echo "Criado .env com APP_KEY e chaves VAPID novas.\n";
} else {
    echo ".env já existe (mantido).\n";
}

require $root . '/src/bootstrap.php';
$sql = file_get_contents("$root/sql/schema.sql");
foreach (array_filter(array_map('trim', preg_split('/;\s*$/m', $sql))) as $stmt) {
    if (!preg_match('/^(--.*\n?)*$/', $stmt)) {
        db()->exec($stmt);
    }
}
echo "Banco de dados pronto (" . count(db()->query('SHOW TABLES')->fetchAll()) . " tabelas).\n";
echo "Abra o site no navegador para criar o primeiro usuário.\n";
