<?php
declare(strict_types=1);

const DOSE_SELECT = "SELECT d.*, m.name, m.dosage, m.unit, m.photo, m.admin_type, m.instructions
                       FROM doses d JOIN medications m ON m.id = d.medication_id";

function dashboard_data(): array
{
    $today = date('Y-m-d');
    $todayDoses = q(DOSE_SELECT . " WHERE d.scheduled_at BETWEEN ? AND ? AND (m.status = 'active' OR d.status <> 'pending')
                    ORDER BY d.scheduled_at", ["$today 00:00:00", "$today 23:59:59"])->fetchAll();

    // Doses que precisam de atenção: vencidas e não confirmadas nas últimas 48h (incluindo adiadas)
    $attention = q(DOSE_SELECT . " WHERE d.status IN ('pending','postponed') AND d.scheduled_at <= NOW()
                    AND d.scheduled_at >= NOW() - INTERVAL 48 HOUR AND m.status = 'active'
                    ORDER BY d.scheduled_at")->fetchAll();

    $next = q(DOSE_SELECT . " WHERE d.status = 'pending' AND d.scheduled_at > NOW() AND m.status = 'active'
                    ORDER BY d.scheduled_at LIMIT 4")->fetchAll();

    $recent = q(DOSE_SELECT . " WHERE d.status IN ('administered','skipped')
                    ORDER BY COALESCE(d.administered_at, d.updated_at) DESC LIMIT 6")->fetchAll();

    $counts = ['done' => 0, 'skipped' => 0, 'late' => 0, 'due' => 0, 'snoozed' => 0, 'upcoming' => 0];
    foreach ($todayDoses as $d) {
        $counts[dose_state($d)]++;
    }
    $lateTotal = 0;
    foreach ($attention as $d) {
        if (dose_state($d) === 'late') {
            $lateTotal++;
        }
    }
    $activeMeds = (int) q("SELECT COUNT(*) FROM medications WHERE status = 'active'")->fetchColumn();

    return compact('todayDoses', 'attention', 'next', 'recent', 'counts', 'lateTotal', 'activeMeds');
}

/** Cartão de dose com botões rápidos (usado no painel). */
function render_dose_card(array $d, bool $actions = true): string
{
    $state = dose_state($d);
    [, $color] = STATE_INFO[$state];
    $id = (int) $d['id'];
    $img = e(photo_url($d['photo']));
    $when = $d['status'] === 'postponed' && $d['snooze_until']
        ? 'adiado até ' . fmt_time($d['snooze_until'])
        : fmt_day($d['scheduled_at']) . ' às ' . fmt_time($d['scheduled_at']) . ' · ' . fmt_relative($d['scheduled_at']);
    if ($d['status'] === 'administered' && $d['administered_at']) {
        $when = 'dado às ' . fmt_time($d['administered_at']) . ' (programado ' . fmt_time($d['scheduled_at']) . ')';
    }
    $html = '<div class="dose-card border-start border-4 border-' . $color . '" data-dose="' . $id . '">'
        . '<a href="dose.php?id=' . $id . '" class="dose-main">'
        . '<img src="' . $img . '" alt="" class="dose-thumb" loading="lazy">'
        . '<div class="flex-grow-1 min-w-0"><div class="fw-semibold text-truncate">' . e($d['name']) . '</div>'
        . '<div class="small text-body-secondary">' . e(dosage_text($d)) . ' · ' . e(ADMIN_TYPES[$d['admin_type']][0] ?? '') . '</div>'
        . '<div class="small">' . e($when) . '</div></div>'
        . '<div class="ms-2 text-end">' . state_badge($state) . '</div></a>';
    if ($actions && in_array($state, ['due', 'late', 'snoozed', 'upcoming'], true)) {
        $html .= '<div class="dose-actions">'
            . '<button class="btn btn-success btn-sm" data-action="done" data-id="' . $id . '"><i class="bi bi-check-lg"></i> Administrado</button>'
            . '<button class="btn btn-outline-secondary btn-sm" data-action="snooze" data-id="' . $id . '"><i class="bi bi-alarm"></i> Adiar</button>'
            . '<button class="btn btn-outline-danger btn-sm" data-action="skip" data-id="' . $id . '"><i class="bi bi-x-lg"></i> Não dado</button>'
            . '</div>';
    }
    return $html . '</div>';
}
