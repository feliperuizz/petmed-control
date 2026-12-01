<?php
/** Primeiro acesso: cria o usuário administrador e o perfil do pet. Some depois que existe um usuário. */
require __DIR__ . '/../src/bootstrap.php';

if (users_exist()) {
    redirect('login.php');
}

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $name = (string) post('name');
    $email = (string) post('email');
    $pass = (string) ($_POST['password'] ?? '');
    $petName = (string) post('pet_name');
    if ($name === '') $errors[] = 'Informe seu nome.';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'E-mail inválido.';
    if (strlen($pass) < 8) $errors[] = 'A senha precisa ter pelo menos 8 caracteres.';
    if ($pass !== ($_POST['password2'] ?? '')) $errors[] = 'As senhas não conferem.';
    if ($petName === '') $errors[] = 'Informe o nome do pet.';
    if (!$errors) {
        db()->beginTransaction();
        $uid = create_user($name, $email, $pass);
        q('INSERT INTO pets (name, species, breed) VALUES (?, ?, ?)', [$petName, 'Cachorro', post('breed') ?: null]);
        db()->commit();
        session_regenerate_id(true);
        $_SESSION['uid'] = $uid;
        flash('Tudo pronto! Agora cadastre o primeiro remédio e ative as notificações.');
        redirect('index.php');
    }
}
page_header('Configuração inicial', '', true);
?>
<div class="auth-wrap">
  <div class="auth-card card shadow-sm" style="max-width:480px">
    <div class="card-body p-4">
      <div class="text-center mb-3">
        <img src="assets/icons/icon-192.png" class="auth-logo" alt="">
        <h1 class="h4 fw-bold mt-3">Bem-vindo ao Pet Med Control</h1>
        <p class="text-body-secondary small">Crie seu acesso. Isso só aparece uma vez.</p>
      </div>
      <?php foreach ($errors as $er): ?><div class="alert alert-danger py-2"><?= e($er) ?></div><?php endforeach; ?>
      <form method="post">
        <?= csrf_field() ?>
        <h6 class="text-uppercase small fw-bold text-body-secondary">🐶 Seu pet</h6>
        <div class="row g-2 mb-3">
          <div class="col-7"><input class="form-control" name="pet_name" placeholder="Nome do cachorro" required value="<?= e(post('pet_name')) ?>"></div>
          <div class="col-5"><input class="form-control" name="breed" placeholder="Raça" value="<?= e(post('breed')) ?>"></div>
        </div>
        <h6 class="text-uppercase small fw-bold text-body-secondary">🔐 Seu acesso</h6>
        <input class="form-control mb-2" name="name" placeholder="Seu nome" required value="<?= e(post('name')) ?>">
        <input class="form-control mb-2" type="email" name="email" placeholder="E-mail" required value="<?= e(post('email')) ?>" autocomplete="username">
        <input class="form-control mb-2" type="password" name="password" placeholder="Senha (mín. 8 caracteres)" required minlength="8" autocomplete="new-password">
        <input class="form-control mb-3" type="password" name="password2" placeholder="Repita a senha" required autocomplete="new-password">
        <button class="btn btn-primary btn-lg w-100">Começar</button>
      </form>
    </div>
  </div>
</div>
<?php page_footer('', true);
