<?php
/** Testes da integração Home Assistant / Alexa. */
require __DIR__ . '/../../src/bootstrap.php';
require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'error' => 'Método não permitido'], 405);
}
csrf_check();
$in = json_body();

switch ($in['action'] ?? '') {
    case 'test_connection':
        json_out(ha_test_connection());

    case 'list_devices':
        json_out(ha_list_devices());

    case 'test_announce':
        $pet = pet();
        $r = ha_announce('Olá! Este é um teste do Pet Med Control. Os lembretes de remédio do ' . ($pet['name'] ?? 'seu cachorro') . ' vão tocar assim.', 'test');
        json_out(['ok' => $r['ok'], 'msg' => $r['ok'] ? 'Anúncio enviado. A Alexa deve falar em alguns segundos.' : $r['error']]);

    case 'retry':
        $r = ha_retry((int) ($in['id'] ?? 0));
        json_out(['ok' => $r['ok'], 'msg' => $r['ok'] ? 'Reenviado com sucesso.' : ($r['error'] ?? 'Falhou de novo.')]);
}
json_out(['ok' => false, 'msg' => 'Ação inválida'], 400);
