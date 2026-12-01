<?php
/**
 * Confirmação de dose. Aceita:
 *  - sessão logada + CSRF (botões do painel), ou
 *  - token assinado da notificação (botões "Administrado"/"Adiar" direto no push, sem abrir o app).
 */
require __DIR__ . '/../../src/bootstrap.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'error' => 'Método não permitido'], 405);
}

$in = $_POST ?: json_body();
$doseId = (int) ($in['id'] ?? 0);
$action = (string) ($in['action'] ?? '');
$token = (string) ($in['t'] ?? '');

$user = current_user();
if ($token !== '') {
    if (!dose_token_valid($doseId, $token) || !in_array($action, ['done', 'snooze'], true)) {
        json_out(['ok' => false, 'error' => 'Link inválido.'], 403);
    }
} else {
    if (!$user) {
        json_out(['ok' => false, 'error' => 'Faça login novamente.'], 401);
    }
    csrf_check();
}

try {
    $r = apply_dose_action($doseId, $action, $user['id'] ?? null, (string) ($in['notes'] ?? ''), $in['administered_at'] ?? null, isset($in['minutes']) ? (int) $in['minutes'] : null);
    json_out(['ok' => true, 'msg' => $r['msg']]);
} catch (RuntimeException $ex) {
    json_out(['ok' => false, 'error' => $ex->getMessage()], 422);
}
