<?php
require __DIR__ . '/../src/bootstrap.php';
require_login();
$count = (int) q('SELECT COUNT(*) FROM push_subscriptions WHERE active = 1')->fetchColumn();

// Diagnóstico: o cron está rodando? Quais lembretes saíram por último?
$cronLast = setting('cron_last_run');
$cronAgo = $cronLast ? time() - strtotime($cronLast) : null;
$cronOk = $cronAgo !== null && $cronAgo < 180;
$cronError = setting('cron_last_error');
$lastEvents = q("SELECT e.stage, e.sent, e.push_ok, e.push_failed, e.created_at, m.name, p.name AS pet_name
                   FROM notification_events e JOIN doses d ON d.id = e.dose_id
                   JOIN medications m ON m.id = d.medication_id JOIN pets p ON p.id = m.pet_id
                  ORDER BY e.id DESC LIMIT 6")->fetchAll();
$pushLog = is_file(ROOT . '/storage/logs/push.log') ? array_slice(file(ROOT . '/storage/logs/push.log', FILE_IGNORE_NEW_LINES), -3) : [];
$stageNames = ['pre' => 'antecipado', 'due' => 'horário', 'r5' => '+5 min', 'r15' => '+15 min', 'late' => 'atraso'];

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
        <div class="d-flex flex-wrap gap-2">
          <button class="btn btn-outline-primary" id="btnTestAll" <?= $count ? '' : 'disabled' ?>><i class="bi bi-send-check"></i> Enviar teste para todos</button>
          <button class="btn btn-outline-success" id="btnTestDose" <?= $count ? '' : 'disabled' ?>><i class="bi bi-capsule"></i> Simular lembrete de remédio</button>
        </div>
        <div class="form-text">A simulação usa exatamente o formato do lembrete real (com os botões Administrado / Adiar).</div>
        <a href="configuracoes.php?tab=dispositivos" class="btn btn-link px-0">Gerenciar aparelhos</a>
        <div id="testResult" class="mt-2"></div>
      </div>
    </div>

    <div class="card section-card mb-3">
      <div class="card-header"><i class="bi bi-activity"></i> Verificador automático (servidor)</div>
      <div class="card-body">
        <?php if ($cronOk): ?>
          <div class="text-success fw-semibold"><i class="bi bi-check-circle-fill"></i> Funcionando · última verificação <?= e(fmt_relative($cronLast)) ?></div>
        <?php elseif ($cronLast): ?>
          <div class="text-danger fw-semibold"><i class="bi bi-x-octagon-fill"></i> Parado desde <?= fmt_datetime($cronLast) ?></div>
          <div class="small text-body-secondary">Os lembretes dos remédios não estão saindo. No servidor, veja <code>storage/logs/cron.log</code>.</div>
        <?php else: ?>
          <div class="text-danger fw-semibold"><i class="bi bi-x-octagon-fill"></i> Nunca rodou</div>
          <div class="small text-body-secondary">O cron do servidor (<code>/etc/cron.d/petmed</code>) não está executando. Sem ele, só os testes chegam.</div>
        <?php endif; ?>
        <?php if ($cronError): ?><div class="small text-danger mt-1">Último erro: <?= e($cronError) ?></div><?php endif; ?>

        <div class="small fw-semibold mt-3 mb-1">Últimos lembretes enviados</div>
        <?php if (!$lastEvents): ?><div class="small text-body-secondary">Nenhum ainda.</div><?php endif; ?>
        <ul class="list-unstyled small mb-0">
          <?php foreach ($lastEvents as $ev): ?>
            <li class="d-flex justify-content-between border-top py-1 gap-2">
              <span class="text-truncate"><?= e($ev['name']) ?><?= multi_pets() ? ' · ' . e($ev['pet_name']) : '' ?> <span class="text-body-secondary">(<?= e($stageNames[$ev['stage']] ?? 'adiado') ?>)</span></span>
              <span class="text-nowrap"><?= fmt_datetime($ev['created_at']) ?>
                <?php if (!$ev['sent']): ?><span class="badge text-bg-light">pulado</span>
                <?php elseif ($ev['push_failed'] && !$ev['push_ok']): ?><span class="badge text-bg-danger">falhou</span>
                <?php elseif (!$ev['push_ok']): ?><span class="badge text-bg-warning">0 aparelhos</span>
                <?php else: ?><span class="badge text-bg-success"><?= (int) $ev['push_ok'] ?> ok</span><?php endif; ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
        <?php if ($pushLog): ?>
          <div class="small fw-semibold mt-3 mb-1">Erros recentes do push</div>
          <pre class="small bg-body-tertiary p-2 rounded mb-0" style="white-space:pre-wrap"><?= e(implode("\n", $pushLog)) ?></pre>
        <?php endif; ?>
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
