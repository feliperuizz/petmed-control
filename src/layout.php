<?php
declare(strict_types=1);

const NAV = [
    'index'        => ['Início', 'bi-house-heart'],
    'medicamentos' => ['Remédios', 'bi-capsule-pill'],
    'historico'    => ['Histórico', 'bi-clock-history'],
    'calendario'   => ['Calendário', 'bi-calendar3'],
    'configuracoes'=> ['Ajustes', 'bi-gear'],
];

function page_header(string $title, string $active = '', bool $bare = false): void
{
    $user = current_user();
    $pet = $user ? pet() : null;
    ?>
<!doctype html>
<html lang="pt-BR" data-bs-theme="light">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title><?= e($title) ?> · Pet Med Control</title>
  <meta name="theme-color" content="#0f766e">
  <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
  <meta name="vapid-key" content="<?= e((string) env('VAPID_PUBLIC_KEY', '')) ?>">
  <link rel="manifest" href="manifest.json">
  <link rel="icon" href="assets/icons/icon-192.png" type="image/png">
  <link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="default">
  <meta name="apple-mobile-web-app-title" content="PetMed">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
  <link href="assets/app.css?v=2" rel="stylesheet">
</head>
<body class="<?= $bare ? 'bare' : 'with-nav' ?>">
<?php if (!$bare && $user): ?>
  <nav class="navbar navbar-expand-md app-navbar sticky-top">
    <div class="container">
      <a class="navbar-brand d-flex align-items-center gap-2" href="index.php">
        <img src="<?= e($pet && $pet['photo'] && !(multi_pets() && !pet_filter()) ? $pet['photo'] : 'assets/icons/icon-192.png') ?>" class="brand-avatar" alt="">
        <span><strong>PetMed</strong> <span class="d-none d-sm-inline fw-normal opacity-75">Control</span></span>
      </a>
      <ul class="navbar-nav ms-auto d-none d-md-flex flex-row gap-1">
        <?php foreach (NAV as $key => [$label, $icon]): ?>
          <li class="nav-item"><a class="nav-link px-3 <?= $active === $key ? 'active' : '' ?>" href="<?= $key ?>.php"><i class="bi <?= $icon ?>"></i> <?= $label ?></a></li>
        <?php endforeach; ?>
      </ul>
      <a href="notificacoes.php" class="btn btn-sm btn-light ms-2 position-relative" id="bellBtn" title="Notificações">
        <i class="bi bi-bell"></i><span class="bell-dot d-none" id="bellDot"></span>
      </a>
    </div>
  </nav>
<?php endif; ?>
  <main class="container py-3 py-md-4">
    <?php foreach (take_flashes() as [$type, $msg]): ?>
      <div class="alert alert-<?= e($type) ?> alert-dismissible fade show" role="alert">
        <?= e($msg) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
      </div>
    <?php endforeach; ?>
<?php
}

function page_footer(string $active = '', bool $bare = false): void
{
    ?>
  </main>
<?php if (!$bare && current_user()): ?>
  <nav class="bottom-nav d-md-none">
    <?php foreach (NAV as $key => [$label, $icon]): ?>
      <a href="<?= $key ?>.php" class="<?= $active === $key ? 'active' : '' ?>"><i class="bi <?= $icon ?>"></i><span><?= $label ?></span></a>
    <?php endforeach; ?>
  </nav>

  <!-- Convite para ativar notificações (primeiro acesso) -->
  <div class="modal fade" id="pushModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
      <div class="modal-body text-center p-4">
        <div class="display-5 mb-2">🐶🔔</div>
        <h5 class="fw-bold">Ativar lembretes neste aparelho?</h5>
        <p class="text-body-secondary mb-3">Você recebe um aviso na hora de cada remédio, mesmo com o navegador fechado.</p>
        <div id="pushModalIos" class="alert alert-info small text-start d-none">
          <b>iPhone/iPad:</b> toque em <i class="bi bi-box-arrow-up"></i> <b>Compartilhar</b> → <b>Adicionar à Tela de Início</b>.
          Depois abra o PetMed pelo ícone e ative aqui.
        </div>
        <button class="btn btn-primary btn-lg w-100 mb-2" id="pushModalYes"><i class="bi bi-bell-fill"></i> Ativar notificações</button>
        <button class="btn btn-link text-body-secondary" data-bs-dismiss="modal" id="pushModalNo">Agora não</button>
      </div>
    </div></div>
  </div>
<?php endif; ?>
  <div class="toast-container position-fixed top-0 end-0 p-3" id="toastBox"></div>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script src="assets/app.js?v=2"></script>
</body>
</html>
<?php
}
