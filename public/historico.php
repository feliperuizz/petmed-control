<?php
require __DIR__ . '/../src/bootstrap.php';
require_login();

$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-d', strtotime('-30 days'));
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : date('Y-m-d');
$medId = (int) ($_GET['med'] ?? 0);
$status = $_GET['status'] ?? '';

$where = ['d.scheduled_at BETWEEN ? AND ?', '(d.status <> "pending" OR d.scheduled_at <= NOW())'];
$params = ["$from 00:00:00", "$to 23:59:59"];
if ($medId) {
    $where[] = 'd.medication_id = ?';
    $params[] = $medId;
}
switch ($status) {
    case 'done':    $where[] = "d.status = 'administered'"; break;
    case 'skipped': $where[] = "d.status = 'skipped'"; break;
    case 'late':    $where[] = "d.status IN ('pending','postponed')"; break;
}
$sql = "SELECT d.*, m.name, m.dosage, m.unit, m.photo, m.admin_type, u.name AS user_name, p.name AS pet_name, p.photo AS pet_photo
          FROM doses d JOIN medications m ON m.id = d.medication_id JOIN pets p ON p.id = m.pet_id
          LEFT JOIN users u ON u.id = d.confirmed_by
         WHERE " . implode(' AND ', $where) . pet_where($params) . ' ORDER BY d.scheduled_at DESC LIMIT 1000';
$rows = q($sql, $params)->fetchAll();

if (isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="historico-petmed-' . $from . '-a-' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Pet', 'Medicamento', 'Dosagem', 'Programado', 'Administrado em', 'Situação', 'Atraso (min)', 'Observações', 'Registrado por'], ';');
    foreach ($rows as $r) {
        $delay = $r['administered_at'] ? (int) round((strtotime($r['administered_at']) - strtotime($r['scheduled_at'])) / 60) : '';
        fputcsv($out, [$r['pet_name'], $r['name'], dosage_text($r), fmt_datetime($r['scheduled_at']), fmt_datetime($r['administered_at']),
            STATE_INFO[dose_state($r)][0], $delay, $r['notes'], $r['user_name']], ';');
    }
    exit;
}

$summary = ['done' => 0, 'skipped' => 0, 'late' => 0, 'onTime' => 0];
foreach ($rows as $r) {
    $st = dose_state($r);
    if ($st === 'done') {
        $summary['done']++;
        if (abs(strtotime($r['administered_at']) - strtotime($r['scheduled_at'])) <= 30 * 60) $summary['onTime']++;
    } elseif ($st === 'skipped') {
        $summary['skipped']++;
    } elseif (in_array($st, ['late', 'due', 'snoozed'], true)) {
        $summary['late']++;
    }
}
$total = $summary['done'] + $summary['skipped'] + $summary['late'];
$adherence = $total ? round(100 * $summary['done'] / $total) : null;
$mp = [];
$meds = q('SELECT m.id, m.name FROM medications m WHERE 1=1' . pet_where($mp) . ' ORDER BY m.name', $mp)->fetchAll();

page_header('Histórico', 'historico');
?>
<h1 class="h4 fw-bold mb-3"><i class="bi bi-clock-history text-primary"></i> Histórico</h1>
<?= pet_filter_bar(['from' => $from, 'to' => $to, 'status' => $status]) ?>

<form class="card section-card mb-3" method="get">
  <div class="card-body row g-2 align-items-end">
    <div class="col-6 col-md-3"><label class="form-label small">De</label><input type="date" name="from" class="form-control" value="<?= e($from) ?>"></div>
    <div class="col-6 col-md-3"><label class="form-label small">Até</label><input type="date" name="to" class="form-control" value="<?= e($to) ?>"></div>
    <div class="col-6 col-md-2"><label class="form-label small">Remédio</label>
      <select name="med" class="form-select"><option value="0">Todos</option>
        <?php foreach ($meds as $m): ?><option value="<?= (int) $m['id'] ?>" <?= $medId === (int) $m['id'] ? 'selected' : '' ?>><?= e($m['name']) ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-6 col-md-2"><label class="form-label small">Situação</label>
      <select name="status" class="form-select">
        <?php foreach (['' => 'Todas', 'done' => 'Administradas', 'late' => 'Atrasadas / sem confirmação', 'skipped' => 'Não administradas'] as $k => $l): ?>
          <option value="<?= $k ?>" <?= $status === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-12 col-md-2 d-flex gap-2"><button class="btn btn-primary flex-grow-1"><i class="bi bi-funnel"></i> Filtrar</button>
      <a class="btn btn-outline-secondary" title="Exportar CSV" href="?<?= e(http_build_query(['from' => $from, 'to' => $to, 'med' => $medId, 'status' => $status, 'csv' => 1])) ?>"><i class="bi bi-download"></i></a></div>
  </div>
</form>

<div class="row g-3 mb-3">
  <div class="col-6 col-md-3"><div class="stat-tile stat-success"><i class="bi bi-check2-circle"></i><div><b><?= $summary['done'] ?></b><span>administradas</span></div></div></div>
  <div class="col-6 col-md-3"><div class="stat-tile stat-danger"><i class="bi bi-exclamation-triangle"></i><div><b><?= $summary['late'] ?></b><span>sem confirmação</span></div></div></div>
  <div class="col-6 col-md-3"><div class="stat-tile stat-secondary"><i class="bi bi-x-circle"></i><div><b><?= $summary['skipped'] ?></b><span>não administradas</span></div></div></div>
  <div class="col-6 col-md-3"><div class="stat-tile stat-info"><i class="bi bi-graph-up"></i><div><b><?= $adherence === null ? '—' : $adherence . '%' ?></b><span>adesão · <?= $summary['onTime'] ?> no horário</span></div></div></div>
</div>

<div class="card section-card">
  <?php if (!$rows): ?>
    <div class="card-body text-body-secondary">Nenhum registro no período.</div>
  <?php else: ?>
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0 history-table">
        <thead><tr><th>Remédio</th><th>Programado</th><th>Administrado</th><th>Situação</th><th>Observações</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): $st = dose_state($r);
            $delay = $r['administered_at'] ? (int) round((strtotime($r['administered_at']) - strtotime($r['scheduled_at'])) / 60) : null; ?>
          <tr onclick="location.href='dose.php?id=<?= (int) $r['id'] ?>'" role="button">
            <td data-label="Remédio"><div class="d-flex align-items-center gap-2"><img src="<?= e(photo_url($r['photo'])) ?>" class="dose-thumb sm" alt=""><div><?= pet_tag($r) ?><div class="fw-semibold"><?= e($r['name']) ?></div><small class="text-body-secondary"><?= e(dosage_text($r)) ?></small></div></div></td>
            <td data-label="Programado"><?= fmt_datetime($r['scheduled_at']) ?></td>
            <td data-label="Administrado"><?= fmt_datetime($r['administered_at']) ?>
              <?php if ($delay !== null && abs($delay) > 5): ?><small class="<?= $delay > 30 ? 'text-danger' : 'text-body-secondary' ?>">(<?= $delay > 0 ? '+' : '' ?><?= $delay ?> min)</small><?php endif; ?></td>
            <td data-label="Situação"><?= state_badge($st) ?><?php if ($r['user_name']): ?><div class="small text-body-secondary"><?= e($r['user_name']) ?></div><?php endif; ?></td>
            <td data-label="Obs." class="small"><?= e($r['notes']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>
<?php page_footer('historico');
