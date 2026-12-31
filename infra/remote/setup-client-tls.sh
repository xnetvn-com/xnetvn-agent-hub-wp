#!/usr/bin/env bash
# Owned-container TLS fixture. Private key never leaves the container or web root boundary.
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab fixture required.\n' >&2; exit 2; }
site="${1:-wp69}"
case "$site" in
  wp69|wp71) ;;
  *) printf 'Usage: %s [wp69|wp71]\n' "$0" >&2; exit 2;;
esac
alias="${XNETVN_RTL_ALIAS:-}"
domain="${XNETVN_RTL_DOMAIN:-}"
fixture_dir=/opt/xnetvn/client-tls
cert="$fixture_dir/server-$site.crt"
key="$fixture_dir/server-$site.key"
vhost="xnetvn-client-tls-$site"
install -d -m 0700 "$fixture_dir"
sans="DNS:$site"
if [[ -n "$alias" && "$alias" != "$site" ]]; then
  sans="$sans,DNS:$alias"
fi
if [[ -n "$domain" && "$domain" != "$site" && "$domain" != "$alias" ]]; then
  sans="$sans,DNS:$domain"
fi
if [[ ! -e "$cert" && ! -e "$key" ]]; then
  umask 077
  openssl req -x509 -newkey rsa:2048 -sha256 -nodes -days 7 \
    -subj "/CN=$site" -addext "subjectAltName=$sans" \
    -keyout "$key" -out "$cert" >/dev/null 2>&1
fi
[[ -f "$cert" && -f "$key" && ! -L "$cert" && ! -L "$key" ]] || exit 2
openssl x509 -in "$cert" -noout -checkend 86400 >/dev/null
# openssl returns 0 for a host mismatch too, so read its answer.
certificate_covers() {
  [[ "$(openssl x509 -in "$cert" -noout -checkhost "$1")" == *'does match certificate'* ]] || {
    printf 'The client test certificate does not cover %s.\n' "$1" >&2
    exit 2
  }
}
certificate_covers "$site"
if [[ -n "$alias" ]]; then
  certificate_covers "$alias"
fi
chmod 0600 "$key"
a2enmod ssl >/dev/null
{
  printf '<VirtualHost *:443>\n'
  printf '    ServerName %s\n' "$site"
  if [[ -n "$alias" && "$alias" != "$site" ]]; then
    printf '    ServerAlias %s\n' "$alias"
  fi
  if [[ -n "$domain" && "$domain" != "$site" && "$domain" != "$alias" ]]; then
    printf '    ServerAlias %s\n' "$domain"
  fi
  printf '    DocumentRoot /var/www/html\n'
  printf '    SSLEngine on\n'
  printf '    SSLProtocol -all +TLSv1.2 +TLSv1.3\n'
  printf '    SSLCertificateFile %s\n' "$cert"
  printf '    SSLCertificateKeyFile %s\n' "$key"
  printf '    <Directory /var/www/html>\n'
  printf '        AllowOverride All\n'
  printf '        Require all granted\n'
  printf '    </Directory>\n'
  printf '</VirtualHost>\n'
} > "/etc/apache2/sites-available/$vhost.conf"
a2ensite "$vhost" >/dev/null
apache2ctl configtest
apache2ctl graceful
printf 'Owned-container TLS fixture ready.\n'
