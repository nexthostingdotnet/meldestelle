#!/bin/bash
# SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Integrationstest der Meldestelle gegen eine laufende Test-Nextcloud (PLAN-A AP 19/21):
# Anonymität (keine IP, kein Log, kein Klartext), Kopfzeilen, Postfach mit Code, Sperre nach Fehlversuchen,
# CSRF und Plus-Sperre über HTTP.
#   bash apps/meldestelle/tests/integration/meldestelle-integration.sh <instanz>     (als root in der WSL)
# Voraussetzung: App eingespielt (ops/wsl/app-einspielen.sh meldestelle <instanz>), keine Plus-Lizenz.
# Legt höchstens einen Kanal „Integration“ an (wenn es keinen aktiven gibt) und zwei Testmeldungen.
# Das Admin-Passwort wird nur aus der Zugangsdatei gelesen und nie ausgegeben.
set -uo pipefail
QUELLE=$(cd "$(dirname "$0")/../../../.." && pwd)
. "$QUELLE/ops/wsl/_gemeinsam.sh"
nur_root

INST=${1:?Instanz fehlt}
NCP=$(nc_pfad "$INST")
case "$INST" in
	nextcloud|bestand) ZUGANG=/srv/nc-test/zugang.txt ;;
	a|b|c) ZUGANG=/srv/nc-test/zugang-$INST.txt ;;
	*) ZUGANG=$NC_BASIS/$INST/zugang.txt ;;
esac
BASIS=$(occ "$INST" config:system:get overwrite.cli.url)
DATEN=$(occ "$INST" config:system:get datadirectory)
NCLOG=$(occ "$INST" config:system:get logfile); [ -n "$NCLOG" ] || NCLOG=$DATEN/nextcloud.log
touch "$NCLOG"
ADMIN_PW=$(awk '$1=="admin"{print $2}' "$ZUGANG")
[ -n "$ADMIN_PW" ] || fehler "kein Admin-Zugang in $ZUGANG"
TMP=$(mktemp -d); trap 'rm -rf "$TMP"; unset ADMIN_PW' EXIT
APP_URL="$BASIS/index.php/apps/meldestelle"
HOST=$(printf '%s' "$BASIS" | sed -E 's#^https?://##; s#/.*##')

OK=0; FEHL=0
pruefe() { local name=$1; shift; if "$@"; then OK=$((OK + 1)); echo "  ok    $name"; else FEHL=$((FEHL + 1)); echo "  FEHLER $name"; fi; }
gleich() { [ "$1" = "$2" ] || { echo "         erwartet '$2', ist '$1'" >&2; return 1; }; }
# Admin-Aufruf: Passwort über eine Konfigurationsdatei an curl, nicht in der Befehlszeile
admin() { # admin <verb> <pfad> [json] → Ausgabe Körper, Status in $TMP/status
	local verb=$1 pfad=$2 daten=${3:-}
	printf 'user = "admin:%s"\n' "$ADMIN_PW" > "$TMP/auth"; chmod 600 "$TMP/auth"
	curl -s -K "$TMP/auth" -X "$verb" -H 'OCS-APIRequest: true' -H 'Content-Type: application/json' -H 'Accept: application/json' \
		${daten:+--data "$daten"} -o "$TMP/body" -w '%{http_code}' "$APP_URL$pfad" > "$TMP/status"
	rm -f "$TMP/auth"; cat "$TMP/body"
}
status() { cat "$TMP/status"; }
json() { php -r '$j=json_decode(stream_get_contents(STDIN),true); $v=$j; foreach(explode(".",$argv[1]) as $k){ if($k==="") continue; $v=is_array($v)?($v[$k]??null):null;} echo is_array($v)?json_encode($v):(is_bool($v)?($v?"true":"false"):(string)$v);' "$1"; }
# Alle Tabellen der App als Text (für Klartext-/IP-Suche); sqlite, mysql und pgsql über die Nextcloud-Verbindung
appdump() {
	(cd "$NCP" && sudo -u nc php -r '
		define("OC_CONSOLE", 1); require "lib/base.php";
		$db = \OCP\Server::get(\OCP\IDBConnection::class);
		$p = \OCP\Server::get(\OCP\IConfig::class)->getSystemValueString("dbtableprefix", "oc_");
		foreach ($db->getInner()->createSchemaManager()->listTableNames() as $t) {
			if (!str_starts_with($t, $p . "ms_")) continue;
			$r = $db->getInner()->executeQuery("SELECT * FROM " . $t);
			while ($z = $r->fetchAssociative()) { echo $t, " ", json_encode($z, JSON_INVALID_UTF8_SUBSTITUTE), "\n"; }
		}')
}
spalten() {
	(cd "$NCP" && sudo -u nc php -r '
		define("OC_CONSOLE", 1); require "lib/base.php";
		$db = \OCP\Server::get(\OCP\IDBConnection::class);
		$p = \OCP\Server::get(\OCP\IConfig::class)->getSystemValueString("dbtableprefix", "oc_");
		$sm = $db->getInner()->createSchemaManager();
		foreach ($sm->listTableNames() as $t) {
			if (!str_starts_with($t, $p . "ms_")) continue;
			foreach ($sm->listTableColumns($t) as $c) { echo $t, ".", $c->getName(), "\n"; }
		}')
}
bruteforce_zeilen() {
	(cd "$NCP" && sudo -u nc php -r '
		define("OC_CONSOLE", 1); require "lib/base.php";
		$db = \OCP\Server::get(\OCP\IDBConnection::class);
		$q = $db->getQueryBuilder(); $q->select($q->func()->count("*"))->from("bruteforce_attempts");
		echo (int)$q->executeQuery()->fetchOne();' 2>/dev/null || echo 0)
}

echo "== Meldestelle-Integration auf $INST ($BASIS)"
echo "-- 0 Kanal"
STAND=$(admin GET /api/admin)
pruefe "Verwaltung erreichbar (Admin)" gleich "$(status)" 200
TOKEN=$(printf '%s' "$STAND" | php -r '$j=json_decode(stream_get_contents(STDIN),true); foreach($j["kanaele"]??[] as $k){ if($k["status"]==="aktiv"){ echo basename(rtrim($k["adresse"],"/")); exit; } }')
KID=$(printf '%s' "$STAND" | php -r '$j=json_decode(stream_get_contents(STDIN),true); foreach($j["kanaele"]??[] as $k){ if($k["status"]==="aktiv"){ echo $k["id"]; exit; } }')
if [ -z "$TOKEN" ]; then
	KID=$(admin POST /api/admin/kanal '{"name":"Integration","profil":"de"}' | json id)
	pruefe "Kanal angelegt" gleich "$(status)" 200
	STAND=$(admin GET /api/admin)
	TOKEN=$(printf '%s' "$STAND" | php -r '$j=json_decode(stream_get_contents(STDIN),true); foreach($j["kanaele"]??[] as $k){ if($k["status"]==="aktiv"){ echo basename(rtrim($k["adresse"],"/")); exit; } }')
fi
[ -n "$TOKEN" ] || fehler "kein aktiver Kanal"
M="$BASIS/index.php/apps/meldestelle/m/$TOKEN"

echo "-- 1 Kopfzeilen der Meldeseite"
curl -s -D "$TMP/kopf" -o "$TMP/formular.html" -c "$TMP/kekse" -b "$TMP/kekse" "$M/melden"
kopf() { grep -i "^$1:" "$TMP/kopf" | head -1 | cut -d' ' -f2- | tr -d '\r'; }
pruefe "200" test "$(head -1 "$TMP/kopf" | grep -c ' 200')" = 1
pruefe "Referrer-Policy no-referrer" gleich "$(kopf Referrer-Policy)" no-referrer
pruefe "X-Robots-Tag noindex" test "$(kopf X-Robots-Tag | grep -c noindex)" = 1
pruefe "Cache-Control no-store" test "$(kopf Cache-Control | grep -c no-store)" = 1
pruefe "X-Frame-Options DENY" test "$(grep -ic '^X-Frame-Options: DENY' "$TMP/kopf")" -ge 1
pruefe "CSP ohne fremde Quellen (kein http: außer self)" test "$(kopf Content-Security-Policy | grep -oE 'https?://[^ ;]+' | grep -vc "$HOST")" = 0
pruefe "Permissions-Policy sperrt Kamera/Mikrofon/Ort" test "$(kopf Permissions-Policy | grep -c 'geolocation=()')" = 1
pruefe "kein externes Skript/Stil/Font im HTML" test "$(grep -oE '(src=|<link[^>]*href=)"https?://[^"]+' "$TMP/formular.html" | grep -vc "$HOST")" = 0
echo "  info  Set-Cookie auf der Meldeseite: $(grep -ic '^set-cookie' "$TMP/kopf") (Nextcloud-Sitzung, siehe STAND-A)"

echo "-- 2 Meldung ohne JavaScript"
MARKE=$(grep -o 'name="marke" value="[^"]*"' "$TMP/formular.html" | head -1 | sed 's/.*value="//; s/"$//')
pruefe "Formularmarke vorhanden" test -n "$MARKE"
GEHEIM="INTEG-$(head -c 9 /dev/urandom | od -An -tx1 | tr -d ' \n')"
LOGZEILEN=$(wc -l < "$NCLOG")
BF_VORHER=$(bruteforce_zeilen)
curl -s -o "$TMP/zuschnell.html" -w '%{http_code}' -H "Origin: $BASIS" -b "$TMP/kekse" \
	--form-string "marke=$MARKE" --form-string "beschreibung=$GEHEIM zu schnell" "$M/melden" > "$TMP/s0"
pruefe "zu schnell gesendet → abgelehnt (400)" gleich "$(cat "$TMP/s0")" 400
sleep 4
curl -s -o "$TMP/fremd.html" -w '%{http_code}' -H "Origin: https://fremd.example" -b "$TMP/kekse" \
	--form-string "marke=$MARKE" --form-string "beschreibung=$GEHEIM fremd" "$M/melden" > "$TMP/s1"
pruefe "fremde Herkunft → neutral abgelehnt" test "$(cat "$TMP/s1")" != 200
curl -s -o "$TMP/danke.html" -w '%{http_code}' -H "Origin: $BASIS" -b "$TMP/kekse" \
	--form-string "marke=$MARKE" --form-string "website=" --form-string "beschreibung=$GEHEIM Beschreibung" \
	--form-string "wann_wo=$GEHEIM Ort" --form-string "beteiligte=$GEHEIM Person" --form-string "anonym=1" "$M/melden" > "$TMP/s2"
pruefe "Meldung angenommen (200)" gleich "$(cat "$TMP/s2")" 200
NUMMER=$(grep -o 'data-feld="nummer">[^<]*' "$TMP/danke.html" | head -1 | cut -d'>' -f2)
CODE=$(grep -o 'data-feld="code">[^<]*' "$TMP/danke.html" | head -1 | cut -d'>' -f2)
pruefe "Fallnummer MS-XXXX-XXXX" test "$(printf '%s' "$NUMMER" | grep -cE '^MS-[0-9A-Z]{4}-[0-9A-Z]{4}$')" = 1
pruefe "Code angezeigt" test "${#CODE}" -ge 24

echo "-- 3 kein Klartext, keine IP"
appdump > "$TMP/dump.txt"
pruefe "Tabellen der App gelesen" test -s "$TMP/dump.txt"
pruefe "Klartext der Meldung nicht in der Datenbank" gleich "$(grep -c "$GEHEIM" "$TMP/dump.txt")" 0
pruefe "Klartext nicht in Datenbankdateien (sqlite)" gleich "$(cat "$DATEN"/*.db* 2>/dev/null | grep -ac "$GEHEIM")" 0
pruefe "Klartext nicht im Datenordner der App" gleich "$(grep -rlaF "$GEHEIM" "$DATEN"/appdata_*/meldestelle 2>/dev/null | wc -l)" 0
pruefe "Code nicht in der Datenbank" gleich "$(grep -c "$(printf '%s' "$CODE" | tr -d ' -')" "$TMP/dump.txt")" 0
pruefe "keine IP-Adresse in den Tabellen der App" gleich "$(grep -cE '127\.0\.0\.1|::1|\b([0-9]{1,3}\.){3}[0-9]{1,3}\b' "$TMP/dump.txt")" 0
spalten > "$TMP/spalten.txt"
pruefe "keine Spalte für IP, Browser oder Herkunft" gleich "$(grep -ciE '\.(ip|ip_?adr|remote|addr|address|user_?agent|agent|referer|referrer)' "$TMP/spalten.txt")" 0
pruefe "keine neue Zeile im Nextcloud-Log mit Fall, Kanal oder Text" gleich "$(tail -n +"$((LOGZEILEN + 1))" "$NCLOG" | grep -cE "$NUMMER|$TOKEN|$GEHEIM|meldestelle")" 0
pruefe "Nextcloud-Drossel (bruteforce_attempts) nicht benutzt" gleich "$(bruteforce_zeilen)" "$BF_VORHER"

echo "-- 4 Postfach mit Code"
curl -s -o /dev/null -c "$TMP/kekse2" "$M/postfach"
curl -s -o "$TMP/ansicht.html" -w '%{http_code}' -H "Origin: $BASIS" -b "$TMP/kekse2" \
	--form-string "nummer=$NUMMER" --form-string "code=$CODE" "$M/postfach" > "$TMP/s3"
pruefe "Anmeldung mit Code (200)" gleich "$(cat "$TMP/s3")" 200
pruefe "Postfach zeigt Fallnummer und Status (Meldungstext nur mit Fallschlüssel)" test "$(grep -c "$NUMMER" "$TMP/ansicht.html")" -ge 1
FALSCH=$(printf 'X%.0s' $(seq 1 24))
curl -s -o "$TMP/falsch1.html" -w '%{http_code}' -H "Origin: $BASIS" --form-string "nummer=$NUMMER" --form-string "code=$FALSCH" "$M/postfach" > "$TMP/s4"
curl -s -o "$TMP/falsch2.html" -w '%{http_code}' -H "Origin: $BASIS" --form-string "nummer=MS-ZZZZ-ZZZZ" --form-string "code=$FALSCH" "$M/postfach" > "$TMP/s5"
pruefe "falscher Code → 403" gleich "$(cat "$TMP/s4")" 403
pruefe "unbekannte Nummer → gleiche Antwort wie falscher Code" gleich "$(sed 's/value="[^"]*"//g' "$TMP/falsch1.html" | md5sum)" "$(sed 's/value="[^"]*"//g' "$TMP/falsch2.html" | md5sum)"

echo "-- 5 Keine Sperre je Fall nach Fehlversuchen (zweite Testmeldung, Prüfung 6 Nr. 128)"
curl -s -o "$TMP/f2.html" -c "$TMP/kekse3" "$M/melden"
MARKE2=$(grep -o 'name="marke" value="[^"]*"' "$TMP/f2.html" | head -1 | sed 's/.*value="//; s/"$//')
sleep 4
# mit Anhang über den echten Dateispeicher (Prüfrunde 21.12.2026: Nextcloud schließt den Stream, jede Meldung mit Anhang scheiterte)
printf 'Beleg %s\n' "$GEHEIM" > "$TMP/beleg.txt"
curl -s -o "$TMP/danke2.html" -H "Origin: $BASIS" -b "$TMP/kekse3" --form-string "marke=$MARKE2" --form-string "beschreibung=$GEHEIM zweite" -F "anhang[]=@$TMP/beleg.txt;type=text/plain" "$M/melden"
NUMMER2=$(grep -o 'data-feld="nummer">[^<]*' "$TMP/danke2.html" | head -1 | cut -d'>' -f2)
pruefe "Meldung mit Anhang angenommen" test -n "$NUMMER2"
CODE2=$(grep -o 'data-feld="code">[^<]*' "$TMP/danke2.html" | head -1 | cut -d'>' -f2)
for i in $(seq 1 10); do curl -s -o /dev/null -H "Origin: $BASIS" --form-string "nummer=$NUMMER2" --form-string "code=$FALSCH" "$M/postfach"; done
curl -s -o "$TMP/nach-fehlern.html" -w '%{http_code}' -H "Origin: $BASIS" --form-string "nummer=$NUMMER2" --form-string "code=$CODE2" "$M/postfach" > "$TMP/s6"
pruefe "nach 10 Fehlversuchen anderer gilt der richtige Code weiter (200)" gleich "$(cat "$TMP/s6")" 200
pruefe "… und öffnet das Postfach dieses Falls" test "$(grep -c "$NUMMER2" "$TMP/nach-fehlern.html")" -ge 1

echo "-- 6 Bearbeiter-API: Anmeldung, CSRF, Plus"
pruefe "ohne Anmeldung → 401" gleich "$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "$APP_URL/api/faelle")" 401
printf 'user = "admin:%s"\n' "$ADMIN_PW" > "$TMP/auth"; chmod 600 "$TMP/auth"
CSRF=$(curl -s -K "$TMP/auth" -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' --data '{"status":"in_pruefung"}' "$APP_URL/api/faelle/1/status")
rm -f "$TMP/auth"
pruefe "POST ohne CSRF-Merkmal → 412" gleich "$CSRF" 412
admin GET "/api/kanal/$KID/bericht" > "$TMP/plus.json"
pruefe "Plus-Route ohne Plus → 403" gleich "$(status)" 403
pruefe "… mit {fehler: plus_noetig, funktion: berichte}" gleich "$(json fehler < "$TMP/plus.json")/$(json funktion < "$TMP/plus.json")" plus_noetig/berichte
admin GET /api/faelle > "$TMP/liste.json"
pruefe "Admin ohne Rolle sieht keine Fälle" gleich "$(php -r 'echo count(json_decode(stream_get_contents(STDIN),true) ?: []);' < "$TMP/liste.json")" 0
CHECK=$(occ "$INST" meldestelle:check 2>&1)
echo "$CHECK" | sed 's/^/  info  /' | head -12

echo "== meldestelle-integration auf $INST: $OK ok, $FEHL Fehler"
[ "$FEHL" = 0 ]
