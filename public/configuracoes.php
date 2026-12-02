<?php
require __DIR__ . '/../src/bootstrap.php';
$user = require_login();

$tabs = [
    'pet'          => ['Pets', 'bi-heart'],
    'alertas'      => ['Alertas', 'bi-bell'],
    'dispositivos' => ['Dispositivos', 'bi-phone'],
    'alexa'        => ['Alexa', 'bi-speaker'],
    'conta'        => ['Conta', 'bi-person-lock'],
];
$tab = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'pet';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $form = (string) post('form');
    try {
        switch ($form) {
            case 'pet':
                $editing = pet_by_id((int) post('id'));
                $photo = $editing['photo'] ?? null;
                if ($new = upload_image('photo', 'pets')) {
                    delete_upload($photo);
                    $photo = $new;
                } elseif (post('remove_photo') === '1') {
                    delete_upload($photo);
                    $photo = null;
                }
                $name = mb_substr((string) post('name'), 0, 80);
                if ($name === '') throw new RuntimeException('Informe o nome do pet.');
                $weight = post('weight_kg') !== '' ? (float) str_replace(',', '.', (string) post('weight_kg')) : null;
                $vals = [$name, post('species') ?: 'Cachorro', post('breed') ?: null, post('birth_date') ?: null, $weight, $photo, post('notes') ?: null];
                if ($editing) {
                    q('UPDATE pets SET name=?, species=?, breed=?, birth_date=?, weight_kg=?, photo=?, notes=? WHERE id=?', [...$vals, $editing['id']]);
                    $petId = (int) $editing['id'];
                    flash("Dados de $name atualizados.");
                } else {
                    q('INSERT INTO pets (name, species, breed, birth_date, weight_kg, photo, notes) VALUES (?,?,?,?,?,?,?)', $vals);
                    $petId = (int) db()->lastInsertId();
                    flash("$name foi adicionado! Agora cadastre os remédios dele.");
                }
                redirect('configuracoes.php?tab=pet&pet_id=' . $petId);

            case 'pet_delete':
                $del = pet_by_id((int) post('id'));
                if (!$del) throw new RuntimeException('Pet não encontrado.');
                if (count(pets_all()) < 2) throw new RuntimeException('É preciso ter pelo menos um pet cadastrado.');
                foreach (q('SELECT photo FROM medications WHERE pet_id = ?', [$del['id']])->fetchAll(PDO::FETCH_COLUMN) as $ph) {
                    delete_upload($ph);
                }
                q('DELETE FROM pets WHERE id = ?', [$del['id']]); // remédios e doses saem junto (ON DELETE CASCADE)
                delete_upload($del['photo']);
                unset($_SESSION['pet_filter']);
                flash("{$del['name']} foi removido, junto com os remédios e o histórico dele.", 'warning');
                break;

            case 'alertas':
                foreach (['notifications_enabled', 'notify_exact', 'remind_5', 'remind_15', 'late_alert'] as $k) {
                    set_setting($k, post($k) === '1' ? '1' : '0');
                }
                set_setting('late_minutes', (string) max(20, min(720, (int) post('late_minutes'))));
                set_setting('advance_minutes', (string) max(0, min(120, (int) post('advance_minutes'))));
                set_setting('postpone_minutes', (string) max(1, min(240, (int) post('postpone_minutes'))));
                set_setting('overdue_minutes', (string) max(5, min(240, (int) post('overdue_minutes'))));
                flash('Preferências de alerta salvas.');
                break;

            case 'device_rename':
                q('UPDATE push_subscriptions SET device_name = ? WHERE id = ?', [mb_substr((string) post('device_name'), 0, 80), (int) post('id')]);
                flash('Nome do dispositivo atualizado.');
                break;
            case 'device_toggle':
                q('UPDATE push_subscriptions SET active = 1 - active WHERE id = ?', [(int) post('id')]);
                flash('Dispositivo atualizado.');
                break;
            case 'device_delete':
                q('DELETE FROM push_subscriptions WHERE id = ?', [(int) post('id')]);
                flash('Dispositivo removido.', 'warning');
                break;

            case 'alexa':
                $url = rtrim((string) post('ha_url'), '/');
                if ($url !== '' && !preg_match('#^https?://#i', $url)) throw new RuntimeException('A URL do Home Assistant deve começar com http:// ou https://');
                set_setting('ha_enabled', post('ha_enabled') === '1' ? '1' : '0');
                set_setting('ha_url', $url);
                set_setting('ha_mode', post('ha_mode') === 'notify_entity' ? 'notify_entity' : 'alexa_media');
                set_setting('ha_notify_service', preg_replace('/[^a-z0-9_]/', '', strtolower((string) post('ha_notify_service'))) ?: 'alexa_media');
                $devices = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) post('ha_devices')) ?: []),
                    fn($d) => preg_match('/^(media_player|notify)\.[a-z0-9_]+$/', $d))));
                set_setting('ha_devices', json_encode($devices));
                set_setting('ha_volume', post('ha_volume') === '' ? '' : (string) max(0, min(100, (int) post('ha_volume'))));
                $stages = array_values(array_intersect((array) ($_POST['ha_stages'] ?? []), ['pre', 'due', 'r5', 'r15', 'late', 'snooze']));
                set_setting('ha_stages', json_encode($stages));
                if (post('ha_token') !== '') set_setting('ha_token_enc', secret_encrypt((string) post('ha_token')));
                if (post('ha_token_clear') === '1') set_setting('ha_token_enc', '');
                flash('Integração com Home Assistant salva.');
                break;

            case 'account':
                $email = (string) post('email');
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('E-mail inválido.');
                q('UPDATE users SET name = ?, email = ? WHERE id = ?', [post('name') ?: $user['name'], mb_strtolower($email), $user['id']]);
                if (($_POST['new_password'] ?? '') !== '') {
                    $hash = q('SELECT password_hash FROM users WHERE id = ?', [$user['id']])->fetchColumn();
                    if (!password_verify((string) ($_POST['current_password'] ?? ''), $hash)) throw new RuntimeException('Senha atual incorreta.');
                    if (strlen($_POST['new_password']) < 8) throw new RuntimeException('A nova senha precisa de pelo menos 8 caracteres.');
                    q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($_POST['new_password'], PASSWORD_DEFAULT), $user['id']]);
                    session_regenerate_id(true);
                }
                flash('Conta atualizada.');
                break;
            case 'add_user':
                if (!filter_var(post('email'), FILTER_VALIDATE_EMAIL) || strlen($_POST['password'] ?? '') < 8 || post('name') === '') {
                    throw new RuntimeException('Preencha nome, e-mail válido e senha com 8+ caracteres.');
                }
                create_user((string) post('name'), (string) post('email'), (string) $_POST['password']);
                flash('Usuário adicionado. Ele pode entrar com o e-mail e a senha informados.');
                break;
            case 'del_user':
                if ((int) post('id') === (int) $user['id']) throw new RuntimeException('Você não pode remover a si mesmo.');
                q('DELETE FROM users WHERE id = ?', [(int) post('id')]);
                flash('Usuário removido.', 'warning');
                break;
            case 'backup':
                require ROOT . '/src/backup.php';
                $file = create_backup();
                header('Content-Type: application/gzip');
                header('Content-Disposition: attachment; filename="' . basename($file) . '"');
                header('Content-Length: ' . filesize($file));
                readfile($file);
                exit;
        }
    } catch (Throwable $ex) {
        if ($ex instanceof PDOException && str_contains($ex->getMessage(), 'Duplicate')) {
            flash('Esse e-mail já está em uso.', 'danger');
        } else {
            flash($ex->getMessage(), 'danger');
        }
    }
    redirect('configuracoes.php?tab=' . $tab);
}

$s = settings_all();
page_header('Ajustes', 'configuracoes');
?>
<h1 class="h4 fw-bold mb-3"><i class="bi bi-gear text-primary"></i> Ajustes</h1>
<ul class="nav nav-pills settings-tabs mb-3 flex-nowrap overflow-auto">
  <?php foreach ($tabs as $k => [$label, $icon]): ?>
    <li class="nav-item"><a class="nav-link text-nowrap <?= $tab === $k ? 'active' : '' ?>" href="?tab=<?= $k ?>"><i class="bi <?= $icon ?>"></i> <?= $label ?></a></li>
  <?php endforeach; ?>
</ul>

<?php if ($tab === 'pet'):
    $pets = pets_all();
    $petParam = $_GET['pet_id'] ?? '';
    $pet = $petParam === 'new' ? null : (pet_by_id((int) $petParam) ?? reset($pets) ?: null); ?>
<div class="pet-list mb-3">
  <?php foreach ($pets as $pid => $pp): ?>
    <a href="?tab=pet&pet_id=<?= $pid ?>" class="pet-card <?= $pet && (int) $pet['id'] === $pid ? 'active' : '' ?>">
      <img src="<?= e(pet_photo($pp)) ?>" alt=""><span class="text-truncate"><?= e($pp['name']) ?></span>
    </a>
  <?php endforeach; ?>
  <a href="?tab=pet&pet_id=new" class="pet-card add <?= !$pet ? 'active' : '' ?>"><span class="pet-add-icon"><i class="bi bi-plus-lg"></i></span><span>Adicionar pet</span></a>
</div>
<form method="post" enctype="multipart/form-data" class="card section-card"><div class="card-body">
  <?= csrf_field() ?><input type="hidden" name="form" value="pet"><input type="hidden" name="id" value="<?= (int) ($pet['id'] ?? 0) ?>">
  <h2 class="h5 fw-bold mb-3"><?= $pet ? 'Dados de ' . e($pet['name']) : 'Novo pet' ?></h2>
  <div class="row g-4">
    <div class="col-md-4 text-center">
      <img src="<?= e(pet_photo($pet)) ?>" class="pet-photo-lg mb-3" id="photoPreview" alt="">
      <input type="file" name="photo" id="photoInput" accept="image/*" class="form-control form-control-sm">
      <?php if (!empty($pet['photo'])): ?><div class="form-check mt-2 text-start"><input class="form-check-input" type="checkbox" name="remove_photo" value="1" id="rmp"><label for="rmp" class="form-check-label small">Remover foto</label></div><?php endif; ?>
    </div>
    <div class="col-md-8">
      <div class="row g-2">
        <div class="col-md-6"><label class="form-label">Nome *</label><input class="form-control" name="name" required maxlength="80" value="<?= e($pet['name'] ?? '') ?>"></div>
        <div class="col-md-6"><label class="form-label">Espécie</label><input class="form-control" name="species" value="<?= e($pet['species'] ?? 'Cachorro') ?>"></div>
        <div class="col-md-6"><label class="form-label">Raça</label><input class="form-control" name="breed" value="<?= e($pet['breed'] ?? '') ?>"></div>
        <div class="col-6 col-md-3"><label class="form-label">Nascimento</label><input type="date" class="form-control" name="birth_date" value="<?= e($pet['birth_date'] ?? '') ?>"></div>
        <div class="col-6 col-md-3"><label class="form-label">Peso (kg)</label><input class="form-control" name="weight_kg" inputmode="decimal" value="<?= e(isset($pet['weight_kg']) ? str_replace('.', ',', (string) (float) $pet['weight_kg']) : '') ?>"></div>
        <div class="col-12"><label class="form-label">Observações</label><textarea class="form-control" name="notes" rows="3" placeholder="Alergias, veterinário, telefone..."><?= e($pet['notes'] ?? '') ?></textarea></div>
      </div>
      <button class="btn btn-primary mt-3"><i class="bi bi-check-lg"></i> <?= $pet ? 'Salvar' : 'Adicionar pet' ?></button>
    </div>
  </div>
</div></form>
<?php if ($pet && count($pets) > 1): ?>
  <form method="post" class="mt-3 text-end" onsubmit="return confirm('Remover <?= e(addslashes($pet['name'])) ?>? Os remédios e todo o histórico dele também serão apagados.')">
    <?= csrf_field() ?><input type="hidden" name="form" value="pet_delete"><input type="hidden" name="id" value="<?= (int) $pet['id'] ?>">
    <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i> Remover <?= e($pet['name']) ?></button>
  </form>
<?php endif; ?>

<?php elseif ($tab === 'alertas'): ?>
<form method="post" class="card section-card"><div class="card-body">
  <?= csrf_field() ?><input type="hidden" name="form" value="alertas">
  <div class="form-check form-switch fs-5 mb-3">
    <input class="form-check-input" type="checkbox" role="switch" name="notifications_enabled" value="1" id="ne" <?= $s['notifications_enabled'] === '1' ? 'checked' : '' ?>>
    <label class="form-check-label fw-semibold" for="ne">Notificações ativadas</label>
  </div>
  <h6 class="fw-bold mt-2">Quando avisar</h6>
  <div class="list-group mb-3">
    <label class="list-group-item d-flex gap-3"><input class="form-check-input flex-shrink-0" type="checkbox" name="notify_exact" value="1" <?= $s['notify_exact'] === '1' ? 'checked' : '' ?>><span><b>No horário exato</b><br><small class="text-body-secondary">“🐶 HORA DO REMÉDIO!”</small></span></label>
    <label class="list-group-item d-flex gap-3"><input class="form-check-input flex-shrink-0" type="checkbox" name="remind_5" value="1" <?= $s['remind_5'] === '1' ? 'checked' : '' ?>><span><b>Lembrete após 5 minutos</b><br><small class="text-body-secondary">se ainda não foi confirmado</small></span></label>
    <label class="list-group-item d-flex gap-3"><input class="form-check-input flex-shrink-0" type="checkbox" name="remind_15" value="1" <?= $s['remind_15'] === '1' ? 'checked' : '' ?>><span><b>Segundo lembrete após 15 minutos</b><br><small class="text-body-secondary">se ainda não foi confirmado</small></span></label>
    <label class="list-group-item d-flex gap-3 align-items-center"><input class="form-check-input flex-shrink-0" type="checkbox" name="late_alert" value="1" <?= $s['late_alert'] === '1' ? 'checked' : '' ?>><span class="flex-grow-1"><b>Alerta de dose atrasada</b> após
      <select name="late_minutes" class="form-select form-select-sm d-inline-block w-auto">
        <?php foreach ([30, 45, 60, 90, 120, 180] as $m): ?><option value="<?= $m ?>" <?= (int) $s['late_minutes'] === $m ? 'selected' : '' ?>><?= $m ?> min</option><?php endforeach; ?>
      </select></span></label>
  </div>
  <div class="row g-3">
    <div class="col-md-4"><label class="form-label fw-semibold">Antecedência do aviso</label>
      <select name="advance_minutes" class="form-select">
        <?php foreach ([0 => 'Sem aviso antecipado', 5 => '5 min antes', 10 => '10 min antes', 15 => '15 min antes', 30 => '30 min antes', 60 => '1 hora antes'] as $m => $l): ?>
          <option value="<?= $m ?>" <?= (int) $s['advance_minutes'] === $m ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-md-4"><label class="form-label fw-semibold">Botão “Adiar” adia por</label>
      <select name="postpone_minutes" class="form-select">
        <?php foreach ([5, 10, 15, 30, 60] as $m): ?><option value="<?= $m ?>" <?= (int) $s['postpone_minutes'] === $m ? 'selected' : '' ?>><?= $m ?> minutos</option><?php endforeach; ?>
      </select></div>
    <div class="col-md-4"><label class="form-label fw-semibold">Considerar “atrasada” após</label>
      <select name="overdue_minutes" class="form-select">
        <?php foreach ([15, 30, 45, 60] as $m): ?><option value="<?= $m ?>" <?= (int) $s['overdue_minutes'] === $m ? 'selected' : '' ?>><?= $m ?> minutos</option><?php endforeach; ?>
      </select></div>
  </div>
  <button class="btn btn-primary mt-3"><i class="bi bi-check-lg"></i> Salvar</button>
  <a href="notificacoes.php" class="btn btn-outline-primary mt-3"><i class="bi bi-send"></i> Testar notificações</a>
</div></form>

<?php elseif ($tab === 'dispositivos'):
    $subs = q('SELECT s.*, u.name AS user_name FROM push_subscriptions s LEFT JOIN users u ON u.id = s.user_id ORDER BY s.created_at DESC')->fetchAll(); ?>
<div class="card section-card">
  <div class="card-header d-flex justify-content-between align-items-center"><span><i class="bi bi-phone"></i> Aparelhos que recebem os lembretes</span>
    <a href="notificacoes.php" class="btn btn-sm btn-primary"><i class="bi bi-plus-lg"></i> Este aparelho</a></div>
  <div class="list-group list-group-flush" id="deviceList">
    <?php if (!$subs): ?><div class="list-group-item text-body-secondary">Nenhum aparelho inscrito. Abra o sistema no celular/computador e ative as notificações.</div><?php endif; ?>
    <?php foreach ($subs as $sb):
        $ua = (string) $sb['user_agent'];
        $icon = preg_match('/iPhone|iPad/i', $ua) ? 'bi-apple' : (preg_match('/Android/i', $ua) ? 'bi-android2' : (preg_match('/Windows/i', $ua) ? 'bi-windows' : 'bi-laptop')); ?>
      <div class="list-group-item" data-endpoint-hash="<?= e($sb['endpoint_hash']) ?>">
        <div class="d-flex align-items-center gap-3">
          <i class="bi <?= $icon ?> fs-3 text-primary"></i>
          <div class="flex-grow-1 min-w-0">
            <form method="post" class="d-flex gap-2"><?= csrf_field() ?><input type="hidden" name="form" value="device_rename"><input type="hidden" name="id" value="<?= (int) $sb['id'] ?>">
              <input class="form-control form-control-sm fw-semibold" name="device_name" value="<?= e($sb['device_name']) ?>" style="max-width:240px"><button class="btn btn-sm btn-light" title="Renomear"><i class="bi bi-check"></i></button></form>
            <div class="small text-body-secondary">
              <?= $sb['active'] ? '<span class="text-success">● ativo</span>' : '<span class="text-secondary">● pausado</span>' ?>
              · inscrito <?= fmt_datetime($sb['created_at']) ?> · último envio OK: <?= fmt_datetime($sb['last_success_at']) ?>
              <?= $sb['failures'] ? '· <span class="text-danger">' . (int) $sb['failures'] . ' falha(s)</span>' : '' ?>
              <span class="this-device badge text-bg-primary d-none">este aparelho</span>
            </div>
          </div>
        </div>
        <div class="d-flex gap-2 mt-2 ms-5">
          <button class="btn btn-sm btn-outline-primary" data-test-sub="<?= (int) $sb['id'] ?>"><i class="bi bi-send"></i> Testar</button>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="form" value="device_toggle"><input type="hidden" name="id" value="<?= (int) $sb['id'] ?>"><button class="btn btn-sm btn-outline-secondary"><?= $sb['active'] ? '<i class="bi bi-pause"></i> Pausar' : '<i class="bi bi-play"></i> Ativar' ?></button></form>
          <form method="post" onsubmit="return confirm('Remover este aparelho?')"><?= csrf_field() ?><input type="hidden" name="form" value="device_delete"><input type="hidden" name="id" value="<?= (int) $sb['id'] ?>"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<?php elseif ($tab === 'alexa'):
    $ha = ha_config();
    $logs = q('SELECT * FROM ha_announcements ORDER BY created_at DESC LIMIT 20')->fetchAll();
    $stages = ['pre' => 'Aviso antecipado', 'due' => 'Horário exato', 'r5' => 'Lembrete +5 min', 'r15' => 'Lembrete +15 min', 'late' => 'Alerta de atraso', 'snooze' => 'Fim do adiamento']; ?>
<div class="row g-3">
  <div class="col-lg-7">
    <form method="post" class="card section-card"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="form" value="alexa">
      <div class="d-flex align-items-center gap-3 mb-3">
        <div class="display-6">🔊</div>
        <div><h5 class="fw-bold mb-0">Home Assistant + Alexa</h5><small class="text-body-secondary">Anúncio de voz nos Echo na hora do remédio. Opcional: o push funciona sem isso.</small></div>
      </div>
      <div class="form-check form-switch fs-5 mb-3"><input class="form-check-input" type="checkbox" role="switch" name="ha_enabled" value="1" id="hae" <?= $ha['enabled'] ? 'checked' : '' ?>><label class="form-check-label fw-semibold" for="hae">Anúncios ativados</label></div>

      <label class="form-label fw-semibold">URL do Home Assistant</label>
      <input class="form-control mb-1" name="ha_url" value="<?= e((string) setting('ha_url')) ?>" placeholder="https://sua-casa.duckdns.org:8123 ou https://xxxx.ui.nabu.casa" <?= env('HA_URL') ? 'disabled' : '' ?>>
      <div class="form-text mb-3"><?= env('HA_URL') ? 'Definida no .env (HA_URL).' : 'Precisa ser acessível pela internet (o servidor Oracle chama essa URL).' ?></div>

      <label class="form-label fw-semibold">Token de acesso (Long-Lived Access Token)</label>
      <?php if ($ha['token_source'] === 'env'): ?>
        <div class="alert alert-success py-2 small mb-3"><i class="bi bi-shield-lock"></i> Token definido na variável de ambiente <code>HA_TOKEN</code> (recomendado).</div>
      <?php else: ?>
        <input type="password" class="form-control mb-1" name="ha_token" autocomplete="off" placeholder="<?= $ha['token_source'] === 'db' ? '•••••••• (salvo, criptografado) — preencha só para trocar' : 'Cole o token aqui' ?>">
        <div class="form-text mb-3">Recomendado: coloque em <code>HA_TOKEN</code> no arquivo .env. Se colar aqui, ele é guardado criptografado com a APP_KEY.
          <?php if ($ha['token_source'] === 'db'): ?><label class="ms-2"><input type="checkbox" name="ha_token_clear" value="1"> apagar token salvo</label><?php endif; ?></div>
      <?php endif; ?>

      <div class="row g-2 mb-3">
        <div class="col-md-6"><label class="form-label fw-semibold">Integração</label>
          <select class="form-select" name="ha_mode" id="haMode">
            <option value="alexa_media" <?= $ha['mode'] === 'alexa_media' ? 'selected' : '' ?>>Alexa Media Player (HACS)</option>
            <option value="notify_entity" <?= $ha['mode'] === 'notify_entity' ? 'selected' : '' ?>>Alexa Devices (nativa do HA)</option>
          </select></div>
        <div class="col-md-6" id="haServiceBox"><label class="form-label fw-semibold">Serviço notify</label>
          <div class="input-group"><span class="input-group-text">notify.</span><input class="form-control" name="ha_notify_service" value="<?= e($ha['service']) ?>"></div></div>
      </div>

      <label class="form-label fw-semibold">Dispositivos Echo de destino</label>
      <textarea class="form-control font-monospace mb-1" name="ha_devices" id="haDevices" rows="3" placeholder="media_player.echo_sala&#10;media_player.echo_quarto"><?= e(implode("\n", $ha['devices'])) ?></textarea>
      <div class="form-text mb-2">Um por linha. Alexa Media Player: <code>media_player.*</code> · Alexa Devices: <code>notify.*_announce</code></div>
      <button type="button" class="btn btn-sm btn-outline-secondary mb-3" id="haList"><i class="bi bi-search"></i> Buscar dispositivos no Home Assistant</button>
      <div id="haDeviceList" class="mb-3"></div>

      <div class="row g-2 mb-3">
        <div class="col-md-4"><label class="form-label fw-semibold">Volume</label>
          <div class="input-group"><input type="number" class="form-control" name="ha_volume" min="0" max="100" value="<?= e((string) setting('ha_volume')) ?>" placeholder="manter"><span class="input-group-text">%</span></div></div>
        <div class="col-md-8"><label class="form-label fw-semibold">Anunciar em</label>
          <div class="d-flex flex-wrap gap-2">
            <?php foreach ($stages as $k => $l): ?>
              <input type="checkbox" class="btn-check" name="ha_stages[]" value="<?= $k ?>" id="hs_<?= $k ?>" <?= in_array($k, $ha['stages'], true) ? 'checked' : '' ?>>
              <label class="btn btn-sm btn-outline-primary" for="hs_<?= $k ?>"><?= $l ?></label>
            <?php endforeach; ?>
          </div></div>
      </div>
      <div class="d-flex flex-wrap gap-2">
        <button class="btn btn-primary"><i class="bi bi-check-lg"></i> Salvar</button>
        <button type="button" class="btn btn-outline-primary" id="haTest"><i class="bi bi-plug"></i> Testar conexão</button>
        <button type="button" class="btn btn-outline-primary" id="haAnnounce"><i class="bi bi-megaphone"></i> Testar anúncio de voz</button>
      </div>
      <div id="haResult" class="mt-3"></div>
    </div></form>
  </div>
  <div class="col-lg-5">
    <div class="card section-card"><div class="card-header"><i class="bi bi-journal-text"></i> Log de anúncios</div>
      <div class="list-group list-group-flush small">
        <?php if (!$logs): ?><div class="list-group-item text-body-secondary">Nenhum anúncio ainda.</div><?php endif; ?>
        <?php foreach ($logs as $lg): ?>
          <div class="list-group-item">
            <div class="d-flex justify-content-between"><span class="badge bg-<?= $lg['status'] === 'sent' ? 'success' : 'danger' ?>"><?= $lg['status'] === 'sent' ? 'enviado' : 'falhou' ?></span>
              <span class="text-body-secondary"><?= fmt_datetime($lg['updated_at']) ?><?= $lg['attempts'] > 1 ? ' · ' . (int) $lg['attempts'] . ' tentativas' : '' ?></span></div>
            <div class="mt-1">“<?= e($lg['message']) ?>”</div>
            <?php if ($lg['error']): ?><div class="text-danger"><?= e($lg['error']) ?></div><?php endif; ?>
            <?php if ($lg['status'] === 'failed'): ?><button class="btn btn-sm btn-outline-secondary mt-1" data-ha-retry="<?= (int) $lg['id'] ?>"><i class="bi bi-arrow-repeat"></i> Reenviar</button><?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="alert alert-light border small mt-3 mb-0"><b>Como funciona:</b> o cron do servidor chama a API REST do seu Home Assistant
      (<code>POST /api/services/notify/…</code>) e ele faz a Alexa falar. Se o HA estiver desligado, o push continua normal e a falha fica neste log.</div>
  </div>
</div>

<?php elseif ($tab === 'conta'):
    $users = q('SELECT id, name, email, last_login_at FROM users ORDER BY id')->fetchAll(); ?>
<div class="row g-3">
  <div class="col-lg-6">
    <form method="post" class="card section-card"><div class="card-header"><i class="bi bi-person"></i> Minha conta</div><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="form" value="account">
      <label class="form-label">Nome</label><input class="form-control mb-2" name="name" value="<?= e($user['name']) ?>">
      <label class="form-label">E-mail</label><input type="email" class="form-control mb-3" name="email" value="<?= e($user['email']) ?>" autocomplete="username">
      <h6 class="fw-bold">Trocar senha</h6>
      <input type="password" class="form-control mb-2" name="current_password" placeholder="Senha atual" autocomplete="current-password">
      <input type="password" class="form-control mb-3" name="new_password" placeholder="Nova senha (mín. 8)" minlength="8" autocomplete="new-password">
      <button class="btn btn-primary"><i class="bi bi-check-lg"></i> Salvar</button>
    </div></form>
    <form method="post" action="logout.php" class="mt-3"><?= csrf_field() ?><button class="btn btn-outline-danger w-100"><i class="bi bi-box-arrow-right"></i> Sair</button></form>
  </div>
  <div class="col-lg-6">
    <div class="card section-card mb-3"><div class="card-header"><i class="bi bi-people"></i> Quem pode acessar</div>
      <ul class="list-group list-group-flush">
        <?php foreach ($users as $u): ?>
          <li class="list-group-item d-flex justify-content-between align-items-center"><span><b><?= e($u['name']) ?></b><br><small class="text-body-secondary"><?= e($u['email']) ?> · último acesso <?= fmt_datetime($u['last_login_at']) ?></small></span>
            <?php if ((int) $u['id'] !== (int) $user['id']): ?><form method="post" onsubmit="return confirm('Remover acesso?')"><?= csrf_field() ?><input type="hidden" name="form" value="del_user"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form><?php endif; ?></li>
        <?php endforeach; ?>
      </ul>
      <form method="post" class="card-body border-top"><?= csrf_field() ?><input type="hidden" name="form" value="add_user">
        <div class="small fw-semibold mb-2">Adicionar pessoa da família</div>
        <div class="row g-2"><div class="col-6"><input class="form-control form-control-sm" name="name" placeholder="Nome" required></div><div class="col-6"><input type="email" class="form-control form-control-sm" name="email" placeholder="E-mail" required></div>
          <div class="col-8"><input type="password" class="form-control form-control-sm" name="password" placeholder="Senha (mín. 8)" minlength="8" required autocomplete="new-password"></div><div class="col-4"><button class="btn btn-sm btn-primary w-100">Adicionar</button></div></div>
      </form>
    </div>
    <form method="post" class="card section-card"><div class="card-body d-flex align-items-center gap-3">
      <?= csrf_field() ?><input type="hidden" name="form" value="backup">
      <i class="bi bi-database-down fs-2 text-primary"></i>
      <div class="flex-grow-1"><b>Backup do banco</b><br><small class="text-body-secondary">O servidor também faz backup automático todo dia às 03:00.</small></div>
      <button class="btn btn-outline-primary"><i class="bi bi-download"></i> Baixar</button>
    </div></form>
  </div>
</div>
<?php endif; ?>
<?php page_footer('configuracoes');
