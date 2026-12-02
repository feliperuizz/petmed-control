<?php
require __DIR__ . '/../src/bootstrap.php';
require_login();

$ym = preg_match('/^\d{4}-\d{2}$/', $_GET['m'] ?? '') ? $_GET['m'] : date('Y-m');
$first = new DateTimeImmutable("$ym-01");
$last = $first->modify('last day of this month')->setTime(23, 59, 59);
$medId = (int) ($_GET['med'] ?? 0);
$selDay = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['d'] ?? '') ? $_GET['d'] : (date('Y-m') === $ym ? date('Y-m-d') : null);

// Doses já registradas/geradas no banco
$sql = DOSE_SELECT . ' WHERE d.scheduled_at BETWEEN ? AND ?';
$params = [$first->format('Y-m-d 00:00:00'), $last->format('Y-m-d H:i:s')];
if ($medId) { $sql .= ' AND d.medication_id = ?'; $params[] = $medId; }
$sql .= pet_where($params);
$items = [];
$seen = [];
foreach (q($sql . ' ORDER BY d.scheduled_at', $params)->fetchAll() as $d) {
    $items[substr($d['scheduled_at'], 0, 10)][] = $d + ['state' => dose_state($d)];
    $seen[$d['medication_id'] . '|' . $d['scheduled_at']] = true;
}

// Projeção dos dias futuros além do que já foi gerado (para planejar o tratamento)
$fromProj = max(now(), $first);
if ($fromProj <= $last) {
    $mp = [];
    $mq = "SELECT m.*, pt.name AS pet_name, pt.photo AS pet_photo FROM medications m JOIN pets pt ON pt.id = m.pet_id
            WHERE m.status = 'active'" . ($medId ? ' AND m.id = ' . $medId : '') . pet_where($mp);
    foreach (q($mq, $mp)->fetchAll() as $m) {
        foreach (med_occurrences($m, med_times((int) $m['id']), $fromProj, $last) as $dt) {
            if (isset($seen[$m['id'] . '|' . $dt])) continue;
            $items[substr($dt, 0, 10)][] = ['id' => 0, 'scheduled_at' => $dt, 'name' => $m['name'], 'dosage' => $m['dosage'], 'unit' => $m['unit'],
                'photo' => $m['photo'], 'status' => 'pending', 'administered_at' => null, 'state' => 'upcoming',
                'pet_name' => $m['pet_name'], 'pet_photo' => $m['pet_photo']];
        }
    }
    foreach ($items as &$list) usort($list, fn($a, $b) => strcmp($a['scheduled_at'], $b['scheduled_at']));
    unset($list);
}

$mp = [];
$meds = q('SELECT m.id, m.name FROM medications m WHERE 1=1' . pet_where($mp) . ' ORDER BY m.name', $mp)->fetchAll();
$prev = $first->modify('-1 month')->format('Y-m');
$next = $first->modify('+1 month')->format('Y-m');
$qs = fn(array $extra) => '?' . http_build_query(array_merge(['m' => $ym, 'med' => $medId ?: null], $extra));

page_header('Calendário', 'calendario');
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <h1 class="h4 fw-bold mb-0"><i class="bi bi-calendar3 text-primary"></i> Calendário</h1>
  <form method="get" class="d-flex gap-2"><input type="hidden" name="m" value="<?= e($ym) ?>">
    <select name="med" class="form-select form-select-sm" onchange="this.form.submit()"><option value="0">Todos os remédios</option>
      <?php foreach ($meds as $m): ?><option value="<?= (int) $m['id'] ?>" <?= $medId === (int) $m['id'] ? 'selected' : '' ?>><?= e($m['name']) ?></option><?php endforeach; ?>
    </select></form>
</div>
<?= pet_filter_bar(['m' => $ym]) ?>

<div class="card section-card mb-3">
  <div class="card-header d-flex justify-content-between align-items-center">
    <a href="<?= e($qs(['m' => $prev, 'd' => null])) ?>" class="btn btn-sm btn-light"><i class="bi bi-chevron-left"></i></a>
    <b><?= MONTHS[(int) $first->format('n')] ?> <?= $first->format('Y') ?></b>
    <a href="<?= e($qs(['m' => $next, 'd' => null])) ?>" class="btn btn-sm btn-light"><i class="bi bi-chevron-right"></i></a>
  </div>
  <div class="card-body p-2">
    <div class="cal-grid cal-head"><?php foreach (WEEKDAYS_SHORT as $w): ?><div><?= $w ?></div><?php endforeach; ?></div>
    <div class="cal-grid">
      <?php for ($i = 0; $i < (int) $first->format('w'); $i++): ?><div class="cal-cell empty"></div><?php endfor; ?>
      <?php for ($day = $first; $day <= $last; $day = $day->modify('+1 day')):
          $key = $day->format('Y-m-d');
          $list = $items[$key] ?? [];
          $c = array_count_values(array_column($list, 'state'));
          $classes = ['cal-cell'];
          if ($key === date('Y-m-d')) $classes[] = 'today';
          if ($key === $selDay) $classes[] = 'selected';
          if (!empty($c['late']) || !empty($c['skipped'])) $classes[] = 'has-problem';
          elseif ($list && count($list) === ($c['done'] ?? 0)) $classes[] = 'all-done'; ?>
        <a href="<?= e($qs(['d' => $key])) ?>" class="<?= implode(' ', $classes) ?>">
          <span class="cal-num"><?= $day->format('j') ?></span>
          <span class="cal-dots">
            <?php foreach (['done' => 'success', 'late' => 'danger', 'due' => 'warning', 'snoozed' => 'purple', 'skipped' => 'secondary', 'upcoming' => 'info'] as $st => $color):
                if (!empty($c[$st])): ?><span class="dot bg-<?= $color ?>" title="<?= STATE_INFO[$st][0] ?>"><?= $c[$st] > 1 ? $c[$st] : '' ?></span><?php endif; endforeach; ?>
          </span>
        </a>
      <?php endfor; ?>
    </div>
    <div class="d-flex flex-wrap gap-3 small text-body-secondary mt-2 px-1">
      <?php foreach (['done', 'late', 'skipped', 'snoozed', 'upcoming'] as $st): ?><span><span class="dot bg-<?= STATE_INFO[$st][1] ?>"></span> <?= STATE_INFO[$st][0] ?></span><?php endforeach; ?>
    </div>
  </div>
</div>

<?php if ($selDay): $list = $items[$selDay] ?? []; ?>
  <div class="card section-card">
    <div class="card-header"><i class="bi bi-calendar-day"></i> <?= date('d/m/Y', strtotime($selDay)) ?> <span class="text-body-secondary">(<?= WEEKDAYS_SHORT[(int) date('w', strtotime($selDay))] ?>)</span></div>
    <div class="list-group list-group-flush">
      <?php if (!$list): ?><div class="list-group-item text-body-secondary">Nenhuma dose neste dia.</div><?php endif; ?>
      <?php foreach ($list as $d): ?>
        <<?= $d['id'] ? 'a href="dose.php?id=' . (int) $d['id'] . '"' : 'div' ?> class="list-group-item <?= $d['id'] ? 'list-group-item-action' : '' ?> d-flex align-items-center gap-2">
          <span class="fw-bold" style="width:3.2rem"><?= fmt_time($d['scheduled_at']) ?></span>
          <img src="<?= e(photo_url($d['photo'])) ?>" class="dose-thumb sm" alt="">
          <span class="flex-grow-1"><?= pet_tag($d) ?><?= e($d['name']) ?> <small class="text-body-secondary"><?= e(dosage_text($d)) ?></small></span>
          <?= state_badge($d['state']) ?>
        </<?= $d['id'] ? 'a' : 'div' ?>>
      <?php endforeach; ?>
    </div>
  </div>
<?php endif; ?>
<?php page_footer('calendario');
