<?php
declare(strict_types=1);

/**
 * Gera um dump SQL compactado (.sql.gz) de todas as tabelas, em PHP puro
 * (não depende do mysqldump nem expõe a senha na linha de comando).
 * Mantém os últimos BACKUP_KEEP arquivos em storage/backups.
 */
function create_backup(): string
{
    $dir = ROOT . '/storage/backups';
    $file = $dir . '/petmed-' . date('Y-m-d_His') . '.sql.gz';
    $gz = gzopen($file, 'wb6');
    if (!$gz) {
        throw new RuntimeException('Não foi possível criar o arquivo de backup.');
    }
    $pdo = db();
    gzwrite($gz, "-- Pet Med Control backup " . date('c') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $create = $pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
        gzwrite($gz, "DROP TABLE IF EXISTS `$table`;\n$create;\n");
        $st = $pdo->query("SELECT * FROM `$table`");
        $batch = [];
        while ($row = $st->fetch(PDO::FETCH_NUM)) {
            $batch[] = '(' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $row)) . ')';
            if (count($batch) >= 200) {
                gzwrite($gz, "INSERT INTO `$table` VALUES\n" . implode(",\n", $batch) . ";\n");
                $batch = [];
            }
        }
        if ($batch) {
            gzwrite($gz, "INSERT INTO `$table` VALUES\n" . implode(",\n", $batch) . ";\n");
        }
        gzwrite($gz, "\n");
    }
    gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
    gzclose($gz);

    $keep = (int) env('BACKUP_KEEP', '14');
    $files = glob($dir . '/petmed-*.sql.gz') ?: [];
    rsort($files);
    foreach (array_slice($files, $keep) as $old) {
        @unlink($old);
    }
    return $file;
}
