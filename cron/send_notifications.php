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
$lock = fopen(ROOT . '/storage/cron.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

$start = microtime(true);
try {
    $stats = run_notifier();
    $msg = sprintf('ok %.2fs | novas doses %d | enviadas %d (puladas %d) | push ok %d falha %d | alexa ok %d falha %d',
        microtime(true) - $start, $stats['generated'], $stats['sent'], $stats['skipped'],
        $stats['push_ok'], $stats['push_failed'], $stats['ha'], $stats['ha_failed']);
    // Só registra no log quando algo aconteceu (o cron roda 1.440 vezes por dia)
    if ($stats['sent'] || $stats['generated'] || in_array('-v', $argv, true)) {
        echo '[' . date('Y-m-d H:i:s') . "] $msg\n";
    }
} catch (Throwable $e) {
    echo '[' . date('Y-m-d H:i:s') . '] ERRO: ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine() . "\n";
    exit(1);
} finally {
    flock($lock, LOCK_UN);
}
