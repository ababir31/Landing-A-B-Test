#!/usr/bin/env bash
# Upgrade test against a REAL MySQL database: 2.1 data → 2.2 campaigns.
#
#   1. Backs up the whole database (mysqldump).
#   2. Puts the plugin back into the 2.1 shape: no campaigns table, no
#      events.campaign_id column, schema version 1.0, old-style settings
#      with a RUNNING test, plus events for two Original pages.
#   3. Runs the upgrade exactly as WordPress would (LABT_Activator::maybe_install).
#   4. Checks: campaigns created, every event linked, totals unchanged,
#      old cookie name kept, a second run changes nothing.
#   5. Restores the backup (also on failure / Ctrl-C).
#
# Configuration (environment variables):
#   WP         Command used to run WP-CLI            (see tests/e2e.sh)
#   MYSQL_BIN  Directory with mysql + mysqldump       (required)
#   DB_SOCKET  MySQL socket                           (required)
#   DB_NAME / DB_USER / DB_PASS                       default: local / root / root

set -uo pipefail
cd "$(dirname "$0")/.."
WP_PATH="$(cd ../../.. && pwd)"
WP="${WP:-wp}"
wp_cli() { eval "$WP" --path=\"\$WP_PATH\" '"$@"' 2>/dev/null; }
php_eval() { wp_cli eval "$1"; }

: "${MYSQL_BIN:?set MYSQL_BIN}"; : "${DB_SOCKET:?set DB_SOCKET}"
DB_NAME="${DB_NAME:-local}" DB_USER="${DB_USER:-root}" DB_PASS="${DB_PASS:-root}"
BACKUP=$(mktemp -t labt-db-backup).sql

"$MYSQL_BIN/mysqldump" --socket="$DB_SOCKET" -u"$DB_USER" -p"$DB_PASS" "$DB_NAME" > "$BACKUP" 2>/dev/null || { echo "backup failed" >&2; exit 2; }
echo "Database backed up to $BACKUP ($(wc -c < "$BACKUP" | tr -d ' ') bytes)"
restore() {
  "$MYSQL_BIN/mysql" --socket="$DB_SOCKET" -u"$DB_USER" -p"$DB_PASS" "$DB_NAME" < "$BACKUP" 2>/dev/null \
    && { echo "Database restored from backup."; rm -f "$BACKUP"; } || echo "!! RESTORE FAILED — backup kept at $BACKUP"
}
trap restore EXIT

PASS=0 FAIL=0
result() { if [[ $2 == 1 ]]; then ((PASS++)); printf '  \033[32mPASS\033[0m  %s\n' "$1"; else ((FAIL++)); printf '  \033[31mFAIL\033[0m  %s\n        %s\n' "$1" "${3:-}"; fi; }
is() { [[ "$1" == "$2" ]] && echo 1 || echo 0; }

# Site URL now: after the 2.1 state is prepared, ANY WordPress load would
# already run the upgrade.
SITE=$(wp_cli option get siteurl)

# ---------------------------------------------------------------- 2.1 state
php_eval '
global $wpdb;
$e = $wpdb->prefix . "landing_ab_events";
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}landing_ab_campaigns" );
$wpdb->query( "TRUNCATE TABLE $e" );
foreach ( array( "campaign_stats", "visitor_cmp" ) as $k ) { $wpdb->query( "ALTER TABLE $e DROP INDEX $k" ); }
$wpdb->query( "ALTER TABLE $e DROP COLUMN campaign_id" );
update_option( "landing_ab_test_schema_version", "1.0" );
update_option( "landing_ab_test_options", array(
  "original_page_id" => 2, "variant_a_page_id" => 7, "variant_b_page_id" => 10, "campaign_active" => 1,
  "redirection_method" => "random", "trusted_proxy_header" => "direct",
  "variant_a_countries" => array(), "variant_b_countries" => array() ) );
$rows = array(
  array( "assignment", "a", 2, "2026-11-01 09:00:00" ), array( "assignment", "a", 2, "2026-11-02 09:00:00" ),
  array( "assignment", "b", 2, "2026-11-03 09:00:00" ), array( "assignment", "b", 2, "2026-11-04 09:00:00" ),
  array( "assignment", "b", 2, "2026-11-05 09:00:00" ),
  array( "conversion", "a", 2, "2026-11-06 09:00:00", 1 ), array( "conversion", "b", 2, "2026-11-06 10:00:00", 3 ),
  array( "conversion", "b", 2, "2026-11-06 11:00:00", 4 ),
  array( "assignment", "a", 3, "2026-09-01 09:00:00" ), array( "assignment", "b", 3, "2026-09-02 09:00:00" ),
);
foreach ( $rows as $i => $r ) {
  $who = isset( $r[4] ) ? $r[4] : $i;
  $wpdb->insert( $e, array( "event_type" => $r[0], "variant" => $r[1], "original_page_id" => $r[2],
    "visitor_hash" => sha1( "v$who-" . $r[2] ), "country" => null, "created_at" => $r[3] ) );
}
// Report from inside the SAME request: any later WordPress load (WP-CLI
// or HTTP) fires `init`, which runs the upgrade.
echo "\n2.1 state prepared:\n";
echo "  schema version: ", get_option( "landing_ab_test_schema_version" ), "\n";
echo "  campaign_id column: ", $wpdb->get_var( "SHOW COLUMNS FROM $e LIKE \"campaign_id\"" ) ? "yes" : "no", "\n";
echo "  campaigns table: ", $wpdb->get_var( "SHOW TABLES LIKE \"{$wpdb->prefix}landing_ab_campaigns\"" ) ? "yes" : "no", "\n";
echo "  events: ", $wpdb->get_var( "SELECT COUNT(*) FROM $e" ), "\n";
'

# ----------------------------------------------------------------- upgrade
# The first request after a plugin update is an ordinary visitor page view.
echo; echo "Upgrade (triggered by one anonymous front-end request)"
code=$(curl -s -o /dev/null -w '%{http_code}' "$SITE/")
result "front-end request after the update succeeds (HTTP $code)" "$(is "$code" 200)"

result "schema version is 2.1" "$(is "$(php_eval 'echo get_option("landing_ab_test_schema_version");')" "2.1")"
idx=$(php_eval 'global $wpdb; $k = array_unique( $wpdb->get_col( "SHOW INDEX FROM {$wpdb->prefix}landing_ab_events", 2 ) ); sort( $k ); echo implode( ",", $k );')
result "events indexes after the upgrade: only the two in use" "$(is "$idx" "PRIMARY,campaign_time,visitor_cmp")" "got '$idx'"
result "campaigns table exists" "$(is "$(php_eval 'global $wpdb; echo $wpdb->get_var("SHOW TABLES LIKE \"{$wpdb->prefix}landing_ab_campaigns\"") ? 1 : 0;')" 1)"
result "events.campaign_id column added" "$(is "$(php_eval 'global $wpdb; echo $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}landing_ab_events LIKE \"campaign_id\"") ? 1 : 0;')" 1)"

got=$(php_eval 'global $wpdb; foreach ($wpdb->get_results("SELECT name,status,original_page_id,cookie_key,started_at FROM {$wpdb->prefix}landing_ab_campaigns ORDER BY id", ARRAY_A) as $r) echo implode("|",$r), ";";')
result "running test → running campaign, old cookie key, start = first event" \
  "$( [[ "$got" == *"Test on Sample Page|running|2|2|2026-11-01 09:00:00;"* ]] && echo 1 || echo 0)" "got: $got"
result "other Original page → archived legacy campaign" "$( [[ "$got" == *"|archived|3|3|2026-09-01 09:00:00;"* ]] && echo 1 || echo 0)" "got: $got"

result "all 10 events kept" "$(is "$(php_eval 'global $wpdb; echo $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}landing_ab_events");')" 10)"
result "no event left without a campaign" "$(is "$(php_eval 'global $wpdb; echo $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}landing_ab_events WHERE campaign_id = 0");')" 0)"

stats=$(php_eval '$o = get_option("landing_ab_test_options"); $s = LABT_Analytics::get_stats($o["campaign_id"], 0); echo $s["a"]["assignments"]," ",$s["a"]["conversions"]," ",$s["b"]["assignments"]," ",$s["b"]["conversions"];')
result "totals unchanged: A 2 visits/1 conv, B 3 visits/2 conv" "$(is "$stats" "2 1 3 2")" "got '$stats'"

opt=$(php_eval '$o = get_option("landing_ab_test_options"); echo $o["campaign_id"]>0?1:0, $o["cookie_key"], $o["campaign_active"];')
result "settings point at the campaign, cookie key '2', still active" "$(is "$opt" "121")" "got '$opt'"

loc=$(curl -s -o /dev/null -D - -b "landing_ab_assign_2=b" "$SITE/sample-page/" | tr -d '\r' | awk 'tolower($1)=="location:"{print $2}')
result "visitor with a 2.1 cookie keeps Variant B" "$( [[ "$loc" == *"/page-b/"* ]] && echo 1 || echo 0)" "got '$loc'"

php_eval 'update_option("landing_ab_test_schema_version", "1.0"); LABT_Activator::maybe_install();'
result "running the upgrade again creates nothing new" "$(is "$(php_eval 'global $wpdb; echo $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}landing_ab_campaigns");')" 2)"
result "upgrade lock released" "$(is "$(php_eval 'var_export(get_option("landing_ab_test_upgrade_lock"));')" "false")"

echo
printf '%d passed, %d failed\n' "$PASS" "$FAIL"
(( FAIL == 0 ))
