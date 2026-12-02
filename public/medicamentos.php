<?php
require __DIR__ . '/../src/bootstrap.php';
require_login();

// Ações: pausar / reativar / finalizar / excluir
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int) post('id');
    $med = q('SELECT * FROM medications WHERE id = ?', [$id])->fetch();
    if ($med) {
        switch (post('action')) {
            case 'pause':
                q("UPDATE medications SET status = 'paused' WHERE id = ?", [$id]);
                regenerate_medication($id);
                flash("{$med['name']} pausado. Os lembretes futuros foram suspensos.");
                break;
            case 'activate':
                q("UPDATE medications SET status = 'active', end_date = IF(end_date < CURDATE(), NULL, end_date) WHERE id = ?", [$id]);
                regenerate_medication($id);
                flash("{$med['name']} reativado.");
                break;
            case 'finish':
                q("UPDATE medications SET status = 'finished' WHERE id = ?", [$id]);
                regenerate_medication($id);
                flash("Tratamento com {$med['name']} finalizado.");
                break;
            case 'delete':
                q('DELETE FROM medications WHERE id = ?', [$id]);
                delete_upload($med['photo']);
                flash("{$med['name']} excluído, junto com o histórico dele.", 'warning');
                break;
        }
    }
    redirect('medicamentos.php');
}

$p = [];
$pw = pet_where($p);
$meds = q('SELECT m.*, pt.name AS pet_name, pt.photo AS pet_photo FROM medications m JOIN pets pt ON pt.id = m.pet_id
            WHERE 1=1' . $pw . ' ORDER BY FIELD(m.status, "active", "paused", "finished"), m.name', $p)->fetchAll();
$nextByMed = [];
foreach (q("SELECT medication_id, MIN(scheduled_at) AS nxt FROM doses WHERE status = 'pending' AND scheduled_at > NOW() GROUP BY medication_id")->fetchAll() as $r) {
    $nextByMed[$r['medication_id']] = $r['nxt'];
}
$groups = ['active' => 'Em tratamento', 'paused' => 'Pausados', 'finished' => 'Finalizados'];

page_header('Remédios', 'medicamentos');
?>
<div class="d-flex align-items-center justify-content-between mb-3">
  <h1 class="h4 fw-bold mb-0"><i class="bi bi-capsule-pill text-primary"></i> Remédios</h1>
  <a href="medicamento.php" class="btn btn-primary"><i class="bi bi-plus-lg"></i> Novo</a>
</div>
<?= pet_filter_bar() ?>

<?php if (!$meds): ?>
  <div class="card section-card"><div class="card-body empty-state">
    <div class="fs-1">💊</div><p>Nenhum remédio cadastrado ainda.</p>
    <a href="medicamento.php" class="btn btn-primary"><i class="bi bi-plus-lg"></i> Cadastrar o primeiro</a>
  </div></div>
<?php endif; ?>

<?php foreach ($groups as $status => $label):
    $list = array_filter($meds, fn($m) => $m['status'] === $status);
    if (!$list) continue; ?>
  <h2 class="h6 text-uppercase text-body-secondary fw-bold mt-4 mb-2"><?= $label ?> <span class="badge text-bg-light"><?= count($list) ?></span></h2>
  <div class="row g-3">
    <?php foreach ($list as $m): [$typeLabel, $typeIcon] = ADMIN_TYPES[$m['admin_type']]; ?>
      <div class="col-md-6 col-xl-4">
        <div class="card med-card h-100 <?= $status !== 'active' ? 'opacity-75' : '' ?>">
          <div class="med-photo" style="background-image:url('<?= e(photo_url($m['photo'])) ?>')">
            <span class="badge text-bg-light"><i class="bi <?= $typeIcon ?>"></i> <?= e($typeLabel) ?></span>
          </div>
          <div class="card-body">
            <?= pet_tag($m) ?>
            <h3 class="h5 fw-bold mb-1"><?= e($m['name']) ?></h3>
            <div class="mb-2"><span class="badge bg-primary-subtle text-primary-emphasis fs-6"><?= e(dosage_text($m)) ?></span></div>
            <div class="small"><i class="bi bi-clock"></i> <?= e(schedule_text($m)) ?></div>
            <div class="small text-body-secondary"><i class="bi bi-calendar-range"></i> <?= fmt_date($m['start_date']) ?> <?= $m['end_date'] ? 'até ' . fmt_date($m['end_date']) : '· uso contínuo' ?></div>
            <?php if (isset($nextByMed[$m['id']])): ?>
              <div class="small mt-1 text-success"><i class="bi bi-alarm"></i> Próxima: <?= e(fmt_day($nextByMed[$m['id']])) ?> às <?= fmt_time($nextByMed[$m['id']]) ?></div>
            <?php endif; ?>
            <?php if ($m['instructions']): ?><div class="small mt-2 text-body-secondary fst-italic">“<?= e(mb_strimwidth($m['instructions'], 0, 110, '…')) ?>”</div><?php endif; ?>
          </div>
          <div class="card-footer bg-transparent d-flex gap-2 flex-wrap">
            <a href="medicamento.php?id=<?= (int) $m['id'] ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-pencil"></i> Editar</a>
            <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $m['id'] ?>">
              <?php if ($status === 'active'): ?>
                <button name="action" value="pause" class="btn btn-sm btn-outline-secondary"><i class="bi bi-pause"></i> Pausar</button>
                <button name="action" value="finish" class="btn btn-sm btn-outline-secondary" onclick="return confirm('Finalizar este tratamento?')"><i class="bi bi-flag"></i> Finalizar</button>
              <?php else: ?>
                <button name="action" value="activate" class="btn btn-sm btn-outline-success"><i class="bi bi-play"></i> Reativar</button>
              <?php endif; ?>
              <button name="action" value="delete" class="btn btn-sm btn-outline-danger" onclick="return confirm('Excluir o remédio e TODO o histórico dele? Para manter o histórico, use Finalizar.')"><i class="bi bi-trash"></i></button>
            </form>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endforeach; ?>
<?php page_footer('medicamentos');
