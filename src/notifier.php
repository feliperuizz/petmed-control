<?php
declare(strict_types=1);

/**
 * Motor de notificações, executado pelo cron a cada minuto.
 *
 * Etapas por dose (cada uma é enviada no máximo uma vez, controlada por notification_events):
 *   pre    -> X minutos antes (antecedência configurável)
 *   due    -> no horário exato
 *   r5     -> 5 min depois, se ainda não confirmado
 *   r15    -> 15 min depois, se ainda não confirmado
 *   late   -> alerta de atraso (padrão: 60 min)
 *   snoozeN-> quando o usuário adia, ao fim do adiamento
 * Nada é marcado como administrado automaticamente.
 */
function run_notifier(?DateTimeImmutable $now = null): array
{
    $now ??= now();
    $stats = ['generated' => 0, 'sent' => 0, 'skipped' => 0, 'push_ok' => 0, 'push_failed' => 0, 'ha' => 0, 'ha_failed' => 0];

    // Tratamentos com data de término no passado viram "finalizados"
    q("UPDATE medications SET status = 'finished' WHERE status = 'active' AND end_date IS NOT NULL AND end_date < CURDATE()");

    // Mantém as próximas doses geradas (idempotente)
    $stats['generated'] = generate_doses($now->modify('-10 minutes'), $now->modify('+' . SCHEDULE_HORIZON_DAYS . ' days'));

    if (!setting_bool('notifications_enabled')) {
        return $stats;
    }

    $advance = (int) setting('advance_minutes');
    $late = max(16, (int) setting('late_minutes'));
    $nowStr = $now->format('Y-m-d H:i:s');

    $doses = q("
        SELECT d.id, d.scheduled_at, d.status, d.snooze_until, d.snooze_count,
               m.id AS med_id, m.name, m.dosage, m.unit, m.instructions, m.photo, m.admin_type,
               m.pet_id, p.name AS pet_name, p.photo AS pet_photo
          FROM doses d
          JOIN medications m ON m.id = d.medication_id
          JOIN pets p ON p.id = m.pet_id
         WHERE m.status = 'active'
           AND (
                (d.status = 'pending'   AND d.scheduled_at <= ? + INTERVAL ? MINUTE AND d.scheduled_at >= ? - INTERVAL 6 HOUR)
             OR (d.status = 'postponed' AND d.snooze_until <= ? AND d.snooze_until >= ? - INTERVAL 6 HOUR)
           )
         ORDER BY d.scheduled_at", [$nowStr, $advance, $nowStr, $nowStr, $nowStr])->fetchAll();

    if (!$doses) {
        return $stats;
    }

    $ids = array_column($doses, 'id');
    $done = [];
    foreach (q('SELECT dose_id, stage FROM notification_events WHERE dose_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids)->fetchAll() as $r) {
        $done[$r['dose_id']][$r['stage']] = true;
    }

    $groups = [];
    foreach ($doses as $d) {
        $sched = strtotime($d['scheduled_at']);
        $t = $now->getTimestamp();
        $stages = [];
        if ($d['status'] === 'postponed') {
            $stages[] = 'snooze' . (int) $d['snooze_count'];
        } else {
            if ($advance > 0 && $t >= $sched - $advance * 60 && $t < $sched) $stages[] = 'pre';
            if (setting_bool('notify_exact') && $t >= $sched) $stages[] = 'due';
            if (setting_bool('remind_5') && $t >= $sched + 5 * 60) $stages[] = 'r5';
            if (setting_bool('remind_15') && $t >= $sched + 15 * 60) $stages[] = 'r15';
            if (setting_bool('late_alert') && $t >= $sched + $late * 60) $stages[] = 'late';
        }
        $pending = array_values(array_filter($stages, fn($s) => empty($done[$d['id']][$s])));
        if (!$pending) {
            continue;
        }
        // Se o cron ficou parado e várias etapas venceram juntas, envia só a mais recente
        $send = array_pop($pending);
        foreach ($pending as $s) {
            q('INSERT IGNORE INTO notification_events (dose_id, stage, sent) VALUES (?, ?, 0)', [$d['id'], $s]);
            $stats['skipped']++;
        }
        $stageAt = match (true) {
            str_starts_with($send, 'snooze') => strtotime((string) $d['snooze_until']),
            $send === 'pre' => $sched - $advance * 60,
            $send === 'r5' => $sched + 5 * 60,
            $send === 'r15' => $sched + 15 * 60,
            $send === 'late' => $sched + $late * 60,
            default => $sched,
        };
        // Remédios do mesmo pet, no mesmo horário e etapa, viram UMA notificação.
        // Várias notificações no mesmo segundo fazem o iPhone segurar e entregar em lote.
        $key = $d['pet_id'] . '|' . (str_starts_with($send, 'snooze') ? 'snooze' : $send) . '|' . date('Y-m-d H:i', $stageAt);
        $groups[$key]['stage'] = $send;
        $groups[$key]['at'] = $stageAt;
        $groups[$key]['doses'][] = $d;
    }

    foreach ($groups as $g) {
        $r = send_group_notification($g['doses'], $g['stage']);
        if ($r === null) {
            continue;
        }
        // Se nenhum aparelho recebeu (serviço de push recusou ou fora do ar), libera para
        // nova tentativa no próximo minuto, por até 10 minutos depois do horário da etapa.
        if ($r['push']['ok'] === 0 && $r['push']['failed'] > 0 && $now->getTimestamp() - $g['at'] < 10 * 60) {
            q('DELETE FROM notification_events WHERE id IN (' . implode(',', array_map('intval', $r['event_ids'])) . ')');
            app_log('push', 'Etapa ' . $g['stage'] . ' (' . count($r['event_ids']) . ' dose(s)): nenhum aparelho recebeu; nova tentativa no próximo minuto.');
        }
        $stats['sent'] += count($r['event_ids']);
        $stats['push_ok'] += $r['push']['ok'];
        $stats['push_failed'] += $r['push']['failed'];
        if ($r['ha'] !== null) {
            $r['ha']['ok'] ? $stats['ha']++ : $stats['ha_failed']++;
        }
    }
    return $stats;
}

/**
 * Envia uma etapa para um grupo de doses (mesmo pet e horário) numa única notificação.
 * Retorna null se outra execução já enviou todas.
 */
function send_group_notification(array $doses, string $stage): ?array
{
    $fresh = [];
    $eventIds = [];
    foreach ($doses as $d) {
        // adiamento: cada dose tem o próprio contador
        $st = str_starts_with($stage, 'snooze') ? 'snooze' . (int) $d['snooze_count'] : $stage;
        $ins = q('INSERT IGNORE INTO notification_events (dose_id, stage) VALUES (?, ?)', [$d['id'], $st]);
        if ($ins->rowCount() > 0) {
            $fresh[] = $d;
            $eventIds[] = (int) db()->lastInsertId();
        }
    }
    if (!$fresh) {
        return null; // já enviadas: evita duplicidade
    }

    $payload = count($fresh) === 1 ? build_push_payload($fresh[0], $stage) : build_group_payload($fresh, $stage);
    $push = push_send($payload);
    q('UPDATE notification_events SET push_ok = ?, push_failed = ? WHERE id IN (' . implode(',', $eventIds) . ')', [$push['ok'], $push['failed']]);

    // Alexa via Home Assistant: módulo independente; uma falha aqui não afeta o push
    $ha = null;
    try {
        $cfg = ha_config();
        $stageKey = str_starts_with($stage, 'snooze') ? 'snooze' : $stage;
        if ($cfg['enabled'] && in_array($stageKey, $cfg['stages'], true)) {
            $msg = count($fresh) === 1 ? build_spoken_message($fresh[0], $stage) : build_group_spoken_message($fresh, $stage);
            $ha = ha_announce($msg, 'dose', (int) $fresh[0]['id'], $eventIds[0]);
        }
    } catch (Throwable $e) {
        app_log('homeassistant', 'Erro: ' . $e->getMessage());
        $ha = ['ok' => false];
    }
    return ['push' => $push, 'ha' => $ha, 'event_ids' => $eventIds];
}

/** Uma notificação para vários remédios do mesmo pet no mesmo horário. */
function build_group_payload(array $doses, string $stage): array
{
    $first = $doses[0];
    $petName = $first['pet_name'] ?? 'seu pet';
    $n = count($doses);
    $time = fmt_time($first['scheduled_at']);
    $title = match (true) {
        $stage === 'pre' => '🔔 Daqui a ' . (int) setting('advance_minutes') . " min: $n remédios de $petName",
        $stage === 'r5', $stage === 'r15' => "⏰ Lembrete: $n remédios de $petName não confirmados",
        $stage === 'late' => "⚠️ $n doses atrasadas de $petName",
        str_starts_with($stage, 'snooze') => "⏰ Hora dos remédios adiados de $petName!",
        default => '🐶 HORA DO REMÉDIO DE ' . mb_strtoupper($petName) . '!',
    };
    $lines = in_array($stage, ['r5', 'r15', 'late'], true) ? ["Programados para as $time:"] : ["$n remédios agora:"];
    foreach ($doses as $d) {
        $lines[] = '• ' . $d['name'] . ' — ' . dosage_text($d);
    }
    $ids = array_map(fn($d) => (int) $d['id'], $doses);
    return [
        'title'   => $title,
        'body'    => implode("\n", $lines),
        'icon'    => !empty($first['pet_photo']) ? app_url($first['pet_photo']) : app_url('assets/icons/icon-192.png'),
        'badge'   => app_url('assets/icons/badge-96.png'),
        'tag'     => 'doses-' . implode('-', $ids),
        'url'     => app_url('index.php'),
        'doseIds' => $ids,
        'tokens'  => array_map('dose_token', $ids),
        'stage'   => $stage,
        'actions' => [
            ['action' => 'done', 'title' => '✅ Dei todos'],
            ['action' => 'snooze', 'title' => '⏰ Adiar todos ' . (int) setting('postpone_minutes') . ' min'],
        ],
    ];
}

function build_group_spoken_message(array $doses, string $stage): string
{
    $petName = $doses[0]['pet_name'] ?? 'seu cachorro';
    $names = array_column($doses, 'name');
    $last = array_pop($names);
    $list = ($names ? implode(', ', $names) . ' e ' : '') . $last;
    if (in_array($stage, ['r5', 'r15', 'late'], true)) {
        return "Alerta! Os remédios $list de $petName, das " . spoken_time($doses[0]['scheduled_at']) . ', ainda não foram confirmados.';
    }
    return "Atenção! Está na hora dos remédios de $petName: $list.";
}

function build_push_payload(array $d, string $stage): array
{
    $petName = $d['pet_name'] ?? 'seu pet';
    $petPhoto = $d['pet_photo'] ?? null;
    $dose = dosage_text($d);
    $time = fmt_time($d['scheduled_at']);
    $instr = trim((string) $d['instructions']);
    if (mb_strlen($instr) > 140) {
        $instr = mb_substr($instr, 0, 137) . '...';
    }

    $isReminder = in_array($stage, ['r5', 'r15', 'late'], true);
    $title = match (true) {
        $stage === 'pre' => '🔔 Daqui a ' . (int) setting('advance_minutes') . " min: {$d['name']} ($petName)",
        $stage === 'r5', $stage === 'r15' => "⏰ Lembrete: {$d['name']} de $petName ainda não confirmado",
        $stage === 'late' => "⚠️ Dose atrasada: {$d['name']} ($petName)",
        str_starts_with($stage, 'snooze') => "⏰ Hora do remédio adiado de $petName!",
        default => "🐶 HORA DO REMÉDIO DE " . mb_strtoupper($petName) . '!',
    };
    $lines = $isReminder
        ? ["{$d['name']} de $petName estava programado para as $time.", "Dosagem: $dose."]
        : ["Está na hora de dar {$d['name']} para $petName.", "Dosagem: $dose."];
    if ($instr !== '') {
        $lines[] = "Orientação: $instr";
    }

    return [
        'title'   => $title,
        'body'    => implode("\n", $lines),
        'icon'    => $petPhoto ? app_url($petPhoto) : app_url('assets/icons/icon-192.png'),
        'image'   => $d['photo'] ? app_url($d['photo']) : null,
        'badge'   => app_url('assets/icons/badge-96.png'),
        'tag'     => 'dose-' . $d['id'],
        'url'     => app_url('dose.php?id=' . $d['id']),
        'doseId'  => (int) $d['id'],
        'token'   => dose_token((int) $d['id']),
        'stage'   => $stage,
        'actions' => [
            ['action' => 'done', 'title' => '✅ Administrado'],
            ['action' => 'snooze', 'title' => '⏰ Adiar ' . (int) setting('postpone_minutes') . ' min'],
        ],
    ];
}

function build_spoken_message(array $d, string $stage): string
{
    $petName = $d['pet_name'] ?? 'seu cachorro';
    $dose = dosage_text($d);
    if (in_array($stage, ['r5', 'r15', 'late'], true)) {
        return "Alerta! Você ainda não confirmou o {$d['name']} de $petName, programado para as "
            . spoken_time($d['scheduled_at']) . '.';
    }
    if ($stage === 'pre') {
        return 'Em ' . (int) setting('advance_minutes') . " minutos será a hora de dar {$d['name']} para $petName. Dosagem: $dose.";
    }
    return "Atenção! Está na hora de administrar {$d['name']} para $petName. Dosagem: $dose.";
}
