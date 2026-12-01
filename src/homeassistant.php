<?php
declare(strict_types=1);

/**
 * Integração opcional com Home Assistant -> Alexa.
 * Tudo aqui falha "em silêncio" (registrando log): se o HA estiver fora do ar,
 * as notificações push continuam funcionando normalmente.
 */

function ha_config(): array
{
    $tokenEnv = (string) env('HA_TOKEN', '');
    $tokenDb = setting('ha_token_enc') ? secret_decrypt((string) setting('ha_token_enc')) : '';
    $devices = json_decode((string) setting('ha_devices'), true) ?: [];
    return [
        'enabled'      => setting_bool('ha_enabled'),
        'url'          => rtrim((string) (env('HA_URL') ?: setting('ha_url')), '/'),
        'token'        => $tokenEnv !== '' ? $tokenEnv : $tokenDb,
        'token_source' => $tokenEnv !== '' ? 'env' : ($tokenDb !== '' ? 'db' : 'none'),
        'mode'         => (string) setting('ha_mode'),
        'service'      => preg_replace('/[^a-z0-9_]/', '', (string) setting('ha_notify_service')) ?: 'alexa_media',
        'devices'      => array_values(array_filter(array_map('trim', $devices))),
        'volume'       => setting('ha_volume') === '' ? null : max(0, min(100, (int) setting('ha_volume'))),
        'stages'       => json_decode((string) setting('ha_stages'), true) ?: [],
    ];
}

/** Requisição HTTP à API REST do HA, com timeout curto. */
function ha_request(string $method, string $path, ?array $body = null, int $timeout = 8): array
{
    $cfg = ha_config();
    if ($cfg['url'] === '' || $cfg['token'] === '') {
        return ['ok' => false, 'code' => 0, 'body' => null, 'error' => 'URL ou token do Home Assistant não configurados.'];
    }
    $ch = curl_init($cfg['url'] . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $cfg['token'], 'Content-Type: application/json'],
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    }
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    $ok = $raw !== false && $code >= 200 && $code < 300;
    $error = '';
    if ($raw === false) {
        $error = 'Sem conexão: ' . $err;
    } elseif (!$ok) {
        $error = "HTTP $code" . ($code === 401 ? ' (token inválido)' : '') . ': ' . mb_substr(strip_tags((string) $raw), 0, 200);
    }
    app_log('homeassistant', "$method $path -> " . ($raw === false ? 'ERRO ' . $err : $code));
    return ['ok' => $ok, 'code' => $code, 'body' => $raw === false ? null : json_decode((string) $raw, true), 'error' => $error];
}

function ha_test_connection(): array
{
    $r = ha_request('GET', '/api/');
    return $r['ok']
        ? ['ok' => true, 'msg' => 'Conectado: ' . ($r['body']['message'] ?? 'API online')]
        : ['ok' => false, 'msg' => $r['error']];
}

/** Lista dispositivos de mídia (Echo) e entidades notify para facilitar a seleção. */
function ha_list_devices(): array
{
    $r = ha_request('GET', '/api/states', null, 10);
    if (!$r['ok'] || !is_array($r['body'])) {
        return ['ok' => false, 'msg' => $r['error'] ?: 'Resposta inesperada', 'devices' => []];
    }
    $out = [];
    foreach ($r['body'] as $st) {
        $id = $st['entity_id'] ?? '';
        if (str_starts_with($id, 'media_player.') || str_starts_with($id, 'notify.')) {
            $out[] = ['id' => $id, 'name' => $st['attributes']['friendly_name'] ?? $id, 'state' => $st['state'] ?? ''];
        }
    }
    usort($out, fn($a, $b) => strcmp($a['id'], $b['id']));
    return ['ok' => true, 'msg' => count($out) . ' dispositivo(s) encontrado(s)', 'devices' => $out];
}

/**
 * Faz o anúncio de voz.
 * Modo "alexa_media": notify.alexa_media com data.type = announce (Alexa Media Player / HACS)
 * Modo "notify_entity": notify.send_message em entidades notify.* (integração Alexa Devices nativa do HA)
 */
function ha_announce_raw(string $message, array $devices, ?int $volume): array
{
    $cfg = ha_config();
    if (!$devices) {
        return ['ok' => false, 'code' => 0, 'error' => 'Nenhum dispositivo Echo selecionado.'];
    }
    if ($volume !== null) {
        $players = array_values(array_filter($devices, fn($d) => str_starts_with($d, 'media_player.')));
        if ($players) {
            ha_request('POST', '/api/services/media_player/volume_set', ['entity_id' => $players, 'volume_level' => round($volume / 100, 2)]);
        }
    }
    if ($cfg['mode'] === 'notify_entity') {
        $r = ha_request('POST', '/api/services/notify/send_message', ['entity_id' => $devices, 'message' => $message]);
    } else {
        $r = ha_request('POST', '/api/services/notify/' . $cfg['service'], [
            'message' => $message,
            'target'  => $devices,
            'data'    => ['type' => 'announce'],
        ]);
    }
    return ['ok' => $r['ok'], 'code' => $r['code'], 'error' => $r['error']];
}

/** Anúncio com registro em log. $eventId evita anúncios duplicados da mesma etapa. */
function ha_announce(string $message, string $kind = 'dose', ?int $doseId = null, ?int $eventId = null): array
{
    $cfg = ha_config();
    $r = ha_announce_raw($message, $cfg['devices'], $cfg['volume']);
    q('INSERT INTO ha_announcements (event_id, dose_id, kind, message, devices, status, http_code, error) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
        $eventId, $doseId, $kind, mb_substr($message, 0, 500), mb_substr(implode(', ', $cfg['devices']), 0, 500),
        $r['ok'] ? 'sent' : 'failed', $r['code'] ?: null, $r['error'] ? mb_substr($r['error'], 0, 500) : null,
    ]);
    return $r;
}

/** Reenvia um anúncio que falhou. */
function ha_retry(int $id): array
{
    $row = q('SELECT * FROM ha_announcements WHERE id = ?', [$id])->fetch();
    if (!$row) {
        return ['ok' => false, 'error' => 'Registro não encontrado.'];
    }
    $cfg = ha_config();
    $r = ha_announce_raw($row['message'], $cfg['devices'], $cfg['volume']);
    q('UPDATE ha_announcements SET status = ?, http_code = ?, error = ?, attempts = attempts + 1, devices = ? WHERE id = ?', [
        $r['ok'] ? 'sent' : 'failed', $r['code'] ?: null, $r['error'] ? mb_substr($r['error'], 0, 500) : null,
        mb_substr(implode(', ', $cfg['devices']), 0, 500), $id,
    ]);
    return $r;
}

/** "14 horas", "8 e meia", "9 e 15". */
function spoken_time(string $dt): string
{
    $h = (int) date('G', strtotime($dt));
    $m = (int) date('i', strtotime($dt));
    $hh = $h . ($h === 1 ? ' hora' : ' horas');
    if ($m === 0) {
        return $hh;
    }
    return $h . ' e ' . ($m === 30 ? 'meia' : $m);
}
