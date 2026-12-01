<?php
/** Backup diário do banco (cron às 03:00). Mantém os últimos BACKUP_KEEP arquivos em storage/backups. */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../src/bootstrap.php';
require ROOT . '/src/backup.php';

$file = create_backup();
echo '[' . date('Y-m-d H:i:s') . '] backup ' . basename($file) . ' (' . round(filesize($file) / 1024, 1) . " KB)\n";
