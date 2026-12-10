#!/usr/bin/env bash
set -euo pipefail

err()  { printf '\033[31m✗ %s\033[0m\n' "$*" >&2; }
ok()   { printf '\033[32m✓ %s\033[0m\n' "$*"; }
info() { printf '  %s\n' "$*"; }

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PLUGIN_DIR="$(dirname "$SCRIPT_DIR")"
PANEL_ROOT="$(cd "$PLUGIN_DIR/../.." && pwd)"
ENV_FILE="$PANEL_ROOT/.env"

WRAPPER_BIN=/usr/local/sbin/pelican-reverse-proxy-certbot
WRAPPER_CONFIG_DIR=/etc/pelican-reverse-proxy
RENEWAL_HOOK=/etc/letsencrypt/renewal-hooks/deploy/pelican-reverse-proxy.sh
SUDOERS_FILE=/etc/sudoers.d/pelican-reverse-proxy

if [[ $EUID -ne 0 ]]; then
  err "This script must be run as root:  sudo bash $0"
  exit 1
fi

WEB_USER="${1:-}"
if [[ -z "$WEB_USER" && -f "$PANEL_ROOT/artisan" ]]; then
  WEB_USER="$(stat -c '%U' "$PANEL_ROOT/artisan" 2>/dev/null || true)"
fi
WEB_USER="${WEB_USER:-www-data}"
if ! id "$WEB_USER" >/dev/null 2>&1; then
  err "Web user '$WEB_USER' does not exist. Re-run with the correct one:"
  err "    sudo bash $0 <web-user>"
  exit 1
fi
ok "Web user: $WEB_USER"

NGINX_BIN="$(command -v nginx || true)"
if [[ -z "$NGINX_BIN" ]]; then
  err "nginx not found in PATH. Install Nginx first."
  exit 1
fi
NGINX_VERSION="$("$NGINX_BIN" -v 2>&1 | sed -n 's|.*nginx/\([0-9.]*\).*|\1|p')"
ok "nginx:   $NGINX_BIN ${NGINX_VERSION:+($NGINX_VERSION)}"

CERTBOT_BIN="$(command -v certbot || true)"
if [[ -n "$CERTBOT_BIN" ]]; then
  ok "certbot: $CERTBOT_BIN"
else
  info "certbot not found — Let's Encrypt mode stays unavailable (manual/none still work)."
fi

read_env() { grep -E "^$1=" "$ENV_FILE" 2>/dev/null | tail -n1 | cut -d= -f2- | sed 's/^"//; s/"$//'; }

SITES_PATH="$(read_env REVERSE_PROXY_SITES_PATH)";        SITES_PATH="${SITES_PATH:-/etc/nginx/pelican-proxy/sites}"
CERTS_PATH="$(read_env REVERSE_PROXY_CERTS_PATH)";        CERTS_PATH="${CERTS_PATH:-/etc/nginx/pelican-proxy/certs}"
WEBROOT="$(read_env REVERSE_PROXY_LETSENCRYPT_WEBROOT)";  WEBROOT="${WEBROOT:-/var/www/letsencrypt}"
WEBROOT="${WEBROOT%/}"

for path in "$SITES_PATH" "$CERTS_PATH" "$WEBROOT"; do
  if [[ ! "$path" =~ ^/[A-Za-z0-9._/-]+$ ]]; then
    err "Refusing to use '$path': only absolute paths with letters, digits, '.', '_', '-' and '/' are supported."
    exit 1
  fi
done

mkdir -p "$SITES_PATH" "$CERTS_PATH" "$WEBROOT"
chown -R "$WEB_USER:$WEB_USER" "$SITES_PATH" "$CERTS_PATH" "$WEBROOT"
chmod 750 "$CERTS_PATH"
chmod 755 "$(dirname "$SITES_PATH")" 2>/dev/null || true
ok "Directories ready: $SITES_PATH, $CERTS_PATH, $WEBROOT"

if [[ -n "$CERTBOT_BIN" ]]; then
  install -d -o root -g root -m 0755 "$WRAPPER_CONFIG_DIR"
  {
    printf 'CERTBOT_BIN=%q\n' "$CERTBOT_BIN"
    printf 'WEBROOT=%q\n' "$WEBROOT"
  } > "$WRAPPER_CONFIG_DIR/certbot.conf"
  chown root:root "$WRAPPER_CONFIG_DIR/certbot.conf"
  chmod 0644 "$WRAPPER_CONFIG_DIR/certbot.conf"
  install -o root -g root -m 0755 "$SCRIPT_DIR/certbot-wrapper.sh" "$WRAPPER_BIN"
  ok "certbot wrapper installed: $WRAPPER_BIN"

  install -d -o root -g root -m 0755 "$(dirname "$RENEWAL_HOOK")"
  cat > "$RENEWAL_HOOK" <<EOF
#!/bin/sh
$NGINX_BIN -t -q && $NGINX_BIN -s reload
EOF
  chown root:root "$RENEWAL_HOOK"
  chmod 0755 "$RENEWAL_HOOK"
  ok "certbot renewal hook installed: $RENEWAL_HOOK"
fi

TMP_SUDOERS="$(mktemp)"
{
  echo "$WEB_USER ALL=(root) NOPASSWD: $NGINX_BIN -t, $NGINX_BIN -s reload"
  if [[ -n "$CERTBOT_BIN" ]]; then
    echo "$WEB_USER ALL=(root) NOPASSWD: $WRAPPER_BIN"
  fi
} > "$TMP_SUDOERS"
chmod 0440 "$TMP_SUDOERS"
if visudo -cf "$TMP_SUDOERS" >/dev/null; then
  mv "$TMP_SUDOERS" "$SUDOERS_FILE"
  chown root:root "$SUDOERS_FILE"
  chmod 0440 "$SUDOERS_FILE"
  ok "sudoers rule installed: $SUDOERS_FILE"
else
  rm -f "$TMP_SUDOERS"
  err "Generated sudoers rule failed validation; nothing was changed."
  exit 1
fi

if [[ -d /etc/nginx/conf.d ]]; then
  echo "include $SITES_PATH/*.conf;" > /etc/nginx/conf.d/pelican-proxy.conf
  ok "Nginx include added: /etc/nginx/conf.d/pelican-proxy.conf"
else
  info "No /etc/nginx/conf.d found — add this inside your http { } block manually:"
  info "    include $SITES_PATH/*.conf;"
fi

set_env() {
  local key="$1" val="$2"
  touch "$ENV_FILE"
  if grep -qE "^$key=" "$ENV_FILE" 2>/dev/null; then
    sed -i "s|^$key=.*|$key=\"$val\"|" "$ENV_FILE"
  else
    printf '%s="%s"\n' "$key" "$val" >> "$ENV_FILE"
  fi
}

HTTP2_DIRECTIVE=false
if [[ -n "$NGINX_VERSION" ]] && [[ "$(printf '%s\n%s\n' 1.25.1 "$NGINX_VERSION" | sort -V | head -n1)" == "1.25.1" ]]; then
  HTTP2_DIRECTIVE=true
fi

set_env REVERSE_PROXY_SITES_PATH     "$SITES_PATH"
set_env REVERSE_PROXY_CERTS_PATH     "$CERTS_PATH"
set_env REVERSE_PROXY_TEST_COMMAND   "sudo $NGINX_BIN -t"
set_env REVERSE_PROXY_RELOAD_COMMAND "sudo $NGINX_BIN -s reload"
set_env REVERSE_PROXY_HTTP2_DIRECTIVE "$HTTP2_DIRECTIVE"
if [[ -n "$CERTBOT_BIN" ]]; then
  set_env REVERSE_PROXY_CERTBOT             "sudo $WRAPPER_BIN"
  set_env REVERSE_PROXY_LETSENCRYPT_WEBROOT "$WEBROOT"
fi
chown "$WEB_USER:$WEB_USER" "$ENV_FILE"
ok ".env updated"

if command -v php >/dev/null 2>&1 && [[ -f "$PANEL_ROOT/artisan" ]]; then
  sudo -u "$WEB_USER" php "$PANEL_ROOT/artisan" config:clear >/dev/null 2>&1 \
    && ok "Config cache cleared" \
    || info "Could not clear config cache — run: php artisan config:clear"
fi

if "$NGINX_BIN" -t >/dev/null 2>&1; then
  { systemctl reload nginx 2>/dev/null || "$NGINX_BIN" -s reload 2>/dev/null; } || true
  ok "Nginx validated and reloaded"
else
  info "Nginx config has issues — fine until you create a proxy."
fi

if command -v php >/dev/null 2>&1 && [[ -f "$PANEL_ROOT/artisan" ]]; then
  sudo -u "$WEB_USER" php "$PANEL_ROOT/artisan" p:reverse-proxy:resync >/dev/null 2>&1 \
    && ok "Existing proxies queued for re-sync" \
    || true
fi

echo
ok "Setup complete."
