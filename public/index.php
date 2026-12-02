<?php
require __DIR__ . '/../src/bootstrap.php';
require_login();

$pet = pet();
$data = dashboard_data();
extract($data);

/** Conteúdo atualizável do painel (também devolvido via ?partial=1 para a atualização automática). */
function render_dashboard_body(array $data, ?array $pet): void
{
    extract($data);
    $nextDose = $next[0] ?? null;
    ?>
  <div class="row g-3 mb-3">
    <div class="col-6 col-lg-3"><div class="stat-tile stat-warning"><i class="bi bi-hourglass-split"></i><div><b><?= count($attention) ?></b><span>pendentes</span></div></div></div>
    <div class="col-6 col-lg-3"><div class="stat-tile stat-danger <?= $lateTotal ? 'pulse' : '' ?>"><i class="bi bi-exclamation-triangle"></i><div><b><?= $lateTotal ?></b><span>atrasadas</span></div></div></div>
    <div class="col-6 col-lg-3"><div class="stat-tile stat-success"><i class="bi bi-check2-circle"></i><div><b><?= $counts['done'] ?></b><span>dadas hoje</span></div></div></div>
    <div class="col-6 col-lg-3"><div class="stat-tile stat-info"><i class="bi bi-capsule"></i><div><b><?= $activeMeds ?></b><span>tratamentos ativos</span></div></div></div>
  </div>

  <div class="row g-3">
    <div class="col-lg-7">
      <?php if ($attention): ?>
        <section class="card section-card mb-3 border-warning-subtle">
          <div class="card-header"><i class="bi bi-bell-fill text-warning"></i> Precisa de atenção</div>
          <div class="card-body d-grid gap-2">
            <?php foreach ($attention as $d) echo render_dose_card($d); ?>
          </div>
        </section>
      <?php endif; ?>

      <section class="card section-card mb-3">
        <div class="card-header"><i class="bi bi-alarm"></i> Próxima administração</div>
        <div class="card-body">
          <?php if ($nextDose): ?>
            <div class="next-dose">
              <img src="<?= e(photo_url($nextDose['photo'])) ?>" alt="" class="next-thumb">
              <div class="flex-grow-1">
                <div class="next-time"><?= fmt_time($nextDose['scheduled_at']) ?> <small><?= e(fmt_day($nextDose['scheduled_at'])) ?></small></div>
                <?= pet_tag($nextDose) ?>
                <div class="fs-5 fw-semibold"><?= e($nextDose['name']) ?></div>
                <div class="text-body-secondary"><?= e(dosage_text($nextDose)) ?> · <span class="countdown" data-at="<?= e(date('c', strtotime($nextDose['scheduled_at']))) ?>"><?= e(fmt_relative($nextDose['scheduled_at'])) ?></span></div>
              </div>
            </div>
            <?php if (count($next) > 1): ?>
              <div class="mt-3 small text-body-secondary">Depois:</div>
              <ul class="list-unstyled mb-0 mt-1">
                <?php foreach (array_slice($next, 1) as $n): ?>
                  <li class="d-flex justify-content-between border-top py-2"><span><?= e($n['name']) ?><?= multi_pets() && !pet_filter() ? ' <span class="text-body-secondary">(' . e($n['pet_name']) . ')</span>' : '' ?> <span class="text-body-secondary">· <?= e(dosage_text($n)) ?></span></span><span class="fw-semibold"><?= e(fmt_day($n['scheduled_at'])) ?> <?= fmt_time($n['scheduled_at']) ?></span></li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
          <?php else: ?>
            <div class="empty-state"><div class="fs-1">🎉</div><p class="mb-2">Nenhuma dose programada.</p>
              <a href="medicamento.php" class="btn btn-primary btn-sm"><i class="bi bi-plus-lg"></i> Cadastrar remédio</a></div>
          <?php endif; ?>
        </div>
      </section>

      <section class="card section-card mb-3">
        <div class="card-header d-flex justify-content-between"><span><i class="bi bi-calendar-day"></i> Hoje</span><span class="small text-body-secondary"><?= date('d/m/Y') ?></span></div>
        <div class="card-body">
          <?php if (!$todayDoses): ?>
            <p class="text-body-secondary mb-0">Nenhuma dose para hoje.</p>
          <?php else: ?>
            <ol class="timeline">
              <?php foreach ($todayDoses as $d): $st = dose_state($d); ?>
                <li class="tl-<?= $st ?>">
                  <a href="dose.php?id=<?= (int) $d['id'] ?>" class="tl-item">
                    <span class="tl-time"><?= fmt_time($d['scheduled_at']) ?></span>
                    <span class="tl-name"><?= pet_tag($d) ?><?= e($d['name']) ?> <small class="text-body-secondary"><?= e(dosage_text($d)) ?></small></span>
                    <?= state_badge($st) ?>
                  </a>
                </li>
              <?php endforeach; ?>
            </ol>
          <?php endif; ?>
        </div>
      </section>
    </div>

    <div class="col-lg-5">
      <section class="card section-card mb-3">
        <div class="card-header d-flex justify-content-between"><span><i class="bi bi-clock-history"></i> Histórico recente</span><a href="historico.php" class="small">ver tudo</a></div>
        <div class="list-group list-group-flush">
          <?php if (!$recent): ?><div class="list-group-item text-body-secondary">Nada registrado ainda.</div><?php endif; ?>
          <?php foreach ($recent as $d): $st = dose_state($d); ?>
            <a href="dose.php?id=<?= (int) $d['id'] ?>" class="list-group-item list-group-item-action d-flex align-items-center gap-2">
              <img src="<?= e(photo_url($d['photo'])) ?>" class="dose-thumb sm" alt="">
              <div class="flex-grow-1 min-w-0"><div class="text-truncate"><?= e($d['name']) ?><?= multi_pets() ? ' <small class="text-body-secondary">· ' . e($d['pet_name']) . '</small>' : '' ?></div>
                <small class="text-body-secondary"><?= e(fmt_day($d['scheduled_at'])) ?> <?= fmt_time($d['scheduled_at']) ?><?= $d['administered_at'] ? ' · dado ' . fmt_time($d['administered_at']) : '' ?></small></div>
              <?= state_badge($st) ?>
            </a>
          <?php endforeach; ?>
        </div>
      </section>
    </div>
  </div>
<?php
}

if (isset($_GET['partial'])) {
    header('Cache-Control: no-store');
    render_dashboard_body($data, $pet);
    exit;
}

page_header('Início', 'index');
$allPets = multi_pets() && !pet_filter();
?>
<section class="pet-hero mb-3">
  <?php if ($allPets): ?>
    <div class="pet-stack">
      <?php foreach (array_slice(pets_all(), 0, 4) as $p): ?><img src="<?= e(pet_photo($p)) ?>" alt="<?= e($p['name']) ?>"><?php endforeach; ?>
    </div>
  <?php else: ?>
    <img src="<?= e(pet_photo($pet)) ?>" class="pet-photo" alt="Foto de <?= e($pet['name'] ?? 'pet') ?>">
  <?php endif; ?>
  <div class="flex-grow-1 min-w-0">
    <div class="small opacity-75"><?= date('H') < 12 ? 'Bom dia' : (date('H') < 18 ? 'Boa tarde' : 'Boa noite') ?>!</div>
    <?php if ($allPets): ?>
      <h1 class="h3 fw-bold mb-0">Seus pets</h1>
      <div class="small opacity-75 text-truncate"><?= e(implode(', ', array_column(pets_all(), 'name'))) ?></div>
    <?php else: ?>
      <h1 class="h3 fw-bold mb-0"><?= e($pet['name'] ?? 'Meu pet') ?></h1>
      <div class="small opacity-75"><?= e(implode(' · ', array_filter([$pet['breed'] ?? '', pet_age($pet['birth_date'] ?? null), !empty($pet['weight_kg']) ? str_replace('.', ',', (string) (float) $pet['weight_kg']) . ' kg' : '']))) ?></div>
    <?php endif; ?>
  </div>
  <a href="medicamento.php" class="btn btn-light fw-semibold d-none d-sm-inline-block"><i class="bi bi-plus-lg"></i> Remédio</a>
</section>
<?= pet_filter_bar() ?>

<div id="pushBanner" class="d-none">
  <div class="alert alert-warning d-flex align-items-center gap-2">
    <i class="bi bi-bell-slash fs-4"></i>
    <div class="flex-grow-1 small"><b>Notificações desativadas neste aparelho.</b> Ative para não esquecer nenhuma dose.</div>
    <a href="notificacoes.php" class="btn btn-sm btn-warning">Ativar</a>
  </div>
</div>

<div id="dashboard" data-refresh="index.php?partial=1">
  <?php render_dashboard_body($data, $pet); ?>
</div>

<a href="medicamento.php" class="fab d-sm-none" aria-label="Novo remédio"><i class="bi bi-plus-lg"></i></a>
<?php page_footer('index');
