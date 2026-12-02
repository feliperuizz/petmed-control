#!/usr/bin/env bash
# Instala/atualiza o Pet Med Control na VM Oracle (Ubuntu 22.04), ao lado do AgroClima.
#
# Uso (dentro da VM, a partir do repositório clonado):
#   bash ~/petmed/deploy/setup_petmed.sh remedio.rumo.tec.br seu-email@exemplo.com
#
# Pode rodar de novo sempre que atualizar o código (git pull): é idempotente.
set -euo pipefail

DOMAIN="${1:?Informe o domínio. Ex.: bash setup_petmed.sh remedio.rumo.tec.br email@exemplo.com}"
EMAIL="${2:?Informe um e-mail (usado no certificado HTTPS e nas chaves VAPID)}"
SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
APP=/var/www/petmed
export DEBIAN_FRONTEND=noninteractive

# O PPA ondrej/php foi congelado: remove se tiver sido adicionado e usa o PHP oficial do Ubuntu (8.1 no 22.04)
if ls /etc/apt/sources.list.d/ondrej-ubuntu-php* >/dev/null 2>&1; then
  sudo rm -f /etc/apt/sources.list.d/ondrej-ubuntu-php* /etc/apt/trusted.gpg.d/ondrej-ubuntu-php.gpg
fi
sudo apt-get update -y
PHPV="$(apt-cache policy php-fpm | sed -n 's/.*Candidate: [0-9]*:\{0,1\}\([0-9]\+\.[0-9]\+\).*/\1/p' | head -1)"
PHPV="${PHPV:-8.1}"
echo "== 1/8 Pacotes (PHP $PHPV, MariaDB, certbot)"
sudo apt-get install -y php$PHPV-fpm php$PHPV-cli php$PHPV-mysql php$PHPV-curl php$PHPV-mbstring \
  php$PHPV-gd php$PHPV-xml php$PHPV-gmp php$PHPV-intl php$PHPV-zip php$PHPV-bcmath \
  mariadb-server certbot python3-certbot-nginx rsync unzip nginx

echo "== 2/8 MariaDB enxuto"
sudo cp "$SRC/deploy/mariadb-petmed.cnf" /etc/mysql/mariadb.conf.d/90-petmed.cnf
sudo systemctl enable --now mariadb
sudo systemctl restart mariadb

echo "== 3/8 Código em $APP"
sudo mkdir -p "$APP"
sudo rsync -a --delete \
  --exclude '.env' --exclude 'storage/' --exclude 'public/uploads/' --exclude 'vendor/' \
  "$SRC/" "$APP/"
sudo mkdir -p "$APP/storage/logs" "$APP/storage/sessions" "$APP/storage/backups" "$APP/public/uploads/meds" "$APP/public/uploads/pets"
sudo cp "$SRC/public/uploads/.htaccess" "$APP/public/uploads/.htaccess"

echo "== 4/8 Dependências PHP (composer)"
if ! command -v composer >/dev/null; then
  php$PHPV -r "copy('https://getcomposer.org/installer', '/tmp/composer-setup.php');"
  sudo php$PHPV /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer
  rm -f /tmp/composer-setup.php
fi
sudo COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --optimize-autoloader -d "$APP"

echo "== 5/8 Banco e .env"
if [ ! -f "$APP/.env" ]; then
  DBPASS="$(openssl rand -hex 16)"
  sudo mysql -e "CREATE DATABASE IF NOT EXISTS petmed CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
                 CREATE USER IF NOT EXISTS 'petmed'@'localhost' IDENTIFIED BY '$DBPASS';
                 ALTER USER 'petmed'@'localhost' IDENTIFIED BY '$DBPASS';
                 GRANT ALL PRIVILEGES ON petmed.* TO 'petmed'@'localhost'; FLUSH PRIVILEGES;"
  sudo env INSTALL_APP_URL="https://$DOMAIN" INSTALL_DB_HOST=localhost INSTALL_DB_USER=petmed \
       INSTALL_DB_PASS="$DBPASS" INSTALL_VAPID_SUBJECT="mailto:$EMAIL" php$PHPV "$APP/bin/install.php"
else
  sudo php$PHPV "$APP/bin/install.php"   # só aplica alterações de schema
fi

echo "== 6/8 Permissões"
sudo chown -R root:www-data "$APP"
sudo find "$APP" -type d -exec chmod 755 {} \;
sudo find "$APP" -type f -exec chmod 644 {} \;
sudo chown -R www-data:www-data "$APP/storage" "$APP/public/uploads"
sudo chmod 640 "$APP/.env"

echo "== 7/8 PHP-FPM + nginx"
sudo cp "$SRC/deploy/php-fpm-petmed.conf" /etc/php/$PHPV/fpm/pool.d/petmed.conf
sudo systemctl enable --now php$PHPV-fpm
sudo systemctl restart php$PHPV-fpm
if [ ! -f /etc/nginx/sites-available/petmed ] || ! sudo grep -q "listen 443" /etc/nginx/sites-available/petmed; then
  sed "s|__DOMAIN__|$DOMAIN|g" "$SRC/deploy/nginx-petmed.conf" | sudo tee /etc/nginx/sites-available/petmed > /dev/null
fi
sudo ln -sf /etc/nginx/sites-available/petmed /etc/nginx/sites-enabled/petmed
if ! sudo nginx -t; then
  # Protege o AgroClima: um site quebrado nunca fica ativo esperando o próximo reload
  sudo rm -f /etc/nginx/sites-enabled/petmed
  echo "!! Configuração do nginx do PetMed inválida. Site desativado; o AgroClima não foi afetado."
  exit 1
fi
sudo systemctl reload nginx

echo "== 8/8 Cron (lembretes a cada minuto + backup diário) e HTTPS"
sudo tee /etc/cron.d/petmed > /dev/null <<EOF
# Pet Med Control
* * * * * www-data php$PHPV $APP/cron/send_notifications.php >> $APP/storage/logs/cron.log 2>&1
0 3 * * * www-data php$PHPV $APP/cron/backup.php >> $APP/storage/logs/backup.log 2>&1
EOF
sudo chmod 644 /etc/cron.d/petmed

if ! sudo grep -q "listen 443" /etc/nginx/sites-available/petmed; then
  if sudo certbot --nginx -d "$DOMAIN" -m "$EMAIL" --agree-tos -n --redirect; then
    echo "HTTPS ativado."
  else
    echo
    echo "!! O certificado HTTPS falhou. Confira se o DNS de $DOMAIN aponta para $(curl -s ifconfig.me)"
    echo "!! e rode de novo:  sudo certbot --nginx -d $DOMAIN -m $EMAIL --agree-tos -n --redirect"
  fi
fi

echo
echo "== Verificando o cron (deve aparecer 'ok ...')"
sudo rm -f "$APP/storage/cron.lock"
sudo chown -R www-data:www-data "$APP/storage"
sudo -u www-data php$PHPV "$APP/cron/send_notifications.php" -v || echo "!! O cron falhou. Veja a mensagem acima."
systemctl is-active --quiet cron || { echo "!! O serviço cron estava parado. Ligando..."; sudo systemctl enable --now cron; }

echo
echo "Pronto! Abra https://$DOMAIN no navegador para criar o usuário e o perfil do pet."
echo "Logs: $APP/storage/logs/cron.log"
