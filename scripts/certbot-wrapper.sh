#!/usr/bin/env bash
# Installed as /usr/local/sbin/pelican-reverse-proxy-certbot by setup.sh.
# Accepts only the certbot calls the plugin makes and rebuilds them from validated values.

set -euo pipefail

CONFIG_FILE=/etc/pelican-reverse-proxy/certbot.conf

fail() { echo "pelican-reverse-proxy-certbot: $*" >&2; exit 64; }

[[ -r "$CONFIG_FILE" ]] || fail "missing $CONFIG_FILE, re-run setup.sh"
# shellcheck source=/dev/null
source "$CONFIG_FILE"
[[ -x "${CERTBOT_BIN:-}" ]] || fail "CERTBOT_BIN is not executable"
[[ -n "${WEBROOT:-}" ]] || fail "WEBROOT is not set"

DOMAIN_RE='^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$'
EMAIL_RE='^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$'

valid_domain() { [[ ${#1} -le 253 && "$1" =~ $DOMAIN_RE ]]; }

[[ $# -ge 1 ]] || fail "no command given"
action="$1"
shift

case "$action" in
  certonly)
    domain="" cert_name="" email="" webroot="" staging=0
    while [[ $# -gt 0 ]]; do
      case "$1" in
        --webroot|--non-interactive|--agree-tos|--keep-until-expiring|--no-eff-email) shift ;;
        --staging) staging=1; shift ;;
        -w) webroot="${2:-}"; shift 2 ;;
        -d) [[ -z "$domain" ]] || fail "only one domain is allowed"; domain="${2:-}"; shift 2 ;;
        --cert-name) cert_name="${2:-}"; shift 2 ;;
        -m) email="${2:-}"; shift 2 ;;
        *) fail "argument not allowed: $1" ;;
      esac
    done

    valid_domain "$domain" || fail "invalid domain"
    [[ "$cert_name" == "$domain" ]] || fail "--cert-name must match the domain"
    [[ "$email" =~ $EMAIL_RE ]] || fail "invalid e-mail"
    [[ "${webroot%/}" == "${WEBROOT%/}" ]] || fail "webroot must be $WEBROOT"

    args=(certonly --webroot -w "$WEBROOT" -d "$domain" --cert-name "$domain"
      --non-interactive --agree-tos --keep-until-expiring --no-eff-email -m "$email")
    [[ $staging -eq 1 ]] && args+=(--staging)

    exec "$CERTBOT_BIN" "${args[@]}"
    ;;

  delete)
    cert_name=""
    while [[ $# -gt 0 ]]; do
      case "$1" in
        --non-interactive) shift ;;
        --cert-name) cert_name="${2:-}"; shift 2 ;;
        *) fail "argument not allowed: $1" ;;
      esac
    done

    valid_domain "$cert_name" || fail "invalid certificate name"

    exec "$CERTBOT_BIN" delete --non-interactive --cert-name "$cert_name"
    ;;

  *)
    fail "command not allowed: $action"
    ;;
esac
