# Instalação na Oracle Cloud: Pet Med Control

Este guia instala o sistema na **mesma VM Oracle do AgroClima** (Ubuntu 22.04, IP `136.248.114.242`). Os dois sistemas convivem sem conflito: o nginx entrega cada um pelo seu domínio.

> **Por que não dá para acessar só pelo IP?**
> As notificações push e a instalação como app (PWA) só funcionam em **HTTPS com um domínio válido**. Essa é uma regra dos navegadores, principalmente do iPhone. Um certificado gratuito do Let's Encrypt resolve isso, mas ele precisa de um nome de domínio. Por isso, o primeiro passo é criar um subdomínio.

---

## 1. Criar o subdomínio (DNS)

No painel onde você criou o `agroclima.rumo.tec.br`, adicione **mais um registro**:

| Tipo | Nome | Valor | TTL |
|---|---|---|---|
| A | `remedio` | `136.248.114.242` | 300 (ou automático) |

Isso cria **remedio.rumo.tec.br**. Para conferir se já propagou (de 1 a 10 minutos), rode no seu PC:

```powershell
nslookup remedio.rumo.tec.br
```

A resposta precisa mostrar `136.248.114.242`.

> **Sem acesso ao DNS?** Use `136-248-114-242.sslip.io` como domínio: ele já aponta para o IP, sem cadastro nenhum. O Let's Encrypt aceita, mas às vezes bate o limite de certificados do sslip.io. O subdomínio próprio é mais confiável.

As portas 80 e 443 já estão liberadas na Oracle (Security List e iptables) por causa do AgroClima. Não é preciso mexer em nada.

---

## 2. Enviar o código para a VM

No seu PC, envie o código para o GitHub (`git push`). Depois entre na VM:

```powershell
ssh -i "E:\Downloads\ssh-key-2026-11-24.key" ubuntu@136.248.114.242
```

Dentro da VM, clone o repositório (só na primeira vez):

```bash
git clone https://github.com/feliperuizz/petmed-control.git ~/petmed
```

> Se o repositório for **privado**, o `git clone` pede usuário e senha. Use seu usuário do GitHub e, no lugar da senha, um **token** (GitHub → Settings → Developer settings → Personal access tokens → *Fine-grained*, com permissão de leitura só nesse repositório).

---

## 3. Rodar o instalador (um comando)

```bash
bash ~/petmed/deploy/setup_petmed.sh remedio.rumo.tec.br seu-email@exemplo.com
```

Ele faz tudo sozinho. Leva de 5 a 10 minutos na primeira vez:

| Etapa | O que acontece |
|---|---|
| Dependências | Instala PHP 8.1 (oficial do Ubuntu), extensões, MariaDB, Composer e certbot |
| Banco de dados | Configura o MariaDB em modo econômico (a VM tem 1 GB). Cria o banco `petmed` e um usuário com senha aleatória |
| Código | Copia o código para `/var/www/petmed` e roda `composer install` |
| `.env` | Gera o `.env` com `APP_KEY` e chaves **VAPID** novas, e aplica o `sql/schema.sql` |
| Permissões | Código como `root:www-data` (somente leitura). `storage/` e `uploads/` graváveis pelo `www-data`. `.env` com permissão `640` |
| Servidor web | Cria um pool PHP-FPM próprio (`/run/php/petmed.sock`) e o site no nginx |
| Cron | Cria o `/etc/cron.d/petmed`: lembretes **a cada minuto** e backup diário às 03:00 |
| HTTPS | Emite o certificado com `certbot --nginx` e redireciona HTTP → HTTPS |

Ao final, abra **https://remedio.rumo.tec.br**. Ele mostra a tela de primeiro acesso, onde você cria o usuário e o perfil do cachorro.

---

## 4. Ativar as notificações em cada aparelho

| Aparelho | Como fazer |
|---|---|
| **Android / PC (Chrome, Edge, Firefox)** | Abra o site, faça login e aceite o convite *"Ativar notificações"*. Para revisar ou testar depois: 🔔 no topo → **Enviar teste para este aparelho** |
| **iPhone / iPad (iOS 16.4+)** | 1. Abra no **Safari** → botão Compartilhar → **Adicionar à Tela de Início**.<br>2. Abra o **PetMed pelo ícone** (fora do Safari).<br>3. 🔔 → **Ativar notificações** → Permitir. |

Cada aparelho aparece em **Ajustes → Dispositivos**. Lá você pode renomear, testar, pausar ou remover cada um.

---

## 5. Atualizar o sistema depois

```bash
cd ~/petmed && git pull
bash ~/petmed/deploy/setup_petmed.sh remedio.rumo.tec.br seu-email@exemplo.com
```

O script é idempotente. Ele **não** mexe no `.env`, nas fotos nem no banco, só aplica alterações de schema.

---

## 6. Referência: o que o instalador configura

### Arquivos e pastas

```
/var/www/petmed/
├── public/            ← raiz do site (nginx)
│   ├── uploads/       ← fotos (www-data; PHP bloqueado aqui)
│   ├── sw.js          ← Service Worker
│   └── manifest.json
├── src/               ← lógica (fora da raiz pública)
├── cron/              ← send_notifications.php e backup.php
├── storage/           ← logs, sessões e backups (www-data)
└── .env               ← segredos (640, nunca vai para o git)
```

### Variáveis do `.env`

| Variável | Para que serve |
|---|---|
| `APP_URL` | URL pública (`https://remedio.rumo.tec.br`), usada nos links das notificações |
| `APP_KEY` | Chave secreta: assina os botões das notificações e criptografa o token do HA |
| `DB_*` | Acesso ao MariaDB |
| `VAPID_PUBLIC_KEY` / `VAPID_PRIVATE_KEY` | Chaves do Web Push |
| `VAPID_SUBJECT` | `mailto:` de contato exigido pelos serviços de push |
| `HA_URL` / `HA_TOKEN` | (opcional) Home Assistant. O token fica **só aqui** |
| `BACKUP_KEEP` | Quantos backups diários manter (padrão 14) |

> ⚠️ **Não troque as chaves VAPID depois que os aparelhos estiverem inscritos.** Se trocar, cada aparelho precisa ativar as notificações de novo. Para gerar um par novo: `php bin/generate_vapid.php`.

### Cron (`/etc/cron.d/petmed`)

```
* * * * * www-data php8.1 /var/www/petmed/cron/send_notifications.php >> /var/www/petmed/storage/logs/cron.log 2>&1
0 3 * * * www-data php8.1 /var/www/petmed/cron/backup.php >> /var/www/petmed/storage/logs/backup.log 2>&1
```

O cron:
- gera as doses dos próximos 14 dias;
- envia cada etapa uma única vez (horário exato, +5 min, +15 min, atraso, fim do adiamento);
- chama o Home Assistant, se estiver ativado.

Uma trava (`flock`) impede duas execuções ao mesmo tempo. A tabela `notification_events` (com uma chave única por dose e etapa) impede notificações duplicadas.

### Backup

- **Automático:** todo dia às 03:00, em `storage/backups/petmed-AAAA-MM-DD_HHMMSS.sql.gz`. Os últimos 14 são mantidos.
- **Manual:** Ajustes → Conta → **Baixar backup**.
- **Restaurar:**
  ```bash
  gunzip -c /var/www/petmed/storage/backups/ARQUIVO.sql.gz | sudo mysql petmed
  ```
- **Cópia para o seu PC** (recomendado de vez em quando):
  ```powershell
  scp -i "E:\Downloads\ssh-key-2026-11-24.key" "ubuntu@136.248.114.242:/var/www/petmed/storage/backups/*.gz" .
  ```

---

## 7. Integração com Home Assistant e Alexa (opcional)

O Home Assistant roda **na sua casa** (Raspberry Pi, mini PC, VM). O servidor Oracle precisa conseguir chamar a API dele pela internet. Há duas formas:

- **Nabu Casa** (Home Assistant Cloud): o mais fácil, com URL `https://xxxx.ui.nabu.casa`.
- **DuckDNS + porta 8123 exposta com HTTPS**: gratuito, mas exige mais configuração.

Passos:

1. **No Home Assistant**, instale a integração de Alexa. Há duas opções:
   - **Alexa Media Player** (via HACS). Cria `media_player.echo_*` e o serviço `notify.alexa_media`. É a opção com suporte a *announce*.
   - **Alexa Devices** (nativa, HA 2025.6+). Cria entidades `notify.<echo>_announce`.
2. **Gere o token:** clique no seu perfil, no canto inferior esquerdo → aba **Segurança** → **Tokens de acesso de longa duração** → Criar.
3. **No servidor**, coloque o token no `.env`:
   ```bash
   sudo nano /var/www/petmed/.env
   # descomente e preencha:
   # HA_URL=https://xxxx.ui.nabu.casa
   # HA_TOKEN=eyJhbGciOi...
   ```
4. **No PetMed**, vá em Ajustes → **Alexa**:
   1. Marque *Anúncios ativados* e escolha a integração.
   2. Clique em **Buscar dispositivos** e toque nos Echo desejados.
   3. Ajuste o volume e as etapas a anunciar.
   4. Salve, depois use **Testar conexão** e **Testar anúncio de voz**.

Como os anúncios funcionam:
- Usam `data: {type: announce}`, que toca o aviso **sem substituir** a música em reprodução.
- Cada anúncio fica registrado no log, com um botão **Reenviar** para os que falharam.
- Se o HA estiver desligado, as notificações push continuam normais. A falha só aparece no log.

---

## 8. Problemas comuns

| Sintoma | Causa e solução |
|---|---|
| Certbot falhou | O DNS ainda não propagou. Espere e rode `sudo certbot --nginx -d remedio.rumo.tec.br` |
| "Notificações desativadas" no iPhone | Precisa estar **instalado na Tela de Início** e aberto pelo ícone (iOS 16.4+) |
| Teste não chega no Android | Desative a economia de bateria para o Chrome e confira se as notificações do Chrome estão permitidas no sistema |
| Lembretes não saem | Veja `tail -f /var/www/petmed/storage/logs/cron.log`. Teste manualmente com `sudo -u www-data php8.1 /var/www/petmed/cron/send_notifications.php -v` |
| Erro 500 | Veja `/var/www/petmed/storage/logs/php-error.log` |
| Alexa não fala | Ajustes → Alexa → **Testar conexão**. HTTP 401 = token errado. "Sem conexão" = o HA não está acessível pela internet |
| AgroClima parou | Os dois sistemas são independentes. Confira com `sudo systemctl status agroclima nginx` |

### Comandos úteis

```bash
sudo systemctl status php8.1-fpm mariadb nginx
tail -n 50 /var/www/petmed/storage/logs/cron.log
sudo mysql petmed -e "SELECT * FROM notification_events ORDER BY id DESC LIMIT 10;"
free -h          # memória (MariaDB e PHP foram configurados para gastar pouco)
```
