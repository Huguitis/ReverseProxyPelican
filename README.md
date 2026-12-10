# Reverse Proxy

A [Pelican Panel](https://pelican.dev) plugin that lets users create and manage Nginx reverse proxies for their game servers: point a custom domain at a server allocation, with HTTP-only, Let's Encrypt or manual SSL.

---

## How it works

Users open the **Reverse Proxies** tab on their server, pick a domain and allocation, choose an SSL mode and hit create. The proxy is saved as *Applying* and a queued job writes the vhost, runs `nginx -t` and reloads Nginx. For Let's Encrypt it also answers the ACME challenge and requests the certificate. When the job finishes the proxy turns *Active* (or *Failed* with the reason), and the user gets a notification.

If anything goes wrong the previous vhost is restored, so a failed re-sync never takes a working site offline. Proxies can be edited afterwards (allocation, SSL mode, certificate) without deleting them.

Generated vhosts include HTTP→HTTPS redirects, HTTP/2, TLS 1.2/1.3 and WebSocket upgrade headers by default.

---

## Requirements

- Pelican Panel `1.0.0-rc.5` or newer, with its **queue worker** and **scheduler** (cron) running, as in the standard Pelican install.
- Nginx on the host that terminates traffic (usually the panel host).
- certbot for automatic SSL (`apt install certbot`).

The proxy host must be able to reach each server's allocation `ip:port`. DNS for proxied domains must point at the proxy host. Allocations on a wildcard address (`0.0.0.0` / `::`) can only be used if they have an alias.

---

## Installation

### 1. Install the plugin

Download the latest release zip from [GitHub](https://github.com/Huguitis/ReverseProxyPelican/releases), then in the panel go to **Admin → Plugins → Import**, upload it and install it.

From the command line instead:

```bash
cd /tmp
curl -L -o reverse-proxy.zip https://github.com/Huguitis/ReverseProxyPelican/archive/refs/heads/main.zip
unzip -q reverse-proxy.zip
mv ReverseProxyPelican-main /var/www/pelican/plugins/reverse-proxy
chown -R www-data:www-data /var/www/pelican/plugins/reverse-proxy
cd /var/www/pelican
sudo -u www-data php artisan p:plugin:install reverse-proxy
```

The folder name must be `reverse-proxy`, matching the plugin id. Avoid installing with `git clone`: the panel stores the install state inside `plugin.json`, so `git pull` would conflict on later updates.

Always run `artisan` as the web user (`sudo -u www-data php artisan ...`). Running it as root leaves root-owned files in `storage/` that the panel can no longer write to.

### 2. Run the setup script

The plugin runs as the web user, but Nginx and certbot need root. Run this once as root:

```bash
sudo bash plugins/reverse-proxy/scripts/setup.sh
```

It creates the directories, installs a scoped sudoers rule and a certbot wrapper, adds a certbot renewal hook that reloads Nginx, detects your Nginx version and writes the necessary values to `.env`. Pass the web user explicitly if auto-detection is wrong:

```bash
sudo bash plugins/reverse-proxy/scripts/setup.sh www-data
```

### 3. Set per-server limits and permissions

Every server starts with a proxy limit of 0. Raise it on the admin server-edit page: open the **Reverse Proxies** tab, set **Limit** and save.

Server owners can always manage their proxies. Subusers need the **Reverse Proxies** permissions (read, create, update, delete) in the server's Users page. Admins without root need the **Server Proxy** permissions on their role.

---

## Updating

From 1.1.0 on, new versions appear on **Admin → Plugins** and install with the **Update** button. Importing a newer zip over the installed plugin works too, and keeps its install state.

After updating, restart the queue worker so it picks up the new code:

```bash
sudo -u www-data php artisan queue:restart
```

### Upgrading from 1.0.0

1.0.0 has no update URL, so import the new zip through **Admin → Plugins → Import** (or replace the folder as in the command-line install above), then run:

```bash
cd /var/www/pelican
sudo -u www-data php artisan migrate --force
sudo -u www-data php artisan optimize:clear
sudo -u www-data php artisan queue:restart
sudo bash plugins/reverse-proxy/scripts/setup.sh
```

Re-running `setup.sh` is required: it replaces the old sudoers rule, which allowed any certbot arguments, with the restricted wrapper, and installs the renewal hook so renewed certificates are actually served.

Subusers lose access to proxies until they are given the new **Reverse Proxies** permissions.

---

## Configuration

Most settings can be changed from the plugin's settings page (admin → Plugins → Reverse Proxy). They are stored in `.env`:

| `.env` key | Default | Description |
|---|---|---|
| `REVERSE_PROXY_SITES_PATH` | `/etc/nginx/pelican-proxy/sites` | Where vhost files are written. |
| `REVERSE_PROXY_CERTS_PATH` | `/etc/nginx/pelican-proxy/certs` | Where manual certificates are stored. |
| `REVERSE_PROXY_TEST_COMMAND` | `nginx -t` | Validation command run before every reload. |
| `REVERSE_PROXY_RELOAD_COMMAND` | `nginx -s reload` | Nginx reload command. |
| `REVERSE_PROXY_NGINX_CONFIG` | `/etc/nginx/nginx.conf` | Main Nginx config, followed through its includes to find domains other sites already serve. |
| `REVERSE_PROXY_COMMAND_TIMEOUT` | `120` | Max seconds for any shell command. |
| `REVERSE_PROXY_HTTP2_DIRECTIVE` | `false` | Use `http2 on;` (Nginx 1.25.1+) instead of `listen ... http2`. |
| `REVERSE_PROXY_WEBSOCKETS` | `true` | Include WebSocket upgrade headers. |
| `REVERSE_PROXY_HSTS` | `false` | Send HSTS header on SSL vhosts. |
| `REVERSE_PROXY_EXTRA_LOCATION` | – | Extra directives injected into each `location /`. |
| `REVERSE_PROXY_ALLOWED_DOMAINS` | – | Comma separated. If set, only these domains and their subdomains are accepted. |
| `REVERSE_PROXY_BLOCKED_DOMAINS` | – | Comma separated domains (and their subdomains) that can never be used. |
| `REVERSE_PROXY_DNS_CHECK` | `true` | Require the domain to resolve before a proxy is created. |
| `REVERSE_PROXY_PUBLIC_IPS` | – | Comma separated. If set, the domain must resolve to one of these IPs. |
| `REVERSE_PROXY_LETSENCRYPT` | `false` | Enable the Let's Encrypt SSL mode. |
| `REVERSE_PROXY_LETSENCRYPT_EMAIL` | – | Contact email for ACME (required for LE). |
| `REVERSE_PROXY_LETSENCRYPT_WEBROOT` | `/var/www/letsencrypt` | Webroot the ACME challenge is served from. Re-run `setup.sh` after changing it. |
| `REVERSE_PROXY_LETSENCRYPT_LIVE` | `/etc/letsencrypt/live` | certbot's live certificate directory. |
| `REVERSE_PROXY_CERTBOT` | `certbot` | certbot command. `setup.sh` points it at the wrapper. |
| `REVERSE_PROXY_LETSENCRYPT_STAGING` | `false` | Use the LE staging endpoint while testing. |
| `REVERSE_PROXY_LETSENCRYPT_DELETE` | `false` | Run `certbot delete` when a proxy is removed or stops using LE. |
| `REVERSE_PROXY_PROBE_HOST` | `127.0.0.1` | Address used to read the certificate Nginx serves. |
| `REVERSE_PROXY_EXPIRY_WARNING_DAYS` | `14` | Certificates expiring sooner are highlighted. |

The panel's own domain and every node FQDN are always rejected. So is any domain another Nginx site on the host already serves, including through wildcard (`*.example.com`, `.example.com`, `www.example.*`) and regex server names. Catch-all regexes are ignored.

---

## SSL modes

- **None**: plain HTTP proxy on port 80.
- **Let's Encrypt**: certbot obtains the certificate and its timer renews it; the renewal hook reloads Nginx. Port 80 must be open and the domain must already resolve to this host.
- **Manual**: paste a PEM full-chain certificate and private key. The plugin checks that the key matches, that the certificate covers the domain and that it has not expired. The key is stored on disk with `0600` permissions and never saved to the database.

Certificate expiry dates are shown in the proxy list and refreshed daily.

---

## Allocation changes and transfers

A proxy always points at an allocation of its own server. If that allocation is removed from the server (released, deleted, or left behind by a transfer), the plugin takes the vhost down within a few minutes and marks the proxy *Allocation lost*, so a domain can never end up forwarding to someone else's server. Edit the proxy and pick a new allocation to bring it back.

---

## Commands

| Command | Description |
|---|---|
| `php artisan p:reverse-proxy:resync [--server=ID] [--sync]` | Rebuild the vhosts of every proxy, e.g. after changing settings. Queued by default. |
| `php artisan p:reverse-proxy:reconcile` | Take orphaned proxies offline and delete vhost files no proxy owns. Runs every 5 minutes. |
| `php artisan p:reverse-proxy:certificates` | Refresh certificate expiry dates. Runs daily. |

---

## Security notes

- The web user can only run `nginx -t`, `nginx -s reload` and `/usr/local/sbin/pelican-reverse-proxy-certbot` as root. The wrapper accepts only the exact certbot calls the plugin makes, so certbot hook options cannot be passed through it.
- The web user owns the vhost directory, which Nginx (running as root) includes. Treat the panel's web user as trusted, as with any panel that manages Nginx.

---

## License

MIT, see [LICENSE](LICENSE).
