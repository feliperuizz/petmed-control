<?php
require __DIR__ . '/../src/bootstrap.php';
require_login();
$count = (int) q('SELECT COUNT(*) FROM push_subscriptions WHERE active = 1')->fetchColumn();
page_header('Notificações', 'configuracoes');
?>
<h1 class="h4 fw-bold mb-3"><i class="bi bi-bell text-primary"></i> Notificações e instalação</h1>

<?php if (!push_configured()): ?>
  <div class="alert alert-danger"><b>Servidor sem chaves VAPID.</b> Rode <code>php bin/generate_vapid.php</code> e coloque as chaves no <code>.env</code>.</div>
<?php endif; ?>

<div class="row g-3">
  <div class="col-lg-6">
    <div class="card section-card mb-3">
      <div class="card-header"><i class="bi bi-phone"></i> Este aparelho</div>
      <div class="card-body">
        <ul class="list-unstyled check-list mb-3" id="supportList">
          <li data-check="https"><i class="bi"></i> Conexão segura (HTTPS)</li>
          <li data-check="sw"><i class="bi"></i> Service Worker</li>
          <li data-check="push"><i class="bi"></i> Suporte a notificações push</li>
          <li data-check="perm"><i class="bi"></i> Permissão concedida</li>
          <li data-check="sub"><i class="bi"></i> Inscrito para receber lembretes</li>
        </ul>
        <div id="iosHint" class="alert alert-info d-none">
          <b><i class="bi bi-apple"></i> iPhone / iPad (iOS 16.4 ou mais novo)</b>
          <ol class="mb-0 mt-2 ps-3">
            <li>Abra este site no <b>Safari</b>.</li>
            <li>Toque em <i class="bi bi-box-arrow-up"></i> <b>Compartilhar</b>.</li>
            <li>Escolha <b>Adicionar à Tela de Início</b> → <b>Adicionar</b>.</li>
            <li>Abra o <b>PetMed</b> pelo ícone novo na tela inicial.</li>
            <li>Volte aqui e toque em <b>Ativar notificações</b> → <b>Permitir</b>.</li>
          </ol>
        </div>
        <div id="unsupportedHint" class="alert alert-warning d-none">
          Este navegador não suporta notificações push. Use Chrome, Edge ou Firefox (computador/Android) ou o Safari com o app instalado (iPhone).
          Você ainda pode acompanhar as doses pelo painel.
        </div>
        <div id="deniedHint" class="alert alert-danger d-none">
          As notificações foram <b>bloqueadas</b> neste navegador. Toque no cadeado ao lado do endereço → Permissões → Notificações → <b>Permitir</b>. Depois recarregue a página.
        </div>
        <label class="form-label small">Nome deste aparelho</label>
        <input class="form-control mb-3" id="deviceName" placeholder="Ex.: Celular do Felipe">
        <div class="d-grid gap-2">
          <button class="btn btn-primary btn-lg" id="btnEnable"><i class="bi bi-bell-fill"></i> Ativar notificações</button>
          <button class="btn btn-outline-primary" id="btnTestMe" disabled><i class="bi bi-send"></i> Enviar teste para este aparelho</button>
          <button class="btn btn-link text-danger d-none" id="btnDisable">Desativar neste aparelho</button>
        </div>
      </div>
    </div>
  </div>

  <div class="col-lg-6">
    <div class="card section-card mb-3">
      <div class="card-header"><i class="bi bi-broadcast"></i> Teste geral</div>
      <div class="card-body">
        <p class="mb-2"><b><?= $count ?></b> aparelho(s) ativo(s) recebem os lembretes.</p>
        <button class="btn btn-outline-primary" id="btnTestAll" <?= $count ? '' : 'disabled' ?>><i class="bi bi-send-check"></i> Enviar teste para todos</button>
        <a href="configuracoes.php?tab=dispositivos" class="btn btn-link">Gerenciar aparelhos</a>
        <div id="testResult" class="mt-3"></div>
      </div>
    </div>

    <div class="card section-card mb-3" id="installCard">
      <div class="card-header"><i class="bi bi-download"></i> Instalar como aplicativo</div>
      <div class="card-body">
        <p class="small text-body-secondary">Instalado, o PetMed abre em tela cheia, com ícone próprio, como um app.</p>
        <button class="btn btn-success d-none" id="btnInstall"><i class="bi bi-plus-square"></i> Instalar o PetMed</button>
        <div id="installedMsg" class="text-success d-none"><i class="bi bi-check-circle-fill"></i> Já está rodando como aplicativo.</div>
        <ul class="small mb-0 mt-2" id="installHowto">
          <li><b>Android (Chrome):</b> menu ⋮ → <b>Instalar app</b> / Adicionar à tela inicial.</li>
          <li><b>Computador (Chrome/Edge):</b> ícone <i class="bi bi-display"></i>⬇ na barra de endereço → Instalar.</li>
          <li><b>iPhone (Safari):</b> Compartilhar → Adicionar à Tela de Início.</li>
        </ul>
      </div>
    </div>

    <div class="alert alert-light border small">
      <b>Importante:</b> o push depende de internet, da permissão concedida e do suporte do navegador. Com o celular em modo
      economia de bateria extrema ou o navegador “forçado a parar”, os avisos podem atrasar. Os lembretes de 5 e 15 minutos e o alerta de atraso existem por isso.
    </div>
  </div>
</div>
<?php page_footer('configuracoes');
