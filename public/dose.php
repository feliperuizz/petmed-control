<?php
require __DIR__ . '/../src/bootstrap.php';
$user = require_login();

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$dose = q("SELECT d.*, m.name, m.dosage, m.unit, m.photo, m.admin_type, m.instructions, m.description, m.status AS med_status,
                   p.name AS pet_name, p.photo AS pet_photo
             FROM doses d JOIN medications m ON m.id = d.medication_id JOIN pets p ON p.id = m.pet_id WHERE d.id = ?", [$id])->fetch();
if (!$dose) {
    flash('Dose não encontrada.', 'danger');
    redirect('index.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        $r = apply_dose_action($id, (string) post('action'), (int) $user['id'], (string) post('notes'), post('administered_at') ?: null, (int) post('minutes') ?: null);
        flash($r['msg']);
    } catch (RuntimeException $ex) {
        flash($ex->getMessage(), 'danger');
    }
    redirect(post('action') === 'undo' ? 'dose.php?id=' . $id : 'index.php');
}

$state = dose_state($dose);
$events = q('SELECT stage, sent, push_ok, push_failed, created_at FROM notification_events WHERE dose_id = ? ORDER BY created_at', [$id])->fetchAll();
$stageLabels = ['pre' => 'Aviso antecipado', 'due' => 'Horário exato', 'r5' => 'Lembrete +5 min', 'r15' => 'Lembrete +15 min', 'late' => 'Alerta de atraso'];
$confirmedBy = $dose['confirmed_by'] ? q('SELECT name FROM users WHERE id = ?', [$dose['confirmed_by']])->fetchColumn() : null;

page_header($dose['name'], 'index');
?>
<div class="d-flex align-items-center gap-2 mb-3">
  <a href="index.php" class="btn btn-sm btn-light"><i class="bi bi-arrow-left"></i></a>
  <h1 class="h5 fw-bold mb-0">Confirmar dose</h1>
</div>

<div class="row g-3">
  <div class="col-lg-6">
    <div class="card section-card overflow-hidden">
      <div class="dose-hero" style="background-image:url('<?= e(photo_url($dose['photo'])) ?>')"></div>
      <div class="card-body">
        <div class="d-flex justify-content-between align-items-start gap-2">
          <div><?= pet_tag($dose) ?><h2 class="h3 fw-bold mb-0"><?= e($dose['name']) ?></h2>
            <div class="text-body-secondary"><i class="bi <?= ADMIN_TYPES[$dose['admin_type']][1] ?>"></i> <?= e(ADMIN_TYPES[$dose['admin_type']][0]) ?></div></div>
          <?= state_badge($state) ?>
        </div>
        <div class="dose-facts mt-3">
          <div><span>Dosagem</span><b><?= e(dosage_text($dose)) ?></b></div>
          <div><span>Programado</span><b><?= e(fmt_day($dose['scheduled_at'])) ?> · <?= fmt_time($dose['scheduled_at']) ?></b></div>
          <?php if ($dose['administered_at']): ?><div><span>Administrado</span><b><?= fmt_datetime($dose['administered_at']) ?></b></div><?php endif; ?>
          <?php if ($dose['status'] === 'postponed' && $dose['snooze_until']): ?><div><span>Adiado até</span><b><?= fmt_time($dose['snooze_until']) ?></b></div><?php endif; ?>
        </div>
        <?php if ($dose['instructions']): ?>
          <div class="alert alert-info mt-3 mb-0"><i class="bi bi-info-circle-fill"></i> <b>Orientação:</b> <?= nl2br(e($dose['instructions'])) ?></div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="col-lg-6">
    <?php if (in_array($dose['status'], ['pending', 'postponed'], true)): ?>
      <form method="post" class="card section-card">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= $id ?>">
        <div class="card-header"><i class="bi bi-clipboard-check"></i> Registrar</div>
        <div class="card-body">
          <label class="form-label">Horário real da administração</label>
          <input type="datetime-local" class="form-control mb-3" name="administered_at" value="<?= date('Y-m-d\TH:i') ?>" max="<?= date('Y-m-d\TH:i', time() + 300) ?>">
          <label class="form-label">Observações <small class="text-body-secondary">(opcional)</small></label>
          <textarea class="form-control mb-3" name="notes" rows="2" maxlength="500" placeholder="Ex.: comeu bem, aceitou o comprimido no petisco"><?= e($dose['notes']) ?></textarea>
          <div class="d-grid gap-2">
            <button name="action" value="done" class="btn btn-success btn-lg"><i class="bi bi-check-circle-fill"></i> Administrado</button>
            <div class="input-group">
              <select name="minutes" class="form-select" style="max-width:130px">
                <?php foreach ([5, 10, 15, 30, 60] as $mn): ?><option value="<?= $mn ?>" <?= (int) setting('postpone_minutes') === $mn ? 'selected' : '' ?>><?= $mn ?> min</option><?php endforeach; ?>
              </select>
              <button name="action" value="snooze" class="btn btn-outline-secondary flex-grow-1"><i class="bi bi-alarm"></i> Adiar</button>
            </div>
            <button name="action" value="skip" class="btn btn-outline-danger" onclick="return confirm('Registrar que esta dose NÃO foi administrada?')"><i class="bi bi-x-circle"></i> Não administrado</button>
          </div>
        </div>
      </form>
    <?php else: ?>
      <div class="card section-card"><div class="card-body">
        <p class="mb-1"><?= state_badge($state) ?></p>
        <?php if ($confirmedBy): ?><p class="small text-body-secondary mb-1">Registrado por <?= e($confirmedBy) ?></p><?php endif; ?>
        <?php if ($dose['notes']): ?><p class="mb-2"><i class="bi bi-chat-left-text"></i> <?= e($dose['notes']) ?></p><?php endif; ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>">
          <button name="action" value="undo" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-counterclockwise"></i> Desfazer registro</button></form>
      </div></div>
    <?php endif; ?>

    <div class="card section-card mt-3"><div class="card-header"><i class="bi bi-bell"></i> Notificações desta dose</div>
      <ul class="list-group list-group-flush small">
        <?php if (!$events): ?><li class="list-group-item text-body-secondary">Nenhuma enviada ainda.</li><?php endif; ?>
        <?php foreach ($events as $ev): ?>
          <li class="list-group-item d-flex justify-content-between">
            <span><?= e($stageLabels[$ev['stage']] ?? (str_starts_with($ev['stage'], 'snooze') ? 'Após adiamento' : $ev['stage'])) ?></span>
            <span class="text-body-secondary"><?= fmt_time($ev['created_at']) ?> · <?= $ev['sent'] ? $ev['push_ok'] . ' entregue(s)' : 'pulada' ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
  </div>
</div>
<?php page_footer('index');
