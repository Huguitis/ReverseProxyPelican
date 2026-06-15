#!/usr/bin/env bash
set -euo pipefail

err()  { printf '\033[31m✗ %s\033[0m\n' "$*" >&2; }
ok()   { printf '\033[32m✓ %s\033[0m\n' "$*"; }
info() { printf '  %s\n' "$*"; }

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PLUGIN_DIR="$(dirname "$SCRIPT_DIR")"
PANEL_ROOT="$(cd "$PLUGIN_DIR/../.." && pwd)"
ENV_FILE="$PANEL_ROOT/.env"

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
ok "nginx:   $NGINX_BIN"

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

mkdir -p "$SITES_PATH" "$CERTS_PATH" "$WEBROOT"
chown -R "$WEB_USER:$WEB_USER" "$SITES_PATH" "$CERTS_PATH" "$WEBROOT"
chmod 750 "$CERTS_PATH"
chmod 755 "$(dirname "$SITES_PATH")" 2>/dev/null || true
ok "Directories ready: $SITES_PATH, $CERTS_PATH, $WEBROOT"

SUDOERS_FILE="/etc/sudoers.d/pelican-reverse-proxy"
TMP_SUDOERS="$(mktemp)"
{
  echo "$WEB_USER ALL=(root) NOPASSWD: $NGINX_BIN -t, $NGINX_BIN -s reload"
  if [[ -n "$CERTBOT_BIN" ]]; then
    echo "$WEB_USER ALL=(root) NOPASSWD: $CERTBOT_BIN *"
  fi
} > "$TMP_SUDOERS"
chmod 0440 "$TMP_SUDOERS"
if visudo -cf "$TMP_SUDOERS" >/dev/null; then
  mv "$TMP_SUDOERS" "$SUDOERS_FILE"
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

set_env REVERSE_PROXY_SITES_PATH    "$SITES_PATH"
set_env REVERSE_PROXY_CERTS_PATH    "$CERTS_PATH"
set_env REVERSE_PROXY_TEST_COMMAND  "sudo $NGINX_BIN -t"
set_env REVERSE_PROXY_RELOAD_COMMAND "sudo $NGINX_BIN -s reload"
if [[ -n "$CERTBOT_BIN" ]]; then
  set_env REVERSE_PROXY_CERTBOT             "sudo $CERTBOT_BIN"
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

echo
ok "Setup complete."
