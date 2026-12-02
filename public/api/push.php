<?php
/** Inscrição de aparelhos e testes de notificação. */
require __DIR__ . '/../../src/bootstrap.php';
$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'error' => 'Método não permitido'], 405);
}
csrf_check();
$in = json_body();

try {
    switch ($in['action'] ?? '') {
        case 'subscribe':
            $id = push_save_subscription((array) ($in['subscription'] ?? []), (int) $user['id'], (string) ($in['device_name'] ?? ''));
            json_out(['ok' => true, 'id' => $id, 'msg' => 'Aparelho inscrito para receber os lembretes.']);

        case 'unsubscribe':
            q('DELETE FROM push_subscriptions WHERE endpoint_hash = ?', [hash('sha256', (string) ($in['endpoint'] ?? ''))]);
            json_out(['ok' => true, 'msg' => 'Notificações desativadas neste aparelho.']);

        case 'status':
            $row = q('SELECT id, device_name, active FROM push_subscriptions WHERE endpoint_hash = ?', [hash('sha256', (string) ($in['endpoint'] ?? ''))])->fetch();
            json_out(['ok' => true, 'registered' => (bool) $row, 'device' => $row ?: null]);

        case 'test':
            $ids = null;
            if (!empty($in['endpoint'])) {
                $id = q('SELECT id FROM push_subscriptions WHERE endpoint_hash = ?', [hash('sha256', (string) $in['endpoint'])])->fetchColumn();
                if (!$id) json_out(['ok' => false, 'error' => 'Este aparelho não está inscrito.']);
                $ids = [(int) $id];
            } elseif (!empty($in['id'])) {
                $ids = [(int) $in['id']];
            }
            $pet = pet();
            $r = push_send([
                'title'  => '🐶 Teste do PetMed',
                'body'   => 'Funcionou! É assim que o lembrete de remédio do ' . ($pet['name'] ?? 'seu pet') . ' vai aparecer.',
                'icon'   => $pet && $pet['photo'] ? app_url($pet['photo']) : app_url('assets/icons/icon-192.png'),
                'image'  => $pet && $pet['photo'] ? app_url($pet['photo']) : null,
                'badge'  => app_url('assets/icons/badge-96.png'),
                'tag'    => 'petmed-test',
                'url'    => app_url('index.php'),
            ], $ids);
            json_out([
                'ok'  => $r['ok'] > 0,
                'msg' => $r['total'] ? "Enviado para {$r['ok']} de {$r['total']} aparelho(s)." : 'Nenhum aparelho inscrito.',
                'errors' => $r['errors'],
            ]);

        case 'test_dose':
            // Mesmo caminho do cron (mesmo formato, botões e "topic"), usando a próxima dose real como exemplo
            $d = q(DOSE_SELECT . " WHERE d.status = 'pending' AND m.status = 'active' AND d.scheduled_at >= NOW() - INTERVAL 1 HOUR
                     ORDER BY d.scheduled_at LIMIT 1")->fetch();
            if (!$d) json_out(['ok' => false, 'error' => 'Cadastre um remédio ativo para simular o lembrete.']);
            $payload = build_push_payload($d, 'due');
            $payload['title'] = '🧪 ' . $payload['title'];
            $payload['tag'] = 'petmed-sim';
            $r = push_send($payload, null, 'sim' . $d['id']);
            json_out([
                'ok'  => $r['ok'] > 0,
                'msg' => $r['total'] ? "Lembrete simulado de {$d['name']} enviado para {$r['ok']} de {$r['total']} aparelho(s)." : 'Nenhum aparelho inscrito.',
                'errors' => $r['errors'],
            ]);
    }
} catch (RuntimeException $ex) {
    json_out(['ok' => false, 'error' => $ex->getMessage()], 422);
}
json_out(['ok' => false, 'error' => 'Ação inválida'], 400);
