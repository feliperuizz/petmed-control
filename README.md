# 🐶 Pet Med Control

Sistema web instalável (PWA) para controlar os remédios de um pet. Ele avisa no celular e no computador, **mesmo com o navegador fechado**, na hora de cada dose. Opcionalmente, também faz a Alexa anunciar o lembrete em voz alta.

- **Stack:** PHP 8.2+ · MariaDB/MySQL · Bootstrap 5 · Web Push (VAPID) · Cron do Linux
- **Hospedagem:** Oracle Cloud (Ubuntu), na mesma VM do AgroClima. Veja **[INSTALL_ORACLE.md](INSTALL_ORACLE.md)**

## Funcionalidades

| Área | O que faz |
|---|---|
| **Painel** | Foto e dados do pet, próxima dose com contagem regressiva, pendentes e atrasadas em destaque, linha do tempo do dia e histórico recente. Atualiza sozinho a cada 30 s ou quando chega um push |
| **Remédios** | Nome, foto, descrição, dosagem e unidade, 8 tipos de administração, orientações, início e término, status (ativo, pausado, finalizado) |
| **Agendamento** | 1x, 2x ou 3x ao dia, a cada X horas, horários personalizados e dias da semana. Fuso America/Sao_Paulo. Gera automaticamente as doses dos próximos 14 dias |
| **Notificações** | Push real (VAPID) com foto do remédio. Etapas: horário exato, +5 min, +15 min, alerta de atraso, aviso antecipado e fim do adiamento. Não há duplicidade (uma chave única por dose e etapa) |
| **Confirmação** | Administrado (horário real e observação), Adiado (5 a 60 min) e Não administrado. Também funciona **direto nos botões da notificação**. Nada é marcado como dado de forma automática |
| **Histórico** | Filtros por remédio, período e situação. Adesão (%), atraso em minutos e exportação CSV |
| **Calendário** | Visão mensal com cores por situação e projeção dos meses seguintes |
| **PWA** | Manifest, Service Worker, ícones, instalação no Android, PC e iPhone, página offline, tela de teste das notificações |
| **Ajustes** | Pet, preferências de alerta, aparelhos inscritos (renomear, testar, pausar, remover), Alexa, usuários da família e backup |
| **Alexa** | Home Assistant pela API REST: Alexa Media Player (`notify.alexa_media`, `type: announce`) ou Alexa Devices nativa. Volume, vários Echo, log com reenvio. É modular: se o HA cair, o push continua |
| **Segurança** | Senhas com `password_hash`, PDO com prepared statements, CSRF, sessão `httponly`/`secure`/`SameSite`, bloqueio após 8 tentativas de login, uploads validados e regravados (GD), PHP bloqueado em `/uploads`, `.env` fora do código, HTTPS obrigatório |

## Estrutura

```
remedio/
├── public/              raiz web
│   ├── index.php        painel
│   ├── medicamentos.php medicamento.php dose.php historico.php calendario.php
│   ├── configuracoes.php notificacoes.php login.php setup.php logout.php
│   ├── api/             push.php, dose_action.php, ha.php
│   ├── sw.js  manifest.json  offline.html
│   └── assets/          app.css, app.js, ícones
├── src/                 bootstrap, db, auth, scheduler, notifier, push, homeassistant, backup, layout
├── cron/                send_notifications.php (a cada minuto) e backup.php (diário)
├── bin/                 install.php, generate_vapid.php, make_icons.php
├── sql/schema.sql       10 tabelas normalizadas
├── deploy/              setup_petmed.sh, nginx, php-fpm, mariadb
└── .env.example
```

### Banco de dados

| Tabela | Conteúdo |
|---|---|
| `users`, `login_attempts` | Acesso e bloqueio de força bruta |
| `pets` | Dados do pet |
| `medications`, `medication_times` | Remédios e horários |
| `doses` | Cada dose programada, com situação, horário real, observação e quem confirmou |
| `push_subscriptions` | Aparelhos inscritos |
| `notification_events` | Uma linha por (dose, etapa): garante que não há duplicidade |
| `ha_announcements` | Log de comunicação com a Alexa |
| `settings` | Preferências |

## Rodar localmente (Windows/XAMPP)

```bash
composer install
# crie o banco "petmed" e então:
php bin/install.php          # cria .env (APP_KEY + VAPID) e as tabelas
php -S 127.0.0.1:8090 -t public
# em outro terminal, simule o cron:
php cron/send_notifications.php -v
```

No Windows com XAMPP, defina `OPENSSL_CONF=C:\xampp\php\extras\ssl\openssl.cnf` antes de rodar. Sem isso, a geração das chaves VAPID falha. Em `localhost`, push e Service Worker funcionam sem HTTPS.
