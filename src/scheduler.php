<?php
declare(strict_types=1);

/** Quantos dias à frente as doses ficam geradas no banco. */
const SCHEDULE_HORIZON_DAYS = 14;

function med_times(int $medId): array
{
    return array_map(
        fn($t) => substr($t, 0, 5),
        q('SELECT time_of_day FROM medication_times WHERE medication_id = ? ORDER BY time_of_day', [$medId])->fetchAll(PDO::FETCH_COLUMN)
    );
}

/**
 * Calcula os horários de um medicamento dentro de [from, to].
 * Respeita data de início/fim, dias da semana e o tipo de agendamento.
 * @return string[] datas 'Y-m-d H:i:00'
 */
function med_occurrences(array $med, array $times, DateTimeImmutable $from, DateTimeImmutable $to): array
{
    $start = new DateTimeImmutable($med['start_date'] . ' 00:00:00');
    $end = $med['end_date'] ? new DateTimeImmutable($med['end_date'] . ' 23:59:59') : null;
    $lo = max($from, $start);
    $hi = ($end && $end < $to) ? $end : $to;
    if ($lo > $hi) {
        return [];
    }
    $mask = (int) $med['weekdays'];
    $out = [];

    if ($med['schedule_type'] === 'interval') {
        $step = max(1, (int) $med['interval_hours']) * 3600;
        $anchor = new DateTimeImmutable($med['start_date'] . ' ' . ($med['interval_start'] ?: '08:00:00'));
        $diff = $lo->getTimestamp() - $anchor->getTimestamp();
        $k = $diff > 0 ? (int) ceil($diff / $step) : 0;
        for ($t = $anchor->getTimestamp() + $k * $step; $t <= $hi->getTimestamp(); $t += $step) {
            $d = (new DateTimeImmutable('@' . $t))->setTimezone(new DateTimeZone(date_default_timezone_get()));
            if ($mask & (1 << (int) $d->format('w'))) {
                $out[] = $d->format('Y-m-d H:i:00');
            }
        }
        return $out;
    }

    for ($day = $lo->setTime(0, 0); $day <= $hi; $day = $day->modify('+1 day')) {
        if (!($mask & (1 << (int) $day->format('w')))) {
            continue;
        }
        foreach ($times as $tm) {
            [$h, $m] = array_map('intval', explode(':', $tm));
            $dt = $day->setTime($h, $m);
            if ($dt >= $lo && $dt <= $hi) {
                $out[] = $dt->format('Y-m-d H:i:00');
            }
        }
    }
    sort($out);
    return $out;
}

/** Gera (de forma idempotente) as doses dos medicamentos ativos no intervalo. */
function generate_doses(DateTimeImmutable $from, DateTimeImmutable $to, ?int $medId = null): int
{
    $sql = "SELECT * FROM medications WHERE status = 'active' AND start_date <= ? AND (end_date IS NULL OR end_date >= ?)";
    $params = [$to->format('Y-m-d'), $from->format('Y-m-d')];
    if ($medId) {
        $sql .= ' AND id = ?';
        $params[] = $medId;
    }
    $ins = db()->prepare("INSERT IGNORE INTO doses (medication_id, scheduled_at, status) VALUES (?, ?, 'pending')");
    $count = 0;
    foreach (q($sql, $params)->fetchAll() as $med) {
        foreach (med_occurrences($med, med_times((int) $med['id']), $from, $to) as $dt) {
            $ins->execute([$med['id'], $dt]);
            $count += $ins->rowCount();
        }
    }
    return $count;
}

/**
 * Depois de criar/editar/pausar um medicamento: remove as doses futuras ainda não tratadas
 * e gera de novo a partir de agora. Doses passadas (e o histórico) não são tocadas.
 */
function regenerate_medication(int $medId): void
{
    q("DELETE FROM doses WHERE medication_id = ? AND status = 'pending' AND scheduled_at > NOW()", [$medId]);
    $now = now();
    generate_doses($now, $now->modify('+' . SCHEDULE_HORIZON_DAYS . ' days'), $medId);
}

/** Texto curto do agendamento, ex.: "08:00 · 14:00 · 20:00 — todos os dias". */
function schedule_text(array $med, ?array $times = null): string
{
    if ($med['schedule_type'] === 'interval') {
        $txt = 'A cada ' . (int) $med['interval_hours'] . 'h a partir das ' . substr((string) $med['interval_start'], 0, 5);
    } else {
        $times ??= med_times((int) $med['id']);
        $txt = $times ? implode(' · ', $times) : 'sem horário';
    }
    return $txt . ' — ' . weekdays_text((int) $med['weekdays']);
}

/** Situação visual de uma dose. */
function dose_state(array $dose): string
{
    switch ($dose['status']) {
        case 'administered':
            return 'done';
        case 'skipped':
            return 'skipped';
        case 'postponed':
            return 'snoozed';
    }
    $sched = strtotime($dose['scheduled_at']);
    if ($sched > time()) {
        return 'upcoming';
    }
    return (time() - $sched) <= (int) setting('overdue_minutes') * 60 ? 'due' : 'late';
}

const STATE_INFO = [
    'done'     => ['Administrado', 'success', 'bi-check-circle-fill'],
    'skipped'  => ['Não administrado', 'secondary', 'bi-x-circle-fill'],
    'snoozed'  => ['Adiado', 'purple', 'bi-alarm-fill'],
    'upcoming' => ['Programado', 'info', 'bi-clock'],
    'due'      => ['Pendente', 'warning', 'bi-hourglass-split'],
    'late'     => ['Atrasado', 'danger', 'bi-exclamation-triangle-fill'],
];

function state_badge(string $state): string
{
    [$label, $color, $icon] = STATE_INFO[$state];
    return '<span class="badge state-badge bg-' . $color . '"><i class="bi ' . $icon . '"></i> ' . $label . '</span>';
}

/** Aplica uma ação de confirmação na dose. */
function apply_dose_action(int $doseId, string $action, ?int $userId, string $notes = '', ?string $when = null, ?int $minutes = null): array
{
    $dose = q('SELECT * FROM doses WHERE id = ?', [$doseId])->fetch();
    if (!$dose) {
        throw new RuntimeException('Dose não encontrada.');
    }
    $notes = mb_substr($notes, 0, 500);
    switch ($action) {
        case 'done':
            $at = $when ? date('Y-m-d H:i:s', strtotime($when)) : date('Y-m-d H:i:s');
            if (strtotime($at) > time() + 300) {
                $at = date('Y-m-d H:i:s');
            }
            q("UPDATE doses SET status = 'administered', administered_at = ?, notes = ?, confirmed_by = ?, snooze_until = NULL WHERE id = ?",
                [$at, $notes ?: $dose['notes'], $userId, $doseId]);
            return ['msg' => 'Dose registrada como administrada.'];
        case 'snooze':
            $min = $minutes ?: (int) setting('postpone_minutes');
            $min = max(1, min(240, $min));
            q("UPDATE doses SET status = 'postponed', snooze_until = NOW() + INTERVAL ? MINUTE, snooze_count = snooze_count + 1, notes = ?, confirmed_by = ? WHERE id = ?",
                [$min, $notes ?: $dose['notes'], $userId, $doseId]);
            return ['msg' => "Adiado por $min minutos. Você será lembrado de novo."];
        case 'skip':
            q("UPDATE doses SET status = 'skipped', administered_at = NULL, notes = ?, confirmed_by = ?, snooze_until = NULL WHERE id = ?",
                [$notes ?: $dose['notes'], $userId, $doseId]);
            return ['msg' => 'Dose registrada como não administrada.'];
        case 'undo':
            q("UPDATE doses SET status = 'pending', administered_at = NULL, snooze_until = NULL, confirmed_by = NULL WHERE id = ?", [$doseId]);
            return ['msg' => 'Confirmação desfeita.'];
    }
    throw new RuntimeException('Ação inválida.');
}
