<?php
/**
 * AAJII Office OS — one-click updates from GitHub, plus safety backups.
 * Data never lives in the plugin files: it is in the database table wp_aajii_docs,
 * so replacing the plugin files never touches staff, leads, notes or any entry.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'AAJII_OS_BASENAME', 'aajii-office-os/aajii-office-os.php' );

function aajii_os_upd_repo()  { return trim( (string) get_option( 'aajii_os_upd_repo', '' ), " /\t\n" ); }
function aajii_os_upd_token() { return trim( (string) get_option( 'aajii_os_upd_token', '' ) ); }

/** Latest release on GitHub: array( version, package, notes, url ) or null. Cached 6 hours. */
function aajii_os_upd_latest( $force = false ) {
	$repo = aajii_os_upd_repo();
	if ( ! preg_match( '#^[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+$#', $repo ) ) { return null; }
	$cached = get_transient( 'aajii_os_upd_latest' );
	if ( ! $force && is_array( $cached ) && ( $cached['repo'] ?? '' ) === $repo ) { return $cached; }
	$args = array( 'timeout' => 15, 'headers' => array( 'Accept' => 'application/vnd.github+json', 'User-Agent' => 'AAJII-Office-OS' ) );
	if ( aajii_os_upd_token() ) { $args['headers']['Authorization'] = 'Bearer ' . aajii_os_upd_token(); }
	$res = wp_remote_get( 'https://api.github.com/repos/' . $repo . '/releases/latest', $args );
	if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
		set_transient( 'aajii_os_upd_error', is_wp_error( $res ) ? $res->get_error_message() : 'GitHub answered ' . wp_remote_retrieve_response_code( $res ), HOUR_IN_SECONDS );
		return null;
	}
	delete_transient( 'aajii_os_upd_error' );
	$rel = json_decode( wp_remote_retrieve_body( $res ), true );
	$ver = ltrim( (string) ( $rel['tag_name'] ?? '' ), 'vV' );
	if ( ! $ver ) { return null; }
	$pkg = '';
	foreach ( (array) ( $rel['assets'] ?? array() ) as $a ) {
		if ( preg_match( '/\.zip$/i', $a['name'] ?? '' ) ) {
			// Private repo: download through the API (needs the token); public: direct link.
			$pkg = aajii_os_upd_token() ? ( $a['url'] ?? '' ) : ( $a['browser_download_url'] ?? '' );
			break;
		}
	}
	if ( ! $pkg ) { $pkg = (string) ( $rel['zipball_url'] ?? '' ); }
	$out = array( 'repo' => $repo, 'version' => $ver, 'package' => $pkg, 'notes' => (string) ( $rel['body'] ?? '' ), 'url' => (string) ( $rel['html_url'] ?? '' ), 'checked' => time() );
	set_transient( 'aajii_os_upd_latest', $out, 6 * HOUR_IN_SECONDS );
	return $out;
}

// Tell WordPress an update exists → "Update now" link + auto-updates work.
add_filter( 'pre_set_site_transient_update_plugins', function ( $t ) {
	if ( ! is_object( $t ) ) { return $t; }
	$l = aajii_os_upd_latest();
	if ( $l && version_compare( $l['version'], AAJII_OS_VER, '>' ) && $l['package'] ) {
		$t->response[ AAJII_OS_BASENAME ] = (object) array(
			'slug' => 'aajii-office-os', 'plugin' => AAJII_OS_BASENAME, 'new_version' => $l['version'],
			'package' => $l['package'], 'url' => $l['url'], 'tested' => get_bloginfo( 'version' ), 'icons' => array(),
		);
	} else {
		unset( $t->response[ AAJII_OS_BASENAME ] );
		$t->no_update[ AAJII_OS_BASENAME ] = (object) array( 'slug' => 'aajii-office-os', 'plugin' => AAJII_OS_BASENAME, 'new_version' => AAJII_OS_VER, 'package' => '', 'url' => '' );
	}
	return $t;
} );

// "View details" popup.
add_filter( 'plugins_api', function ( $res, $action, $args ) {
	if ( 'plugin_information' !== $action || ( $args->slug ?? '' ) !== 'aajii-office-os' ) { return $res; }
	$l = aajii_os_upd_latest();
	return (object) array(
		'name' => 'AAJII Office OS', 'slug' => 'aajii-office-os', 'version' => $l ? $l['version'] : AAJII_OS_VER,
		'author' => 'AAJII Luxury Interior', 'sections' => array( 'changelog' => $l ? nl2br( esc_html( $l['notes'] ) ) : 'No release information.' ),
	);
}, 10, 3 );

// Private repos: send the token when WordPress downloads from GitHub.
add_filter( 'http_request_args', function ( $args, $url ) {
	$tok = aajii_os_upd_token();
	if ( $tok && 0 === strpos( $url, 'https://api.github.com/repos/' . aajii_os_upd_repo() . '/' ) ) {
		$args['headers'] = array_merge( (array) ( $args['headers'] ?? array() ), array( 'Authorization' => 'Bearer ' . $tok, 'User-Agent' => 'AAJII-Office-OS' ) );
		if ( false !== strpos( $url, '/releases/assets/' ) ) { $args['headers']['Accept'] = 'application/octet-stream'; }
	}
	return $args;
}, 10, 2 );

// GitHub "source code" zips unpack into owner-repo-sha/ — rename to aajii-office-os/.
add_filter( 'upgrader_source_selection', function ( $source, $remote, $upgrader, $extra = array() ) {
	if ( ( $extra['plugin'] ?? '' ) !== AAJII_OS_BASENAME ) { return $source; }
	global $wp_filesystem;
	$want = trailingslashit( $remote ) . 'aajii-office-os/';
	if ( untrailingslashit( $source ) === untrailingslashit( $want ) ) { return $source; }
	// the plugin may sit one level deeper inside the repo
	if ( $wp_filesystem->exists( trailingslashit( $source ) . 'aajii-office-os/aajii-office-os.php' ) ) { $source = trailingslashit( $source ) . 'aajii-office-os/'; }
	if ( ! $wp_filesystem->exists( trailingslashit( $source ) . 'aajii-office-os.php' ) ) { return new WP_Error( 'aajii_os_bad_zip', 'This update does not contain aajii-office-os.php' ); }
	return $wp_filesystem->move( untrailingslashit( $source ), untrailingslashit( $want ), true ) ? $want : new WP_Error( 'aajii_os_move', 'Could not prepare the update folder' );
}, 10, 4 );

// Safety copy of all data before any update of this plugin (kept in uploads, last 10).
function aajii_os_backup_to_disk( $why = 'manual' ) {
	global $wpdb;
	$up  = wp_upload_dir();
	$dir = trailingslashit( $up['basedir'] ) . 'aajii-os-backups';
	if ( ! wp_mkdir_p( $dir ) ) { return false; }
	if ( ! file_exists( $dir . '/.htaccess' ) ) { file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); file_put_contents( $dir . '/index.php', '<?php // silence' ); }
	$rows = $wpdb->get_results( 'SELECT col, id, data FROM ' . aajii_os_table() . ' WHERE deleted=0', ARRAY_A );
	$out  = array();
	foreach ( (array) $rows as $r ) { $out[ $r['col'] ][ $r['id'] ] = json_decode( $r['data'] ); }
	$file = $dir . '/backup-' . gmdate( 'Ymd-His' ) . '-' . $why . '-' . wp_generate_password( 8, false ) . '.json';
	file_put_contents( $file, wp_json_encode( $out ) );
	$all = glob( $dir . '/backup-*.json' );
	if ( $all && count( $all ) > 10 ) { sort( $all ); foreach ( array_slice( $all, 0, count( $all ) - 10 ) as $old ) { @unlink( $old ); } } // phpcs:ignore
	return $file;
}
add_filter( 'upgrader_pre_install', function ( $ok, $extra ) {
	$ours = ( $extra['plugin'] ?? '' ) === AAJII_OS_BASENAME;
	$upload = ( $extra['type'] ?? '' ) === 'plugin' && ( $extra['action'] ?? '' ) === 'install';
	if ( $ours || $upload ) { aajii_os_backup_to_disk( 'before-update' ); }
	return $ok;
}, 10, 2 );
// Also when a zip is uploaded with "Replace current with uploaded".
add_action( 'upgrader_process_complete', function () { delete_transient( 'aajii_os_upd_latest' ); } );

// Database changes for new versions run by themselves, adding only — never deleting.
add_action( 'init', function () {
	if ( get_option( 'aajii_os_version' ) !== AAJII_OS_VER ) { aajii_os_install(); }
}, 20 );
