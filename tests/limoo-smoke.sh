#!/usr/bin/env bash
# Test the actual release in disposable containers on an isolated network.
# PHP_IMAGE needs php:8.3-apache with pdo_mysql, curl, mbstring and openssl.
set -euo pipefail
archive=${1:?pass a Limoo release zip}
prefix="amir-smoke-$$"
tmp=$(mktemp -d)
cleanup() {
  if [[ $? != 0 ]]; then docker exec "$prefix-web" tail -12 /tmp/apache.log || true; fi
  docker rm -f "$prefix-web" "$prefix-db" >/dev/null 2>&1 || true
  docker network rm "$prefix" >/dev/null 2>&1 || true
  rm -rf "$tmp"
}
trap cleanup EXIT
unzip -q "$archive" -d "$tmp"
cd "$tmp"
test ! -f amir-private/.env && test ! -f public_html/.env
test ! -f amir-private/database/02_catalog.sql
test ! -f amir-private/database/catalog-seed.json
test ! -d public_html/images/products
test ! -d amir-private/tests
docker network create --internal "$prefix" >/dev/null
docker run -d --name "$prefix-db" --network "$prefix" --network-alias db \
  -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 -e MARIADB_DATABASE=amir_test_limoo \
  -e MARIADB_USER=shop -e MARIADB_PASSWORD=fixture "${DB_IMAGE:-mariadb:10.6}" >/dev/null
sql() { docker exec -i "$prefix-db" mariadb -N "$@"; }
web() { docker exec -i "$prefix-web" "$@"; }
docker run -d --name "$prefix-web" --network "$prefix" --network-alias shop.test \
  "${PHP_IMAGE:-amir-system-web}" sleep 300 >/dev/null
key=$(openssl rand -hex 32)
cat > amir-private/.env <<EOF
APP_URL=https://shop.test
NODE_ENV=production
DB_HOST=db
DB_USER=shop
DB_PASSWORD=fixture
DB_NAME=amir_test_limoo
SETUP_TOKEN=$(openssl rand -hex 32)
AMIR_JOB_KEY=$key
AMIR_OPS_DIR=/srv/amir-ops
AMIR_WEB_JOBS=true
SMS_ORDERS_ENABLED=true
SMS_GATEWAY_URL=https://shop.test/test
SMS_GATEWAY_TOKEN=fixture
AMIR_BACKUP_PUT_URL=https://shop.test/remote
AMIR_BACKUP_PUT_TOKEN=fixture
AMIR_FILE_BACKUP_REMOTE=true
AMIR_MFA_KEY=$(openssl rand -hex 32)
EOF
docker cp amir-private "$prefix-web:/srv/"
docker cp public_html "$prefix-web:/srv/"
web bash -e <<'SERVER'
mkdir -m700 /srv/amir-ops
chmod 600 /srv/amir-private/.env
chown -R www-data:www-data /srv/amir-*
a2enmod ssl rewrite >/dev/null
a2dissite 000-default >/dev/null
echo 'disable_functions=putenv,exec,shell_exec,system,flock' > /usr/local/etc/php/conf.d/shared.ini
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=shop.test -addext subjectAltName=DNS:shop.test \
 -keyout /tmp/server.key -out /usr/local/share/ca-certificates/shop.crt 2>/dev/null
update-ca-certificates >/dev/null
cat >/etc/apache2/sites-enabled/shop.conf <<'EOF'
ErrorLog /tmp/apache.log
ServerName shop.test
DocumentRoot /srv/public_html
<Directory /srv/public_html>
  Options FollowSymLinks
  AllowOverride All
  Require all granted
</Directory>
<VirtualHost *:443>
  ErrorLog /tmp/apache.log
  SSLEngine on
  SSLCertificateFile /usr/local/share/ca-certificates/shop.crt
  SSLCertificateKeyFile /tmp/server.key
</VirtualHost>
EOF
mkdir /tmp/remote
chown www-data /tmp/remote
cat >/tmp/receiver.php <<'MOCK'
<?php
if ($_SERVER["REQUEST_METHOD"] !== "PUT" || (getallheaders()["Authorization"] ?? "") !== "Bearer fixture") {
    http_response_code(403);
    exit;
}
file_put_contents("/tmp/remote/" . basename($_SERVER["REQUEST_URI"]), file_get_contents("php://input"));
http_response_code(201);
MOCK
sed -i '1i RewriteEngine On\nRewriteRule ^remote/ receiver.php [END]' /srv/public_html/.htaccess
cp /tmp/receiver.php /srv/public_html/receiver.php
apachectl start
SERVER
for i in {1..60}; do
  if sql -e 'select 1' amir_test_limoo >/dev/null 2>&1; then break; fi
  sleep 1
done
cat amir-private/database/{01_schema,02_empty_store}.sql | sql amir_test_limoo
for table in products product_vehicles bundle_items bundles stock_movements shipping_weights orders; do
  test "$(sql amir_test_limoo -e "SELECT COUNT(*) FROM $table")" = 0
done
for table in categories brands vehicles; do
  test "$(sql amir_test_limoo -e "SELECT COUNT(*) FROM $table")" -gt 0
done
sql amir_test_limoo <<'EOF'
INSERT INTO settings VALUES ('fixture',JSON_QUOTE(CONCAT('امیر 🎧',CHAR(39,10,92,34))));
EOF
request() { web curl -sS --max-time 30 -o /tmp/result -w '%{http_code}' "$@"; }
post() { request -X POST -H "X-Amir-Job-Key: $key" "https://shop.test/ops/run/$1"; }
test "$(request https://shop.test/)" = 200
test "$(request http://shop.test/cart)" = 302
test "$(request https://shop.test/api/bootstrap)" = 200
web grep -q '"checkout_paused":true' /tmp/result
test "$(request -X POST https://shop.test/ops/run/preflight)" = 404
test "$(post preflight)" = 200
web sh -ec 'cd /srv/amir-private; cp -p .env /tmp/fixture-env; sed -i "/^AMIR_MFA_KEY=/d" .env'
test "$(post preflight)" = 503
# Exercise the one-time setup, session rotation and owner dashboard against the empty release.
web bash -e <<'CHECK'
cd /srv/amir-private
api=https://shop.test/api
curl -fsS -c /tmp/cookies "$api/bootstrap" >/tmp/bootstrap
php -r '
$cfg = parse_ini_file(".env", false, INI_SCANNER_RAW);
echo json_encode(["name"=>"Owner Fixture", "phone"=>"09123456789",
    "password"=>bin2hex(random_bytes(16)), "setup_token"=>$cfg["SETUP_TOKEN"]]);
' >/tmp/form
csrf=$(php -r 'echo json_decode(file_get_contents("/tmp/bootstrap"),true)["data"]["csrf"];')
test "$(curl -sS -b /tmp/cookies -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' \
  --data-binary @/tmp/form -w '%{http_code}' -o /tmp/unconfigured "$api/setup")" = 503
cp -p /tmp/fixture-env .env
curl -fsS -b /tmp/cookies -c /tmp/cookies -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' \
  --data-binary @/tmp/form "$api/setup" >/tmp/setup
grep -q '__Host-as_session' /tmp/cookies
test "$(curl -sS -b /tmp/cookies -o /dev/null -w '%{http_code}' "$api/admin/overview")" = 403
csrf=$(php -r 'echo json_decode(file_get_contents("/tmp/setup"),true)["data"]["csrf"];')
factor() {
  curl -fsS -b /tmp/cookies -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' --data-binary @- "$api/auth/factor"
}
php -r 'echo json_encode(["action"=>"begin","password"=>json_decode(file_get_contents("/tmp/form"),true)["password"]]);' | factor >/tmp/begin
php -r 'require "php/api.php";
$secret=json_decode(file_get_contents("/tmp/begin"),true)["data"]["secret"];
echo json_encode(["action"=>"confirm","code"=>AdminFactor::code($secret,intdiv(time(),30))]);' | factor >/tmp/confirmed
php -r 'if (count(json_decode(file_get_contents("/tmp/confirmed"),true)["data"]["codes"]) !== 8) exit(1);'
sed -i '/SETUP_TOKEN=/d' .env
for page in overview settings health; do
  curl -fsS -b /tmp/cookies "$api/admin/$page" > /tmp/report
  grep -q '"status":"success"' /tmp/report
done
php -r '
$r=json_decode(file_get_contents("/tmp/report"),true)["data"];
$c=array_column($r["deployment_checks"],"status","id");
if (!$r["integrity_ok"] || $c["setup_closed"] !== "pass" || $c["checkout"] !== "warn") exit(1);'
CHECK
test "$(post preflight)" = 200
web sh -ec 'cd /srv/amir-private; cp -p .env /tmp/enrolled-env; sed -i "s/^AMIR_MFA_KEY=.*/AMIR_MFA_KEY=$(openssl rand -hex 32)/" .env'
test "$(post preflight)" = 503
web cp -p /tmp/enrolled-env /srv/amir-private/.env
test "$(post preflight)" = 200
test "$(request https://shop.test/payment/callback)" = 400
web grep -q 'پیگیری پرداخت' /tmp/result
test "$(request https://shop.test/admin)" = 200
web grep -q 'noindex' /tmp/result
test "$(request https://shop.test/manifest.json)" = 200
test "$(request https://shop.test/.env)" = 403
test "$(request -X POST https://shop.test/ops/run/backup)" = 404
test "$(request -X POST -H "X-Amir-Job-Key: $key" http://shop.test/ops/run/backup)" = 404
web bash -c 'cd /srv/amir-ops && touch -d "16 days ago" amir-amir_test_limoo-20010101T010101Z.sql.gz{,.sha256}'
for job in maintenance sms monitor backup files; do
  code=$(post "$job")
  if [[ $code != 200 ]]; then
    echo "$job failed ($code)" >&2
    web cat /tmp/result
    exit 1
  fi
  web grep -q '"ok":true' /tmp/result
done
test "$(sql amir_test_limoo -e "select count(*) from settings where id in ('sms_last_success','maintenance_last_success')")" = 2
web sh -c 'cd /srv/amir-ops && sha256sum -c *.sha256 && gzip -t *.gz'
web test ! -e /srv/amir-ops/amir-amir_test_limoo-20010101T010101Z.sql.gz
web sh -c 'cd /tmp/remote && sha256sum -c *.sha256 && cmp *.gz /srv/amir-ops/*.gz'
web sh -c 'cd /tmp/remote && cmp *.zip /srv/amir-ops/*.zip'
docker cp "$prefix-web:/srv/amir-ops" "$tmp/check"
python3 - <<'PY'
from pathlib import Path
from zipfile import ZipFile
with ZipFile(next(Path("check").glob("*.zip"))) as archive:
    assert archive.testzip() is None
    assert not any(".env" in name or "receiver.php" in name for name in archive.namelist())
    assert "php/Shop/AdminFactor.php" in archive.namelist()
    assert any(name.startswith("public/images/") for name in archive.namelist())
    assert b"AMIR_CPANEL_RELEASE" in archive.read("public/index.php")
PY
sql -e 'CREATE DATABASE amir_test_restored'
web sh -c 'gzip -dc /srv/amir-ops/*.sql.gz' | sql amir_test_restored
test "$(sql -e 'SELECT COUNT(*) FROM amir_test_restored.settings')" = "$(sql -e 'SELECT COUNT(*) FROM amir_test_limoo.settings')"
test "$(sql -e 'SELECT COUNT(*) FROM amir_test_limoo.settings a JOIN amir_test_restored.settings b ON a.id=b.id WHERE BINARY a.value<>BINARY b.value')" = 0
# A local snapshot must not mask a failed off-site upload.
remote_state() {
  local check=${1:-remote_backup}
  web php -r 'require "/srv/amir-private/php/api.php";
    $cfg=read_config();
    $s=new Shop(new DB($cfg),$cfg);
    echo array_column(health_report($s)["deployment_checks"],"status","id")[$argv[1]];' "$check"
}
test "$(remote_state)" = pass
test "$(remote_state remote_files)" = pass
web sed -i 's/AMIR_BACKUP_PUT_TOKEN=fixture/AMIR_BACKUP_PUT_TOKEN=wrong/' /srv/amir-private/.env
sleep 1
test "$(post backup)" = 503
test "$(remote_state)" = warn
test "$(post files)" = 503
test "$(remote_state remote_files)" = warn
test "$(remote_state file_backup)" = pass
# A failed backup must preserve the last known good pointer.
latest=$(web cat /srv/amir-ops/amir_test_limoo.latest)
sql amir_test_limoo -e 'CREATE VIEW invalid_view AS SELECT id FROM settings'
sleep 1
test "$(post backup)" = 503
test "$(web cat /srv/amir-ops/amir_test_limoo.latest)" = "$latest"
web sed -i 's/AMIR_WEB_JOBS=true/AMIR_WEB_JOBS=false/' /srv/amir-private/.env
test "$(post maintenance)" = 404
web sed -i '/disable_functions/d' /usr/local/etc/php/conf.d/shared.ini
web sh -c 'cd /srv/amir-private && php php/maintenance.php && php php/sms-worker.php && php php/monitor.php'
echo "Shared hosting, HTTPS jobs, SQL restore and CLI checks passed"
