#!/usr/bin/env bash
# End-to-end smoke test against a REAL running WordPress site.
#
# What it does:
#   1. Saves the plugin's current settings.
#   2. Temporarily reconfigures the campaign via WP-CLI.
#   3. Makes real HTTP requests with curl and checks redirects / cookies.
#   4. Restores the original settings (also on failure / Ctrl-C).
#
# Analytics rows created by the test are deleted again at the end
# (only rows created after the test started, for the test's Original page).
#
# Configuration (environment variables):
#   SITE_URL   Base URL of the site          default: WP-CLI's siteurl
#   WP         Command used to run WP-CLI    default: "wp"
#   ORIGINAL   Original page ID               default: 2
#   VARIANT_A  Variant A page ID              default: 7
#   VARIANT_B  Variant B page ID              default: 10
#
# Example for a Local (by Flywheel) site:
#   WP='php -d mysqli.default_socket=/path/to/mysqld.sock /usr/local/bin/wp' tests/e2e.sh
#
# Uses the same PASS / FAIL / XFAIL (known bug) / XPASS convention as run.php.

set -uo pipefail
cd "$(dirname "$0")/.."
WP_PATH="$(cd ../../.. && pwd)"

WP="${WP:-wp}"
wp_cli() { eval "$WP" --path=\"\$WP_PATH\" '"$@"' 2>/dev/null; }

ORIGINAL="${ORIGINAL:-2}"
VARIANT_A="${VARIANT_A:-7}"
VARIANT_B="${VARIANT_B:-10}"
SITE_URL="${SITE_URL:-$(wp_cli option get siteurl)}"
if [[ -z "$SITE_URL" ]]; then
  echo "Could not reach WP-CLI. Set WP=... (see header)." >&2
  exit 2
fi

ORIG_URL=$(wp_cli eval "echo get_permalink($ORIGINAL);")
A_URL=$(wp_cli eval "echo get_permalink($VARIANT_A);")
B_URL=$(wp_cli eval "echo get_permalink($VARIANT_B);")
OPTION=landing_ab_test_options
BACKUP=$(wp_cli option get "$OPTION" --format=json)
STARTED_AT=$(wp_cli eval 'echo current_time("mysql", true);')
# Campaign the tests run under (the site's current one) and its cookie key.
CAMPAIGN_ID=$(wp_cli eval '$o = LABT_Settings::get_options(); echo (int) $o["campaign_id"];')
KEY=$(wp_cli eval 'echo LABT_Redirector::cookie_key();')
MAX_CAMPAIGN=$(wp_cli eval 'global $wpdb; echo (int) $wpdb->get_var("SELECT MAX(id) FROM {$wpdb->prefix}landing_ab_campaigns");')
# Safety net: exact copy of every existing campaign row, put back on exit.
# "Send everyone to the winner" lives in its own option; keep it too.
WINNER_SNAPSHOT=$(wp_cli eval 'echo base64_encode(serialize(get_option("landing_ab_test_winner", null)));')
# Country-database update switch + its scheduled task.
GEOIP_SNAPSHOT=$(wp_cli eval 'echo base64_encode(serialize(array(get_option("landing_ab_test_geoip", null), wp_next_scheduled("labt_geoip_update"))));')
CAMPAIGNS_SNAPSHOT=$(wp_cli eval 'global $wpdb; echo base64_encode(serialize($wpdb->get_results("SELECT * FROM {$wpdb->prefix}landing_ab_campaigns", ARRAY_A)));')
if [[ -z "$CAMPAIGN_ID" || "$CAMPAIGN_ID" == 0 ]]; then
  echo "The site has no campaign yet — open the plugin's Settings screen and Save once." >&2
  exit 2
fi

THANKS_ID=""
restore() {
  if [[ -n "$THANKS_ID" ]]; then
    wp_cli post delete "$THANKS_ID" --force >/dev/null
  fi
  if [[ -n "$BACKUP" ]]; then
    wp_cli option update "$OPTION" "$BACKUP" --format=json >/dev/null
  fi
  if [[ -n "${WINNER_SNAPSHOT:-}" ]]; then
    wp_cli eval "\$w = unserialize(base64_decode('$WINNER_SNAPSHOT')); if ( null === \$w ) { delete_option('landing_ab_test_winner'); } else { update_option('landing_ab_test_winner', \$w); }" >/dev/null
  fi
  if [[ -n "${GEOIP_SNAPSHOT:-}" ]]; then
    wp_cli eval "list(\$g, \$next) = unserialize(base64_decode('$GEOIP_SNAPSHOT')); if ( null === \$g ) { delete_option('landing_ab_test_geoip'); } else { update_option('landing_ab_test_geoip', \$g, false); } wp_clear_scheduled_hook('labt_geoip_update'); if ( \$next ) { wp_schedule_event(\$next, 'weekly', 'labt_geoip_update'); }" >/dev/null
  fi
  if [[ -n "${CAMPAIGNS_SNAPSHOT:-}" ]]; then
    wp_cli eval "global \$wpdb; foreach (unserialize(base64_decode('$CAMPAIGNS_SNAPSHOT')) as \$row) { \$wpdb->replace(\$wpdb->prefix . 'landing_ab_campaigns', \$row); }" >/dev/null
  fi
  wp_cli eval "global \$wpdb; \$wpdb->query(\$wpdb->prepare(\"DELETE FROM {\$wpdb->prefix}landing_ab_events WHERE created_at >= %s AND original_page_id IN (%d, 0)\", '$STARTED_AT', $ORIGINAL)); \$wpdb->query(\$wpdb->prepare(\"DELETE FROM {\$wpdb->prefix}landing_ab_events WHERE campaign_id > %d\", $MAX_CAMPAIGN)); \$wpdb->query(\$wpdb->prepare(\"DELETE FROM {\$wpdb->prefix}landing_ab_campaigns WHERE id > %d\", $MAX_CAMPAIGN));" >/dev/null
  echo "Settings and campaign records restored, test data removed."
}
trap restore EXIT

configure() { # $1 = JSON fragment merged over the base campaign
  local json
  json=$(printf '{"campaign_id":%d,"cookie_key":"%s","campaign_name":"e2e","original_page_id":%d,"variant_a_page_id":%d,"variant_b_page_id":%d,"campaign_active":1,"redirection_method":"random","trusted_proxy_header":"direct","variant_a_countries":["US"],"variant_b_countries":["BD"]%s}' \
    "$CAMPAIGN_ID" "$KEY" "$ORIGINAL" "$VARIANT_A" "$VARIANT_B" "${1:+,$1}")
  # Later duplicate keys win when PHP decodes JSON, so the fragment overrides.
  wp_cli option update "$OPTION" "$json" --format=json >/dev/null
}

# location <url> [curl args...]  → prints the Location header (empty if none)
location() {
  local url=$1; shift
  curl -s -o /dev/null -D - "$@" "$url" | tr -d '\r' | awk 'tolower($1)=="location:"{print $2}'
}
headers() { local url=$1; shift; curl -s -o /dev/null -D - "$@" "$url" | tr -d '\r'; }

PASS=0 FAIL=0 XFAIL=0 XPASS=0
result() { # $1 name, $2 0|1 ok, $3 known-bug marker (optional), $4 detail
  if [[ -z "${3:-}" ]]; then
    if [[ $2 == 1 ]]; then ((PASS++)); printf '  \033[32mPASS\033[0m  %s\n' "$1"
    else ((FAIL++)); printf '  \033[31mFAIL\033[0m  %s\n        %s\n' "$1" "${4:-}"; fi
  else
    if [[ $2 == 1 ]]; then ((XPASS++)); printf '  \033[36mXPASS\033[0m %s  [%s looks fixed — remove the marker]\n' "$1" "$3"
    else ((XFAIL++)); printf '  \033[33mXFAIL\033[0m %s  [known bug, %s]\n' "$1" "$3"; fi
  fi
}
is() { [[ "$1" == "$2" ]] && echo 1 || echo 0; }

echo "Site: $SITE_URL   Original: $ORIG_URL   A: $A_URL   B: $B_URL"

# ---------------------------------------------------------------- Random mode
echo; echo "Random mode"
configure ''

JAR=$(mktemp)
first=$(location "$ORIG_URL" -c "$JAR")
result "Original redirects to a variant" "$( [[ "$first" == "$A_URL" || "$first" == "$B_URL" ]] && echo 1 || echo 0 )" "" "got: '$first'"
result "assignment cookie is set" "$(grep -q "landing_ab_assign_$KEY" "$JAR" && echo 1 || echo 0)"
again=$(location "$ORIG_URL" -b "$JAR")
result "returning visitor gets the same variant" "$(is "$again" "$first")" "" "first '$first', then '$again'"
rm -f "$JAR"

status=$(curl -s -o /dev/null -w '%{http_code}' "$ORIG_URL")
result "redirect status is 302" "$(is "$status" 302)" "" "got $status"

a=0 b=0
for _ in $(seq 1 40); do
  case "$(location "$ORIG_URL")" in "$A_URL") ((a++));; "$B_URL") ((b++));; esac
done
result "40 fresh visitors reach both variants (A=$a B=$b)" "$( (( a > 5 && b > 5 )) && echo 1 || echo 0)"

result "variant page itself does not redirect" "$(is "$(location "$A_URL")" "")"
result "non-page URL (blog home) does not redirect" "$(is "$(location "$SITE_URL/")" "")"

got=$(location "$ORIG_URL?utm_source=google&gclid=abc" -b "landing_ab_assign_$KEY=a")
result "UTM / gclid kept on redirect" "$(is "$got" "$A_URL?utm_source=google&gclid=abc")"

got=$(location "$ORIG_URL?utm_campaign=black%20friday%26more" -b "landing_ab_assign_$KEY=b")
result "encoded values pass through unchanged" "$(is "$got" "$B_URL?utm_campaign=black%20friday%26more")" "" "got '$got'"

got=$(location "$ORIG_URL?utm_source=x" -b "landing_ab_assign_$KEY=a")
result "no Location header injection / stray params" "$(is "$got" "$A_URL?utm_source=x")" "" "got '$got'"

result "redirect marked not cacheable" "$(headers "$ORIG_URL" | grep -qi '^cache-control:.*no-cache' && echo 1 || echo 0)"

configure '"campaign_active":0'
result "inactive campaign does not redirect" "$(is "$(location "$ORIG_URL")" "")"

# ------------------------------------------------------------------- Geo mode
# Local requests come from 127.0.0.1 (no country), so we switch the trusted
# proxy to Cloudflare and send a CF-Connecting-IP header to pick a country.
echo; echo "Geo mode (simulated via CF-Connecting-IP)"
configure '"redirection_method":"geo","trusted_proxy_header":"cloudflare"'

result "US visitor → Variant A" "$(is "$(location "$ORIG_URL" -H 'CF-Connecting-IP: 8.8.8.8')" "$A_URL")"
result "BD visitor → Variant B" "$(is "$(location "$ORIG_URL" -H 'CF-Connecting-IP: 103.4.145.1')" "$B_URL")"
result "GB visitor (unlisted) stays on Original" "$(is "$(location "$ORIG_URL" -H 'CF-Connecting-IP: 81.2.69.142')" "")"
result "Original served to unlisted visitor is not cacheable" "$(headers "$ORIG_URL" -H 'CF-Connecting-IP: 81.2.69.142' | grep -qi '^cache-control:.*no-cache' && echo 1 || echo 0)"
result "no country (local IP) stays on Original" "$(is "$(location "$ORIG_URL")" "")"

configure '"redirection_method":"geo","trusted_proxy_header":"direct"'
result "direct mode ignores a forged CF header" "$(is "$(location "$ORIG_URL" -H 'CF-Connecting-IP: 8.8.8.8')" "")"

# ------------------------------------------------------------------ Analytics
# Uses a temporary thank-you page with the conversion shortcode, a real
# browser User-Agent, and counts rows in the real MySQL events table.
echo; echo "Analytics (real database)"
BROWSER='Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15'
THANKS_ID=$(wp_cli post create --post_type=page --post_status=publish --post_title='LABT e2e thank you' --post_content='[landing_ab_conversion]' --porcelain)
THANKS_URL=$(wp_cli eval "echo get_permalink($THANKS_ID);")
configure ''

count() { # $1 event_type → rows created by this test run
  wp_cli eval "global \$wpdb; echo (int) \$wpdb->get_var(\$wpdb->prepare(\"SELECT COUNT(*) FROM {\$wpdb->prefix}landing_ab_events WHERE event_type=%s AND original_page_id=%d AND created_at >= %s\", '$1', $ORIGINAL, '$STARTED_AT'));"
}

J1=$(mktemp); J2=$(mktemp)
location "$ORIG_URL" -A "$BROWSER" -c "$J1" >/dev/null
location "$ORIG_URL" -A "$BROWSER" -c "$J2" >/dev/null   # second person, same IP + browser
location "$ORIG_URL" -A "$BROWSER" -b "$J1" >/dev/null   # first person returns
result "two people on one network = 2 visitors, returning visit not re-counted" "$(is "$(count assignment)" 2)" "" "got $(count assignment)"

cookie=$(awk '$6 ~ /^landing_ab_assign_/ {print $7}' "$J1")
result "assignment cookie carries a visitor ID" "$( [[ "$cookie" =~ ^[ab]\.[0-9a-f]{16}$ ]] && echo 1 || echo 0)" "" "cookie '$cookie'"

curl -s -o /dev/null -A "$BROWSER" -b "$J1" -c "$J1" "$THANKS_URL"
curl -s -o /dev/null -A "$BROWSER" -b "$J1" "$THANKS_URL"
result "conversion recorded once for the converting visitor" "$(is "$(count conversion)" 1)" "" "got $(count conversion)"

curl -s -o /dev/null -A "$BROWSER" "$THANKS_URL"
curl -s -o /dev/null -A "$BROWSER" -b "landing_ab_assign_$KEY=b.0123456789abcdef" "$THANKS_URL"
result "no conversion without a recorded assignment" "$(is "$(count conversion)" 1)" "" "got $(count conversion)"

before=$(count assignment)
for ua in 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' 'facebookexternalhit/1.1' 'curl/8.4.0'; do
  location "$ORIG_URL" -A "$ua" >/dev/null
done
result "bots are redirected but not counted" "$(is "$(count assignment)" "$before")" "" "went from $before to $(count assignment)"

stats=$(wp_cli eval "\$s = LABT_Analytics::get_stats($CAMPAIGN_ID, 0); echo \$s['a']['assignments'] + \$s['b']['assignments'], ' ', \$s['a']['conversions'] + \$s['b']['conversions'];")
result "stats query (cohort JOIN) works on MySQL" "$(is "$stats" "2 1")" "" "got '$stats'"
rm -f "$J1" "$J2"

# ------------------------------------------------- Campaign lifecycle (MySQL)
# Runs the real Settings logic (the same code the Save / Start / Stop
# buttons call) against MySQL. Campaigns created here are removed at the end.
echo; echo "Campaign lifecycle (real database)"
LC='$save = function ( $c = array(), $t = "", $m = "new" ) { return LABT_Setup_Form::apply_campaign_changes( array_merge( LABT_Settings::get_options(), $c ), $t, $m ); };
$st = function ( $id ) { $c = LABT_Campaigns::get( $id ); return $c ? $c["status"] : "none"; };'
# campaign_id 0 = act like a site with no test yet, so the round-trip runs on
# brand-new campaigns (removed at the end) and never touches existing ones.
configure '"campaign_active":0,"campaign_id":0,"cookie_key":""'
out=$(wp_cli eval "$LC"'
$s1 = $save( array( "campaign_name" => "e2e lifecycle" ), "start" ); $first = $s1["campaign_id"];
echo $st( $first ), " ";
$s2 = $save( array( "variant_b_page_id" => '"$VARIANT_A"' ), "", "new" ); // invalid (A = B) → refused
echo $st( $first ), " ", $s2["campaign_active"], " ";
$s3 = $save( array( "variant_b_page_id" => '"$VARIANT_B"' ), "start" );
echo $st( $s3["campaign_id"] ), " ", $s3["cookie_key"] === "c" . $s3["campaign_id"] ? "key-ok" : "key-bad", " ";
$s4 = $save( array(), "stop" );
$c  = LABT_Campaigns::get( $s4["campaign_id"] );
echo $c["status"], " ", is_array( $c["final_stats"] ) ? "frozen" : "not-frozen";')
result "start → change → stop round-trip on MySQL" "$( [[ "$out" =~ ^running\ stopped\ 0\ running\ key-ok\ stopped\ frozen$ ]] && echo 1 || echo 0)" "" "got '$out'"

render() { # $1 = PHP callable that renders an admin page; prints any PHP notices
  wp_cli eval 'wp_set_current_user( 1 ); $errors = array();
set_error_handler( function ( $no, $str, $file, $line ) use ( &$errors ) { if ( false !== strpos( $file, "landing" ) || false !== strpos( $file, "Landing" ) ) { $errors[] = "$str @ " . basename( $file ) . ":$line"; } return true; } );
ob_start(); '"$1"'; $html = ob_get_clean();
echo $errors ? "ERRORS: " . implode( " | ", $errors ) : "clean", " ", strlen( $html ) > 2000 ? "rendered" : "empty";'
}
configure ''
got=$(render 'LABT_Settings::render_settings_page()')
result "Settings screen renders without PHP notices" "$(is "$got" "clean rendered")" "" "$got"
got=$(render 'LABT_Analytics::render_admin_page()')
result "Analytics screen renders without PHP notices" "$(is "$got" "clean rendered")" "" "$got"

# --------------------------------------------------------- History (MySQL)
# Real admin-post handlers, called as WordPress would (nonce + $_POST); the
# redirect they end with is caught so the request can report.
echo; echo "History (real database)"
POST='$post = function ( $handler, $nonce_action, array $fields ) {
  wp_set_current_user( 1 );
  $_POST = $_REQUEST = array_merge( $fields, array( "_wpnonce" => wp_create_nonce( $nonce_action ) ) );
  add_filter( "wp_redirect", function ( $to ) { throw new Exception( $to ); } );
  try { call_user_func( $handler ); } catch ( Exception $e ) { return $e->getMessage(); }
  return "no redirect";
};'
configure '"campaign_active":0,"campaign_id":0,"cookie_key":""'
out=$(wp_cli eval "$LC $POST"'
$id = $save( array( "campaign_name" => "e2e history" ), "start" )["campaign_id"];
LABT_Analytics::get_stats( $id, 0 );
wp_set_current_user( 1 ); ob_start(); LABT_Settings::render_settings_page(); $html = ob_get_clean();
echo false !== strpos( $html, "id=\"lab-stop-dialog\"" ) && false !== strpos( $html, "name=\"lab_winner\"" ) ? "dialog " : "no-dialog ";
LABT_Campaigns::update( $id, array( "notes" => "kept" ) );
$post( array( "LABT_Setup_Form", "handle_save" ), LABT_Settings::NONCE_ACTION, array_merge(
  array( "lab_toggle" => "stop", "lab_winner" => "b", "lab_notes" => "" ),
  array( "landing_ab_test_options" => LABT_Settings::get_options() ) ) );
$c = LABT_Campaigns::get( $id );
echo $c["status"], " ", $c["winner"], " ", $c["notes"];')
result "Stop dialog shown while running; winner saved, empty notes keep earlier notes" "$(is "$out" "dialog stopped b kept")" "" "got '$out'"

out=$(wp_cli eval "$POST"'
$id = (int) LABT_Settings::get_options()["campaign_id"];
$to = $post( array( "LABT_History", "handle_action" ), LABT_History::NONCE_ACTION, array( "do" => "save_result", "campaign" => $id, "winner" => "a", "notes" => "Hero won", "name" => "e2e renamed" ) );
$c  = LABT_Campaigns::get( $id );
echo $c["winner"], "|", $c["notes"], "|", $c["name"], "|", false !== strpos( $to, "lab_notice=saved" ) ? "redirect-ok" : $to;')
result "History form: save winner, notes, name" "$(is "$out" "a|Hero won|e2e renamed|redirect-ok")" "" "got '$out'"

got=$(render 'LABT_History::render_page()')
result "History list renders without PHP notices" "$(is "$got" "clean rendered")" "" "$got"
got=$(render '$_GET["campaign"] = LABT_Settings::get_options()["campaign_id"]; LABT_History::render_page()')
result "History detail renders without PHP notices" "$(is "$got" "clean rendered")" "" "$got"

out=$(wp_cli eval "$POST"'
$id = (int) LABT_Settings::get_options()["campaign_id"];
$to = $post( array( "LABT_History", "handle_action" ), LABT_History::NONCE_ACTION, array( "do" => "duplicate", "campaign" => $id ) );
$o  = LABT_Settings::get_options(); $c = LABT_Campaigns::get( $o["campaign_id"] );
echo $c["status"], "|", $c["name"], "|", $o["cookie_key"] === "c" . $c["id"] ? "key-ok" : "key-bad", "|", false !== strpos( $to, "page=landing-ab-test" ) ? "to-settings" : $to;')
result "Duplicate → draft copy on Settings, own cookie key" "$(is "$out" "draft|Copy of e2e renamed|key-ok|to-settings")" "" "got '$out'"

out=$(wp_cli eval "$POST"'
global $wpdb; $e = $wpdb->prefix . "landing_ab_events";
$copy = (int) LABT_Settings::get_options()["campaign_id"];
$wpdb->insert( $e, array( "event_type" => "assignment", "variant" => "a", "campaign_id" => $copy, "original_page_id" => 0, "visitor_hash" => sha1( "e2e-del" ), "created_at" => current_time( "mysql", true ) ) );
$post( array( "LABT_History", "handle_action" ), LABT_History::NONCE_ACTION, array( "do" => "delete", "campaign" => $copy ) );
echo LABT_Campaigns::get( $copy ) ? "still-there" : "gone", " ", $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $e WHERE campaign_id = %d", $copy ) ), " ", (int) LABT_Settings::get_options()["campaign_id"];')
result "Delete removes the test and its events, Settings detached" "$(is "$out" "gone 0 0")" "" "got '$out'"

out=$(wp_cli eval 'wp_set_current_user( 1 ); global $wpdb;
$id = (int) $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}landing_ab_campaigns WHERE name = \"e2e renamed\"" );
$wpdb->insert( $wpdb->prefix . "landing_ab_events", array( "event_type" => "assignment", "variant" => "b", "campaign_id" => $id, "original_page_id" => 0, "visitor_hash" => sha1( "e2e-csv" ), "created_at" => current_time( "mysql", true ) ) );
$rows = LABT_Analytics::get_events_for_export( $id, 0 );
echo in_array( sha1( "e2e-csv" ), array_column( $rows, "visitor_hash" ), true ) ? "has-row" : "missing", " ", count( $rows );' 2>&1)
result "CSV export of one past test contains only its rows" "$(is "$out" "has-row 1")" "" "got '$out'"

# ------------------------------------------------------ Settings & winner (6)
echo; echo "Settings screen and Apply winner"
got=$(wp_cli eval 'wp_set_current_user( 1 ); ob_start(); LABT_Settings::render_settings_page(); $h = ob_get_clean();
echo ( false !== strpos( $h, "id=\"lab-step-3\"" ) ? "steps " : "no-steps " ), ( false !== strpos( $h, "LABT e2e thank you" ) ? "found" : "not-found" );')
result "Settings has 3 steps and finds the thank-you page with the shortcode" "$(is "$got" "steps found")" "" "got '$got'"

configure ''
got=$(wp_cli eval 'wp_set_current_user( 1 ); $_GET = array(); ob_start(); LABT_Analytics::render_admin_page(); $h = ob_get_clean();
echo preg_match( "/<option value=.0.\s+selected/", $h ) ? "whole" : "other (" . strlen( $h ) . " bytes)";')
result "Analytics opens on the whole test" "$(is "$got" "whole")" "" "got '$got'"

configure '"campaign_active":0,"campaign_id":0,"cookie_key":""'
WIN_ID=$(wp_cli eval "$LC"'
$id = $save( array( "campaign_name" => "e2e winner" ), "start" )["campaign_id"];
LABT_Setup_Form::apply_campaign_changes( LABT_Settings::get_options(), "stop", "new", array( "winner" => "b", "notes" => null, "apply" => true ) );
echo $id;')
loc=$(location "$ORIG_URL?utm_source=e2e")
result "winner applied: Original → Variant B, query string kept" "$(is "$loc" "${B_URL}?utm_source=e2e")" "" "got '$loc'"
loc=$(location "$A_URL")
result "winner applied: Variant A page itself is not redirected" "$(is "$loc" "")" "" "got '$loc'"
hdr=$(headers "$ORIG_URL")
set_cookie=$(grep -ci '^set-cookie: landing_ab' <<<"$hdr" || true)
n=$(wp_cli eval 'global $wpdb; echo (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}landing_ab_events WHERE created_at >= %s AND campaign_id >= %d", "'"$STARTED_AT"'", '"$WIN_ID"' ) );')
result "winner applied: no cookie set, nothing recorded" "$(is "$set_cookie $n" "0 0")" "" "cookies=$set_cookie events=$n"

wp_cli eval "$LC"'$save( array( "campaign_name" => "e2e after winner" ), "start" );' >/dev/null
w=$(wp_cli eval 'echo LABT_Winner::get() ? "on" : "off";')
loc=$(location "$ORIG_URL")
result "starting a new test switches the winner off and tests again" "$( [[ "$w" == off && ( "$loc" == "$A_URL" || "$loc" == "$B_URL" ) ]] && echo 1 || echo 0)" "" "winner=$w loc=$loc"

# --------------------------------------------------- Phase 7: SEO + Cloudflare
echo; echo "Canonical links and Cloudflare country"
canon() { curl -s "$@" | grep -o '<link rel="canonical" href="[^"]*"' | head -1 | sed 's/.*href="//; s/"$//'; }
configure ''
got=$(canon "$B_URL")
result "running test: Variant B's canonical points at the Original" "$(is "$got" "$ORIG_URL")" "" "got '$got'"
configure '"campaign_active":0'
got=$(canon "$B_URL")
result "no test running: Variant B keeps its own canonical" "$(is "$got" "$B_URL")" "" "got '$got'"

configure '"redirection_method":"geo","trusted_proxy_header":"cloudflare"'
result "Cloudflare mode: CF-IPCountry: BD → Variant B (no IP lookup)" "$(is "$(location "$ORIG_URL" -H 'CF-IPCountry: BD')" "$B_URL")"
result "Cloudflare mode: CF-IPCountry: XX (unknown) stays on Original" "$(is "$(location "$ORIG_URL" -H 'CF-IPCountry: XX')" "")"
configure '"redirection_method":"geo","trusted_proxy_header":"direct"'
result "direct mode ignores a forged CF-IPCountry header" "$(is "$(location "$ORIG_URL" -H 'CF-IPCountry: US')" "")"

out=$(wp_cli eval "$POST"'
$form = function ( $extra ) use ( $post ) { return $post( array( "LABT_Setup_Form", "handle_save" ), LABT_Settings::NONCE_ACTION, array_merge( array( "landing_ab_test_options" => LABT_Settings::get_options(), "lab_geoip_form" => "1" ), $extra ) ); };
$form( array( "lab_geoip_auto" => "1" ) );
echo LABT_GeoIP_Updater::is_enabled() ? "on" : "off", "+", wp_next_scheduled( "labt_geoip_update" ) ? "scheduled" : "none", " ";
$form( array() );
echo LABT_GeoIP_Updater::is_enabled() ? "on" : "off", "+", wp_next_scheduled( "labt_geoip_update" ) ? "scheduled" : "none";')
result "Test Setup form: ticking monthly updates schedules the check; unticking removes it" "$(is "$out" "on+scheduled off+none")" "" "got '$out'"

out=$(wp_cli eval "$POST"'
$form = function ( $extra ) use ( $post ) { return $post( array( "LABT_Setup_Form", "handle_save" ), LABT_Settings::NONCE_ACTION, array_merge( array( "landing_ab_test_options" => LABT_Settings::get_options(), "lab_geoip_form" => "1" ), $extra ) ); };
$state = function () { return ( LABT_GeoIP_Updater::is_enabled() ? "on" : "off" ) . "+" . ( wp_next_scheduled( "labt_geoip_update" ) ? "scheduled" : "none" ); };
LABT_GeoIP_Updater::set_enabled( true );
wp_clear_scheduled_hook( "labt_geoip_update" );                        // what deactivation does
echo $state(), " ";
do_action( "activate_" . plugin_basename( LABT_PLUGIN_FILE ) );        // the real activation hook
echo $state(), " ";
wp_clear_scheduled_hook( "labt_geoip_update" );
$form( array( "lab_geoip_auto" => "1" ) );                              // save with the box still ticked
echo $state();
LABT_GeoIP_Updater::set_enabled( false );')
result "after deactivation, reactivating or re-saving brings the monthly update check back" "$(is "$out" "on+none on+scheduled on+scheduled")" "" "got '$out'"

out=$(wp_cli eval 'require_once ABSPATH . "wp-admin/includes/class-wp-screen.php"; require_once ABSPATH . "wp-admin/includes/screen.php"; require_once ABSPATH . "wp-admin/includes/misc.php"; require_once ABSPATH . "wp-admin/includes/class-wp-privacy-policy-content.php";
$GLOBALS["current_screen"] = WP_Screen::get( "dashboard" ); $GLOBALS["wp_actions"]["admin_init"] = 1;
LABT_Plugin::add_privacy_policy_content();
$t = WP_Privacy_Policy_Content::get_suggested_policy_text();
foreach ( $t as $row ) { if ( "Landing A/B Test" === $row["plugin_name"] && false !== strpos( $row["policy_text"], "30 days" ) ) { echo "ok"; } }')
result "privacy-policy text registered for the Policy Guide" "$(is "$out" "ok")" "" "got '$out'"

# ------------------------------------------------- Phase 9: Analytics verdict
echo; echo "Analytics: verdict, warnings, states (synthetic events)"
AN='$fill = function ( $id, $variant, $n, $conv, $country = null ) {
  global $wpdb; $t = LABT_Activator::events_table(); $orig = (int) LABT_Settings::get_options()["original_page_id"]; $now = current_time( "mysql", true );
  $rows = array();
  for ( $i = 0; $i < $n; $i++ ) {
    $h = md5( uniqid( "", true ) . $i );
    $rows[] = $wpdb->prepare( "(%s,%s,%d,%d,%s,%s,%s)", "assignment", $variant, $id, $orig, $h, (string) $country, $now );
    if ( $i < $conv ) { $rows[] = $wpdb->prepare( "(%s,%s,%d,%d,%s,%s,%s)", "conversion", $variant, $id, $orig, $h, (string) $country, $now ); }
  }
  foreach ( array_chunk( $rows, 500 ) as $chunk ) { $wpdb->query( "INSERT INTO $t (event_type,variant,campaign_id,original_page_id,visitor_hash,country,created_at) VALUES " . implode( ",", $chunk ) ); }
};
$page = function ( $get = array() ) {
  wp_set_current_user( 1 ); $_GET = $get; ob_start(); LABT_Analytics::render_admin_page(); $h = ob_get_clean();
  preg_match( "/data-lab-verdict=\"([^\"]*)\"/", $h, $v ); preg_match_all( "/data-lab-warning=\"([^\"]*)\"/", $h, $w ); preg_match( "/data-lab-stayed=\"(\d+)\"/", $h, $o );
  return array( "verdict" => $v[1] ?? "-", "warn" => implode( ",", $w[1] ) ?: "-", "stayed" => $o[1] ?? "-",
    "empty" => false !== strpos( $h, "lab-analytics-empty" ), "range" => false !== strpos( $h, "id=\"lab-days\"" ),
    "leaderB" => (bool) preg_match( "/lab-variant-b lab-stat-card--leader/", $h ), "html" => $h );
};'
configure '"campaign_active":0,"campaign_id":0,"cookie_key":""'
out=$(wp_cli eval "$LC $AN"'
$id = $save( array( "campaign_name" => "e2e verdict", "redirection_method" => "random" ), "start" )["campaign_id"];
$p = $page(); echo $p["empty"] ? "empty" : "not-empty", " ", $p["verdict"], " | ";
$fill( $id, "a", 1000, 50 ); $fill( $id, "b", 1000, 80 );
$p = $page(); echo $p["verdict"], " ", $p["leaderB"] ? "B-tagged" : "B-untagged", " ", $p["warn"], " ", $p["range"] ? "range" : "no-range";')
result "running test: empty state, then 5% vs 8% on 1,000 each → B is winning, B card tagged" "$(is "$out" "empty - | winner:b B-tagged - range")" "" "got '$out'"

out=$(wp_cli eval "$LC $AN"'
$save( array(), "stop" ); $id = $save( array( "campaign_name" => "e2e split" ), "start" )["campaign_id"];
$fill( $id, "a", 120, 4 ); $fill( $id, "b", 60, 3 );
echo $page()["verdict"], " "; $fill( $id, "a", 480, 0 ); $fill( $id, "b", 340, 0 );
echo $page()["warn"];')
result "too early under 100 visitors per version; lopsided 50/50 split (600 vs 400) is flagged" "$(is "$out" "too_early:b uneven-split")" "" "got '$out'"

out=$(wp_cli eval "$LC $AN"'
$real = (bool) LABT_Settings::conversion_pages( 1 );
add_filter( "labt_conversion_shortcode_detected", "__return_false", 99 ); $w = $page()["warn"];
remove_filter( "labt_conversion_shortcode_detected", "__return_false", 99 ); add_filter( "labt_conversion_shortcode_detected", "__return_true", 99 );
echo $w, " / ", $page()["warn"], " / detected-on-site=", $real ? "yes" : "no";')
result "warns when no published page has the conversion shortcode (and stops when it does)" "$( [[ "$out" == *no-shortcode*" / "* && "$out" != *" / "*no-shortcode*" / "* ]] && echo 1 || echo 0)" "" "got '$out'"

out=$(wp_cli eval "$LC $AN"'
$save( array(), "stop" ); $id = $save( array( "campaign_name" => "e2e geo", "redirection_method" => "geo" ), "start" )["campaign_id"];
$fill( $id, "o", 50, 0, "GB" ); echo false !== strpos( $page()["html"], "data-lab-empty=\"all-stayed\"" ) ? "all-stayed-msg " : "no-msg ";
$fill( $id, "a", 30, 2, "US" ); $fill( $id, "b", 20, 1, "BD" );
$p = $page(); echo $p["stayed"], " ", preg_match( "/of everyone who opened it/", $p["html"] ) && false !== strpos( $p["html"], "50%" ) ? "share-ok" : "share-missing";')
result "country test: explains when everyone stayed on the Original; later 50 stayed, shown with their share (50%)" "$(is "$out" "all-stayed-msg 50 share-ok")" "" "got '$out'"

out=$(wp_cli eval "$LC $AN"'
$save( array(), "stop" ); $p = $page( array( "days" => "7" ) );
echo $p["range"] ? "range" : "no-range", " ", false !== strpos( $p["html"], "Showing the whole test." ) ? "whole" : "?", " ", $p["stayed"], " ", false !== strpos( $p["html"], "lab-status--inactive\">Stopped" ) ? "stopped" : "?";')
result "stopped test: no time range, ?days=7 ignored (whole test), status says Stopped" "$(is "$out" "no-range whole 50 stopped")" "" "got '$out'"

out=$(wp_cli eval "$LC $AN"'
$o = LABT_Settings::get_options(); $d = LABT_Campaigns::create( array( "name" => "e2e draft", "original_page_id" => $o["original_page_id"], "variant_a_page_id" => $o["variant_a_page_id"], "variant_b_page_id" => $o["variant_b_page_id"], "cookie_key" => "e2edraft" ) );
update_option( "landing_ab_test_options", array_merge( $o, array( "campaign_id" => $d, "cookie_key" => "e2edraft", "campaign_active" => 0 ) ) );
$p = $page(); echo false !== strpos( $p["html"], "hasn&#039;t started yet" ) || false !== strpos( $p["html"], "hasn'"'"'t started yet" ) ? "draft-msg" : "no-msg", " ", $p["verdict"], " ", false !== strpos( $p["html"], "lab-stats-grid" ) ? "cards" : "no-cards";')
result "test not started: says so with a link to start it, no cards or verdict" "$(is "$out" "draft-msg - no-cards")" "" "got '$out'"

# ---------------------------------------- Phase 10: trend + country tables
echo; echo "Analytics + History: trend and country tables"
NOTICES='$errs = array(); set_error_handler( function ( $no, $str, $file, $line ) use ( &$errs ) { if ( false !== stripos( $file, "landing" ) ) { $errs[] = "$str @ " . basename( $file ) . ":$line"; } return true; } );'
out=$(wp_cli eval "$LC $AN $NOTICES"'
$save( array(), "stop" ); $id = $save( array( "campaign_name" => "e2e trend", "redirection_method" => "random" ), "start" )["campaign_id"];
$fill( $id, "a", 300, 15 ); $fill( $id, "b", 200, 20 );
global $wpdb; $wpdb->query( $wpdb->prepare( "UPDATE " . LABT_Activator::events_table() . " SET created_at = %s WHERE campaign_id = %d AND variant = %s", gmdate( "Y-m-d H:i:s", time() - 3 * DAY_IN_SECONDS ), $id, "b" ) );
$p = $page(); preg_match( "/data-lab-trend=\"([^\"]*)\"/", $p["html"], $t );
echo $t[1] ?? "no-trend", " ", false !== strpos( $p["html"], "data-lab-countries" ) ? "countries" : "no-countries", " ", $errs ? implode( "|", $errs ) : "clean";')
result "random test: day-by-day table, 4 days incl. quiet ones, no country table, no PHP notices" "$(is "$out" "day:4 no-countries clean")" "" "got '$out'"

out=$(wp_cli eval "$LC $AN $NOTICES"'
$save( array(), "stop" ); $id = $save( array( "campaign_name" => "e2e countries", "redirection_method" => "geo" ), "start" )["campaign_id"];
$fill( $id, "a", 40, 4, "US" ); $fill( $id, "b", 25, 5, "BD" ); $fill( $id, "o", 10, 0, "GB" ); $fill( $id, "o", 5, 0, null );
$p = $page(); preg_match( "/data-lab-countries=\"(\d+)\"/", $p["html"], $c );
preg_match( "#United Kingdom[^<]*</th>(.*?)</tr>#s", $p["html"], $gb );
echo $c[1] ?? "none", " ", preg_match( "#Not located</th>#", $p["html"] ) ? "not-located" : "?", " ", isset( $gb[1] ) && preg_match_all( "#<td class=\"num\">-</td>#", $gb[1] ) === 2 ? "gb-dash" : "gb-?", " ", $errs ? implode( "|", $errs ) : "clean";
$save( array(), "stop" );
$_GET = array( "campaign" => $id ); wp_set_current_user( 1 ); ob_start(); LABT_History::render_page(); $h = ob_get_clean();
echo " | history: ", preg_match( "/data-lab-verdict=\"[^\"]+\"/", $h ) ? "verdict " : "no-verdict ", preg_match( "/data-lab-trend=\"day:1\"/", $h ) ? "trend " : "no-trend ", preg_match( "/data-lab-countries=\"4\"/", $h ) ? "countries " : "no-countries ", $errs ? implode( "|", $errs ) : "clean";')
result "country test: 4 rows incl. Not located, Original rows show '-'; History page has panel, trend, countries" "$(is "$out" "4 not-located gb-dash clean | history: verdict trend countries clean")" "" "got '$out'"

# ---------------------------------------- Phase 11: polish
echo; echo "Analytics polish: links, time range, export label, headings"
out=$(wp_cli eval "$LC $AN $NOTICES"'
$save( array(), "stop" ); $id = $save( array( "campaign_name" => "e2e polish", "redirection_method" => "random" ), "start" )["campaign_id"];
$fill( $id, "a", 120, 6 ); $fill( $id, "b", 120, 12 );
$h = $page()["html"]; $r = array();
$r[] = preg_match( "#<select id=\"lab-days\" name=\"days\" data-lab-autosubmit>#", $h ) ? "autosubmit" : "no-autosubmit";
$r[] = ( false !== strpos( $h, "Export raw data (CSV)" ) && false === strpos( $h, "Export CSV" ) ) ? "export" : "no-export";
$r[] = preg_match_all( "#<a href=\"[^\"]+\"(?=[^>]*target=\"_blank\")(?=[^>]*rel=\"noopener\")[^>]*>[^<]+<span class=\"screen-reader-text\">#", $h ) >= 2 ? "links" : "no-links";
$r[] = preg_match( "#<h2 id=\"lab-verdict-title\"#", $h ) ? "verdict-h2" : "verdict-?";
$save( array(), "stop" );
$_GET = array( "campaign" => $id ); wp_set_current_user( 1 ); ob_start(); LABT_History::render_page(); $hh = ob_get_clean();
$r[] = preg_match( "#<h3 id=\"lab-verdict-title\"#", $hh ) ? "history-h3" : "history-?";
$r[] = false !== strpos( $hh, "Export raw data (CSV)" ) ? "history-export" : "history-no-export";
echo implode( " ", $r ), " ", $errs ? implode( "|", $errs ) : "clean";')
result "time range applies on change, page links open in a new tab, export label, panel heading level per page" "$(is "$out" "autosubmit export links verdict-h2 history-h3 history-export clean")" "" "got '$out'"

# ---------------------------------------- Phase 13: form handlers wiring
echo; echo "Form handlers"
out=$(wp_cli eval '
echo has_action( "admin_post_landing_ab_test_save", array( "LABT_Setup_Form", "handle_save" ) ) ? "save " : "no-save ";
echo has_action( "admin_post_landing_ab_test_reset_my_cookies", array( "LABT_Setup_Form", "handle_reset_my_cookies" ) ) ? "reset " : "no-reset ";
echo has_action( "admin_post_landing_ab_test_toggle" ) ? "legacy-toggle" : "no-legacy";')
result "Save and Reset my cookies go to LABT_Setup_Form; the old toggle action is gone" "$(is "$out" "save reset no-legacy")" "" "got '$out'"

# ---------------------------------------- Phase 14: schema 2.1 indexes
echo; echo "Database: schema 2.1"
IDX='global $wpdb; $idx = function () use ( $wpdb ) { $k = array_unique( $wpdb->get_col( "SHOW INDEX FROM {$wpdb->prefix}landing_ab_events", 2 ) ); sort( $k ); return implode( ",", $k ); };'
out=$(wp_cli eval "$IDX"'echo get_option( "landing_ab_test_schema_version" ), " ", $idx();')
result "this site was upgraded on its first request: schema 2.1, only the two indexes in use" "$(is "$out" "2.1 PRIMARY,campaign_time,visitor_cmp")" "" "got '$out'"
out=$(wp_cli eval "$IDX"'
$t = "{$wpdb->prefix}landing_ab_events";
$wpdb->query( "ALTER TABLE $t ADD KEY created_at (created_at), ADD KEY visitor_campaign (visitor_hash, original_page_id)" );
update_option( "landing_ab_test_schema_version", "2.0" );
$before = $idx(); $rows = $wpdb->get_var( "SELECT COUNT(*) FROM $t" );
LABT_Activator::maybe_install();
echo $before === "PRIMARY,campaign_time,created_at,visitor_campaign,visitor_cmp" ? "old-shape " : "? ", $idx(), " ", get_option( "landing_ab_test_schema_version" ), " ", $rows === $wpdb->get_var( "SELECT COUNT(*) FROM $t" ) ? "rows-kept" : "ROWS-CHANGED";
LABT_Activator::install(); echo " again:", $idx();')
result "2.0 → 2.1 upgrade drops the old indexes, keeps every row, and is safe to run twice" "$(is "$out" "old-shape PRIMARY,campaign_time,visitor_cmp 2.1 rows-kept again:PRIMARY,campaign_time,visitor_cmp")" "" "got '$out'"

# -------------------------------------------------------- Home Page as Original
echo; echo "Home Page as Original"
configure '"original_page_id":0'
result "an unrelated page does NOT redirect" "$(is "$(location "$ORIG_URL")" "")"

# --------------------------------------------------------------------- Summary
echo
printf '%d passed, %d failed, %d known bugs (xfail), %d unexpectedly fixed (xpass)\n' "$PASS" "$FAIL" "$XFAIL" "$XPASS"
(( FAIL + XPASS == 0 ))
