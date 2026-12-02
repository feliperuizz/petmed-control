<?php
/**
 * Diagnóstico: envia um lembrete simulado pelo MESMO caminho do cron (PHP CLI) e mostra a resposta
 * completa de cada serviço de push (Apple, Google, Mozilla).
 *
 *   sudo -u www-data php /var/www/petmed/bin/test_push.php
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../src/bootstrap.php';

echo 'PHP ' . PHP_VERSION . ' | usuário ' . (function_exists('posix_geteuid') ? posix_getpwuid(posix_geteuid())['name'] : '?')
    . ' | gmp ' . (extension_loaded('gmp') ? 'sim' : 'NÃO') . ' | openssl ' . OPENSSL_VERSION_TEXT
    . ' | curl ' . (curl_version()['version'] ?? '?') . "\n";
echo 'APP_URL=' . env('APP_URL') . ' | VAPID_SUBJECT=' . env('VAPID_SUBJECT') . ' | VAPID pública: ' . substr((string) env('VAPID_PUBLIC_KEY'), 0, 12) . "...\n";
echo 'Hora do servidor: ' . date('Y-m-d H:i:s T') . "\n\n";

$d = q(DOSE_SELECT . " WHERE m.status = 'active' ORDER BY d.scheduled_at DESC LIMIT 1")->fetch();
$payload = $d ? build_push_payload($d, 'due') : ['title' => 'Teste', 'body' => 'Teste'];
$payload['title'] = '🧪 (cron) ' . $payload['title'];
$payload['tag'] = 'petmed-sim-cli';
echo 'Payload: ' . strlen(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . " bytes\n";

$r = push_send($payload);
echo "Resultado: {$r['ok']} ok, {$r['failed']} falha(s) de {$r['total']}\n";
foreach ($r['errors'] as $er) {
    echo " - $er\n";
}
