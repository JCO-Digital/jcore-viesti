#!/usr/bin/env bash
# Runs the plugin in a real WordPress against a real router. Nothing leaves this
# machine: Mailpit plays the provider. Needs Docker, Go and a checkout of
# viesti-router. Everything it creates is removed at the end.
#
#   ROUTER_DIR=~/Projects/Devops/mail-routing PLUGINS_DIR=<folder with two-factor, mailgun and smtp2go> tests/e2e.sh
set -euo pipefail
: "${ROUTER_DIR:?set ROUTER_DIR}" "${PLUGINS_DIR:?set PLUGINS_DIR}"
here=$(cd "$(dirname "$0")/.." && pwd)
tmp=$(mktemp -d); id=viesti-e2e-$$
db_port=33199 smtp_port=18125 pit_port=18126 router_port=18127
router_pid=
cleanup() {
	[ -z "$router_pid" ] || kill "$router_pid" 2>/dev/null || true
	docker rm -f "$id-db" "$id-pit" "$id-wp" >/dev/null 2>&1 || true
	rm -rf "$tmp"
}
trap cleanup EXIT

docker run -d --name "$id-db" --tmpfs /var/lib/mysql -e MARIADB_ROOT_PASSWORD=x -e MARIADB_DATABASE=wp -p 127.0.0.1:$db_port:3306 mariadb:lts >/dev/null
docker run -d --name "$id-pit" -e MP_SMTP_AUTH_ACCEPT_ANY=1 -e MP_SMTP_AUTH_ALLOW_INSECURE=1 \
	-p 127.0.0.1:$smtp_port:1025 -p 127.0.0.1:$pit_port:8025 axllent/mailpit:v1 >/dev/null
(cd "$ROUTER_DIR" && go build -o "$tmp/bin/" ./cmd/...) &
mkdir "$tmp/wp" && docker run --rm --entrypoint tar wordpress:latest -C /usr/src/wordpress -c . | tar -x -C "$tmp/wp"
wait $!
mkdir -p "$tmp/wp/wp-content/plugins/jcore-viesti"
docker run -d --init --name "$id-wp" --network host --user "$(id -u):$(id -g)" -e HOME=/tmp --entrypoint sleep \
	-v "$tmp/wp:/var/www/html" -v "$here:/var/www/html/wp-content/plugins/jcore-viesti:ro" -w /var/www/html \
	jcodigi/wordpress:8.3 infinity >/dev/null

cat > "$tmp/router.yaml" <<-YAML
	server: {listen: "127.0.0.1:$router_port", db_path: "$tmp/router.db"}
	providers: [{name: pit, type: smtp, smtp_addr: "127.0.0.1:$smtp_port", username: u, password: p, insecure: true}]
	staging: {from: staging@our.fi}
	backup: {interval: 0s}
YAML
export VIESTI_ROUTER_CONFIG=$tmp/router.yaml MAILCTL_URL=http://127.0.0.1:$router_port
MAILCTL_TOKEN=$("$tmp/bin/viesti-router" token e2e); export MAILCTL_TOKEN
ctl() { "$tmp/bin/mailctl" "$@"; }
router_start() {
	"$tmp/bin/viesti-router" 2>>"$tmp/router.log" & router_pid=$!
	for _ in $(seq 50); do curl -fs "$MAILCTL_URL/healthz" >/dev/null && return; sleep .1; done; return 1
}
router_stop() { kill "$router_pid"; wait "$router_pid" || true; router_pid=; }
wp() {
	docker exec "$id-wp" wp "$@"
}
check() { wp eval-file wp-content/plugins/jcore-viesti/tests/e2e.php "$@"; }
code() { ctl --json site enrol "$1" | sed -n 's/.*"code": "\(.*\)".*/\1/p'; }
fails() { if "$@" >"$tmp/out" 2>&1; then echo "FAIL: should have failed: $*"; exit 1; fi; }
step() { echo "== $* (${SECONDS}s)"; }

router_start
for d in example.com our.fi; do ctl domain route $d pit >/dev/null; done
for _ in $(seq 60); do docker exec "$id-db" healthcheck.sh --connect >/dev/null 2>&1 && break; sleep .5; done
for p in two-factor mailgun smtp2go; do cp -rL "$PLUGINS_DIR/$p" "$tmp/wp/wp-content/plugins/"; done
wp config create --dbname=wp --dbuser=root --dbpass=x --dbhost=127.0.0.1:$db_port --quiet
wp core install --url=https://example.com --title='Töst & Co' --admin_user=admin --admin_email=admin@client.fi --skip-email --quiet
wp plugin activate mailgun jcore-viesti two-factor --quiet
site=$(ctl --json site add --url https://www.example.com --domain example.com --from wp@example.com | sed -n 's/.*"id": "\(.*\)".*/\1/p')

step "provisioning next to the Mailgun plugin"
fails wp jcore-viesti enable
fails wp jcore-viesti enrol wrong --router="$MAILCTL_URL"
wp jcore-viesti enrol "$(code "$site")" --router="$MAILCTL_URL"
[ "$(wp config get JCORE_VIESTI_KEY | cut -c1-4)" = mrs_ ]
wp jcore-viesti test ok@x.fi
check standby
docker exec "$id-wp" ln -s /var/www/html /tmp/linked
linked() { docker exec -w /tmp "$id-wp" wp --path=/tmp/linked eval-file /var/www/html/wp-content/plugins/jcore-viesti/tests/e2e.php symlink "$1"; }
wp eval 'update_option( "mailgun", array( "useAPI" => "1", "apiKey" => "x", "domain" => "example.com" ) );'
linked wp-content/plugins/mailgun/includes/wp-mail-api.php
wp plugin deactivate mailgun --quiet
linked ''
wp jcore-viesti enable

step "production mail"
wp plugin activate smtp2go --quiet
check production "$pit_port"
wp plugin deactivate smtp2go --quiet

step "router down, then back"
router_stop
check outage-send
router_start
wp jcore-viesti flush
check outage-after "$pit_port"

step "revoked key, then a new one"
ctl site revoke "$site"
check revoked
wp jcore-viesti enrol "$(code "$site")"
[ "$(grep -c JCORE_VIESTI_KEY "$tmp/wp/wp-config.php")" = 1 ]
wp jcore-viesti flush

step "refused sender"
ctl site set "$site" --policy reject >/dev/null
check refused
ctl site set "$site" --policy rewrite >/dev/null

step "staging"
ctl site set "$site" --environment staging >/dev/null
check staging "$pit_port"
wp jcore-viesti test someone@x.fi

step "copy of the site with its key"
ctl site set "$site" --environment production >/dev/null
wp option update home https://copy.dev.example.net --quiet
check copy "$pit_port"
wp option update home https://example.com --quiet

step "read-only wp-config.php"
wp config delete JCORE_VIESTI_KEY --quiet
chmod 444 "$tmp/wp/wp-config.php"
wp jcore-viesti enrol "$(code "$site")"
check database-key
chmod 644 "$tmp/wp/wp-config.php"

step "local environment"
wp config set WP_ENVIRONMENT_TYPE local --quiet
check local
wp config delete WP_ENVIRONMENT_TYPE --quiet

step "multisite"
wp core multisite-convert --quiet
wp plugin activate jcore-viesti --network --quiet
# Network settings live elsewhere, so a converted site starts in standby.
wp jcore-viesti enrol "$(code "$site")" --router="$MAILCTL_URL"
wp jcore-viesti enable
wp site create --slug=sub --quiet
wp --url=https://example.com/sub/ eval-file wp-content/plugins/jcore-viesti/tests/e2e.php multisite "$pit_port"

step "uninstall"
wp eval 'define( "WP_UNINSTALL_PLUGIN", "x" ); include WP_PLUGIN_DIR . "/jcore-viesti/uninstall.php"; global $wpdb; if ( $wpdb->get_var( "SHOW TABLES LIKE \"%viesti%\"" ) || get_site_option( "jcore_viesti_settings" ) ) { exit( 1 ); }'
[ ! -s "$tmp/wp/wp-content/debug.log" ] || { cat "$tmp/wp/wp-content/debug.log"; exit 1; }
echo "All good."
