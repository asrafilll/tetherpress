#!/usr/bin/env bash
# Seeds a local wp-env site with realistic TetherPress data for screenshots.
# Needs: wp-env running with bin/demo/tetherpress-demo.php mapped as an mu-plugin.
# Usage: TP_URL=http://localhost:8894 bin/demo/seed.sh
set -euo pipefail
cd "$(dirname "$0")/../.."
WP="npx -y @wordpress/env@10 run cli --"
URL=${TP_URL:-http://localhost:8894}
q() { $WP wp "$@" 2>/dev/null | tr -d '\r'; }

q option update blogname "Kopi Senja Roastery" >/dev/null
q option update blogdescription "Kopi lokal, sangrai tiap Senin" >/dev/null
q option update timezone_string "Asia/Jakarta" >/dev/null
q option update time_format "H:i" >/dev/null
q user update admin --display_name="Dewi Lestari" --first_name=Dewi --last_name=Lestari >/dev/null
for u in "bagas:Bagas Pratama Wicaksono Adiningrat:editor" "sari:Sari Utami:editor" "rina:Rina Wulandari:editor"; do
	IFS=: read -r login name role <<< "$u"
	q user get "$login" >/dev/null 2>&1 || q user create "$login" "$login@example.com" --role="$role" --display_name="$name" --user_pass=password >/dev/null
done

# Big counts: about 1,270 older changes spread over the last 90 days.
q eval '
global $wpdb;
$table = $wpdb->prefix . "tetherpress_changes";
$posts = array();
$names = array( "Sejarah Kopi Senja", "Profil Petani Kopi Gayo", "Panduan Grind Size", "Kenapa Kopi Kami Disangrai Tiap Senin", "Resep Es Kopi Susu Gula Aren", "Lowongan Barista", "Jam Buka Saat Lebaran", "Cara Memesan Grosir" );
foreach ( $names as $n => $title ) {
	$date    = gmdate( "Y-m-d H:i:s", time() - 120 * DAY_IN_SECONDS + $n * 3600 );
	$posts[] = wp_insert_post( array( "post_title" => $title, "post_content" => "<p>" . $title . ".</p>", "post_status" => "publish", "post_date_gmt" => $date, "post_date" => get_date_from_gmt( $date ) ) );
}
$users = array( 1, 2, 3, 4 );
for ( $i = 0; $i < 1270; $i++ ) {
	$id = $posts[ $i % count( $posts ) ];
	$p   = get_post( $id );
	$now = \TetherPress\JournalTypes::post_current( (string) $id );
	$wpdb->insert( $table, array(
		"change_set"   => wp_generate_uuid4(),
		"ability"      => "tetherpress/update-post",
		"user_id"      => $users[ $i % 4 ],
		"object_type"  => "post",
		"object_id"    => $id,
		"object_key"   => "",
		"client"       => array( "Claude", "Bagas laptop — Cursor + Claude Code (kantor)", "ChatGPT", "Gemini" )[ $i % 4 ],
		"label"        => "Post “" . $p->post_title . "”",
		"existed"      => 1,
		"before_value" => "b64:" . base64_encode( serialize( array_merge( $now, array( "post_content" => $now["post_content"] . " (older draft)" ) ) ) ),
		"after_value"  => "b64:" . base64_encode( serialize( $now ) ),
		"created_at"   => gmdate( "Y-m-d H:i:s", time() - DAY_IN_SECONDS * 3 - $i * 6000 ),
	) );
}' >/dev/null

ABOUT=$(q post create --post_type=page --post_status=publish --post_title="About" --post_content='<!-- wp:paragraph --><p>Kopi Senja is a small roastery in Bandung. We roast every monday and ship accross Indonesia.</p><!-- /wp:paragraph -->' --porcelain)
MENU=$(q post create --post_type=page --post_status=publish --post_title="Menu & Harga" --post_content='<!-- wp:paragraph --><p>Espresso 25k. Cappuccino 32k. Kopi susu gula aren 28k. See our beans at /shop-old/.</p><!-- /wp:paragraph -->' --porcelain)

# Keys named "TetherPress: <app>" are the ones Connected apps lists.
key() { q user application-password create "$1" "TetherPress: $2" --porcelain | tail -1; }
DEWI=$(key admin "Claude")
BAGAS=$(key bagas "Bagas laptop — Cursor + Claude Code (kantor)")
SARI=$(key sari "ChatGPT")
RINA=$(key rina "Gemini")

call() { TP_URL=$URL TP_USER=$1 TP_PASS=$2 node bin/demo/mcp.mjs "$3" "$4"; }
cid() { sed -n 's/.*"change_id":"\([0-9a-f-]*\)".*/\1/p'; }

# Older activity (moved to yesterday below).
call sari "$SARI" tetherpress-create-post '{"post_type":"page","title":"Kebijakan Pengiriman","status":"publish","content":"<p>Kami kirim ke seluruh Indonesia setiap Selasa dan Jumat.</p>"}' >/dev/null
PROMO=$(call bagas "$BAGAS" tetherpress-create-post '{"title":"Promo Akhir Tahun","status":"draft","content":"<p>Diskon 20% untuk semua biji kopi.</p>"}' | cid)
call bagas "$BAGAS" tetherpress-undo "{\"change_id\":\"$PROMO\"}" >/dev/null
call rina "$RINA" tetherpress-create-post '{"title":"Cara Menyimpan Biji Kopi Agar Tetap Segar","status":"draft","content":"<p>Simpan di wadah kedap udara.</p>"}' >/dev/null
q db query "UPDATE wp_tetherpress_changes SET created_at = DATE_SUB(created_at, INTERVAL 1 DAY), undone_at = IF(undone_at IS NULL, NULL, DATE_SUB(undone_at, INTERVAL 1 DAY)); UPDATE wp_tetherpress_audit SET created_at = DATE_SUB(created_at, INTERVAL 1 DAY)" >/dev/null

# Today.
call admin "$DEWI" tetherpress-update-post "{\"id\":$MENU,\"content\":\"<!-- wp:paragraph --><p>Espresso 25k. Cappuccino 32k. Kopi susu gula aren 28k. See our beans at /shop/.</p><!-- /wp:paragraph -->\"}" >/dev/null
call admin "$DEWI" mcp-adapter-execute-ability '{"ability_name":"woocommerce/update-product","parameters":{"id":0,"price":"85rb"}}' >/dev/null || true
call admin "$DEWI" mcp-adapter-execute-ability '{"ability_name":"wp-rocket/clear-cache","parameters":{}}' >/dev/null
call admin "$DEWI" mcp-adapter-execute-ability '{"ability_name":"wordpress/update-tagline","parameters":{"tagline":"Kopi sangrai segar dari Bandung"}}' >/dev/null
call sari "$SARI" tetherpress-create-post '{"title":"10 Cara Menyeduh Kopi Manual di Rumah untuk Pemula yang Baru Belajar Seduh","status":"draft","content":"<p>Mulai dari V60, French press, sampai AeroPress.</p>"}' >/dev/null
call admin "$DEWI" tetherpress-update-post "{\"id\":$ABOUT,\"title\":\"About us\",\"content\":\"<!-- wp:paragraph --><p>Kopi Senja is a small roastery in Bandung. We roast every Monday and ship across Indonesia, from Aceh to Papua.</p><!-- /wp:paragraph -->\"}" >/dev/null

# A person edits "Menu & Harga" after Claude did: undo would remove their edit.
sleep 7
q post update "$MENU" --user=bagas --post_content='<!-- wp:paragraph --><p>Espresso 25k. Cappuccino 32k. Kopi susu gula aren 30k. See our beans at /shop/.</p><!-- /wp:paragraph -->' >/dev/null
BAGAS_ID=$(q user get bagas --field=ID)
q post meta update "$MENU" _edit_last "$BAGAS_ID" >/dev/null

# Gemini has not been used for 41 days.
RINA_ID=$(q user get rina --field=ID)
q eval "\$k = WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS; \$list = get_user_meta( $RINA_ID, \$k, true ); foreach ( \$list as &\$p ) { \$p['last_used'] = time() - 41 * DAY_IN_SECONDS; } update_user_meta( $RINA_ID, \$k, \$list );" >/dev/null
echo "Seeded. Pages: About=$ABOUT Menu=$MENU"

q user get tamu >/dev/null 2>&1 || q user create tamu tamu@example.com --role=contributor --display_name="Tamu" --user_pass=password >/dev/null
echo "Added older changes and a contributor with no changes (tamu / password)."
