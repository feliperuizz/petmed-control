<?php
require __DIR__ . '/../src/bootstrap.php';
require_login();

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$med = $id ? q('SELECT * FROM medications WHERE id = ?', [$id])->fetch() : null;
if ($id && !$med) {
    flash('Remédio não encontrado.', 'danger');
    redirect('medicamentos.php');
}

$errors = [];
$form = $med ?: [
    'name' => '', 'description' => '', 'dosage' => '', 'unit' => '', 'admin_type' => 'oral_comprimido',
    'instructions' => '', 'photo' => null, 'start_date' => date('Y-m-d'), 'end_date' => null,
    'frequency' => '1x', 'schedule_type' => 'times', 'interval_hours' => 8, 'interval_start' => '08:00',
    'weekdays' => 127, 'status' => 'active', 'pet_id' => (int) (pet()['id'] ?? 0),
];
$times = $med ? med_times($id) : ['08:00'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $form = array_merge($form, [
        'name'           => mb_substr((string) post('name'), 0, 120),
        'description'    => (string) post('description'),
        'dosage'         => mb_substr(str_replace(',', '.', (string) post('dosage')), 0, 30),
        'unit'           => mb_substr((string) post('unit'), 0, 30),
        'admin_type'     => (string) post('admin_type'),
        'instructions'   => (string) post('instructions'),
        'start_date'     => (string) post('start_date'),
        'end_date'       => post('end_date') ?: null,
        'frequency'      => (string) post('frequency'),
        'interval_hours' => (int) post('interval_hours'),
        'interval_start' => (string) post('interval_start'),
        'status'         => in_array(post('status'), ['active', 'paused', 'finished'], true) ? post('status') : 'active',
        'pet_id'         => (int) post('pet_id') ?: (int) $form['pet_id'],
    ]);
    $mask = 0;
    foreach ((array) ($_POST['weekdays'] ?? []) as $wd) {
        if (ctype_digit((string) $wd) && (int) $wd >= 0 && (int) $wd <= 6) {
            $mask |= 1 << (int) $wd;
        }
    }
    $form['weekdays'] = $mask;
    $times = [];
    foreach ((array) ($_POST['times'] ?? []) as $t) {
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $t)) {
            $times[] = $t;
        }
    }
    $times = array_values(array_unique($times));
    sort($times);

    if (!pet_by_id((int) $form['pet_id'])) $errors[] = 'Escolha para qual pet é o remédio.';
    if ($form['name'] === '') $errors[] = 'Informe o nome do remédio.';
    if ($form['dosage'] === '') $errors[] = 'Informe a dosagem.';
    if ($form['unit'] === '') $errors[] = 'Informe a unidade (ex.: gotas, comprimido, ml).';
    if (!isset(ADMIN_TYPES[$form['admin_type']])) $errors[] = 'Tipo de administração inválido.';
    if (!isset(FREQUENCIES[$form['frequency']])) $errors[] = 'Frequência inválida.';
    if (!DateTime::createFromFormat('Y-m-d', $form['start_date'])) $errors[] = 'Data de início inválida.';
    if ($form['end_date'] && (!DateTime::createFromFormat('Y-m-d', $form['end_date']) || $form['end_date'] < $form['start_date'])) {
        $errors[] = 'A data de término deve ser igual ou posterior ao início.';
    }
    if ($mask === 0) $errors[] = 'Escolha pelo menos um dia da semana.';
    $form['schedule_type'] = $form['frequency'] === 'interval' ? 'interval' : 'times';
    if ($form['schedule_type'] === 'interval') {
        if ($form['interval_hours'] < 1 || $form['interval_hours'] > 72) $errors[] = 'O intervalo deve ficar entre 1 e 72 horas.';
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d/', $form['interval_start'])) $errors[] = 'Informe o horário da primeira dose.';
        $times = [];
    } elseif (!$times) {
        $errors[] = 'Informe pelo menos um horário.';
    }

    $newPhoto = null;
    if (!$errors) {
        try {
            $newPhoto = upload_image('photo', 'meds');
        } catch (RuntimeException $ex) {
            $errors[] = $ex->getMessage();
        }
    }

    if (!$errors) {
        $photo = $form['photo'];
        if ($newPhoto) {
            delete_upload($photo);
            $photo = $newPhoto;
        } elseif (post('remove_photo') === '1') {
            delete_upload($photo);
            $photo = null;
        }
        $pdo = db();
        $pdo->beginTransaction();
        $params = [
            $form['name'], $form['description'] ?: null, $form['dosage'], $form['unit'], $form['admin_type'],
            $form['instructions'] ?: null, $photo, $form['start_date'], $form['end_date'], $form['frequency'],
            $form['schedule_type'],
            $form['schedule_type'] === 'interval' ? $form['interval_hours'] : null,
            $form['schedule_type'] === 'interval' ? $form['interval_start'] : null,
            $mask, $form['status'], (int) $form['pet_id'],
        ];
        if ($med) {
            q('UPDATE medications SET name=?, description=?, dosage=?, unit=?, admin_type=?, instructions=?, photo=?, start_date=?, end_date=?,
               frequency=?, schedule_type=?, interval_hours=?, interval_start=?, weekdays=?, status=?, pet_id=? WHERE id = ?', [...$params, $id]);
        } else {
            q('INSERT INTO medications (name, description, dosage, unit, admin_type, instructions, photo, start_date, end_date,
               frequency, schedule_type, interval_hours, interval_start, weekdays, status, pet_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', $params);
            $id = (int) $pdo->lastInsertId();
        }
        q('DELETE FROM medication_times WHERE medication_id = ?', [$id]);
        foreach ($times as $t) {
            q('INSERT INTO medication_times (medication_id, time_of_day) VALUES (?, ?)', [$id, $t . ':00']);
        }
        $pdo->commit();
        regenerate_medication($id);

        $next = q("SELECT scheduled_at FROM doses WHERE medication_id = ? AND status = 'pending' AND scheduled_at > NOW() ORDER BY scheduled_at LIMIT 1", [$id])->fetchColumn();
        flash($form['name'] . ' salvo.' . ($next ? ' Próxima dose: ' . fmt_day($next) . ' às ' . fmt_time($next) . '.' : ''));
        redirect('medicamentos.php');
    }
}

page_header($med ? 'Editar remédio' : 'Novo remédio', 'medicamentos');
$wdMask = (int) $form['weekdays'];
?>
<div class="d-flex align-items-center gap-2 mb-3">
  <a href="medicamentos.php" class="btn btn-sm btn-light"><i class="bi bi-arrow-left"></i></a>
  <h1 class="h4 fw-bold mb-0"><?= $med ? 'Editar ' . e($med['name']) : 'Novo remédio' ?></h1>
</div>
<?php foreach ($errors as $er): ?><div class="alert alert-danger py-2"><?= e($er) ?></div><?php endforeach; ?>

<form method="post" enctype="multipart/form-data" class="row g-3" id="medForm">
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= (int) $id ?>">

  <div class="col-lg-7">
    <div class="card section-card mb-3"><div class="card-header"><i class="bi bi-info-circle"></i> Dados do remédio</div><div class="card-body">
      <?php if (multi_pets()): ?>
        <label class="form-label">Para qual pet? *</label>
        <div class="d-flex flex-wrap gap-2 mb-3">
          <?php foreach (pets_all() as $pid => $pp): ?>
            <input type="radio" class="btn-check" name="pet_id" id="pet_<?= $pid ?>" value="<?= $pid ?>" <?= (int) $form['pet_id'] === $pid ? 'checked' : '' ?> required>
            <label class="btn btn-outline-primary pet-pick" for="pet_<?= $pid ?>"><img src="<?= e(pet_photo($pp)) ?>" alt=""> <?= e($pp['name']) ?></label>
          <?php endforeach; ?>
        </div>
      <?php else: ?>
        <input type="hidden" name="pet_id" value="<?= (int) $form['pet_id'] ?>">
      <?php endif; ?>
      <div class="mb-3">
        <label class="form-label">Nome do medicamento *</label>
        <input class="form-control form-control-lg" name="name" required maxlength="120" value="<?= e($form['name']) ?>" placeholder="Ex.: Colírio Tobramicina">
      </div>
      <div class="row g-2 mb-3">
        <div class="col-4"><label class="form-label">Dosagem *</label>
          <input class="form-control" name="dosage" required inputmode="decimal" value="<?= e(str_replace('.', ',', (string) $form['dosage'])) ?>" placeholder="2"></div>
        <div class="col-8"><label class="form-label">Unidade *</label>
          <input class="form-control" name="unit" required list="units" value="<?= e($form['unit']) ?>" placeholder="gotas">
          <datalist id="units"><option>gotas</option><option>comprimido</option><option>comprimidos</option><option>meio comprimido</option><option>ml</option><option>mg</option><option>aplicação</option><option>cápsula</option><option>unidade</option></datalist></div>
      </div>
      <label class="form-label">Tipo de administração</label>
      <div class="type-grid mb-3">
        <?php foreach (ADMIN_TYPES as $key => [$label, $icon]): ?>
          <input type="radio" class="btn-check" name="admin_type" id="t_<?= $key ?>" value="<?= $key ?>" <?= $form['admin_type'] === $key ? 'checked' : '' ?>>
          <label class="btn btn-outline-primary" for="t_<?= $key ?>"><i class="bi <?= $icon ?>"></i><span><?= $label ?></span></label>
        <?php endforeach; ?>
      </div>
      <div class="mb-3">
        <label class="form-label">Orientações de administração</label>
        <textarea class="form-control" name="instructions" rows="2" placeholder="Ex.: Aplicar no olho esquerdo. Dar junto com a comida."><?= e($form['instructions']) ?></textarea>
        <div class="form-text">Aparece na notificação e no anúncio da Alexa.</div>
      </div>
      <div>
        <label class="form-label">Descrição / observações</label>
        <textarea class="form-control" name="description" rows="2" placeholder="Para que serve, quem receitou..."><?= e($form['description']) ?></textarea>
      </div>
    </div></div>

    <div class="card section-card mb-3"><div class="card-header"><i class="bi bi-alarm"></i> Agendamento</div><div class="card-body">
      <label class="form-label">Frequência</label>
      <select class="form-select mb-3" name="frequency" id="frequency">
        <?php foreach (FREQUENCIES as $k => $label): ?>
          <option value="<?= $k ?>" <?= $form['frequency'] === $k ? 'selected' : '' ?>><?= $label ?></option>
        <?php endforeach; ?>
      </select>

      <div id="timesBox">
        <label class="form-label">Horários</label>
        <div id="timesList" class="d-flex flex-wrap gap-2 mb-2">
          <?php foreach ($times ?: ['08:00'] as $t): ?>
            <div class="input-group time-chip"><input type="time" class="form-control" name="times[]" value="<?= e($t) ?>" required>
              <button type="button" class="btn btn-outline-danger rm-time" title="Remover"><i class="bi bi-x"></i></button></div>
          <?php endforeach; ?>
        </div>
        <button type="button" class="btn btn-sm btn-outline-primary" id="addTime"><i class="bi bi-plus"></i> Adicionar horário</button>
      </div>

      <div id="intervalBox" class="row g-2">
        <div class="col-6"><label class="form-label">A cada (horas)</label>
          <input type="number" class="form-control" name="interval_hours" min="1" max="72" value="<?= (int) ($form['interval_hours'] ?: 8) ?>"></div>
        <div class="col-6"><label class="form-label">Primeira dose às</label>
          <input type="time" class="form-control" name="interval_start" value="<?= e(substr((string) ($form['interval_start'] ?: '08:00'), 0, 5)) ?>"></div>
      </div>

      <label class="form-label mt-3">Dias da semana</label>
      <div class="d-flex flex-wrap gap-1 mb-1" id="wdBox">
        <?php foreach (WEEKDAYS_SHORT as $i => $d): ?>
          <input type="checkbox" class="btn-check wd" name="weekdays[]" id="wd<?= $i ?>" value="<?= $i ?>" <?= $wdMask & (1 << $i) ? 'checked' : '' ?>>
          <label class="btn btn-outline-primary btn-sm wd-btn" for="wd<?= $i ?>"><?= $d ?></label>
        <?php endforeach; ?>
      </div>
      <div class="d-flex gap-2"><button type="button" class="btn btn-link btn-sm p-0" id="wdAll">todos os dias</button><span class="text-body-secondary small">·</span><button type="button" class="btn btn-link btn-sm p-0" id="wdWork">seg a sex</button></div>

      <div class="row g-2 mt-2">
        <div class="col-6"><label class="form-label">Início do tratamento *</label>
          <input type="date" class="form-control" name="start_date" required value="<?= e($form['start_date']) ?>"></div>
        <div class="col-6"><label class="form-label">Término <small class="text-body-secondary">(opcional)</small></label>
          <input type="date" class="form-control" name="end_date" value="<?= e((string) $form['end_date']) ?>"></div>
      </div>
      <div class="form-text"><i class="bi bi-globe-americas"></i> Horários no fuso de Brasília (America/Sao_Paulo).</div>
    </div></div>
  </div>

  <div class="col-lg-5">
    <div class="card section-card mb-3"><div class="card-header"><i class="bi bi-camera"></i> Foto do remédio ou embalagem</div><div class="card-body text-center">
      <img src="<?= e(photo_url($form['photo'])) ?>" id="photoPreview" class="photo-preview mb-3" alt="">
      <input type="file" class="form-control" name="photo" id="photoInput" accept="image/*">
      <?php if ($form['photo']): ?>
        <div class="form-check mt-2 text-start"><input class="form-check-input" type="checkbox" name="remove_photo" value="1" id="rmPhoto"><label class="form-check-label" for="rmPhoto">Remover foto atual</label></div>
      <?php endif; ?>
      <div class="form-text">JPG, PNG ou WEBP até 10 MB. A foto aparece nas notificações.</div>
    </div></div>

    <div class="card section-card mb-3"><div class="card-header"><i class="bi bi-toggle-on"></i> Status</div><div class="card-body">
      <div class="btn-group w-100" role="group">
        <?php foreach (['active' => ['Ativo', 'success'], 'paused' => ['Pausado', 'secondary'], 'finished' => ['Finalizado', 'dark']] as $k => [$label, $c]): ?>
          <input type="radio" class="btn-check" name="status" id="st_<?= $k ?>" value="<?= $k ?>" <?= $form['status'] === $k ? 'checked' : '' ?>>
          <label class="btn btn-outline-<?= $c ?>" for="st_<?= $k ?>"><?= $label ?></label>
        <?php endforeach; ?>
      </div>
      <div class="form-text">Só remédios ativos geram lembretes.</div>
    </div></div>

    <div class="d-grid gap-2 sticky-save">
      <button class="btn btn-primary btn-lg"><i class="bi bi-check-lg"></i> Salvar remédio</button>
      <a href="medicamentos.php" class="btn btn-light">Cancelar</a>
    </div>
  </div>
</form>
<?php page_footer('medicamentos');
