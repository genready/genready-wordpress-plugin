#!/usr/bin/env bash
# Tests of the check for refused bots on real sites: Apache, MySQL, WordPress and real security plugins.
#
# Usage: run.sh <job> <zip of the plugin>     (the jobs are the functions job_* below)
#
# It runs in a job of .github/workflows/bots-integration.yml, never on another machine: it changes Apache and MySQL.
# checks.tsv lists all checks. A "gate" stops the release. Each check writes results/<job>/result-<id>.json through
# check.php, which holds every decision. A check that did not run counts as failed, so nothing here has to be careful:
# a site that breaks stops, and the next one starts.
#
# How a visit gets its address: Apache takes it from the header X-Test-Ip (mod_remoteip), as behind a proxy. When EDGE has
# an address of Cloudflare, PHP gets that one, and the address of the visitor is only in the headers of Cloudflare.
set -uo pipefail
[ "${GITHUB_ACTIONS:-}" = true ] || { echo "This script changes Apache and MySQL. It runs in GitHub Actions only." >&2; exit 2; }

HERE=$(cd "$(dirname "$0")" && pwd)
# Everybody can read the log of a job. So all output of this script goes through the mask for addresses.
if [ "${MASKED:-}" != yes ]; then
	MASKED=yes bash "$HERE/run.sh" "$@" 2>&1 | php "$HERE/check.php" clean
	codes=("${PIPESTATUS[@]}")
	exit $((codes[0] ? codes[0] : codes[1]))
fi

JOB=$1
ZIP=$2
RESULTS=$HERE/../../results
OUT=$RESULTS/$JOB
ROOT=/var/www/site          # No path has our name in it: each log line with "genready" must be from the plugin.
LOGS=/var/log/site
HOST=bots.example.com
URL=http://$HOST
COOKIES=/tmp/cookies.txt
VISITOR=198.51.100.7        # Documentation addresses, never a real visitor.
STRANGER=203.0.113.9
TABLE=wp_genready_bot_visits
FILE=$ROOT/wp-content/mu-plugins/0-genready-bots.php
AIOS=all-in-one-wp-security-and-firewall
mkdir -p "$OUT" && OUT=$(cd "$OUT" && pwd)

# What the jobs change. Default: the newest WordPress, PHP as a module of Apache, MySQL of the runner.
FPM=no; DATABASE=mysql; WORDPRESS=latest; OFF=
NONCE=; NAME=; ANSWER=; PRIVACY=; EDGE=
case $JOB in
	site-mariadb) DATABASE=mariadb ;;
	site-fpm) FPM=yes ;;
	aios) OFF=gethostbyaddr ;;
	old) FPM=yes; WORDPRESS=6.5; OFF=gethostbyaddr ;;   # The workflow installs PHP 7.4 for it.
esac

check() { php "$HERE/check.php" "$@"; }
clock() { echo "$(date +%T) $*"; }
wp() { sudo -u www-data env HOME=/tmp/www php -d memory_limit=512M /usr/local/bin/wp --path="$ROOT" "$@"; }
sql() { sudo mysql --batch --raw --skip-column-names site -e "$1"; }

# result <id> <state> <evidence>
result() { echo "== $1: $2: $3"; check result "$OUT" "$1" "$2" "[$SITE] $3"; }
# verdict <id> <arguments of check.php>
verdict() {
	local id=$1 line; shift
	line=$(check "$@") || line=$'fail\tthe check itself broke'
	result "$id" "${line%%$'\t'*}" "${line#*$'\t'}"
}

# ---------------------------------------------------------------- The server

packages() {
	local name missing=() names=(apache2 php-mysql php-curl php-xml php-mbstring php-zip php-gd php-intl libapache2-mod-php)
	local options=(-y -qq --no-install-recommends -o Acquire::Retries=3 -o Acquire::http::Timeout=15 -o Acquire::https::Timeout=15)
	[ "$FPM" = yes ] && names=("${names[@]:0:8}" php-fpm)
	[ "$JOB" = old ] && names=(apache2)
	for name in "${names[@]}"; do
		[ "$(dpkg-query -W -f='${db:Status-Status}' "$name" 2>/dev/null)" = installed ] || missing+=("$name")
	done
	clock "missing packages: ${missing[*]:-none}"
	[ ${#missing[@]} -eq 0 ] && return 0
	sudo rm -f /var/lib/man-db/auto-update   # No index of manual pages: it takes a minute.
	sudo timeout 90 apt-get update -qq "${options[@]:3}" || sudo timeout 90 apt-get update -qq "${options[@]:3}"
	for name in 1 2 3; do sudo timeout 90 apt-get install -d "${options[@]}" "${missing[@]}" >/dev/null && break; done
	sudo env DEBIAN_FRONTEND=noninteractive NEEDRESTART_SUSPEND=1 apt-get install "${options[@]}" "${missing[@]}" >/dev/null
}

# php_ini [line...]: our settings of PHP, and these lines. 128M is the default of PHP. The PHP 7.4 of the runner has no limit.
php_ini() {
	printf '%s\n' opcache.enable=1 opcache.revalidate_freq=0 display_errors=0 memory_limit=128M "disable_functions=$OFF" "$@" | sudo tee "$INI/99-test.ini" >/dev/null
	restart
}
restart() {
	[ "$FPM" = no ] || sudo systemctl restart "php$PHP-fpm" || return 1
	sudo systemctl restart apache2
}

database() {
	if [ "$DATABASE" = mariadb ]; then
		docker run -d --name mariadb -e MARIADB_ROOT_PASSWORD=root -p 127.0.0.1:3306:3306 mariadb:11.8@sha256:2b25eed044d8a905fc485627cd479a424b44561ae5f5a39b63cc3e89edbb20d8 >/dev/null || return 1
		DB_HOST=127.0.0.1
	else
		sudo systemctl start mysql || return 1
		DB_HOST=localhost
	fi
	# The runner image gives the root user of MySQL the public password "root".
	printf '[client]\nuser=root\npassword=root\nhost=%s\n' "$DB_HOST" | sudo tee /root/.my.cnf >/dev/null
	for _ in $(seq 60); do sudo mysql -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 1; done
	sudo mysql -e "CREATE DATABASE site; CREATE USER site@'%' IDENTIFIED BY 'site'; CREATE USER site@localhost IDENTIFIED BY 'site'; GRANT ALL ON site.* TO site@'%'; GRANT ALL ON site.* TO site@localhost;"
}

# The PHP of the web server can have another version than the one of the command line. Sets $PHP.
web_php() {
	local line; line=$(php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;')
	if [ "$JOB" = old ]; then
		PHP=7.4
	elif [ "$FPM" = yes ]; then
		PHP=$(for file in /etc/php/*/fpm; do [ -d "$file" ] && basename "$(dirname "$file")"; done | sort -V | tail -n 1)
	else
		PHP=$(for file in /etc/apache2/mods-available/php*.load; do [ -e "$file" ] && basename "$file" .load; done | sed 's/^php//' | sort -V | tail -n 1)
	fi
	clock "PHP: ${PHP:-none} for the web server, $line for the command line"
	[ -n "$PHP" ]
}

server() {
	local phar=https://github.com/wp-cli/wp-cli/releases/download/v3.0.1/wp-cli-3.0.1.phar handler= file
	packages || return 1
	clock 'packages are here'
	web_php || return 1
	curl -fsSLo /tmp/wp.phar "$phar" || return 1
	echo "$(curl -fsSL "$phar.sha256" | cut -d' ' -f1)  /tmp/wp.phar" | sha256sum -c - || return 1
	sudo install -m 755 /tmp/wp.phar /usr/local/bin/wp
	echo "127.0.0.1 $HOST" | sudo tee -a /etc/hosts >/dev/null
	sudo install -d -o www-data -g www-data "$ROOT" "$LOGS" /var/test /tmp/www
	sudo install -m 644 "$ZIP" /tmp/www/plugin.zip
	for file in /etc/apache2/mods-enabled/php*.load; do
		[ -e "$file" ] && sudo a2dismod -qf "$(basename "$file" .load)"
	done
	if [ "$FPM" = yes ]; then
		INI=/etc/php/$PHP/fpm/conf.d
		handler="<FilesMatch \"\\.php\$\">
			SetHandler \"proxy:unix:/run/php/php$PHP-fpm.sock|fcgi://localhost\"
		</FilesMatch>"
		sudo a2dismod -qf mpm_prefork mpm_worker
		sudo a2enmod -q mpm_event proxy_fcgi rewrite remoteip headers expires setenvif access_compat || return 1
	else
		INI=/etc/php/$PHP/apache2/conf.d
		sudo a2dismod -qf mpm_event mpm_worker
		sudo a2enmod -q mpm_prefork "php$PHP" rewrite remoteip headers expires setenvif access_compat || return 1
	fi
	echo 'Listen 127.0.0.1:80' | sudo tee /etc/apache2/ports.conf >/dev/null
	sudo tee /etc/apache2/sites-available/site.conf >/dev/null <<-CONF
		<VirtualHost 127.0.0.1:80>
			ServerName $HOST
			DocumentRoot $ROOT
			RemoteIPHeader X-Test-Ip
			RemoteIPInternalProxy 127.0.0.1
			<Directory $ROOT>
				AllowOverride All
				Require all granted
			</Directory>
			$handler
			ErrorLog $LOGS/apache.log
			LogFormat "%{X-Pair}i %{X-Arm}i %>s %D" pairs
			CustomLog $LOGS/pairs.log pairs
		</VirtualHost>
	CONF
	# The runner loads Xdebug, which slows each page.
	sudo find /etc/php -path '*/conf.d/*' \( -name '*xdebug.ini' -o -name '*pcov.ini' \) -delete
	sudo a2dissite -q 000-default; sudo a2ensite -q site || return 1
	database || return 1
	php_ini || return 1
	sudo -u www-data env HOME=/tmp/www wp core download --version="$WORDPRESS" --path=/tmp/www/core --quiet || return 1
	{
		apache2 -v | head -1
		sudo mysql -Ne 'SELECT CONCAT("Database ", VERSION())'
		sudo -u www-data env HOME=/tmp/www wp core version --path=/tmp/www/core | sed 's/^/WordPress /'
	} > "$OUT/versions.txt"
	clock 'the server is ready'
}

# ---------------------------------------------------------------- One site

# site <name> [plugin]: a new WordPress with an empty database, GenReady, and one other plugin. The check is on.
site() {
	SITE=$1; DIR=$OUT/$SITE; PRIVACY=; mkdir -p "$DIR"
	clock "site $SITE"
	sudo find "$ROOT" /var/test -mindepth 1 -delete
	sudo find "$LOGS" -type f -exec truncate -s 0 {} +
	sudo mysql -e 'DROP DATABASE IF EXISTS site; CREATE DATABASE site'
	sudo -u www-data cp -a /tmp/www/core/. "$ROOT/"
	php_ini || return 1   # Empties the opcode cache too.
	wp config create --dbname=site --dbuser=site --dbpass=site --dbhost="$DB_HOST" --quiet &&
		wp config set DISABLE_WP_CRON true --raw --quiet &&
		wp config set AUTOMATIC_UPDATER_DISABLED true --raw --quiet &&
		wp config set WP_DEBUG true --raw --quiet &&
		wp config set WP_DEBUG_DISPLAY false --raw --quiet &&
		wp config set WP_DEBUG_LOG "$LOGS/php.log" --quiet &&
		wp core install --url="$URL" --title=Test --admin_user=admin --admin_password=password --admin_email="admin@$HOST" --skip-email --quiet || return 1
	sudo install -o www-data -g www-data -m 644 "$HERE/site.php" "$ROOT/"
	# The name is that of a part of the configuration. The tab reports any other file that runs before WordPress.
	sudo install -o www-data -g www-data -m 644 "$HERE/caught.php" "$ROOT/wp-config-caught.php"
	# Not in the speed test: it measures the plugin alone.
	[ "$SITE" = speed ] || sudo sed -i "/all, stop editing/i require '$ROOT/wp-config-caught.php';" "$ROOT/wp-config.php"
	step permalinks || return 1
	wp plugin install /tmp/www/plugin.zip --activate --quiet || return 1
	if [ -n "${2:-}" ]; then
		wp plugin install "$2" --activate --quiet || return 1
		step plugin "$2" || return 1
		echo "$ANSWER" | sed -E 's/.*"note":"([^"]*)".*/\1/' >> "$OUT/versions.txt"
		NAME=$(tail -n 1 "$OUT/versions.txt" | sed 's/ version [^ ]*$//')
	fi
	step state "$([ "$FPM" = yes ] && echo fpm)" || return 1
	[[ $ANSWER == *"\"php\":\"$PHP."* ]] || { echo "The web server does not run PHP $PHP."; return 1; }
	echo "$ANSWER" | sed -E 's/.*"php":"([^"]*)".*/PHP \1/' >> "$OUT/versions.txt"
	login && rest on && [ "$(kept)" = 'file table option event' ]
}

# from <address of the visitor>: the headers of a request, in $FROM.
from() {
	FROM=(-H "X-Test-Ip: ${EDGE:-$1}")
	[ -z "$EDGE" ] || FROM+=(-H "CF-Connecting-IP: $1" -H "X-Forwarded-For: $1")
}
# step <name> [value]: one step of site.php, as the administrator, through Apache. The answer goes to $ANSWER.
step() {
	local jar=(); from $VISITOR
	[ "$1" = login ] && jar=(-c "$COOKIES")
	ANSWER=$(curl -s -m 90 "${jar[@]}" -A "$(check agent browser)" "${FROM[@]}" -G --data-urlencode "step=$1" --data-urlencode "value=${2:-}" "$URL/site.php")
	echo "$1: $ANSWER" | tee -a "$DIR/steps.txt"
	[[ $ANSWER == *'"ok":true'* ]]
}
# admin <curl arguments>: a request of the browser of the administrator.
admin() { from $VISITOR; curl -s -m 90 -b "$COOKIES" -A "$(check agent browser)" "${FROM[@]}" "$@"; }
# Follows redirects on the test site. The site has no HTTPS, so a redirect to a page of a vendor (https) stops here.
FOLLOW=(-L --max-redirs 5 --proto-redir =http)
# page <file> <path>: a page of the admin as it is, without redirects. Prints the seconds. An answer that is not 200 leaves no
# page: the file, and the log of the job, then say the status and where the answer points to.
page() {
	local code seconds target
	rm -f "$1"
	read -r code seconds target <<<"$(admin -o "$1" -w '%{http_code} %{time_total} %{redirect_url}' "$URL/wp-admin/$2")"
	if [ "$code" != 200 ]; then
		echo "wp-admin/$2: status ${code:-none}, Location: $(sed -E 's#^https?://[^/]*##' <<<"${target:-none}")" | tee "$1" | tee -a "$DIR/steps.txt" >&2
	fi
	echo "${seconds:-0}"
}
login() {
	step login || return 1
	# Some plugins send the first visit of the administrator to a welcome page. This visit takes that.
	admin "${FOLLOW[@]}" -o /dev/null "$URL/wp-admin/"
	page /tmp/nonce.txt 'admin-ajax.php?action=rest-nonce' >/dev/null
	NONCE=$(cat /tmp/nonce.txt)
	[[ $NONCE =~ ^[0-9a-f]{10}$ ]]
}
# rest <on|off>: the button of the tab. The answer goes to $ANSWER.
rest() {
	ANSWER=$(admin -X POST -H "X-WP-Nonce: $NONCE" "$URL/wp-json/genready/v1/bots/$1")
	echo "bots/$1: $ANSWER" | tee -a "$DIR/steps.txt"
	[[ $ANSWER == '{"ok":true}' ]]
}
# visits <how many> <bot> <address> [path]: prints the status codes.
visits() {
	local agent codes='' i; agent=$(check agent "$2"); from "$3"
	for ((i = 0; i < $1; i++)); do
		codes+=" $(curl -s -m 60 -o /tmp/body -w '%{http_code}' -A "$agent" "${FROM[@]}" "$URL${4:-/}")"
	done
	echo "${codes# }"
}
# bot <how many> <bot> [path]: visits from a published address of the bot.
bot() { visits "$1" "$2" "$(check address "$2")" "${3:-/}"; }
counted() { sql "SELECT COALESCE(SUM(visits), 0) FROM $TABLE WHERE ${1:-1}"; }

# tab <name>: saves what the tab says as $DIR/tab-<name>.txt. Prints the seconds.
tab() {
	page /tmp/tab.html 'options-general.php?page=genready&tab=bots'
	check flat /tmp/tab.html > "$DIR/tab-$1.txt"
}
# says <id> <name of the tab> <answers of the visits> <wanted answers> <wanted lines...>
says() {
	local id=$1 name=$2; shift 2
	tab "$name" >/dev/null
	verdict "$id" says "$DIR/tab-$name.txt" "$@"
}

# What the check keeps on the site.
kept() {
	local all=()
	sudo test -e "$FILE" && all+=(file)
	[ -n "$(sql "SHOW TABLES LIKE '$TABLE'")" ] && all+=(table)
	[ -n "$(sql "SELECT 1 FROM wp_options WHERE option_name = 'genready_bots_on'")" ] && all+=(option)
	[ -n "$(sql "SELECT 1 FROM wp_options WHERE option_name = 'cron' AND option_value LIKE '%genready%'")" ] && all+=(event)
	echo "${all[*]:-nothing}"
}
# Every trace of the plugin, by name. For the state after its removal.
traces() {
	{
		sudo find "$ROOT/wp-content" -iname '*genready*'
		sql "SELECT table_name FROM information_schema.tables WHERE table_name LIKE '%genready%'"
		sql "SELECT option_name FROM wp_options WHERE option_name LIKE '%genready%' OR (option_name = 'cron' AND option_value LIKE '%genready%')"
		sql "SELECT meta_key FROM wp_usermeta WHERE meta_key LIKE '%genready%'"
	} | sort -u | paste -sd' '
}

# Gate: no address in our table, options, texts or the PHP log. Call it while the check is on and has counts.
privacy() {
	PRIVACY=done
	sql "SELECT * FROM $TABLE" > "$DIR/rows.txt"
	sql "SELECT CONCAT(name, '\t', REPLACE(REPLACE(value, '\n', ' '), '\t', ' ')) FROM (SELECT option_name AS name, option_value AS value FROM wp_options UNION ALL SELECT meta_key, meta_value FROM wp_usermeta) AS all_values WHERE name LIKE '%genready%'" > "$DIR/options.txt"
	sudo cat "$LOGS/php.log" > "$DIR/php-log.txt"
	verdict no-address leaks "$(sql "SELECT GROUP_CONCAT(column_name ORDER BY ordinal_position SEPARATOR ' ') FROM information_schema.columns WHERE table_schema = 'site' AND table_name = '$TABLE'")" \
		"$DIR/rows.txt" "$DIR/options.txt" "$DIR/php-log.txt" "$DIR"/tab-*.txt
}
# Gate: no warning from our plugin in the logs of PHP and Apache. The last step on each site, also on one that broke.
finish() {
	step log "test message of $SITE"
	sudo cat "$LOGS/php.log" > "$DIR/php-log.txt"
	sudo cat "$LOGS/apache.log" > "$DIR/apache-log.txt"
	verdict no-warning warnings "test message of $SITE" "$DIR/php-log.txt" "$DIR/apache-log.txt"
	sudo cat /var/test/caught.txt > "$DIR/caught.txt"
	verdict recorder-quiet quiet "test message of $SITE" "$DIR/caught.txt" "$(sudo test -e /var/test/quiet-start.php && echo yes)"
	tail -n 200 "$DIR/php-log.txt" > /tmp/tail && cp /tmp/tail "$DIR/php-log.txt"
	sudo cat "$ROOT/.htaccess" > "$DIR/htaccess.txt"
}
# on_site <function>: runs the tests of one site. When a step of the other plugin fails, the search for addresses still runs.
on_site() {
	if "$1"; then result complete pass 'all steps'; else result complete fail "$1 stopped early, see the log of the job"; fi
	if [ "$PRIVACY" != done ]; then
		rest on; bot 1 bingbot; tab after-stop >/dev/null
		privacy
	fi
	finish
}

# ---------------------------------------------------------------- Checks for more than one job

check_count() {
	says turn-on empty "$(kept)" 'file table option event' 'tab: on' 'clear: No visit yet > *'
	local got; got="$(bot 2 Googlebot) / $(bot 1 Googlebot /sample-page/) / $(visits 2 Googlebot $STRANGER) / $(visits 2 browser $VISITOR) / counted $(counted)"
	says count counted "$got" '200 200 / 200 / 200 200 / 200 200 / counted 5' 'clear: No refusal seen > Googlebot' 'unconfirmed: 2 visits used the name of a bot*' '!line: *' '!gap: *'
	says visitors counted "$got" '200 200 / 200 / 200 200 / 200 200 / counted 5' 'card: AI bots that visited your site' 'visitor: Googlebot > 3 visits seen' 'visitor: Googlebot > Last visit: *' '!visitor: Googlebot > 5 visits*'
}

# The plugin folder goes away, by FTP for example, and our must-use file stays.
check_no_folder() {
	local before got file; before=$(counted)
	sudo mv "$ROOT/wp-content/plugins/genready" "$ROOT/wp-content/away"
	got="$(visits 2 browser $VISITOR) / $(bot 2 Googlebot)"
	file=$(sudo test -e "$FILE" && echo there)
	got="$got / file $file / counted $(($(counted) - before))"
	sudo mv "$ROOT/wp-content/away" "$ROOT/wp-content/plugins/genready"
	got="$got / with the folder again $(bot 1 Googlebot), counted $(($(counted) - before))"
	verdict no-folder same "$got" '200 200 / 200 200 / file there / counted 0 / with the folder again 200, counted 1' 'visitor / Googlebot'
}

# Last check on a site: the plugin is removed as on the Plugins screen.
check_uninstall() {
	local before after; before=$(kept)
	wp plugin uninstall genready --deactivate || return 1
	after=$(traces)
	verdict uninstall same "$before / left: ${after:-nothing} / $(visits 1 browser $VISITOR)" 'file table option event / left: nothing / 200' 'before / after / visitor'
}

# check_many <id> <table with the log> <wanted lines...>: the tab with about 5,000 rows in the log of the other plugin.
check_many() {
	local id=$1 log=$2 rows seconds all ours; shift 2
	rows=$(sql "SELECT COUNT(*) FROM $log")
	sudo mysql -e "TRUNCATE mysql.general_log; SET GLOBAL log_output = 'TABLE'; SET GLOBAL general_log = 1"
	seconds=$(tab many)
	sudo mysql -e 'SET GLOBAL general_log = 0'
	all=$(sql "SELECT COUNT(*) FROM mysql.general_log WHERE command_type IN ('Query', 'Execute')")
	ours=$(sql "SELECT COUNT(*) FROM mysql.general_log WHERE CONVERT(argument USING utf8mb4) LIKE '%$log%' OR CONVERT(argument USING utf8mb4) LIKE '%$TABLE%'")
	verdict "$id" says "$DIR/tab-many.txt" "$([ "$rows" -ge 4900 ] && [ "$ours" -gt 0 ] && awk "BEGIN { exit !($seconds > 0 && $seconds < 3) }" && echo 'enough rows, below 3 s')" 'enough rows, below 3 s' "$@"
	result "$id" info "$rows rows, $seconds s for the whole page, $all queries, $ours of them for this log and our table"
}

# check_names <plugin folder>: the menus, tabs and buttons in "How to fix" are still in this version of the plugin.
check_names() {
	local page pages=/tmp/pages-$1; mkdir -p "$pages"
	while read -r page; do
		admin "${FOLLOW[@]}" -o "$pages/$(sed -E 's/[^a-zA-Z0-9]+/-/g' <<<"$page").html" "$URL/wp-admin/$page"
	done < <(awk -F'\t' -v plugin="$1" '$1 == plugin { print $2 }' "$HERE/fix-steps.tsv" | sort -u)
	verdict "names-$1" texts "$1" "$pages" "$ROOT"
}

# ---------------------------------------------------------------- Jobs site, site-mariadb and site-fpm

# The second click on "Turn on", and each update, run dbDelta() again. It must not change the table.
check_no_alter() {
	sudo mysql -e "TRUNCATE mysql.general_log; SET GLOBAL log_output = 'TABLE'; SET GLOBAL general_log = 1"
	rest on
	sudo mysql -e 'SET GLOBAL general_log = 0'
	sql "SELECT CONVERT(argument USING utf8mb4) FROM mysql.general_log WHERE CONVERT(argument USING utf8mb4) LIKE '%$TABLE%'" | tr -s '[:space:]' ' ' > "$DIR/statements.txt"
	verdict no-alter same "$ANSWER, looked at the table: $(grep -qi 'describe' "$DIR/statements.txt" && echo yes), ALTER: $(grep -ci 'alter table' "$DIR/statements.txt")" '{"ok":true}, looked at the table: yes, ALTER: 0' 'second time'
}

# check_together <id> <visits at a time> <rounds>: each round starts with an empty table, where two inserts can meet.
check_together() {
	local id=$1 many=$2 round got='' want='' agent address; agent=$(check agent Googlebot); address=$(check address Googlebot)
	for ((round = 0; round < $3; round++)); do
		rest off && rest on || return 1
		got+=" $(seq "$many" | xargs -P "$many" -I{} curl -s -m 60 -o /dev/null -w '%{http_code}\n' -A "$agent" -H "X-Test-Ip: $address" "$URL/" | grep -c 200):$(counted)"
		want+=" $many:$many"
	done
	verdict "$id" same "$got" "$want" 'pages with status 200 : counted visits, in each round'
}

check_half_file() {
	local start=$ROOT/wp-content/plugins/genready/src/Bots/start.php before got; before=$(counted)
	sudo cp -p "$start" /var/test/start.php
	sudo truncate -s "$(($(sudo stat -c %s "$start") / 2))" "$start"
	got="$(visits 1 browser $VISITOR) $(bot 1 Googlebot), counted $(($(counted) - before))"
	sudo cp -p /var/test/start.php "$start"
	verdict half-file same "$got / whole file: $(bot 1 Googlebot), counted $(($(counted) - before))" '200 200, counted 0 / whole file: 200, counted 1' 'half of start.php'
}

check_read_only() {
	local got
	rest off || return 1
	sudo chmod 555 "$ROOT/wp-content/mu-plugins"
	rest on; got="$(kept) / $(bot 1 Googlebot) / counted $(counted)"
	says read-only read-only "$got" 'table option event / 200 / counted 1' 'gap: Our small file is not in wp-content/mu-plugins, so the check starts together with your other plugins. *' 'clear: No refusal seen > Googlebot'
	sudo chmod 755 "$ROOT/wp-content/mu-plugins"
	rest off; rest on
}

check_no_create() {
	rest off || return 1
	sudo mysql -e "REVOKE CREATE ON site.* FROM site@localhost; REVOKE CREATE ON site.* FROM site@'%'"
	rest on
	verdict no-create same "$(grep -o 'GenReady could not create its table in your database, so the check is not on' <<<"$ANSWER") / $(kept) / $(visits 1 browser $VISITOR)" 'GenReady could not create its table in your database, so the check is not on / nothing / 200' 'answer / kept / visitor'
	sudo mysql -e "GRANT CREATE ON site.* TO site@localhost; GRANT CREATE ON site.* TO site@'%'"
	rest on
}

check_low_memory() {
	local before got; before=$(counted)
	wp config set WP_MEMORY_LIMIT 40M --quiet
	php_ini memory_limit=40M
	got="$(bot 1 Googlebot)"
	says low-memory low-memory "$got" 200 'gap: Your site gives WordPress little memory. *'
	result low-memory info "counted $(($(counted) - before)) of 1 visit with 40 MB"
	php_ini
}

# The weekly event, now. It loads the published lists from genready.ai, the only request to the outside.
check_lists() {
	local date=
	admin -o /dev/null "$URL/wp-cron.php"
	for _ in $(seq 30); do   # With PHP-FPM the answer comes before the event runs.
		date=$(sql "SELECT option_value FROM wp_options WHERE option_name = 'genready_bot_lists'" | grep -oE '"[0-9]{4}-[0-9]{2}-[0-9]{2}"')
		[ -n "$date" ] && break
		sleep 1
	done
	verdict lists same "${date:+lists with a date} / $(kept)" 'lists with a date / file table option event' "weekly event ${date:-without lists}"
}

# The list of visitors with the most rows that the table can have for one bot in 30 days: 2,000 pages a day. MySQL stops a
# recursive query after 1,000 steps, so the numbers come from lists of ten.
check_visitors_many() {
	local ten='(SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)'
	local rows whole asked pages
	sql "DELETE FROM $TABLE"
	sql "INSERT INTO $TABLE (day, bot, confirmed, outcome, status, blocked_by, path_hash, path, visits, last_at)
		SELECT DATE_SUB(UTC_DATE(), INTERVAL days.n DAY), 'ChatGPT-User', 1, 'read', 200, '', MD5(pages.n), CONCAT('/page-', pages.n, '/'), 1, UNIX_TIMESTAMP() - days.n * 86400
		FROM (SELECT a.n + 10 * b.n AS n FROM $ten a CROSS JOIN $ten b WHERE b.n < 3) days
		CROSS JOIN (SELECT a.n + 10 * b.n + 100 * c.n + 1000 * d.n AS n FROM $ten a CROSS JOIN $ten b CROSS JOIN $ten c CROSS JOIN $ten d WHERE d.n < 2) pages"
	rows=$(sql "SELECT COUNT(*) FROM $TABLE")
	whole=$(tab visitors-many)
	asked=$(admin -H "X-WP-Nonce: $NONCE" -o /tmp/pages.json -w '%{time_total}' "$URL/wp-json/genready/v1/bots/pages?bot=ChatGPT-User")
	pages=$(grep -o '"page":' /tmp/pages.json | wc -l)
	verdict visitors-many says "$DIR/tab-visitors-many.txt" "$rows rows / $pages pages / $(awk "BEGIN { print ($whole > 0 && $whole < 3) ? \"tab below 3 s\" : \"tab too slow\" }") / $(awk "BEGIN { print ($asked > 0 && $asked < 1) ? \"pages below 1 s\" : \"pages too slow\" }")" \
		'60000 rows / 20 pages / tab below 3 s / pages below 1 s' 'visitor: ChatGPT ChatGPT-User > 60,000 visits seen'
	result visitors-many info "$rows rows, $whole s for the whole page, ${asked:-0} s for the pages of one bot"
	sql "DELETE FROM $TABLE"
}

all_of_a_site() {
	site main || return 1
	check_count
	check_no_alter
	check_together two-visits 2 10
	check_together fifty-visits 50 4
	check_no_folder
	check_half_file
	check_lists
	privacy
	check_visitors_many   # After privacy: its rows must not go into the saved files.
	check_read_only
	check_low_memory
	check_no_create
	rest off
	says turn-off off "$(kept)" nothing 'tab: off' '!clear: *'
	rest on && bot 1 Googlebot
	check_uninstall
}
job_site() { on_site all_of_a_site; }
job_site_mariadb() { on_site all_of_a_site; }
job_site_fpm() { on_site all_of_a_site; }

# ---------------------------------------------------------------- Job old: WordPress 6.5, PHP 7.4 and one security plugin

old_site() {
	site main $AIOS || return 1
	check_count
	check_no_folder
	# The biggest lists, twice, in a page that leaves 13 MB. A lack of memory would break the page and the count. start.php
	# starts with 12 MB, and 1 MB of that is its reserve. So the recorder may take 11 MB.
	local before got took lists=$ROOT/wp-content/plugins/genready/data/bot-lists.json; before=$(counted 'confirmed = 1')
	sudo cp -p "$lists" /var/test/bot-lists.json
	step biggest-lists 13 || return 1
	got="$(visits 2 Googlebot 66.249.66.1) / counted $(($(counted 'confirmed = 1') - before)) / MB free: $(sudo cat /var/test/free.txt | sort -u | sed -E 's/^1[23](\..*)?$/12 to 14/' | paste -sd' ')"
	took=$(sudo cat /var/test/took.txt | sort -n | tail -n 1)
	verdict biggest-lists same "$got / the recorder took up to 11 MB: $(awk -v took="$took" 'BEGIN { print (took > 0 && took <= 11) ? "yes" : "no" }')" '200 200 / counted 2 / MB free: 12 to 14 / the recorder took up to 11 MB: yes' 'visits'
	result biggest-lists info "the recorder took ${took:-an unknown number of} MB"
	sudo rm -f "$ROOT/wp-content/mu-plugins/test-fill.php"
	wp option delete genready_bot_lists
	sudo cp -p /var/test/bot-lists.json "$lists"
	# The table starts again, so the numbers below are only of the firewall.
	rest off && rest on || return 1
	aios_inside aios-old
	privacy
	check_uninstall
}
job_old() { on_site old_site; }

# ---------------------------------------------------------------- Job aios: All In One Security

LINE='line: Your site refuses Googlebot'
LATER='line: Your site tells Googlebot to come back later'

# aios_inside <id>: the firewall in its normal mode refuses inside WordPress.
aios_inside() {
	local got; got=$(bot 2 Googlebot)
	step aios-fake-googlebots || return 1
	got="$got / $(bot 4 Googlebot) / $(visits 1 browser $VISITOR) / counted $(counted)"
	sleep 3   # Its log comes after the answer.
	says "$1" inside "$got" '200 200 / 403 403 403 403 / 200 / counted 6' \
		"$LINE > 4 of 6 visits: refused (error 403: access forbidden)" "$LINE > by: $NAME, rule \"Block fake Googlebots\"" "$LINE > step: Click \"Internet bot settings\" and turn off \"Block fake Googlebots\". *" '!gap: *'
}

aios_modes() {
	local got log=wp_aiowps_audit_log
	site modes $AIOS || return 1
	aios_inside aios-inside

	# Now the firewall starts in wp-config.php, before WordPress. Its log has the old refusals too: they count once.
	step aios-wpconfig || return 1
	got="$(bot 2 Googlebot) / counted $(counted)"
	sleep 3
	got="$got / in its log $(sql "SELECT COUNT(*) FROM $log WHERE event_type = 'rule_triggered'")"
	says aios-switch switch "$got" '403 403 / counted 6 / in its log 6' "$LINE > 6 times: refused (error 403: access forbidden)" "$LINE > by: $NAME, rule \"Block fake Googlebots\"" "limit: $NAME runs before WordPress. We read its log to fill the gap.*"

	# Its maintenance mode answers 503 inside WordPress. These visits must not hide the refusals in the log.
	step aios-fake-googlebots off && step aios-maintenance || return 1
	got="$(bot 2 Googlebot) / counted $(counted)"
	says aios-maintenance maintenance "$got" '503 503 / counted 8' "$LINE > 6 times: refused (error 403: access forbidden)" "$LATER > 2 times: told to come back later (error 503: service unavailable)" "$LATER > by: $NAME" "$LATER > step: First look if a maintenance mode is on: open AIOS, Tools, *"
	privacy
}

aios_must_use() {
	site must-use $AIOS || return 1
	step aios-fake-googlebots && step aios-mu || return 1
	local got; got="$(bot 2 Googlebot) / counted $(counted)"
	sleep 3
	says aios-must-use must-use "$got" '403 403 / counted 2' "$LINE > 2 of 2 visits: refused (error 403: access forbidden)" "$LINE > by: $NAME, rule \"Block fake Googlebots\""
	privacy
}

aios_log() {
	local claude='line: Your site refuses Claude' got lines log=wp_aiowps_audit_log
	site log $AIOS || return 1
	step aios-fake-googlebots && step aios-user-agents Claude-User && step aios-prepend || return 1
	got="$(bot 3 Claude-User) / $(bot 2 Googlebot) / $(visits 1 Googlebot $STRANGER) / $(bot 1 bingbot) / counted $(counted)"
	sleep 3
	# The log has no name of the bot, only its address. So we know the company, and Googlebot because its list is of one bot.
	lines=("$claude > We do not know which of its bots it was: Claude and ClaudeBot. If you block one of them on purpose and it was that one, nothing is wrong." "$claude > 3 times: refused" "$claude > by: $NAME, rule \"Blocked user agents\"" "$claude > This number comes from the log of $NAME. *"
		"$LINE > 2 times: refused" "$LINE > by: $NAME, rule \"Block fake Googlebots\"" 'clear: No refusal seen > Bingbot' "limit: $NAME runs before WordPress. We read its log to fill the gap.*")
	says aios-log log "$got" '403 403 403 / 403 403 / 403 / 200 / counted 1' "${lines[@]}"

	# A rule that guards the login page is in the log too, but no bot needs that page. So the tab stays as it was.
	step aios-login || return 1
	got="$(bot 2 PerplexityBot /wp-login.php)"
	step aios-login off || return 1
	sleep 3
	got="$got / in its log $(sql "SELECT COUNT(*) FROM $log WHERE event_type = 'rule_triggered' AND details LIKE '%Cookie based prevent bruteforce%'")"
	says aios-login login "$got" '302 302 / in its log 2' "${lines[@]}" '!line: Your site refuses Perplexity*'
	privacy
	check_names $AIOS
	sql "SET SESSION cte_max_recursion_depth = 5000;
		INSERT INTO $log (network_id, site_id, username, ip, level, event_type, details, stacktrace, created, country_code)
		WITH RECURSIVE seq (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM seq WHERE n < 4980)
		SELECT r.network_id, r.site_id, r.username, CONCAT('198.18.', n DIV 250, '.', n MOD 250), r.level, r.event_type, r.details, r.stacktrace, r.created, r.country_code
		FROM seq JOIN (SELECT * FROM $log WHERE event_type = 'rule_triggered' AND details LIKE '%Block fake Googlebots%' ORDER BY id DESC LIMIT 1) AS r"
	check_many aios-many $log "${lines[@]}"
}

# A site behind Cloudflare without mod_remoteip: PHP sees Cloudflare in REMOTE_ADDR. All In One Security has its default
# setting, so it tests and logs the address of Cloudflare. Its list has the published ranges of Google, as on a real site,
# and gethostbyaddr() is off in this job. So its answer never depends on a DNS lookup.
aios_cloudflare() {
	local got name ours log=wp_aiowps_audit_log EDGE
	EDGE=$(check address cloudflare) && ours=$(check address Googlebot) || return 1
	site cloudflare $AIOS || return 1
	# No request goes out of this site: not from WordPress (updates, Site Health), and not from the firewall, which asks a
	# service for its public address when it sees a local one.
	wp config set WP_HTTP_BLOCK_EXTERNAL true --raw --quiet && wp config set AIOS_DISABLE_EXTERNAL_IP_ADDR true --raw --quiet || return 1
	step cloudflare $VISITOR || return 1
	name="$NAME refused 6 visits, but it saw the address of Cloudflare and not of the visitors. We cannot tell if they were AI bots. The rule was \"Block fake Googlebots\". It tests each visitor that calls itself Googlebot. As long as $NAME sees the address of Cloudflare, this rule can refuse the real Googlebot too. *"

	# Inside WordPress: it refuses the real Googlebot, and only we know who it was.
	got=$(bot 2 Googlebot)
	step aios-fake-googlebots published || return 1
	got="$got / $(bot 4 Googlebot) / $(visits 1 browser $VISITOR) / counted $(counted)"
	sleep 3
	got="$got / in its log $(sql "SELECT COUNT(*) FROM $log WHERE event_type = 'rule_triggered'"), of Cloudflare $(sql "SELECT COUNT(*) FROM $log WHERE event_type = 'rule_triggered' AND ip = '$EDGE'")"
	says aios-cloudflare-inside inside "$got" '200 200 / 403 403 403 403 / 200 / counted 6 / in its log 4, of Cloudflare 4' \
		"$LINE > 4 of 6 visits: refused (error 403: access forbidden)" "$LINE > by: $NAME" \
		"$LINE > We count the refusals of $NAME ourselves. Its log has the address of Cloudflare and not of the visitor, so the log cannot give the rule for each bot." \
		"$LINE > The log has 4 such refusals, of people and bots together. The rule was \"Block fake Googlebots\". *" \
		"$LINE > step: At \"IP address detection settings\", choose \"HTTP_CF_CONNECTING_IP\". *" "!$LINE > step: Click \"Internet bot settings\" *" '!gap: *'

	# Before WordPress: only its log has these refusals, and nobody can say who it was. Our table starts again, so it has
	# no refusal of the firewall in WordPress.
	step aios-wpconfig && rest off && rest on || return 1
	got="$(bot 2 Googlebot) / counted $(counted)"
	sleep 3
	says aios-cloudflare-early early "$got" '403 403 / counted 0' '!line: *' '!clear: No refusal seen *' "gap: $name" "gap: At \"IP address detection settings\", choose \"HTTP_CF_CONNECTING_IP\". *" \
		"limit: $NAME runs before WordPress. We read its log to fill the gap.*"

	# The owner follows the steps. The real Googlebot comes in, a false one does not. The old entries stay for 7 days.
	step aios-address HTTP_CF_CONNECTING_IP || return 1
	got="$(bot 2 Googlebot) / $(visits 1 Googlebot $STRANGER) / counted $(counted)"
	sleep 3
	says aios-cloudflare-fixed fixed "$got" '200 200 / 403 / counted 2' '!line: *' 'clear: No refusal seen > Googlebot' "gap: $name"

	# Another rule refuses it now. The log has its address, so the tab names the bot and the rule.
	step aios-request-strings || return 1
	got="$(bot 2 Googlebot /a,b/) / $(bot 1 Googlebot) / counted $(counted)"
	sleep 3
	got="$got / in its log with the address of the bot $(sql "SELECT COUNT(*) FROM $log WHERE event_type = 'rule_triggered' AND ip = '$ours'")"
	says aios-cloudflare-rule rule "$got" '403 403 / 200 / counted 3 / in its log with the address of the bot 2' "$LINE > 2 times: refused" \
		"$LINE > by: $NAME, rule \"Block request strings\"" "$LINE > This number comes from the log of $NAME. *" "gap: $name"
	privacy
	check_uninstall
}
job_aios() { on_site aios_modes; on_site aios_must_use; on_site aios_log; on_site aios_cloudflare; }

# ---------------------------------------------------------------- Jobs wordfence and wordfence-early

REASON='UA/Referrer/IP Range not allowed'

wordfence_site() {
	site "$1" wordfence || return 1
	# The name of the table has capitals. Find it, so the queries work on each server.
	HITS=$(sql "SHOW TABLES LIKE 'wp\\_wf%its'" | head -1)
	[ -n "$HITS" ] && step wordfence-quiet
}
wordfence_inside() {
	local got
	wordfence_site inside || return 1
	got=$(bot 2 Googlebot)
	step wordfence-block || return 1
	got="$got / $(bot 3 Googlebot) / $(visits 1 browser $VISITOR) / counted $(counted)"
	says wordfence-inside inside "$got" '200 200 / 503 503 503 / 200 / counted 5' "$LATER > 3 of 5 visits: told to come back later (error 503: service unavailable)" "$LATER > by: Wordfence Security" '!gap: *'
	step wordfence-late || return 1
	got="$(bot 1 Googlebot) / counted $(counted)"
	says wordfence-inside inside-late "$got" '503 / counted 6' "$LATER > 4 of 6 visits: told to come back later (error 503: service unavailable)" "$LATER > by: Wordfence Security"
	privacy
	check_uninstall
}
job_wordfence() { on_site wordfence_inside; on_site htaccess; }

# A wrong step in "How to fix" for .htaccess can stop a site or open it for every bot. So a real Apache reads the file
# before and after the change. This is the site of the job with the least to do.
#
# htaccess_state <name of the tab>: three bots, and the bots in the warnings of the tab.
htaccess_state() {
	tab "$1" >/dev/null
	echo "$(bot 1 ChatGPT-User) $(bot 1 PerplexityBot) $(bot 1 Claude-User), warning for $(sed -nE 's/^rule: A rule in \.htaccess can refuse ([^>]*) > .*/\1/p' "$DIR/tab-$1.txt" | LC_ALL=C sort -u | paste -sd'+')"
}
# htaccess_fix <id> <bots in the warnings before> <after> <lines of the file>: PerplexityBot may come in, the other two not.
htaccess_fix() {
	local id=$1 got changed=no file=$DIR/$1
	{ echo "$4"; cat "$DIR/wordpress.txt"; } > "$file-before.txt"
	sudo install -o www-data -g www-data -m 644 "$file-before.txt" "$ROOT/.htaccess"
	got=$(htaccess_state "$id-before")
	step rule-steps PerplexityBot
	echo "$ANSWER" > "$file-steps.json"
	if check follow "$file-steps.json" "$DIR/tab-$id-before.txt" "$file-before.txt" PerplexityBot > "$file-after.txt"; then
		sudo install -o www-data -g www-data -m 644 "$file-after.txt" "$ROOT/.htaccess" && changed=yes
	fi
	verdict "$id" same "$got / changed: $changed / $(htaccess_state "$id-after"), visitor $(visits 2 browser $VISITOR)" \
		"403 403 403, warning for $2 / changed: yes / 403 200 403, warning for $3, visitor 200 200" 'ChatGPT, Perplexity, Claude'
}
# The same file with an OR in the last condition too, as after a line was deleted by hand. One step is only for this. Apache
# then refuses every visitor, also the administrator, so no tab opens: the steps are those of the file without this OR.
htaccess_stray_or() {
	local file=$DIR/htaccess-stray-or changed=no before
	sed 's/Claude-User \[NC\]/Claude-User [NC,OR]/' "$DIR/htaccess-or-before.txt" > "$file-before.txt"
	sudo install -o www-data -g www-data -m 644 "$file-before.txt" "$ROOT/.htaccess"
	before=$(visits 1 browser $VISITOR)
	if check follow "$DIR/htaccess-or-steps.json" "$DIR/tab-htaccess-or-before.txt" "$file-before.txt" PerplexityBot > "$file-after.txt"; then
		sudo install -o www-data -g www-data -m 644 "$file-after.txt" "$ROOT/.htaccess" && changed=yes
	fi
	verdict htaccess-stray-or same "$(grep -c 'NC,OR' "$file-before.txt") to $(grep -c 'NC,OR' "$file-after.txt") lines with OR, changed: $changed / $(bot 1 ChatGPT-User) $(bot 1 PerplexityBot) $(bot 1 Claude-User), visitor $(visits 2 browser $VISITOR)" \
		'3 to 2 lines with OR, changed: yes / 403 200 403, visitor 200 200' "a visitor got $before before the change; after it"
}
htaccess() {
	local two='Claude (Claude-User)' three='Perplexity (PerplexityBot)' ua='RewriteCond %{HTTP_USER_AGENT}' env='SetEnvIfNoCase User-Agent'
	site htaccess || return 1
	sudo cat "$ROOT/.htaccess" > "$DIR/wordpress.txt"
	htaccess_fix htaccess-or "ChatGPT+$two+$three" "ChatGPT+$two" "<IfModule mod_rewrite.c>
		RewriteEngine On
		$ua ChatGPT-User [NC,OR]
		$ua PerplexityBot [NC,OR]
		$ua Claude-User [NC]
		RewriteRule .* - [F,L]
		</IfModule>"
	htaccess_stray_or
	htaccess_fix htaccess-deny "ChatGPT, $two, and $three" "ChatGPT and $two" "$env \"(ChatGPT-User|PerplexityBot|Claude-User)\" bad_bot
		Order Allow,Deny
		Allow from all
		Deny from env=bad_bot"
	htaccess_fix htaccess-require "ChatGPT+$two+$three" "ChatGPT+$two" "$env \"ChatGPT-User\" bad_bot
		$env \"PerplexityBot\" bad_bot
		$env \"Claude-User\" bad_bot
		<RequireAll>
		Require all granted
		Require not env bad_bot
		</RequireAll>"
	sudo install -o www-data -g www-data -m 644 "$DIR/wordpress.txt" "$ROOT/.htaccess"
	privacy
}

# An early refusal goes to a file. A later normal visit makes Wordfence move the file to its table, at most each 8 seconds.
# This makes normal visits until Wordfence has done it.
wordfence_moved() {
	local from try last how='by itself'; from=$(date +%s)
	for try in $(seq 30); do
		sleep 1
		visits 1 browser $VISITOR >/dev/null
		last=$(sql "SELECT option_value FROM wp_options WHERE option_name = 'wordfence_lastSyncAttackData'")
		[ "${last:-0}" -gt "$from" ] && { echo "Wordfence moved its file $how after $((last - from)) seconds" | tee -a "$DIR/steps.txt"; return 0; }
		# The way through the browser, that Wordfence uses after 10 failed calls to itself.
		[ "$try" = 15 ] && { how='only with a direct call'; curl -s -m 60 -o /dev/null -A "$(check agent browser)" -H "X-Test-Ip: $VISITOR" "$URL/?wordfence_syncAttackData=$from"; }
	done
	echo 'Wordfence never moved its file' | tee -a "$DIR/steps.txt"; return 1
}
wordfence_log() {
	local got lines limit='limit: Wordfence Security runs before WordPress. We read its log to fill the gap.*'
	wordfence_site log || return 1
	step wordfence-prepend && step state || return 1
	visits 2 browser $VISITOR >/dev/null
	got=$(bot 1 Googlebot)
	step wordfence-block || return 1

	# A new Wordfence is in learning mode for 7 days. It refuses early and does not log that.
	got="$got / $(bot 2 Googlebot) / counted $(counted)"
	wordfence_moved >/dev/null
	says wordfence-learning learning "$got" '200 / 503 503 / counted 1' 'gap: Wordfence Security is in learning mode. It does not log the visits that it refuses early, so we cannot count them.' "!$LATER*"

	step wordfence-enable || return 1
	got="$(bot 3 Googlebot) / $(visits 1 Googlebot $STRANGER) / counted $(counted)"
	wordfence_moved >/dev/null
	lines=("$LATER > by: Wordfence Security, reason \"$REASON\"" "$limit" "$LATER > step: Look in the list \"Current blocks\" at the rules of the type \"Advanced Block\". *" '!gap: *')
	says wordfence-log log "$got" '503 503 503 / 503 / counted 1' "$LATER > 3 times: told to come back later (error 503: service unavailable)" "$LATER > This number comes from the log of Wordfence Security. *" "${lines[@]}"

	# The same block inside WordPress now: these visits are in the log of Wordfence and in our table. They count once.
	# The early firewall reads this setting from a file, which Wordfence writes when WordPress loads. In the request that
	# changes the setting, it can write the file too soon. So a page of a visitor comes first, as on a real site.
	step wordfence-late || return 1
	visits 1 browser $VISITOR >/dev/null
	got="$(bot 2 Googlebot) / counted $(counted) / in its log $(sql "SELECT COUNT(*) FROM $HITS WHERE statusCode = 503 AND UA LIKE '%Googlebot%'")"
	lines=("$LATER > 5 times: told to come back later (error 503: service unavailable)" "${lines[@]}")
	says wordfence-once once "$got" '503 503 / counted 3 / in its log 6' "${lines[@]}"
	privacy
	check_names wordfence
	sql "SET SESSION cte_max_recursion_depth = 5000;
		INSERT INTO $HITS (attackLogTime, ctime, IP, jsRun, statusCode, isGoogle, userID, newVisit, URL, referer, UA, action, actionDescription, actionData)
		WITH RECURSIVE seq (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM seq WHERE n < 4980)
		SELECT r.attackLogTime - n, r.ctime - n, INET6_ATON(CONCAT('::ffff:198.18.', n DIV 250, '.', n MOD 250)), r.jsRun, r.statusCode, r.isGoogle, r.userID, r.newVisit, r.URL, r.referer, r.UA, r.action, r.actionDescription, r.actionData
		FROM seq JOIN (SELECT * FROM $HITS WHERE action LIKE 'blocked:%' ORDER BY id LIMIT 1) AS r"
	check_many wordfence-many "$HITS" "${lines[@]}"
}
job_wordfence_early() { on_site wordfence_log; }

# ---------------------------------------------------------------- Job kadence: Kadence Security

kadence() {
	local got line='line: Your site refuses ChatGPT' rule='rule: A rule in .htaccess can refuse DuckAssist' address i text
	site kadence better-wp-security || return 1
	step kadence-start || return 1
	address=$(check address ChatGPT-User)
	got=$(bot 2 ChatGPT-User)
	# Wrong logins from the address of the bot: the plugin locks the address out.
	for ((i = 0; i < 6; i++)); do
		curl -s -m 60 -o /dev/null -w '%{http_code}\n' -A "$(check agent browser)" -H "X-Test-Ip: $address" -b 'wordpress_test_cookie=WP%20Cookie%20check' -d log=admin -d pwd=wrong "$URL/wp-login.php"
	done > "$DIR/logins.txt"
	got="$got / $(bot 2 ChatGPT-User /sample-page/) / $(visits 1 browser $VISITOR) / counted $(counted)"
	says kadence-lockout lockout "$got" '200 200 / 403 403 / 200 / counted 4' "$line > 2 of 4 visits: refused (error 403: access forbidden)" "$line > by: $NAME" "$line > page: /sample-page/" "$line > step: Open Security, Firewall, and click Logs. *"

	step kadence-htaccess CCBot,DuckAssistBot || return 1
	text=$(sudo grep -n '\^DuckAssistBot' "$ROOT/.htaccess" | head -1 | tr -s '[:space:]' ' ')   # 185: RewriteCond ...
	text=${text% }
	got="$(bot 1 DuckAssistBot) / $(bot 1 CCBot) / $(bot 1 Googlebot) / counted $(counted) / rule ${text:+is there}"
	says kadence-htaccess htaccess "$got" '403 / 403 / 200 / counted 5 / rule is there' "$rule > Line ${text%%:*}: ${text#*: }" "$rule > This part of the file belongs to Kadence Security." "$rule > step: Open Security, Firewall, and click Configure, then Ban Users." \
		'group: Rules in .htaccess > .htaccess, line *' '!line: Your site refuses DuckAssist*'
	privacy
	check_names better-wp-security
	check_uninstall
}
job_kadence() { on_site kadence; }

# ---------------------------------------------------------------- Job extra: Really Simple Security and Jetpack

# The free version refuses nobody. So the check must see its site as a normal one.
rsssl() {
	site rsssl really-simple-ssl || return 1
	step rsssl || return 1
	says rsssl rsssl "$(bot 2 Googlebot) / counted $(counted)" '200 200 / counted 2' 'clear: No refusal seen > Googlebot' '!line: *'
	privacy
}
jetpack() {
	local got line='line: Your site refuses Perplexity (PerplexityBot)'
	site jetpack jetpack || return 1
	got=$(bot 1 PerplexityBot)
	step jetpack-block "$(check address PerplexityBot)" || return 1
	got="$got / $(bot 2 PerplexityBot) / counted $(counted)"
	says jetpack-inside inside "$got" '200 / 403 403 / counted 3' "$line > 2 of 3 visits: refused (error 403: access forbidden)" "$line > by: $NAME"
	step jetpack-prepend && step state || return 1
	got="$(bot 2 PerplexityBot) / $(visits 1 browser $VISITOR) / counted $(counted)"
	says jetpack-early early "$got" '403 403 / 200 / counted 5' "$line > 4 of 5 visits: refused (error 403: access forbidden)" "$line > by: $NAME"
	privacy
}
job_extra() { on_site rsssl; on_site jetpack; }

# ---------------------------------------------------------------- Job speed

speed() {
	local arm file content=$ROOT/wp-content
	site speed || return 1
	# The late start would run in the arm "off" and in no real site with this file. See arms.php.
	for arm in off on slow timed; do sudo install -d -o www-data -g www-data "$content/mu-$arm"; done
	sudo cp -p "$FILE" "$content/mu-on/"
	sudo install -m 644 "$HERE/mu-slow.php" "$HERE/mu-timed.php" "$HERE/arms.php" "$content/"
	sudo mv "$content/mu-slow.php" "$content/mu-slow/"; sudo mv "$content/mu-timed.php" "$content/mu-timed/"
	wp config set WP_DEBUG false --raw --quiet
	sudo sed -i "/all, stop editing/i require __DIR__ . '/wp-content/arms.php';" "$ROOT/wp-config.php"
	# One worker: no two visits at the same time, and each visit has the same warm process.
	printf 'StartServers 1\nMinSpareServers 1\nMaxSpareServers 1\nMaxRequestWorkers 1\nMaxConnectionsPerChild 0\nMaxKeepAliveRequests 0\n' | sudo tee /etc/apache2/conf-available/one-worker.conf >/dev/null
	sudo a2enconf -q one-worker && restart || return 1

	rm -rf /tmp/plan; mkdir -p /tmp/plan && check plan "$URL" $VISITOR /tmp/plan || return 1
	curl -s -K /tmp/plan/warm.conf
	sudo rm -f /var/test/timed.txt
	sudo truncate -s 0 "$LOGS/pairs.log"
	sql "DELETE FROM $TABLE"
	clock 'warm, now the measurement'
	for file in /tmp/plan/visits-*.conf; do curl -s -K "$file"; done
	clock 'measured'
	sleep 1
	sudo cat "$LOGS/pairs.log" > "$DIR/pairs.txt"
	sudo cat /var/test/timed.txt > "$DIR/timed.txt"
	verdict speed speed "$DIR/pairs.txt" "$DIR/timed.txt" "$(counted)"
}
job_speed() { speed || echo '== STOPPED EARLY: speed'; }

# ----------------------------------------------------------------

SITE=server
if server; then
	"job_${JOB//-/_}"
else
	echo 'The server did not start.' | tee "$OUT/versions.txt"
fi
clock 'end'
sort -u -o "$OUT/versions.txt" "$OUT/versions.txt"
# The workflow uploads the results only after this. A job that stops before it uploads nothing, so its checks "did not run".
check mask "$OUT" && echo masked=yes >> "${GITHUB_OUTPUT:-/dev/null}"
check summary "$RESULTS" "$JOB" > /tmp/table.md; state=$?
cat /tmp/table.md
exit $state
