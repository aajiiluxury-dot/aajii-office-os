<?php
/**
 * Plugin Name: AAJII Office OS
 * Description: Team office system for AAJII Luxury Interior and GHARBANOW — leads, projects, tasks, dispatch challans (MDC/HDC/FDC), stock, accounts, attendance, reports. Opens at yoursite.com/office for logged-in staff.
 * Version: 2.4.7
 * Author: AAJII Luxury Interior
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'AAJII_OS_VER', '2.4.7' );
define( 'AAJII_OS_DIR', plugin_dir_path( __FILE__ ) );
define( 'AAJII_OS_SLUG', 'office' );
require_once AAJII_OS_DIR . 'updater.php';
require_once AAJII_OS_DIR . 'join.php';
require_once AAJII_OS_DIR . 'ads.php';

/* ------------------------------------------------------------------ */
/*  Storage: one table of JSON documents (collection + id)             */
/* ------------------------------------------------------------------ */
function aajii_os_table() { global $wpdb; return $wpdb->prefix . 'aajii_docs'; }
function aajii_os_ms() { return (int) round( microtime( true ) * 1000 ); }

function aajii_os_install() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$t  = aajii_os_table();
	$cs = $wpdb->get_charset_collate();
	dbDelta( "CREATE TABLE $t (
  col varchar(64) NOT NULL,
  id varchar(64) NOT NULL,
  data longtext NULL,
  updated bigint(20) NOT NULL DEFAULT 0,
  deleted tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (col,id),
  KEY updated (updated)
) $cs;" );

	add_role( 'aajii_staff', 'Office Staff', array( 'read' => true, 'aajii_office' => true ) );
	add_role( 'aajii_pending', 'Office Staff (waiting for approval)', array() );
	$admin = get_role( 'administrator' );
	if ( $admin ) { $admin->add_cap( 'aajii_office' ); }

	aajii_os_rewrite();
	flush_rewrite_rules();

	if ( ! (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t" ) ) { aajii_os_seed(); }
	aajii_os_schedule();
	update_option( 'aajii_os_version', AAJII_OS_VER );
}
register_activation_hook( __FILE__, 'aajii_os_install' );

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'aajii_os_daily_report' ); wp_clear_scheduled_hook( 'aajii_os_ads_fetch' );
	flush_rewrite_rules();
} );

function aajii_os_seed() {
	$file = AAJII_OS_DIR . 'seed/seed.json';
	if ( ! file_exists( $file ) ) { return; }
	$seed = json_decode( file_get_contents( $file ), true );
	if ( ! is_array( $seed ) ) { return; }
	foreach ( $seed as $col => $docs ) {
		foreach ( $docs as $id => $data ) { aajii_os_put( $col, $id, $data ); }
	}
}

function aajii_os_get( $col, $id ) {
	global $wpdb;
	$row = $wpdb->get_var( $wpdb->prepare( 'SELECT data FROM ' . aajii_os_table() . ' WHERE col=%s AND id=%s AND deleted=0', $col, $id ) );
	return $row ? json_decode( $row, true ) : null;
}
function aajii_os_all( $col ) {
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, data FROM ' . aajii_os_table() . ' WHERE col=%s AND deleted=0', $col ), ARRAY_A );
	$out  = array();
	foreach ( (array) $rows as $r ) { $d = json_decode( $r['data'], true ); if ( is_array( $d ) ) { $d['id'] = $r['id']; $out[] = $d; } }
	return $out;
}
function aajii_os_put( $col, $id, $data ) {
	global $wpdb;
	$wpdb->replace( aajii_os_table(), array(
		'col' => $col, 'id' => $id, 'data' => wp_json_encode( (object) $data ), 'updated' => aajii_os_ms(), 'deleted' => 0,
	), array( '%s', '%s', '%s', '%d', '%d' ) );
}
function aajii_os_remove( $col, $id ) {
	global $wpdb;
	$wpdb->replace( aajii_os_table(), array( 'col' => $col, 'id' => $id, 'data' => null, 'updated' => aajii_os_ms(), 'deleted' => 1 ), array( '%s', '%s', '%s', '%d', '%d' ) );
}

/* ------------------------------------------------------------------ */
/*  Who is the user?                                                   */
/* ------------------------------------------------------------------ */
function aajii_os_staff_id( $uid = 0 ) {
	$uid = $uid ? $uid : get_current_user_id();
	$sid = get_user_meta( $uid, 'aajii_staff_id', true );
	if ( ! $sid && user_can( $uid, 'manage_options' ) ) {
		// First time the site admin opens the OS: link to the founder record.
		foreach ( aajii_os_all( 'staff' ) as $s ) {
			if ( ( $s['role'] ?? '' ) === 'founder' && empty( $s['wpUser'] ) ) {
				$sid = $s['id'];
				update_user_meta( $uid, 'aajii_staff_id', $sid );
				$doc = $s; unset( $doc['id'] ); $doc['wpUser'] = $uid; $doc['uid'] = 'wp' . $uid;
				aajii_os_put( 'staff', $sid, $doc );
				break;
			}
		}
	}
	return $sid ? $sid : '';
}
function aajii_os_staff_doc() { $sid = aajii_os_staff_id(); return $sid ? aajii_os_get( 'staff', $sid ) : null; }
function aajii_os_is_member() {
	if ( ! is_user_logged_in() || ! current_user_can( 'aajii_office' ) ) { return false; }
	if ( current_user_can( 'manage_options' ) ) { return true; }
	$s = aajii_os_staff_doc();
	return $s && ( ! isset( $s['active'] ) || false !== $s['active'] );
}
function aajii_os_is_founder() {
	if ( current_user_can( 'manage_options' ) ) { return true; }
	$s = aajii_os_staff_doc();
	return $s && ( $s['role'] ?? '' ) === 'founder' && ( $s['active'] ?? true ) !== false;
}

/* ------------------------------------------------------------------ */
/*  /office page                                                       */
/* ------------------------------------------------------------------ */
function aajii_os_rewrite() {
	add_rewrite_rule( '^' . AAJII_OS_SLUG . '/?$', 'index.php?aajii_office=1', 'top' );
}
add_action( 'init', 'aajii_os_rewrite' );
add_filter( 'query_vars', function ( $v ) { $v[] = 'aajii_office'; return $v; } );

add_action( 'template_redirect', function () {
	if ( ! get_query_var( 'aajii_office' ) ) { return; }
	nocache_headers();
	if ( isset( $_GET['file'] ) ) { aajii_os_serve_file( (string) wp_unslash( $_GET['file'] ) ); exit; } // phpcs:ignore WordPress.Security.NonceVerification
	if ( isset( $_GET['join'] ) ) { aajii_os_join_page( sanitize_text_field( wp_unslash( $_GET['join'] ) ) ); exit; } // phpcs:ignore WordPress.Security.NonceVerification
	if ( ! is_user_logged_in() ) { wp_safe_redirect( wp_login_url( home_url( '/' . AAJII_OS_SLUG . '/' ) ) ); exit; }
	if ( ! current_user_can( 'aajii_office' ) ) { wp_die( 'Your account does not have access to the Office OS. Ask the founder.', 'Office OS', array( 'response' => 403 ) ); }

	$html = file_get_contents( AAJII_OS_DIR . 'app/index.html' );
	$cfg  = array(
		'rest'    => esc_url_raw( rest_url( 'aajii/v1/' ) ),
		'nonce'   => wp_create_nonce( 'wp_rest' ),
		'logout'  => wp_logout_url( home_url( '/' . AAJII_OS_SLUG . '/' ) ),
		'admin'   => current_user_can( 'manage_options' ),
		'poll'    => 15000,
	);
	$inject = '<script>window.AAJII_WP=' . wp_json_encode( $cfg ) . ';</script>' . "\n<script>\n" . file_get_contents( AAJII_OS_DIR . 'app/wp-adapter.js' ) . "\n</script>\n";
	$marker = "<script>\nconst LOGO";
	$pos    = strpos( $html, $marker );
	$html   = false === $pos ? str_replace( '</body>', $inject . '</body>', $html ) : substr( $html, 0, $pos ) . $inject . substr( $html, $pos );
	header( 'Content-Type: text/html; charset=utf-8' );
	echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- full app document shipped with the plugin
	exit;
} );

// Staff go straight to the Office OS after login and never see wp-admin.
add_filter( 'login_redirect', function ( $to, $req, $user ) {
	if ( $user instanceof WP_User && in_array( 'aajii_staff', (array) $user->roles, true ) ) { return home_url( '/' . AAJII_OS_SLUG . '/' ); }
	return $to;
}, 10, 3 );
add_action( 'admin_init', function () {
	if ( wp_doing_ajax() ) { return; }
	$u = wp_get_current_user();
	if ( in_array( 'aajii_staff', (array) $u->roles, true ) && ! $u->has_cap( 'edit_posts' ) ) { wp_safe_redirect( home_url( '/' . AAJII_OS_SLUG . '/' ) ); exit; }
} );
add_filter( 'show_admin_bar', function ( $show ) {
	$u = wp_get_current_user();
	return in_array( 'aajii_staff', (array) $u->roles, true ) ? false : $show;
} );

/* ------------------------------------------------------------------ */
/*  REST API used by the app                                           */
/* ------------------------------------------------------------------ */
add_action( 'rest_api_init', function () {
	$member  = function () { return aajii_os_is_member(); };
	$founder = function () { return aajii_os_is_member() && ( aajii_os_is_founder() || aajii_os_is_os_admin() ); };
	$tadmin  = function () { return aajii_os_is_member() && aajii_os_is_team_admin(); };
	register_rest_route( 'aajii/v1', '/me', array( 'methods' => 'GET', 'permission_callback' => $member, 'callback' => 'aajii_os_rest_me' ) );
	register_rest_route( 'aajii/v1', '/sync', array( 'methods' => 'GET', 'permission_callback' => $member, 'callback' => 'aajii_os_rest_sync' ) );
	register_rest_route( 'aajii/v1', '/write', array( 'methods' => 'POST', 'permission_callback' => $member, 'callback' => 'aajii_os_rest_write' ) );
	register_rest_route( 'aajii/v1', '/user', array( 'methods' => 'POST', 'permission_callback' => $tadmin, 'callback' => 'aajii_os_rest_user' ) );
	register_rest_route( 'aajii/v1', '/leadsetup', array( 'methods' => 'GET', 'permission_callback' => $founder, 'callback' => function ( WP_REST_Request $r ) { return array( 'url' => add_query_arg( 'key', aajii_os_lead_key(), aajii_os_lead_url() ), 'script' => aajii_os_apps_script( strtoupper( (string) $r->get_param( 'brand' ) ) ) ); } ) );
	register_rest_route( 'aajii/v1', '/reset', array( 'methods' => 'POST', 'permission_callback' => $tadmin, 'callback' => 'aajii_os_rest_reset' ) );
	register_rest_route( 'aajii/v1', '/link', array( 'methods' => 'POST', 'permission_callback' => $tadmin, 'callback' => 'aajii_os_rest_link' ) );
	register_rest_route( 'aajii/v1', '/join', array( 'methods' => array( 'GET', 'POST' ), 'permission_callback' => '__return_true', 'callback' => 'aajii_os_rest_join' ) );
	register_rest_route( 'aajii/v1', '/joindecide', array( 'methods' => 'POST', 'permission_callback' => $tadmin, 'callback' => 'aajii_os_rest_joindecide' ) );
	register_rest_route( 'aajii/v1', '/joinlink', array( 'methods' => 'POST', 'permission_callback' => $tadmin, 'callback' => function ( WP_REST_Request $r ) { if ( $r->get_param( 'renew' ) ) { delete_option( 'aajii_os_join_code' ); } return array( 'url' => aajii_os_join_url() ); } ) );
	register_rest_route( 'aajii/v1', '/founderlogin', array( 'methods' => array( 'GET', 'POST' ), 'permission_callback' => function () { return aajii_os_is_member() && aajii_os_is_founder(); }, 'callback' => 'aajii_os_rest_founderlogin' ) );
	$member = function () { return aajii_os_is_member(); };
	register_rest_route( 'aajii/v1', '/upload', array( 'methods' => 'POST', 'permission_callback' => $member, 'callback' => 'aajii_os_rest_upload' ) );
	register_rest_route( 'aajii/v1', '/filedel', array( 'methods' => 'POST', 'permission_callback' => $member, 'callback' => 'aajii_os_rest_filedel' ) );
	register_rest_route( 'aajii/v1', '/password', array( 'methods' => 'POST', 'permission_callback' => function () { return is_user_logged_in(); }, 'callback' => 'aajii_os_rest_password' ) );
	// Incoming leads from Google Sheet (Meta / Google ads), Google Ads lead form webhook, website forms. Protected by a secret key.
	register_rest_route( 'aajii/v1', '/lead', array( 'methods' => array( 'POST', 'GET' ), 'permission_callback' => '__return_true', 'callback' => 'aajii_os_rest_lead' ) );
} );
add_filter( 'rest_post_dispatch', function ( $res, $server, $req ) {
	if ( 0 === strpos( $req->get_route(), '/aajii/v1' ) ) { $res->header( 'Cache-Control', 'no-store' ); }
	return $res;
}, 10, 3 );

/** Can the logged-in person see a section? Same rule as the app: Settings → Who sees what, else the default. */
function aajii_os_can_see( $section ) {
	if ( aajii_os_is_founder() || aajii_os_is_os_admin() ) { return true; }
	$staff = aajii_os_get( 'staff', (string) aajii_os_staff_id() );
	$role  = is_array( $staff ) ? ( $staff['role'] ?? '' ) : '';
	$set   = aajii_os_get( 'settings', 'main' );
	$map   = is_array( $set ) && isset( $set['navRoles'] ) && is_array( $set['navRoles'] ) ? $set['navRoles'] : array();
	$defaults = array( 'leads' => array( 'founder', 'sales', 'marketing' ), 'ads' => array( 'founder', 'marketing' ) );
	$allowed  = isset( $map[ $section ] ) && is_array( $map[ $section ] ) ? $map[ $section ] : ( $defaults[ $section ] ?? array() );
	return in_array( $role, $allowed, true );
}

/** OS admins run the system (Admin page: settings, staff, access, leads setup, GPS). Default: Indrajeet. Set in Admin or wp-admin → Settings → Office OS. */
function aajii_os_admin_ids() {
	$set = aajii_os_get( 'settings', 'main' );
	return is_array( $set ) && ! empty( $set['osAdmins'] ) && is_array( $set['osAdmins'] ) ? $set['osAdmins'] : array( 'indrajit' );
}
function aajii_os_is_os_admin() { return in_array( (string) aajii_os_staff_id(), aajii_os_admin_ids(), true ); }

/** Team admins manage members (approve joins, edit staff, reset passwords). Founder always; plus Settings → teamAdmins (default Indrajeet). */
function aajii_os_is_team_admin() {
	if ( aajii_os_is_founder() || aajii_os_is_os_admin() ) { return true; }
	$set    = aajii_os_get( 'settings', 'main' );
	$admins = is_array( $set ) && isset( $set['teamAdmins'] ) && is_array( $set['teamAdmins'] ) ? $set['teamAdmins'] : array( 'indrajit' );
	return in_array( (string) aajii_os_staff_id(), $admins, true );
}

function aajii_os_rest_me() {
	return array( 'staffId' => aajii_os_staff_id(), 'founder' => aajii_os_is_founder(), 'now' => aajii_os_ms() );
}

function aajii_os_rest_sync( WP_REST_Request $r ) {
	global $wpdb;
	$since = max( 0, (int) $r->get_param( 'since' ) );
	$now   = aajii_os_ms();
	$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT col, id, data, updated, deleted FROM ' . aajii_os_table() . ' WHERE updated > %d ORDER BY updated ASC', $since ), ARRAY_A );
	$docs  = array();
	$leads = aajii_os_can_see( 'leads' );
	$tadm  = aajii_os_is_team_admin();
	$adsok = aajii_os_can_see( 'ads' );
	foreach ( (array) $rows as $row ) {
		if ( 'joins' === $row['col'] && ! $tadm ) { continue; }
		if ( ( 'adspend' === $row['col'] || 'adsdata' === $row['col'] ) && ! $adsok ) { continue; }
		if ( 'leads' === $row['col'] && ! $leads ) { continue; } // leads only for the roles allowed in Settings → Who sees what
		$docs[] = array( 'c' => $row['col'], 'id' => $row['id'], 'u' => (int) $row['updated'], 'x' => (int) $row['deleted'], 'd' => $row['deleted'] ? null : json_decode( $row['data'] ) );
	}
	return array( 'now' => $now, 'docs' => $docs );
}

function aajii_os_valid_key( $s ) { return is_string( $s ) && preg_match( '/^[A-Za-z0-9_\-]{1,64}$/', $s ); }

function aajii_os_rest_write( WP_REST_Request $r ) {
	$ops     = (array) $r->get_param( 'ops' );
	$founder = aajii_os_is_founder() || aajii_os_is_os_admin(); // full write access: founder (owner) and OS admins
	$me      = aajii_os_staff_id();
	$locked  = array( 'staff', 'settings' );
	$done    = 0;
	foreach ( $ops as $op ) {
		$kind = $op['op'] ?? '';
		$col  = $op['c'] ?? '';
		$id   = $op['id'] ?? '';
		$data = isset( $op['data'] ) && is_array( $op['data'] ) ? $op['data'] : array();
		if ( ! aajii_os_valid_key( $col ) || ! aajii_os_valid_key( $id ) || ! in_array( $kind, array( 'set', 'update', 'delete' ), true ) ) {
			return new WP_Error( 'bad_op', 'Invalid write', array( 'status' => 400 ) );
		}
		if ( 'joins' === $col || 'adsdata' === $col ) { return new WP_Error( 'forbidden', 'This is filled automatically', array( 'status' => 403 ) ); }
		if ( 'adspend' === $col && ! aajii_os_can_see( 'ads' ) ) { return new WP_Error( 'forbidden', 'Only Marketing can update ad spend', array( 'status' => 403 ) ); }
		if ( 'staff' === $col && ! $founder && aajii_os_is_team_admin() ) {
			$cur = aajii_os_get( 'staff', $id );
			if ( ( is_array( $cur ) && ( $cur['role'] ?? '' ) === 'founder' ) || ( $data['role'] ?? '' ) === 'founder' || 'delete' === $kind ) { return new WP_Error( 'forbidden', 'Only the founder can change this', array( 'status' => 403 ) ); }
		} elseif ( in_array( $col, $locked, true ) && ! $founder ) {
			// A team member may change only their own message language.
			$own_lang = ( 'staff' === $col && 'update' === $kind && $id === $me && array_keys( $data ) === array( 'lang' ) );
			if ( ! $own_lang ) { return new WP_Error( 'forbidden', 'Only the founder can change this', array( 'status' => 403 ) ); }
		}
		if ( 'leads' === $col && ! aajii_os_can_see( 'leads' ) ) { return new WP_Error( 'forbidden', 'Leads are only for Sales and Marketing', array( 'status' => 403 ) ); }
		if ( 'leads' === $col && 'update' === $kind && array_key_exists( 'ownerId', $data ) && ! aajii_os_can_assign() ) {
			$cur = aajii_os_get( 'leads', $id );
			if ( ! is_array( $cur ) || (string) ( $cur['ownerId'] ?? '' ) !== (string) $data['ownerId'] ) { return new WP_Error( 'forbidden', 'Only Marketing can reassign leads', array( 'status' => 403 ) ); }
		}
		if ( 'delete' === $kind ) { aajii_os_remove( $col, $id ); }
		elseif ( 'set' === $kind ) { aajii_os_put( $col, $id, $data ); }
		else { $cur = aajii_os_get( $col, $id ); aajii_os_put( $col, $id, array_merge( is_array( $cur ) ? $cur : array(), $data ) ); }
		if ( 'staff' === $col && 'delete' !== $kind && ( isset( $data['email'] ) || isset( $data['wpUser'] ) || isset( $data['uid'] ) ) ) { $sd = aajii_os_get( 'staff', $id ); if ( is_array( $sd ) && ! empty( $sd['wpUser'] ) ) { aajii_os_sync_email( $sd['wpUser'], $sd['email'] ?? '' ); } }
		if ( 'leads' === $col && 'delete' !== $kind && isset( $data['temp'] ) && ( ( 'update' === $kind && empty( $data['ownerId'] ) ) || ( 'set' === $kind && ! aajii_os_can_assign() ) ) ) { aajii_os_route_hot( $id, aajii_os_get( 'leads', $id ) ); }
		$done++;
	}
	return array( 'ok' => $done, 'now' => aajii_os_ms() );
}

function aajii_os_phone10( $p ) { $d = preg_replace( '/\D/', '', (string) $p ); return substr( $d, -10 ); }

function aajii_os_rest_user( WP_REST_Request $r ) {
	$phone = aajii_os_phone10( $r->get_param( 'phone' ) );
	$pw    = (string) $r->get_param( 'password' );
	$name  = sanitize_text_field( (string) $r->get_param( 'name' ) );
	if ( strlen( $phone ) !== 10 ) { return new WP_Error( 'phone', 'Enter a 10-digit number', array( 'status' => 400 ) ); }
	if ( strlen( $pw ) < 6 ) { return new WP_Error( 'pw', 'Password must be at least 6 characters', array( 'status' => 400 ) ); }
	if ( username_exists( $phone ) ) { return new WP_Error( 'exists', 'A login with this number already exists', array( 'status' => 409 ) ); }
	$uid = wp_insert_user( array(
		'user_login' => $phone, 'user_pass' => $pw, 'display_name' => $name ? $name : $phone,
		'first_name' => $name, 'user_email' => $phone . '@staff.invalid', 'role' => 'aajii_staff',
	) );
	if ( is_wp_error( $uid ) ) { return $uid; }
	return array( 'uid' => 'wp' . $uid );
}

function aajii_os_rest_link( WP_REST_Request $r ) {
	$uid = (int) preg_replace( '/\D/', '', (string) $r->get_param( 'uid' ) );
	$sid = (string) $r->get_param( 'staffId' );
	if ( ! $uid || ! get_userdata( $uid ) || ! aajii_os_valid_key( $sid ) ) { return new WP_Error( 'bad', 'Invalid link', array( 'status' => 400 ) ); }
	update_user_meta( $uid, 'aajii_staff_id', $sid );
	$doc = aajii_os_get( 'staff', $sid );
	if ( $doc ) { $doc['wpUser'] = $uid; aajii_os_put( 'staff', $sid, $doc ); }
	return array( 'ok' => true );
}

/** Copy the staff email to their WordPress login so "Lost your password?" can email them a reset link. Never touches site admins. */
function aajii_os_sync_email( $uid, $email ) {
	$uid   = (int) $uid;
	$email = sanitize_email( (string) $email );
	if ( ! $uid || ! is_email( $email ) || user_can( $uid, 'manage_options' ) ) { return; }
	$u = get_userdata( $uid );
	if ( ! $u || 0 === strcasecmp( $u->user_email, $email ) ) { return; }
	$other = email_exists( $email );
	if ( $other && (int) $other !== $uid ) { return; }
	wp_update_user( array( 'ID' => $uid, 'user_email' => $email ) );
}

// Keep the WordPress username equal to the staff WhatsApp number.
function aajii_os_sync_login( $uid, $phone10 ) {
	global $wpdb;
	$u = get_userdata( $uid );
	if ( ! $u || strlen( $phone10 ) !== 10 || $u->user_login === $phone10 ) { return true; }
	if ( user_can( $uid, 'manage_options' ) ) { return true; } // never rename the site admin
	$other = username_exists( $phone10 );
	if ( $other && (int) $other !== (int) $uid ) { return new WP_Error( 'exists', 'Another login already uses ' . $phone10, array( 'status' => 409 ) ); }
	$wpdb->update( $wpdb->users, array( 'user_login' => $phone10, 'user_nicename' => $phone10 ), array( 'ID' => $uid ) );
	clean_user_cache( $uid );
	return true;
}
/** Founder's own Office OS login, separate from the website admin account. */
function aajii_os_rest_founderlogin( WP_REST_Request $r ) {
	$doc = null;
	foreach ( aajii_os_all( 'staff' ) as $st ) { if ( ( $st['role'] ?? '' ) === 'founder' && ( $st['active'] ?? true ) !== false ) { $doc = $st; break; } }
	if ( ! $doc ) { return new WP_Error( 'bad', 'No founder profile found', array( 'status' => 404 ) ); }
	$sid   = $doc['id'];
	$cur   = (int) ( $doc['wpUser'] ?? 0 );
	$sep   = $cur && get_userdata( $cur ) && ! user_can( $cur, 'manage_options' );
	$phone = aajii_os_phone10( $doc['phone'] ?? '' );
	if ( 'GET' === $r->get_method() ) { return array( 'separate' => $sep, 'phone' => $phone, 'email' => $doc['email'] ?? '' ); }
	$pw = (string) $r->get_param( 'password' );
	if ( strlen( $pw ) < 8 ) { return new WP_Error( 'pw', 'Use at least 8 characters for the founder password', array( 'status' => 400 ) ); }
	if ( strlen( $phone ) !== 10 ) { return new WP_Error( 'phone', 'Add your WhatsApp number to your founder profile first', array( 'status' => 400 ) ); }
	if ( $sep ) { wp_set_password( $pw, $cur ); return array( 'ok' => true, 'phone' => $phone, 'updated' => true ); }
	$login = username_exists( $phone ) ? 'founder_' . $phone : $phone;
	if ( username_exists( $login ) ) { return new WP_Error( 'exists', 'A login named ' . $login . ' already exists. Ask your developer to remove it first.', array( 'status' => 409 ) ); }
	$uid = wp_insert_user( array( 'user_login' => $login, 'user_pass' => $pw, 'display_name' => $doc['name'] ?? 'Founder', 'first_name' => $doc['name'] ?? '', 'user_email' => $login . '@staff.invalid', 'role' => 'aajii_staff' ) );
	if ( is_wp_error( $uid ) ) { return $uid; }
	update_user_meta( $uid, 'aajii_staff_id', $sid );
	$d = $doc; unset( $d['id'] ); $d['wpUser'] = (int) $uid; $d['uid'] = 'wp' . $uid; // the website admin keeps opening the OS as founder too (its own link stays)
	aajii_os_put( 'staff', $sid, $d );
	aajii_os_put( 'activity', wp_generate_password( 20, false ), array( 'at' => aajii_os_ms(), 'who' => $doc['name'] ?? 'Founder', 'whoId' => $sid, 'brand' => '', 'text' => 'Founder set up a separate Office OS login', 'kind' => 'ok' ) );
	return array( 'ok' => true, 'phone' => $phone );
}

function aajii_os_rest_reset( WP_REST_Request $r ) {
	$uid = (int) preg_replace( '/\D/', '', (string) $r->get_param( 'uid' ) );
	if ( ! $uid || ! get_userdata( $uid ) ) { return new WP_Error( 'bad', 'This person has no login yet', array( 'status' => 404 ) ); }
	if ( ! aajii_os_is_founder() && user_can( $uid, 'manage_options' ) ) { return new WP_Error( 'forbidden', 'Only the founder can change this login', array( 'status' => 403 ) ); }
	$tsd = aajii_os_get( 'staff', (string) get_user_meta( $uid, 'aajii_staff_id', true ) );
	if ( ! aajii_os_is_founder() && is_array( $tsd ) && ( $tsd['role'] ?? '' ) === 'founder' ) { return new WP_Error( 'forbidden', 'Only the founder can change the founder login', array( 'status' => 403 ) ); }
	$phone = aajii_os_phone10( $r->get_param( 'phone' ) );
	$res   = aajii_os_sync_login( $uid, $phone );
	if ( is_wp_error( $res ) ) { return $res; }
	$pw = (string) $r->get_param( 'password' );
	if ( '' !== $pw ) {
		if ( strlen( $pw ) < 6 ) { return new WP_Error( 'pw', 'Password must be at least 6 characters', array( 'status' => 400 ) ); }
		if ( $uid === get_current_user_id() ) { wp_set_password( $pw, $uid ); wp_set_auth_cookie( $uid, true ); }
		else { wp_set_password( $pw, $uid ); }
	}
	return array( 'ok' => true, 'username' => get_userdata( $uid )->user_login );
}

// People who used the join link can't log in until a team admin approves them.
add_filter( 'wp_authenticate_user', function ( $user ) {
	if ( $user instanceof WP_User && in_array( 'aajii_pending', (array) $user->roles, true ) ) {
		return new WP_Error( 'aajii_pending', '<strong>Waiting for approval.</strong> Your details were sent. You can log in once the office approves you.' );
	}
	return $user;
} );

// Staff can log in with the number saved in the Office OS even if their username is different.
add_filter( 'authenticate', function ( $user, $username, $password ) {
	if ( $user instanceof WP_User || '' === (string) $password ) { return $user; }
	$uname = trim( (string) $username );
	if ( false !== strpos( $uname, '@' ) ) { // email saved on the staff profile
		foreach ( aajii_os_all( 'staff' ) as $s ) {
			if ( ! empty( $s['email'] ) && 0 === strcasecmp( trim( $s['email'] ), $uname ) && ! empty( $s['wpUser'] ) && ( $s['active'] ?? true ) !== false ) {
				$u = get_userdata( (int) $s['wpUser'] );
				if ( $u && wp_check_password( $password, $u->user_pass, $u->ID ) ) { return $u; }
			}
		}
		return $user;
	}
	$p = aajii_os_phone10( $username );
	if ( strlen( $p ) !== 10 || strlen( preg_replace( '/\D/', '', (string) $username ) ) > 12 ) { return $user; }
	foreach ( aajii_os_all( 'staff' ) as $s ) {
		if ( aajii_os_phone10( $s['phone'] ?? '' ) === $p && ! empty( $s['wpUser'] ) && ( $s['active'] ?? true ) !== false ) {
			$u = get_userdata( (int) $s['wpUser'] );
			if ( $u && wp_check_password( $password, $u->user_pass, $u->ID ) ) { return $u; }
		}
	}
	return $user;
}, 30, 3 );

add_filter( 'login_message', function ( $m ) {
	if ( isset( $_GET['action'] ) && 'lostpassword' === $_GET['action'] ) { // phpcs:ignore
		$m .= '<p class="message"><b>Forgot your password?</b> Type the email saved on your Office OS profile and you will get a reset link. No email saved? Ask the office to set a new password for you (Members → Edit).</p>';
	}
	return $m;
} );

function aajii_os_rest_password( WP_REST_Request $r ) {
	$u = wp_get_current_user();
	if ( ! wp_check_password( (string) $r->get_param( 'old' ), $u->user_pass, $u->ID ) ) { return new WP_Error( 'auth/wrong-password', 'Current password is wrong', array( 'status' => 400 ) ); }
	$new = (string) $r->get_param( 'new' );
	if ( strlen( $new ) < 6 ) { return new WP_Error( 'pw', 'Password must be at least 6 characters', array( 'status' => 400 ) ); }
	wp_set_password( $new, $u->ID );
	wp_set_auth_cookie( $u->ID, true );
	return array( 'ok' => true, 'reload' => true );
}

/* ------------------------------------------------------------------ */
/*  Incoming leads: Google Sheet (Meta/Google ads), Google Ads webhook, */
/*  website forms → Office OS Leads with the call timer running        */
/* ------------------------------------------------------------------ */
function aajii_os_lead_key() {
	$k = get_option( 'aajii_os_lead_key' );
	if ( ! $k ) { $k = wp_generate_password( 28, false ); update_option( 'aajii_os_lead_key', $k, false ); }
	return $k;
}
function aajii_os_lead_url() { return rest_url( 'aajii/v1/lead' ); }

function aajii_os_sla_start( $ms ) {
	$set   = aajii_os_get( 'settings', 'main' );
	$hm    = function ( $s, $d ) { $p = explode( ':', $s ? $s : $d ); return (int) $p[0] * 60 + (int) ( $p[1] ?? 0 ); };
	$open  = $hm( $set['inTime'] ?? '', '10:00' );
	$close = $hm( $set['outTime'] ?? '', '20:00' );
	$tz    = new DateTimeZone( 'Asia/Kolkata' );
	$d     = new DateTime( '@' . (int) floor( $ms / 1000 ) ); $d->setTimezone( $tz );
	$mins  = (int) $d->format( 'G' ) * 60 + (int) $d->format( 'i' );
	$sun   = $d->format( 'w' ) === '0';
	if ( ! $sun && $mins >= $open && $mins < $close ) { return $ms; }
	if ( $mins >= $close || $sun ) { $d->modify( '+1 day' ); }
	while ( $d->format( 'w' ) === '0' ) { $d->modify( '+1 day' ); }
	$d->setTime( intdiv( $open, 60 ), $open % 60, 0 );
	return $d->getTimestamp() * 1000;
}

function aajii_os_pick_owner( $brand ) {
	$staff = array_values( array_filter( aajii_os_all( 'staff' ), function ( $s ) { return ( $s['active'] ?? true ) !== false; } ) );
	usort( $staff, function ( $a, $b ) { return strcmp( $a['id'], $b['id'] ); } );
	foreach ( array( array( 'sales' ), array( 'marketing' ), array( 'head', 'founder' ) ) as $roles ) {
		$pool = array_values( array_filter( $staff, function ( $s ) use ( $roles, $brand ) { return in_array( $s['role'] ?? '', $roles, true ) && in_array( $brand, (array) ( $s['brands'] ?? array( $brand ) ), true ); } ) );
		if ( $pool ) {
			$i = (int) get_option( 'aajii_os_rr_' . $brand, 0 );
			update_option( 'aajii_os_rr_' . $brand, $i + 1, false );
			return $pool[ $i % count( $pool ) ];
		}
	}
	return null;
}

/** Who may reassign leads: founder + Marketing (or the roles set in settings.assignRoles). */
function aajii_os_can_assign() {
	if ( aajii_os_is_founder() || aajii_os_is_os_admin() ) { return true; }
	$staff = aajii_os_get( 'staff', (string) aajii_os_staff_id() );
	$set   = aajii_os_get( 'settings', 'main' );
	$roles = is_array( $set ) && ! empty( $set['assignRoles'] ) && is_array( $set['assignRoles'] ) ? $set['assignRoles'] : array( 'founder', 'marketing' );
	return is_array( $staff ) && in_array( $staff['role'] ?? '', $roles, true );
}

/** Hot / Warm leads: most go to the chosen person (default Jubishree, 75%), the rest are shared between the other Sales staff. */
function aajii_os_hot_owner( $brand ) {
	$set   = aajii_os_get( 'settings', 'main' );
	$set   = is_array( $set ) ? $set : array();
	$hot   = (string) ( $set['hotOwner'] ?? 'jubishree' );
	$share = max( 0, min( 100, (int) ( $set['hotShare'] ?? 75 ) ) );
	if ( '' === $hot || 'off' === $hot ) { return null; }
	$st = aajii_os_get( 'staff', $hot );
	if ( ! is_array( $st ) || ( $st['active'] ?? true ) === false ) { return null; }
	$st['id'] = $hot;
	$n = (int) get_option( 'aajii_os_hot_n', 0 ) + 1;
	update_option( 'aajii_os_hot_n', $n, false );
	if ( floor( $n * $share / 100 ) > floor( ( $n - 1 ) * $share / 100 ) ) { return $st; }
	for ( $i = 0; $i < 4; $i++ ) { $o = aajii_os_pick_owner( $brand ); if ( $o && $o['id'] !== $hot ) { return $o; } }
	return $st;
}

/** Route a lead that has just become Hot/Warm (once per lead). Returns the new owner name or ''. */
function aajii_os_route_hot( $id, $lead ) {
	if ( ! is_array( $lead ) || ! empty( $lead['hotRouted'] ) || ! in_array( $lead['temp'] ?? '', array( 'Hot', 'Warm' ), true ) ) { return ''; }
	$o = aajii_os_hot_owner( $lead['brand'] ?? 'AAJII' );
	$lead['hotRouted'] = true;
	if ( $o && ( $lead['ownerId'] ?? '' ) !== $o['id'] ) {
		$lead['ownerId'] = $o['id'];
		aajii_os_put( 'leads', $id, $lead );
		aajii_os_put( 'activity', wp_generate_password( 20, false ), array( 'at' => aajii_os_ms(), 'who' => 'Auto', 'whoId' => '', 'brand' => $lead['brand'] ?? '', 'text' => "{$lead['temp']} lead {$lead['name']} given to {$o['name']}", 'kind' => 'warn' ) );
		return $o['name'];
	}
	aajii_os_put( 'leads', $id, $lead );
	return '';
}

function aajii_os_lead_flatten( $p ) {
	$out = array();
	// Google Ads lead form webhook
	if ( ! empty( $p['user_column_data'] ) && is_array( $p['user_column_data'] ) ) {
		foreach ( $p['user_column_data'] as $c ) { $k = $c['column_id'] ?? ( $c['column_name'] ?? '' ); if ( $k ) { $out[ $k ] = $c['string_value'] ?? ''; } }
		unset( $p['user_column_data'] );
		$out['aajii_google_marker'] = 1;
	}
	// Elementor "advanced data" webhook
	if ( ! empty( $p['fields'] ) && is_array( $p['fields'] ) ) {
		foreach ( $p['fields'] as $id => $f ) { if ( is_array( $f ) ) { $out[ $f['title'] ?? $id ] = $f['value'] ?? ''; } }
		unset( $p['fields'] );
	}
	foreach ( $p as $k => $v ) { if ( is_scalar( $v ) ) { $out[ $k ] = $v; } }
	$norm = array();
	foreach ( $out as $k => $v ) { $nk = trim( preg_replace( '/[^a-z0-9]+/', '_', strtolower( (string) $k ) ), '_' ); if ( '' !== $nk ) { $norm[ $nk ] = is_string( $v ) ? trim( $v ) : $v; } }
	return $norm;
}

function aajii_os_ingest_lead( $p, $defaults = array() ) {
	$f    = aajii_os_lead_flatten( $p );
	$take = function ( $keys ) use ( &$f ) {
		foreach ( $keys as $k ) { if ( isset( $f[ $k ] ) && '' !== (string) $f[ $k ] ) { $v = (string) $f[ $k ]; unset( $f[ $k ] ); return $v; } }
		return '';
	};
	$name = $take( array( 'full_name', 'name', 'fullname', 'your_name', 'client_name', 'customer_name' ) );
	if ( '' === $name ) { $name = trim( $take( array( 'first_name' ) ) . ' ' . $take( array( 'last_name' ) ) ); }
	$phone_raw = $take( array( 'phone_number', 'phone', 'mobile', 'mobile_number', 'whatsapp', 'whatsapp_number', 'contact_number', 'contact', 'number', 'your_phone' ) );
	$email     = $take( array( 'email', 'email_address', 'your_email' ) );
	$area      = $take( array( 'city', 'area', 'location', 'locality', 'town', 'address', 'street_address', 'postal_code' ) );
	$need      = $take( array( 'requirement', 'need', 'service', 'services', 'what_are_you_looking_for', 'interested_in', 'message', 'your_message', 'comments' ) );
	$campaign  = $take( array( 'campaign_name', 'campaign', 'utm_campaign' ) );
	$adname    = $take( array( 'ad_name', 'ad_group_name' ) );
	$adset     = $take( array( 'adset_name', 'ad_set_name' ) );
	$formname  = $take( array( 'form_name' ) );
	$platform  = strtolower( $take( array( 'platform' ) ) );
	$ext       = $take( array( 'lead_id', 'leadgen_id', 'id' ) );
	$created_raw = $take( array( 'created_time', 'created_at', 'received', 'date', 'timestamp', 'submitted_at' ) );
	$stage_raw   = $take( array( 'stage', 'current_stage', 'lead_stage', 'pipeline_stage', 'status' ) );
	$tag_raw     = $take( array( 'tag', 'temperature', 'lead_tag', 'priority', 'lead_temperature' ) );
	// Form answers by meaning (Meta / Google question names vary)
	$fuzzy = function ( $words ) use ( &$f ) {
		foreach ( $f as $k => $v ) {
			if ( '' === (string) $v || in_array( $k, array( 'aajii_google_marker', 'is_test', 'lead_status', 'inbox_url' ), true ) ) { continue; }
			foreach ( $words as $w ) { if ( false !== strpos( $k, $w ) ) { unset( $f[ $k ] ); return trim( str_replace( '_', ' ', (string) $v ) ); } }
		}
		return '';
	};
	$budget   = $fuzzy( array( 'budget', 'price', 'amount' ) );
	$timeline = $fuzzy( array( 'when', 'timeline', 'start', 'months', 'plan_to' ) );
	$meetmode = $fuzzy( array( 'meet', 'consult', 'mode', 'how_would', 'prefer' ) );
	$project  = $fuzzy( array( 'project', 'type', 'property', 'construction', 'house', 'floor', 'bhk', 'plot' ) );
	if ( '' === $area ) { $area = $fuzzy( array( 'city', 'district', 'location', 'place' ) ); }
	$project = $project ? ucfirst( preg_replace_callback( '/\bg\s*\+\s*(\d)/i', function ( $m ) { return 'G+' . $m[1]; }, $project ) ) : '';
	$budget  = preg_replace( '/(\d)\s*l\b/i', '$1L', preg_replace( '/(\d)\s*cr\b/i', '$1Cr', $budget ) );
	$timeline = $timeline ? ucfirst( $timeline ) : '';
	$meetmode = $meetmode ? ucfirst( $meetmode ) : '';
	$is_test   = ! empty( $f['is_test'] ) && 'false' !== strtolower( (string) $f['is_test'] );
	$google    = ! empty( $f['aajii_google_marker'] );
	$src_in    = $take( array( 'source' ) );
	$brand_in  = strtoupper( $take( array( 'brand' ) ) );
	$row       = $take( array( '_row', 'row' ) );
	$skip = array( 'aajii_google_marker', 'key', 'google_key', 'os_status', 'api_version', 'form_id', 'campaign_id', 'adgroup_id', 'creative_id', 'gcl_id', 'is_test', 'ad_id', 'adset_id', 'is_organic', 'created_time', 'inbox_url', 'lead_status', 'retailer_item_id', 'asset_id' );
	$extra = array();
	foreach ( $f as $k => $v ) { if ( ! in_array( $k, $skip, true ) && '' !== (string) $v && strlen( (string) $v ) < 300 ) { $extra[] = str_replace( '_', ' ', $k ) . ': ' . $v; } }

	$digits  = preg_replace( '/\D/', '', $phone_raw );
	$phone10 = substr( $digits, -10 );
	if ( strlen( $phone10 ) < 10 && '' === $email ) { return array( 'status' => 'error', 'msg' => 'No phone number or email', 'row' => $row ); }
	if ( '' === $name ) { $name = $phone10 ? $phone10 : $email; }

	$sources = array( 'Meta ad', 'Google ad', 'ChatGPT ad', 'Website', 'WhatsApp', 'Phone call', 'Referral', 'Architect', 'Walk-in', 'Other' );
	$src_d   = $defaults['source'] ?? '';
	if ( in_array( $src_in, $sources, true ) ) { $source = $src_in; }
	elseif ( in_array( $src_d, $sources, true ) ) { $source = $src_d; }
	elseif ( preg_match( '/chatgpt|openai/i', $campaign . ' ' . $formname . ' ' . $src_in . ' ' . $platform ) ) { $source = 'ChatGPT ad'; }
	elseif ( $google || false !== stripos( $campaign . ' ' . $formname . ' ' . $src_in, 'google' ) ) { $source = 'Google ad'; }
	elseif ( in_array( $platform, array( 'fb', 'ig', 'facebook', 'instagram', 'messenger' ), true ) || $adname || $campaign || $formname ) { $source = 'Meta ad'; }
	else { $source = 'Website'; }

	$brand = in_array( $brand_in, array( 'AAJII', 'GHARBANOW' ), true ) ? $brand_in : strtoupper( $defaults['brand'] ?? '' );
	if ( ! in_array( $brand, array( 'AAJII', 'GHARBANOW' ), true ) ) { $brand = ( false !== stripos( $campaign . ' ' . $formname, 'gharbanow' ) ) ? 'GHARBANOW' : 'AAJII'; }

	$leads = aajii_os_all( 'leads' );
	$now   = aajii_os_ms();
	foreach ( $leads as $l ) {
		if ( $ext && ( $l['extId'] ?? '' ) === $ext ) { return array( 'status' => 'duplicate', 'msg' => 'Already in Office OS', 'row' => $row, 'id' => $l['id'] ); }
	}
	$ad_line = trim( implode( ' · ', array_filter( array( $campaign ? 'Campaign: ' . $campaign : '', $adset ? 'Ad set: ' . $adset : '', $adname ? 'Ad: ' . $adname : '', $formname ? 'Form: ' . $formname : '' ) ) ) );
	if ( $phone10 && strlen( $phone10 ) === 10 ) {
		foreach ( $leads as $l ) {
			if ( substr( preg_replace( '/\D/', '', $l['phone'] ?? '' ), -10 ) === $phone10 && ! in_array( $l['stage'] ?? '', array( 'Won', 'Lost' ), true ) ) {
				$id = $l['id']; unset( $l['id'] );
				$l['note']        = trim( ( $l['note'] ?? '' ) . "\n" . wp_date( 'd M, g:i a', (int) ( $now / 1000 ), new DateTimeZone( 'Asia/Kolkata' ) ) . " — enquired again via {$source}" . ( $ad_line ? " ({$ad_line})" : '' ) );
				$l['reEnquiryAt'] = $now;
				aajii_os_put( 'leads', $id, $l );
				aajii_os_put( 'activity', wp_generate_password( 20, false ), array( 'at' => $now, 'who' => 'Lead form', 'whoId' => '', 'brand' => $l['brand'] ?? $brand, 'text' => "Repeat enquiry from {$l['name']} via {$source}", 'kind' => 'warn' ) );
				return array( 'status' => 'duplicate', 'msg' => 'Existing lead updated', 'row' => $row, 'id' => $id );
			}
		}
	}
	$owner = null;
	$want  = trim( (string) ( $defaults['owner'] ?? '' ) );
	if ( '' !== $want ) {
		$w10 = aajii_os_phone10( $want );
		foreach ( aajii_os_all( 'staff' ) as $st ) {
			if ( ( $st['active'] ?? true ) === false ) { continue; }
			if ( ( strlen( $w10 ) === 10 && aajii_os_phone10( $st['phone'] ?? '' ) === $w10 ) || false !== stripos( $st['name'] ?? '', $want ) ) { $owner = $st; break; }
		}
	}
	$tag0 = ucfirst( strtolower( trim( (string) $tag_raw ) ) );
	if ( ! $owner && in_array( $tag0, array( 'Hot', 'Warm' ), true ) ) { $owner = aajii_os_hot_owner( $brand ); }
	if ( ! $owner ) {
		$set = aajii_os_get( 'settings', 'main' );
		$fix = (string) ( $set['leadOwner'] ?? '' );
		if ( $fix ) { $st = aajii_os_get( 'staff', $fix ); if ( $st && ( $st['active'] ?? true ) !== false ) { $st['id'] = $fix; $owner = $st; } }
	}
	if ( ! $owner ) { $owner = aajii_os_pick_owner( $brand ); }
	$stages_map = array( 'new' => 'New', 'contacted' => 'Contacted', 'meeting booked' => 'Meet booked', 'meet booked' => 'Meet booked', 'meeting done' => 'Meet done', 'meet done' => 'Meet done',
		'site visit' => 'Site visit / measure', 'measurement' => 'Site visit / measure', '2d' => '2D planning', 'planning' => '2D planning', 'estimate' => 'Estimate sent', 'quotation' => 'Estimate sent',
		'negotiation' => 'Negotiation', 'won' => 'Won', 'converted' => 'Won', 'closed won' => 'Won', 'lost' => 'Lost', 'not interested' => 'Lost', 'junk' => 'Lost' );
	$stage = 'New';
	$sr    = strtolower( trim( str_replace( '_', ' ', $stage_raw ) ) );
	foreach ( $stages_map as $k => $v ) { if ( '' !== $sr && false !== strpos( $sr, $k ) ) { $stage = $v; break; } }
	$tag = ucfirst( strtolower( trim( $tag_raw ) ) );
	if ( ! in_array( $tag, array( 'Hot', 'Warm', 'Cold' ), true ) ) { $tag = ''; }
	$created = $created_raw ? strtotime( $created_raw ) : false;
	$created = ( $created && $created < time() + 600 ) ? $created * 1000 : $now;
	$imported = $now - $created > 2 * 3600000; // older than 2 hours: an existing lead being brought in, not a fresh enquiry
	$plat = in_array( $platform, array( 'fb', 'facebook' ), true ) ? 'Facebook' : ( in_array( $platform, array( 'ig', 'instagram' ), true ) ? 'Instagram' : ( 'Google ad' === $source ? 'Google' : '' ) );
	$note  = implode( "\n", array_filter( array( $is_test ? 'TEST LEAD from the ad platform' : '', $ad_line, $email ? 'Email: ' . $email : '', implode( "\n", $extra ) ) ) );
	$lead  = array(
		'brand' => $brand, 'source' => $source, 'name' => sanitize_text_field( $name ), 'phone' => $phone10 ? $phone10 : '',
		'email' => sanitize_email( $email ), 'area' => sanitize_text_field( $area ), 'need' => sanitize_text_field( $need ),
		'ownerId' => $owner ? $owner['id'] : '', 'note' => sanitize_textarea_field( $note ), 'createdAt' => $created, 'slaStart' => $imported ? $created : aajii_os_sla_start( $now ),
		'stage' => $stage, 'calls' => array(), 'by' => '', 'via' => 'auto', 'extId' => $ext, 'campaign' => $campaign,
		'platform' => $plat, 'propertyType' => sanitize_text_field( $project ), 'budget' => sanitize_text_field( $budget ), 'timeline' => sanitize_text_field( $timeline ),
		'meetMode' => sanitize_text_field( $meetmode ), 'temp' => $tag, 'hotRouted' => in_array( $tag, array( 'Hot', 'Warm' ), true ), 'imported' => $imported, 'nextFollowUp' => ( $imported && ! in_array( $stage, array( 'Won', 'Lost' ), true ) ) ? $now : null,
	);
	$id = wp_generate_password( 20, false );
	aajii_os_put( 'leads', $id, $lead );
	aajii_os_put( 'activity', wp_generate_password( 20, false ), array( 'at' => $now, 'who' => 'Lead form', 'whoId' => '', 'brand' => $brand, 'text' => ( $imported ? 'Imported lead ' : 'New lead ' ) . "{$lead['name']} ({$source}) assigned to " . ( $owner ? $owner['name'] : 'nobody — set up Sales staff' ), 'kind' => 'warn' ) );
	return array( 'status' => 'created', 'msg' => 'Added to Office OS' . ( $owner ? ' · ' . $owner['name'] : '' ), 'row' => $row, 'id' => $id );
}

function aajii_os_rest_lead( WP_REST_Request $r ) {
	$p = $r->get_json_params();
	if ( ! is_array( $p ) || ! $p ) { $p = $r->get_body_params(); }
	if ( ! is_array( $p ) ) { $p = array(); }
	$q   = $r->get_query_params();
	$key = (string) ( $q['key'] ?? ( $r->get_header( 'x_aajii_key' ) ?? ( $p['key'] ?? ( $p['google_key'] ?? '' ) ) ) );
	if ( ! hash_equals( aajii_os_lead_key(), $key ) ) { return new WP_Error( 'bad_key', 'Wrong or missing key', array( 'status' => 401 ) ); }
	if ( 'GET' === $r->get_method() ) { return array( 'ok' => true, 'msg' => 'AAJII Office OS lead link is working.' ); }
	$defaults = array( 'source' => $q['source'] ?? ( $p['source'] ?? '' ), 'brand' => $q['brand'] ?? ( $p['brand'] ?? '' ), 'owner' => $q['owner'] ?? ( $p['owner'] ?? '' ) );
	unset( $p['key'], $p['google_key'] );
	if ( isset( $p['rows'] ) && is_array( $p['rows'] ) ) {
		$res = array();
		foreach ( array_slice( $p['rows'], 0, 200 ) as $row ) { $res[] = is_array( $row ) ? aajii_os_ingest_lead( $row, $defaults ) : array( 'status' => 'error', 'msg' => 'Bad row' ); }
		return array( 'ok' => true, 'results' => $res );
	}
	unset( $p['source'], $p['brand'], $p['owner'] );
	$res = aajii_os_ingest_lead( $p, $defaults );
	return array_merge( array( 'ok' => 'error' !== $res['status'] ), $res );
}

function aajii_os_apps_script( $brand = 'AAJII' ) {
	$brand = in_array( $brand, array( 'AAJII', 'GHARBANOW' ), true ) ? $brand : 'AAJII';
	$url = aajii_os_lead_url();
	$key = aajii_os_lead_key();
	return <<<JS
/* AAJII Office OS — send leads from this Google Sheet to the Office OS.
   Works for Meta (Facebook/Instagram) and Google ad lead sheets.
   Run setup once and allow the permissions: existing leads are brought in now (50 at a time),
   new rows follow every minute. To NOT bring old leads, run markOldRowsAsSkipped first. */
const OS_URL = '{$url}';
const OS_KEY = '{$key}';
const BRAND  = '{$brand}';   // AAJII or GHARBANOW
const SOURCE = '';        // '' = detect automatically, or 'Meta ad' / 'Google ad'
const SHEET  = '';        // '' = find the tab that has a phone column, or type the tab name
const OWNER  = '';        // '' = share between Sales staff, or a staff name / WhatsApp number to give ALL leads of this sheet to one person
const STATUS = 'OS Status';

function sheet_() {
  const ss = SpreadsheetApp.getActiveSpreadsheet();
  if (SHEET) return ss.getSheetByName(SHEET);
  for (const sh of ss.getSheets()) {
    if (sh.getLastColumn() < 2 || sh.getLastRow() < 1) continue;
    const head = sh.getRange(1, 1, 1, sh.getLastColumn()).getValues()[0].map(h => String(h).toLowerCase());
    if (head.some(h => /phone|mobile|whatsapp/.test(h))) return sh;
  }
  return ss.getSheets()[0];
}
function statusCol_(sh) {
  const head = sh.getRange(1, 1, 1, Math.max(1, sh.getLastColumn())).getValues()[0];
  let c = head.indexOf(STATUS) + 1;
  if (!c) { c = head.filter(String).length + 1; sh.getRange(1, c).setValue(STATUS); }
  return c;
}
function sendNewLeads() {
  const lock = LockService.getScriptLock(); if (!lock.tryLock(20000)) return;
  try {
    const sh = sheet_(), last = sh.getLastRow(); if (last < 2) return;
    const sc = statusCol_(sh), width = sh.getLastColumn();
    const data = sh.getRange(1, 1, last, width).getValues(), head = data[0];
    const rows = [];
    for (let i = 1; i < data.length && rows.length < 50; i++) {
      if (!data[i].some(v => /\d{10}/.test(String(v).replace(/\D/g, '')))) continue; // no phone in this row
      if (String(data[i][sc - 1]).trim() || !data[i].some(String)) continue;
      const o = { _row: i + 1 };
      head.forEach((h, j) => { if (h && j !== sc - 1 && data[i][j] !== '') o[h] = data[i][j] instanceof Date ? data[i][j].toISOString() : String(data[i][j]); });
      rows.push(o);
    }
    if (!rows.length) return;
    const res = UrlFetchApp.fetch(OS_URL + '?key=' + encodeURIComponent(OS_KEY), { method: 'post', contentType: 'application/json', muteHttpExceptions: true,
      payload: JSON.stringify({ brand: BRAND, source: SOURCE, owner: OWNER, rows: rows }) });
    const stamp = Utilities.formatDate(new Date(), 'Asia/Kolkata', 'dd MMM HH:mm');
    if (res.getResponseCode() !== 200) { rows.forEach(r => sh.getRange(r._row, sc).setValue('Error ' + res.getResponseCode() + ' ' + stamp)); return; }
    JSON.parse(res.getContentText()).results.forEach((r, i) => {
      const label = r.status === 'created' ? 'Sent ✓' : r.status === 'duplicate' ? 'Duplicate ✓' : 'Error: ' + r.msg;
      sh.getRange(rows[i]._row, sc).setValue(label + ' · ' + stamp);
    });
  } finally { lock.releaseLock(); }
}
function markOldRowsAsSkipped() {
  const sh = sheet_(), last = sh.getLastRow(); if (last < 2) return;
  const sc = statusCol_(sh), r = sh.getRange(2, sc, last - 1, 1), v = r.getValues();
  r.setValues(v.map(x => [x[0] || 'Old — not sent']));
}
function setup() {
  ScriptApp.getProjectTriggers().forEach(t => { if (t.getHandlerFunction() === 'sendNewLeads') ScriptApp.deleteTrigger(t); });
  ScriptApp.newTrigger('sendNewLeads').timeBased().everyMinutes(1).create();
  sendNewLeads();
}
JS;
}

/* ------------------------------------------------------------------ */
/*  Login page in AAJII colours                                        */
/* ------------------------------------------------------------------ */
add_action( 'login_enqueue_scripts', function () {
	$logo = esc_url( plugins_url( 'assets/aajii-logo.png', __FILE__ ) );
	echo '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@600&family=Outfit:wght@300;400;500;600&display=swap"><style>
body.login{background:#0C3E35!important;font-family:"Outfit",Calibri,system-ui,sans-serif;color:#1A1F1D}
body.login #login h1 a{background-image:url(' . $logo . ')!important;background-size:contain!important;width:220px!important;height:118px!important}
body.login #loginform,body.login #lostpasswordform,body.login form{background:#FFFFFF!important;border:1.5px solid #FFD170!important;border-radius:14px!important;box-shadow:0 10px 30px rgba(0,0,0,.25)!important}
body.login label,body.login form label,body.login .forgetmenot label{color:#0C3E35!important;font-weight:500}
body.login input[type=text],body.login input[type=password],body.login input[type=email]{background:#FFFFFF!important;border:1px solid #C9D8CD!important;color:#1A1F1D!important;border-radius:8px!important;box-shadow:none!important}
body.login input[type=text]:focus,body.login input[type=password]:focus{border-color:#0C3E35!important;box-shadow:0 0 0 2px rgba(12,62,53,.15)!important}
body.login #wp-submit,body.login .button-primary{background:#FFD170!important;border-color:#FFD170!important;color:#0C3E35!important;font-weight:600!important;border-radius:8px!important;text-shadow:none!important;box-shadow:none!important}
body.login #wp-submit:hover{background:#F5C24F!important;border-color:#F5C24F!important}
body.login #nav a,body.login #backtoblog a,body.login .privacy-policy-link{color:#E4EFE7!important}
body.login .message,body.login .notice,body.login .success{background:#FFFFFF!important;color:#1A1F1D!important;border:1px solid #C9D8CD!important;border-left:4px solid #FFD170!important}
body.login .button.wp-hide-pw .dashicons,body.login .dashicons{color:#0C3E35!important}
</style>';
} );
add_filter( 'login_headerurl', function () { return home_url( '/' ); } );
// Login page labels: WhatsApp number or email instead of "Username".
add_filter( 'gettext', function ( $t, $text, $domain ) {
	if ( 'default' !== $domain || ! in_array( $GLOBALS['pagenow'] ?? '', array( 'wp-login.php' ), true ) ) { return $t; }
	$map = array( 'Username or Email Address' => 'WhatsApp number or Email', 'Username' => 'WhatsApp number or Email', 'Please enter your username or email address. You will receive an email message with instructions on how to reset your password.' => 'Enter the email saved on your Office OS profile. You will get an email with a link to set a new password.' );
	return $map[ $text ] ?? $t;
}, 10, 3 );
add_filter( 'login_message', function ( $m ) {
	if ( isset( $_GET['redirect_to'] ) && false !== strpos( wp_unslash( $_GET['redirect_to'] ), '/' . AAJII_OS_SLUG ) ) { // phpcs:ignore
		$m .= '<p class="message"><b>AAJII Office OS</b><br>Log in with your 10-digit WhatsApp number or your email.</p>';
	}
	return $m;
} );

/* ------------------------------------------------------------------ */
/*  Daily email report (8:15 pm India time)                            */
/* ------------------------------------------------------------------ */
function aajii_os_schedule() {
	if ( wp_next_scheduled( 'aajii_os_daily_report' ) ) { return; }
	$tz   = new DateTimeZone( 'Asia/Kolkata' );
	$next = new DateTime( 'today 20:15', $tz );
	if ( $next->getTimestamp() <= time() ) { $next->modify( '+1 day' ); }
	wp_schedule_event( $next->getTimestamp(), 'daily', 'aajii_os_daily_report' );
}
add_action( 'aajii_os_daily_report', function () { if ( get_option( 'aajii_os_report_on', '1' ) === '1' ) { aajii_os_send_report(); } } );

function aajii_os_send_report() {
	$tz    = new DateTimeZone( 'Asia/Kolkata' );
	$today = ( new DateTime( 'now', $tz ) )->format( 'Y-m-d' );
	$dk    = function ( $ms ) use ( $tz ) { $d = new DateTime( '@' . (int) floor( $ms / 1000 ) ); $d->setTimezone( $tz ); return $d->format( 'Y-m-d' ); };
	$now   = aajii_os_ms();
	$staff = aajii_os_all( 'staff' );
	$name  = function ( $id ) use ( $staff ) { foreach ( $staff as $s ) { if ( $s['id'] === $id ) { return $s['name']; } } return '—'; };
	$set   = aajii_os_get( 'settings', 'main' );
	$sla   = ( (int) ( $set['slaMin'] ?? 5 ) ) * 60000;
	$e     = 'esc_html';

	$active = array_filter( $staff, function ( $s ) { return ( $s['active'] ?? true ) !== false && ( $s['role'] ?? '' ) !== 'founder'; } );
	$att    = array_filter( aajii_os_all( 'attendance' ), function ( $a ) use ( $today ) { return ( $a['date'] ?? '' ) === $today; } );
	$attRows = array();
	foreach ( $active as $s ) {
		$a = null; foreach ( $att as $x ) { if ( ( $x['staffId'] ?? '' ) === $s['id'] ) { $a = $x; } }
		$attRows[] = array( $e( $s['name'] ), $a ? ( ! empty( $a['late'] ) ? 'Late' : 'On time' ) : 'Absent' );
	}
	$leads   = aajii_os_all( 'leads' );
	$newL    = array_filter( $leads, function ( $l ) use ( $dk, $today ) { return ! empty( $l['createdAt'] ) && $dk( $l['createdAt'] ) === $today; } );
	$missed  = array_filter( $leads, function ( $l ) use ( $now, $sla ) { return empty( $l['firstCallAt'] ) && empty( $l['imported'] ) && empty( $l['oldLead'] ) && ! in_array( $l['stage'] ?? '', array( 'Won', 'Lost' ), true ) && ! empty( $l['slaStart'] ) && $now - $l['slaStart'] > $sla; } );
	$overdue = array_filter( aajii_os_all( 'tasks' ), function ( $t ) use ( $now ) { return ( $t['status'] ?? '' ) !== 'done' && ! empty( $t['due'] ) && $t['due'] < $now; } );
	$stuck   = array_filter( aajii_os_all( 'dispatches' ), function ( $d ) use ( $now ) { return ( $d['status'] ?? '' ) === 'dispatched' && $now - ( $d['at'] ?? $now ) > 86400000; } );
	$appr    = array_filter( aajii_os_all( 'approvals' ), function ( $a ) { return ( $a['status'] ?? '' ) === 'pending'; } );
	$acc     = array_filter( aajii_os_all( 'accounts' ), function ( $a ) use ( $today ) { return ( $a['date'] ?? '' ) === $today; } );
	$in = 0; $out = 0; foreach ( $acc as $a ) { if ( ( $a['type'] ?? '' ) === 'in' ) { $in += (float) $a['amount']; } else { $out += (float) $a['amount']; } }

	$sec = function ( $h, $rows, $empty ) {
		$o = '<h3 style="color:#0C3E35;margin:18px 0 6px;font-size:15px">' . esc_html( $h ) . ' (' . count( $rows ) . ')</h3>';
		if ( ! $rows ) { return $o . '<div style="color:#5B6862;font-size:13px">' . esc_html( $empty ) . '</div>'; }
		$o .= '<table style="width:100%;border-collapse:collapse;font-size:13px">';
		foreach ( $rows as $r ) { $o .= '<tr>'; foreach ( $r as $c ) { $o .= '<td style="padding:6px;border-bottom:1px solid #EBEFE9">' . $c . '</td>'; } $o .= '</tr>'; }
		return $o . '</table>';
	};
	$rupee = function ( $n ) { return '&#8377;' . number_format_i18n( $n ); };
	$body  = '<div style="font-family:Arial,sans-serif;max-width:720px;margin:auto;color:#16201B"><div style="background:#0C3E35;color:#fff;padding:16px 20px;border-radius:10px 10px 0 0"><b style="font-size:18px">Daily report · ' . esc_html( $today ) . '</b><div style="color:#FFD170;font-style:italic;font-size:12px">Done Once. Done Right.</div></div><div style="border:1px solid #D9E0DA;border-top:0;padding:16px 20px">';
	$body .= '<p><b>' . count( $att ) . '/' . count( $active ) . '</b> present · <b>' . count( $newL ) . '</b> new leads · <b>' . count( $missed ) . '</b> leads not called · <b>' . count( $stuck ) . '</b> challans stuck 24h+ · ' . $rupee( $in ) . ' in / ' . $rupee( $out ) . ' out</p>';
	$body .= $sec( 'Attendance', $attRows, 'No team members.' );
	$body .= $sec( 'Leads not called in time', array_map( function ( $l ) use ( $name, $e ) { return array( $e( $l['name'] ?? '' ), $e( $l['phone'] ?? '' ), $e( $name( $l['ownerId'] ?? '' ) ) ); }, array_values( $missed ) ), 'Every lead was called in time.' );
	$body .= $sec( 'Overdue tasks', array_map( function ( $t ) use ( $name, $e ) { return array( $e( $t['title'] ?? '' ), $e( $name( $t['assignee'] ?? '' ) ) ); }, array_values( $overdue ) ), 'No overdue tasks.' );
	$body .= $sec( 'Challans not received in 24 hours', array_map( function ( $d ) use ( $e ) { return array( $e( $d['challan'] ?? '' ), $e( $d['source'] ?? '' ) ); }, array_values( $stuck ) ), 'All challans received.' );
	$body .= $sec( 'Approvals waiting', array_map( function ( $a ) use ( $name, $e ) { return array( $e( $a['type'] ?? '' ), $e( $name( $a['by'] ?? '' ) ) ); }, array_values( $appr ) ), 'Nothing waiting.' );
	$body .= '<p style="font-size:12px;color:#5B6862">Open the Office OS: ' . esc_html( home_url( '/' . AAJII_OS_SLUG . '/' ) ) . '</p></div></div>';

	$to = get_option( 'aajii_os_report_to', get_option( 'admin_email' ) );
	return wp_mail( $to, 'AAJII daily report · ' . $today . ' · ' . count( $missed ) . ' leads missed · ' . count( $stuck ) . ' challans stuck', $body, array( 'Content-Type: text/html; charset=UTF-8' ) );
}

/* ------------------------------------------------------------------ */
/*  Settings → Office OS (admin page: report email, test, backup)      */
/* ------------------------------------------------------------------ */
add_action( 'admin_menu', function () {
	add_options_page( 'Office OS', 'Office OS', 'manage_options', 'aajii-office-os', 'aajii_os_admin_page' );
} );
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $l ) {
	array_unshift( $l, '<a href="' . esc_url( home_url( '/' . AAJII_OS_SLUG . '/' ) ) . '" target="_blank">Open Office OS</a>', '<a href="' . esc_url( admin_url( 'options-general.php?page=aajii-office-os' ) ) . '">Settings</a>' );
	return $l;
} );

add_action( 'admin_post_aajii_os_backup', function () {
	if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'No access' ); }
	check_admin_referer( 'aajii_os_backup' );
	global $wpdb;
	$rows = $wpdb->get_results( 'SELECT col, id, data FROM ' . aajii_os_table() . ' WHERE deleted=0', ARRAY_A );
	$out  = array();
	foreach ( (array) $rows as $r ) { $out[ $r['col'] ][ $r['id'] ] = json_decode( $r['data'] ); }
	nocache_headers();
	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="aajii-office-os-backup-' . gmdate( 'Y-m-d' ) . '.json"' );
	echo wp_json_encode( $out, JSON_PRETTY_PRINT ); // phpcs:ignore
	exit;
} );

function aajii_os_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) { return; }
	$msg = '';
	if ( isset( $_POST['aajii_os_save'] ) && check_admin_referer( 'aajii_os_settings' ) ) {
		update_option( 'aajii_os_report_to', sanitize_text_field( wp_unslash( $_POST['report_to'] ?? '' ) ) );
		update_option( 'aajii_os_report_on', isset( $_POST['report_on'] ) ? '1' : '0' );
		$msg = 'Saved.';
	}
	if ( isset( $_POST['aajii_os_test'] ) && check_admin_referer( 'aajii_os_settings' ) ) {
		$msg = aajii_os_send_report() ? 'Test report sent. Check the inbox (and spam folder).' : 'Email could not be sent. Install and set up the "WP Mail SMTP" plugin with your Gmail, then try again.';
	}
	if ( isset( $_POST['aajii_os_upd_save'] ) && check_admin_referer( 'aajii_os_settings' ) ) {
		update_option( 'aajii_os_upd_repo', sanitize_text_field( wp_unslash( $_POST['upd_repo'] ?? '' ) ) );
		if ( isset( $_POST['upd_token'] ) && '' !== $_POST['upd_token'] ) { update_option( 'aajii_os_upd_token', sanitize_text_field( wp_unslash( $_POST['upd_token'] ) ), false ); }
		if ( ! empty( $_POST['upd_token_clear'] ) ) { delete_option( 'aajii_os_upd_token' ); }
		delete_site_transient( 'update_plugins' ); delete_transient( 'aajii_os_upd_latest' );
		$l   = aajii_os_upd_latest( true );
		$msg = $l ? ( version_compare( $l['version'], AAJII_OS_VER, '>' ) ? 'Update ' . $l['version'] . ' is available. Go to Plugins → Update now.' : 'You have the latest version (' . AAJII_OS_VER . ').' ) : 'Could not read updates: ' . ( get_transient( 'aajii_os_upd_error' ) ?: 'check the repository name.' );
		wp_update_plugins();
	}
	if ( isset( $_POST['aajii_os_admins_save'] ) && check_admin_referer( 'aajii_os_settings' ) ) {
		$ids = array_values( array_filter( array_map( 'sanitize_key', (array) wp_unslash( $_POST['os_admins'] ?? array() ) ) ) );
		$set = aajii_os_get( 'settings', 'main' ); $set = is_array( $set ) ? $set : array();
		$set['osAdmins'] = $ids ? $ids : array( 'indrajit' );
		aajii_os_put( 'settings', 'main', $set );
		$msg = 'Office OS admins saved.';
	}
	if ( isset( $_POST['aajii_os_backup_now'] ) && check_admin_referer( 'aajii_os_settings' ) ) { $msg = aajii_os_backup_to_disk( 'manual' ) ? 'Safety copy saved on the server.' : 'Could not save the safety copy.'; }
	if ( isset( $_POST['aajii_os_newkey'] ) && check_admin_referer( 'aajii_os_settings' ) ) { delete_option( 'aajii_os_lead_key' ); aajii_os_lead_key(); $msg = 'New key made. Update the Apps Script and any webhooks.'; }
	$next = wp_next_scheduled( 'aajii_os_daily_report' );
	?>
	<div class="wrap">
		<h1>AAJII Office OS</h1>
		<?php if ( $msg ) : ?><div class="notice notice-success"><p><?php echo esc_html( $msg ); ?></p></div><?php endif; ?>
		<p><a class="button button-primary" href="<?php echo esc_url( home_url( '/' . AAJII_OS_SLUG . '/' ) ); ?>" target="_blank">Open the Office OS</a></p>
		<h2>Office OS admins</h2>
		<form method="post"><?php wp_nonce_field( 'aajii_os_settings' ); ?>
			<p>Admins open the <b>Admin</b> page inside the Office OS (settings, staff, who sees what, leads setup, GPS). Safety net: you can always change this here.</p>
			<p><?php $adm = aajii_os_admin_ids(); foreach ( aajii_os_all( 'staff' ) as $st ) { if ( ( $st['active'] ?? true ) === false ) { continue; } ?>
				<label style="display:inline-block;margin:0 16px 6px 0"><input type="checkbox" name="os_admins[]" value="<?php echo esc_attr( $st['id'] ); ?>" <?php checked( in_array( $st['id'], $adm, true ) ); ?>> <?php echo esc_html( $st['name'] ?? $st['id'] ); ?></label>
			<?php } ?></p>
			<p><button class="button button-primary" name="aajii_os_admins_save" value="1">Save admins</button></p>
		</form>
		<h2>Staff logins</h2>
		<p>Easiest: open the Office OS → <b>Settings → Staff → Edit</b> a person → enter their WhatsApp number and a temporary password → Save. Their login is created automatically; they log in at <code><?php echo esc_html( wp_login_url() ); ?></code> with their 10-digit number as username.</p>
		<p>Reset a password: <b>Users</b> → click the person (username = their number) → <b>Set New Password</b>.</p>
		<h2>Daily report email</h2>
		<form method="post"><?php wp_nonce_field( 'aajii_os_settings' ); ?>
			<table class="form-table">
				<tr><th><label for="report_to">Send to (comma separated)</label></th><td><input class="regular-text" id="report_to" name="report_to" value="<?php echo esc_attr( get_option( 'aajii_os_report_to', get_option( 'admin_email' ) ) ); ?>"></td></tr>
				<tr><th>Daily at 8:15 pm</th><td><label><input type="checkbox" name="report_on" <?php checked( get_option( 'aajii_os_report_on', '1' ), '1' ); ?>> On</label>
				<p class="description">Next send: <?php echo $next ? esc_html( wp_date( 'd M Y, g:i a', $next, new DateTimeZone( 'Asia/Kolkata' ) ) ) : 'not scheduled'; ?> (India time)</p></td></tr>
			</table>
			<p><button class="button button-primary" name="aajii_os_save" value="1">Save</button> <button class="button" name="aajii_os_test" value="1">Send a test report now</button></p>
		</form>
		<h2>Leads from Meta / Google ads and the website</h2>
		<p>New leads land in <b>Leads / CRM</b> with the call timer running, shared turn by turn between active Sales staff. Same number again = the old lead is updated, not duplicated.</p>
		<p><b>Your lead link</b> (keep it private, it contains the key):</p>
		<p><input class="large-text code" readonly onclick="this.select()" value="<?php echo esc_attr( add_query_arg( 'key', aajii_os_lead_key(), aajii_os_lead_url() ) ); ?>"></p>
		<h3>A. Google Sheet that receives your Meta / Google ad leads</h3>
		<ol>
			<li>Open the lead sheet → <b>Extensions → Apps Script</b>.</li>
			<li>Delete what is there, paste the code below, click <b>Save</b>. (For GHARBANOW sheets change <code>BRAND</code> to <code>'GHARBANOW'</code>.)</li>
			<li>Choose <b>setup</b> → <b>Run</b> → allow permissions. Existing leads come in now (50 a minute), new ones within a minute; the sheet shows <i>Sent ✓</i> in the new "OS Status" column.</li>
			<li>Don't want old leads? Run <b>markOldRowsAsSkipped</b> once before setup. The same steps are also in the Office OS → Settings.</li>
		</ol>
		<textarea class="large-text code" rows="14" readonly onclick="this.select()"><?php echo esc_textarea( aajii_os_apps_script() ); ?></textarea>
		<h3>B. Google Ads lead form (direct, optional)</h3>
		<p>Google Ads → the lead form asset → <b>Lead delivery → Webhook integration</b>: Webhook URL = <code><?php echo esc_html( aajii_os_lead_url() ); ?></code>, Key = <code><?php echo esc_html( aajii_os_lead_key() ); ?></code> → <b>Send test data</b>.</p>
		<h3>C. Website form (Elementor)</h3>
		<p>Edit the form → <b>Actions After Submit → Webhook</b> → paste the lead link above and add <code>&amp;source=Website</code> at the end.</p>
		<form method="post"><?php wp_nonce_field( 'aajii_os_settings' ); ?><p><button class="button" name="aajii_os_newkey" value="1" onclick="return confirm('The old link and script will stop working. Continue?')">Make a new key</button></p></form>
		<h2>Updates</h2>
		<p>Installed version: <b><?php echo esc_html( AAJII_OS_VER ); ?></b>. New versions come from GitHub: WordPress shows <b>Update now</b> on the Plugins page (or updates by itself if you click <b>Enable auto-updates</b> there). Your data is never in the plugin files, and a safety copy is saved before every update.</p>
		<form method="post"><?php wp_nonce_field( 'aajii_os_settings' ); ?>
			<table class="form-table">
				<tr><th><label for="upd_repo">GitHub repository</label></th><td><input class="regular-text" id="upd_repo" name="upd_repo" placeholder="aajiiluxury-dot/aajii-office-os" value="<?php echo esc_attr( aajii_os_upd_repo() ? aajii_os_upd_repo() : 'aajiiluxury-dot/aajii-office-os' ); ?>"></td></tr>
				<tr><th><label for="upd_token">Access token (private repository only)</label></th><td><input class="regular-text" id="upd_token" name="upd_token" type="password" autocomplete="off" placeholder="<?php echo aajii_os_upd_token() ? 'Saved — type to replace' : 'Leave empty for a public repository'; ?>">
				<?php if ( aajii_os_upd_token() ) : ?><label><input type="checkbox" name="upd_token_clear" value="1"> Remove saved token</label><?php endif; ?></td></tr>
			</table>
			<p><button class="button button-primary" name="aajii_os_upd_save" value="1">Save and check for updates</button></p>
		</form>
		<h2>Backup</h2>
		<p>Download all Office OS data as one file. Your normal website backup (Hostinger backups / UpdraftPlus) also includes it.</p>
		<form method="post" style="margin-bottom:8px"><?php wp_nonce_field( 'aajii_os_settings' ); ?><button class="button" name="aajii_os_backup_now" value="1">Save a safety copy on the server now</button> <span class="description">(last 10 kept in wp-content/uploads/aajii-os-backups, not public)</span></form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'aajii_os_backup' ); ?><input type="hidden" name="action" value="aajii_os_backup"><button class="button">Download backup (.json)</button></form>
	</div>
	<?php
}

/* ------------------------------------------------------------------ */
/*  Files uploaded from the computer / phone (private, members only)   */
/* ------------------------------------------------------------------ */
function aajii_os_files_dir() {
	$u   = wp_upload_dir();
	$dir = trailingslashit( $u['basedir'] ) . 'aajii-os-files';
	if ( ! is_dir( $dir ) ) { wp_mkdir_p( $dir ); }
	if ( ! file_exists( $dir . '/.htaccess' ) ) { file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); } // phpcs:ignore
	if ( ! file_exists( $dir . '/index.php' ) ) { file_put_contents( $dir . '/index.php', "<?php // Silence\n" ); } // phpcs:ignore
	return $dir;
}
function aajii_os_file_ok_ext( $name ) {
	$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
	$ok  = array( 'pdf', 'jpg', 'jpeg', 'png', 'webp', 'heic', 'gif', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'txt', 'dwg', 'dxf', 'skp', 'zip', 'rar', '7z', 'mp4', 'mov', 'mp3', 'm4a' );
	return in_array( $ext, $ok, true ) ? $ext : '';
}
function aajii_os_rest_upload( WP_REST_Request $r ) {
	$f = $r->get_file_params()['file'] ?? null;
	if ( ! $f || ! empty( $f['error'] ) || ! is_uploaded_file( $f['tmp_name'] ) ) {
		$max = size_format( wp_max_upload_size() );
		return new WP_Error( 'upload', 'Upload did not arrive. Files must be under ' . $max . '.', array( 'status' => 400 ) );
	}
	$ext = aajii_os_file_ok_ext( $f['name'] );
	if ( ! $ext ) { return new WP_Error( 'type', 'This file type is not allowed. Use PDF, photos, Word/Excel/PowerPoint, DWG/SKP, ZIP or video.', array( 'status' => 400 ) ); }
	$sub = gmdate( 'Y' );
	$dir = aajii_os_files_dir() . '/' . $sub;
	if ( ! is_dir( $dir ) ) { wp_mkdir_p( $dir ); }
	$tok  = strtolower( wp_generate_password( 24, false ) );
	$dest = $dir . '/' . $tok . '.' . $ext;
	if ( ! move_uploaded_file( $f['tmp_name'], $dest ) ) { return new WP_Error( 'save', 'Could not save the file on the server', array( 'status' => 500 ) ); }
	return array( 'token' => $sub . '/' . $tok . '.' . $ext, 'name' => sanitize_file_name( $f['name'] ), 'size' => (int) $f['size'], 'url' => add_query_arg( 'file', $sub . '/' . $tok . '.' . $ext, home_url( '/' . AAJII_OS_SLUG . '/' ) ) );
}
function aajii_os_file_path( $token ) {
	if ( ! preg_match( '#^(\d{4})/([a-z0-9]{24})\.([a-z0-9]{2,4})$#', $token, $m ) || ! aajii_os_file_ok_ext( 'x.' . $m[3] ) ) { return ''; }
	$p = aajii_os_files_dir() . '/' . $m[1] . '/' . $m[2] . '.' . $m[3];
	return file_exists( $p ) ? $p : '';
}
function aajii_os_rest_filedel( WP_REST_Request $r ) {
	$p = aajii_os_file_path( (string) $r->get_param( 'token' ) );
	if ( $p ) { wp_delete_file( $p ); }
	return array( 'ok' => true );
}
function aajii_os_serve_file( $token ) {
	if ( ! aajii_os_is_member() ) { auth_redirect(); exit; }
	$p = aajii_os_file_path( $token );
	if ( ! $p ) { status_header( 404 ); echo 'File not found.'; exit; }
	$name = '';
	foreach ( aajii_os_all( 'files' ) as $fd ) { if ( ( $fd['fileToken'] ?? '' ) === $token ) { $name = $fd['fileName'] ?? ''; break; } }
	$ext    = strtolower( pathinfo( $p, PATHINFO_EXTENSION ) );
	$mime   = wp_check_filetype( $p )['type'] ?: 'application/octet-stream';
	$inline = in_array( $ext, array( 'pdf', 'jpg', 'jpeg', 'png', 'webp', 'gif', 'mp4', 'mov', 'mp3', 'm4a', 'txt' ), true );
	$name   = $name ? $name : basename( $p );
	nocache_headers();
	header( 'Content-Type: ' . $mime );
	header( 'Content-Length: ' . filesize( $p ) );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Content-Disposition: ' . ( $inline ? 'inline' : 'attachment' ) . '; filename="' . str_replace( '"', '', $name ) . '"' );
	readfile( $p ); // phpcs:ignore
	exit;
}
