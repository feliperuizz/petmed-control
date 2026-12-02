<?php
declare(strict_types=1);

use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

function push_configured(): bool
{
    return env('VAPID_PUBLIC_KEY') && env('VAPID_PRIVATE_KEY');
}

/**
 * Envia um payload Web Push para os dispositivos inscritos.
 * Inscrições expiradas (404/410) são removidas automaticamente.
 * @param int[]|null $onlyIds limita a alguns dispositivos (ex.: teste)
 */
function push_send(array $payload, ?array $onlyIds = null, ?string $topic = null): array
{
    $sql = 'SELECT * FROM push_subscriptions WHERE active = 1';
    $params = [];
    if ($onlyIds !== null) {
        if (!$onlyIds) {
            return ['total' => 0, 'ok' => 0, 'failed' => 0, 'errors' => []];
        }
        $sql .= ' AND id IN (' . implode(',', array_fill(0, count($onlyIds), '?')) . ')';
        $params = array_values($onlyIds);
    }
    $subs = q($sql, $params)->fetchAll();
    $result = ['total' => count($subs), 'ok' => 0, 'failed' => 0, 'errors' => []];
    if (!$subs) {
        return $result;
    }
    if (!push_configured()) {
        $result['failed'] = count($subs);
        $result['errors'][] = 'Chaves VAPID não configuradas no .env';
        return $result;
    }

    $webPush = new WebPush([
        'VAPID' => [
            'subject'    => (string) env('VAPID_SUBJECT', 'mailto:admin@example.com'),
            'publicKey'  => (string) env('VAPID_PUBLIC_KEY'),
            'privateKey' => (string) env('VAPID_PRIVATE_KEY'),
        ],
    ], ['TTL' => 4 * 3600, 'urgency' => 'high'], 10);
    $webPush->setReuseVAPIDHeaders(true);

    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $byEndpoint = [];
    foreach ($subs as $s) {
        $byEndpoint[$s['endpoint']] = $s;
        // Sem o cabeçalho "Topic": o push da Apple (iPhone) recusa com HTTP 400 e não traz benefício aqui
        $webPush->queueNotification(Subscription::create([
            'endpoint'        => $s['endpoint'],
            'publicKey'       => $s['p256dh'],
            'authToken'       => $s['auth'],
            'contentEncoding' => 'aes128gcm',
        ]), $json);
    }

    foreach ($webPush->flush() as $report) {
        $s = $byEndpoint[$report->getEndpoint()] ?? null;
        if ($report->isSuccess()) {
            $result['ok']++;
            if ($s) {
                q('UPDATE push_subscriptions SET last_success_at = NOW(), failures = 0 WHERE id = ?', [$s['id']]);
            }
            continue;
        }
        $result['failed']++;
        $code = $report->getResponse() ? $report->getResponse()->getStatusCode() : 0;
        // O motivo real vem no corpo da resposta (ex.: {"reason":"BadWebPushTopic"}), não na mensagem do Guzzle
        $body = trim((string) $report->getResponseContent());
        $result['errors'][] = ($s['device_name'] ?? 'dispositivo') . ": HTTP $code " . ($body !== '' ? mb_substr($body, 0, 200) : mb_substr($report->getReason(), 0, 150));
        if ($s) {
            if ($report->isSubscriptionExpired()) {
                q('DELETE FROM push_subscriptions WHERE id = ?', [$s['id']]);
            } else {
                q('UPDATE push_subscriptions SET failures = failures + 1 WHERE id = ?', [$s['id']]);
            }
        }
    }
    if ($result['errors']) {
        app_log('push', implode(' | ', $result['errors']));
    }
    return $result;
}

function push_save_subscription(array $sub, ?int $userId, string $deviceName): int
{
    $endpoint = (string) ($sub['endpoint'] ?? '');
    $p256 = (string) ($sub['keys']['p256dh'] ?? '');
    $auth = (string) ($sub['keys']['auth'] ?? '');
    if (!preg_match('#^https://#', $endpoint) || strlen($endpoint) > 2000 || $p256 === '' || $auth === '') {
        throw new RuntimeException('Inscrição inválida.');
    }
    $hash = hash('sha256', $endpoint);
    q('INSERT INTO push_subscriptions (user_id, endpoint, endpoint_hash, p256dh, auth, device_name, user_agent)
       VALUES (?, ?, ?, ?, ?, ?, ?)
       ON DUPLICATE KEY UPDATE p256dh = VALUES(p256dh), auth = VALUES(auth), device_name = VALUES(device_name),
                               user_agent = VALUES(user_agent), user_id = VALUES(user_id), active = 1, failures = 0', [
        $userId, $endpoint, $hash, $p256, $auth,
        mb_substr($deviceName ?: 'Dispositivo', 0, 80),
        mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
    ]);
    return (int) q('SELECT id FROM push_subscriptions WHERE endpoint_hash = ?', [$hash])->fetchColumn();
}
