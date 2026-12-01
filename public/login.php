<?php
require __DIR__ . '/../src/bootstrap.php';

if (!users_exist()) {
    redirect('setup.php');
}
if (current_user()) {
    redirect('index.php');
}

$error = '';
$return = safe_return((string) ($_GET['r'] ?? $_POST['r'] ?? ''));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (login_blocked()) {
        $error = 'Muitas tentativas. Aguarde 15 minutos e tente de novo.';
    } elseif (attempt_login((string) post('email'), (string) ($_POST['password'] ?? ''))) {
        redirect($return);
    } else {
        $error = 'E-mail ou senha incorretos.';
    }
}
$pet = pet();
page_header('Entrar', '', true);
?>
<div class="auth-wrap">
  <div class="auth-card card shadow-sm">
    <div class="card-body p-4">
      <div class="text-center mb-4">
        <img src="<?= e($pet && $pet['photo'] ? $pet['photo'] : 'assets/icons/icon-192.png') ?>" class="auth-logo" alt="">
        <h1 class="h4 fw-bold mt-3 mb-0">Pet Med Control</h1>
        <p class="text-body-secondary small">Remédios do <?= e($pet['name'] ?? 'seu pet') ?> na hora certa</p>
      </div>
      <?php if ($error): ?><div class="alert alert-danger py-2"><?= e($error) ?></div><?php endif; ?>
      <form method="post" autocomplete="on">
        <?= csrf_field() ?>
        <input type="hidden" name="r" value="<?= e($return) ?>">
        <div class="form-floating mb-2">
          <input type="email" class="form-control" id="email" name="email" placeholder="email" required autofocus value="<?= e(post('email')) ?>" autocomplete="username">
          <label for="email">E-mail</label>
        </div>
        <div class="form-floating mb-3">
          <input type="password" class="form-control" id="password" name="password" placeholder="senha" required autocomplete="current-password">
          <label for="password">Senha</label>
        </div>
        <button class="btn btn-primary btn-lg w-100">Entrar</button>
      </form>
    </div>
  </div>
</div>
<?php page_footer('', true);
