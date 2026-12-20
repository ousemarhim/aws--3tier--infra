#!/bin/bash
set -x
exec > /var/log/user-data.log 2>&1

# --- Paquets (PHP-FPM est necessaire avec Apache sur Amazon Linux 2023) ---
dnf install -y httpd amazon-efs-utils
dnf install -y php8.3 php8.3-fpm php8.3-mysqlnd || dnf install -y php8.2 php8.2-fpm php8.2-mysqlnd

# --- Limites d'upload ---
cat > /etc/php.d/99-upload.ini << 'INI'
upload_max_filesize = 10M
post_max_size = 12M
INI

# --- Metadonnees (IMDSv2) ---
TOKEN=$(curl -sX PUT "http://169.254.169.254/latest/api/token" -H "X-aws-ec2-metadata-token-ttl-seconds: 300")
curl -s -H "X-aws-ec2-metadata-token: $TOKEN" http://169.254.169.254/latest/meta-data/instance-id > /var/www/instance-id
curl -s -H "X-aws-ec2-metadata-token: $TOKEN" http://169.254.169.254/latest/meta-data/placement/availability-zone > /var/www/instance-az

# --- Stockage partage EFS (hors racine web) ---
mkdir -p /var/www/materials
echo "${efs_id}:/ /var/www/materials efs _netdev,tls 0 0" >> /etc/fstab
for i in 1 2 3 4 5 6; do
  mount -a -t efs && break
  sleep 10
done
chown apache:apache /var/www/materials
chmod 775 /var/www/materials

# --- Health check ---
echo "OK" > /var/www/html/health

# --- Configuration de l'application ---
cat > /var/www/html/config.php << 'PHPCFG'
<?php
define('DB_HOST', '${db_host}');
define('DB_NAME', '${db_name}');
define('DB_USER', '${db_user}');
define('DB_PASS', '${db_pass}');
define('REDIS_HOST', '${redis_host}');
PHPCFG
chown root:apache /var/www/html/config.php
chmod 640 /var/www/html/config.php

# --- Code de l'application (fourni par Terraform, compresse) ---
echo "${app_b64}" | base64 -d | gunzip > /var/www/html/index.php

systemctl enable --now php-fpm
systemctl enable --now httpd
