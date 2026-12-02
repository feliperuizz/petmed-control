<?php
/**
 * Executado pelo cron do Linux a cada minuto:
 *   * * * * * php /var/www/petmed/cron/send_notifications.php >> /var/www/petmed/storage/logs/cron.log 2>&1
 *
 * Gera as próximas doses, envia push (e Alexa, se ativado) e evita duplicidade.
 * Não depende de nenhuma página aberta.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../src/bootstrap.php';

// Trava: impede duas execuções simultâneas (se uma demorar mais de 1 minuto)
$lock = @fopen(ROOT . '/storage/cron.lock', 'c');
if (!$lock) {
    // Normalmente: o arquivo foi criado pelo root (rodou o cron com sudo). Corrija com:
    //   sudo chown -R www-data:www-data /var/www/petmed/storage
    echo '[' . date('Y-m-d H:i:s') . '] ERRO: sem permissão para criar ' . ROOT . '/storage/cron.lock (usuário ' . (function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '?') : '?') . ")\n";
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

$start = microtime(true);
try {
    $stats = run_notifier();
    set_setting('cron_last_run', date('Y-m-d H:i:s')); // a tela de Notificações mostra se o cron está rodando
    $msg = sprintf('ok %.2fs | novas doses %d | enviadas %d (puladas %d) | push ok %d falha %d | alexa ok %d falha %d',
        microtime(true) - $start, $stats['generated'], $stats['sent'], $stats['skipped'],
        $stats['push_ok'], $stats['push_failed'], $stats['ha'], $stats['ha_failed']);
    // Só registra no log quando algo aconteceu (o cron roda 1.440 vezes por dia)
    if ($stats['sent'] || $stats['generated'] || in_array('-v', $argv, true)) {
        echo '[' . date('Y-m-d H:i:s') . "] $msg\n";
    }
} catch (Throwable $e) {
    echo '[' . date('Y-m-d H:i:s') . '] ERRO: ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine() . "\n";
    try {
        set_setting('cron_last_error', date('d/m H:i') . ' — ' . mb_substr($e->getMessage(), 0, 300));
    } catch (Throwable) {
    }
    exit(1);
} finally {
    flock($lock, LOCK_UN);
}
