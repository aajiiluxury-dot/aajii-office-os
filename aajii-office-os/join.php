<?php
/**
 * Self sign-up for existing team members: they open a link, pick their name, add their WhatsApp number,
 * set a password and fill in their details. A team admin (founder / Indrajeet) approves before they can log in.
 * Passwords are stored only as WordPress hashes — nobody can read them; admins can set a new one instead.
 */
defined( 'ABSPATH' ) || exit;

function aajii_os_join_code() {
	$c = get_option( 'aajii_os_join_code' );
	if ( ! $c ) { $c = strtolower( wp_generate_password( 10, false ) ); update_option( 'aajii_os_join_code', $c, false ); }
	return $c;
}
function aajii_os_join_url() { return add_query_arg( 'join', aajii_os_join_code(), home_url( '/' . AAJII_OS_SLUG . '/' ) ); }

/** Staff who can still claim their account: active, not founder, no login, no request waiting. */
function aajii_os_join_open_staff() {
	$out = array();
	foreach ( aajii_os_all( 'staff' ) as $s ) {
		if ( ( $s['active'] ?? true ) === false || ( $s['role'] ?? '' ) === 'founder' || ! empty( $s['wpUser'] ) || ! empty( $s['uid'] ) ) { continue; }
		if ( aajii_os_get( 'joins', $s['id'] ) ) { continue; }
		$out[] = array( 'id' => $s['id'], 'name' => $s['name'] ?? '', 'dept' => $s['dept'] ?? '' );
	}
	usort( $out, function ( $a, $b ) { return strcasecmp( $a['name'], $b['name'] ); } );
	return $out;
}

function aajii_os_rest_join( WP_REST_Request $r ) {
	if ( ! hash_equals( aajii_os_join_code(), (string) $r->get_param( 'c' ) ) ) { return new WP_Error( 'link', 'This link has expired. Ask the office for the new link.', array( 'status' => 403 ) ); }
	if ( 'GET' === $r->get_method() ) { return array( 'staff' => aajii_os_join_open_staff() ); }

	$ip  = preg_replace( '/[^0-9a-f:.]/i', '', (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) );
	$key = 'aajii_os_join_' . md5( $ip );
	$n   = (int) get_transient( $key );
	if ( $n >= 8 ) { return new WP_Error( 'slow', 'Too many tries. Please wait an hour or ask the office.', array( 'status' => 429 ) ); }
	set_transient( $key, $n + 1, HOUR_IN_SECONDS );

	$sid   = (string) $r->get_param( 'staffId' );
	$phone = aajii_os_phone10( $r->get_param( 'phone' ) );
	$pw    = (string) $r->get_param( 'password' );
	$open  = wp_list_pluck( aajii_os_join_open_staff(), 'id' );
	if ( ! aajii_os_valid_key( $sid ) || ! in_array( $sid, $open, true ) ) { return new WP_Error( 'taken', 'This name already has a login or a request waiting. Ask the office.', array( 'status' => 409 ) ); }
	if ( strlen( $phone ) !== 10 || ! preg_match( '/^[6-9]/', $phone ) ) { return new WP_Error( 'phone', 'Enter your 10-digit WhatsApp number', array( 'status' => 400 ) ); }
	if ( strlen( $pw ) < 6 ) { return new WP_Error( 'pw', 'Password must be at least 6 characters', array( 'status' => 400 ) ); }
	if ( username_exists( $phone ) ) { return new WP_Error( 'exists', 'This number already has a login. Ask the office.', array( 'status' => 409 ) ); }
	foreach ( aajii_os_all( 'staff' ) as $s ) {
		if ( $s['id'] !== $sid && aajii_os_phone10( $s['phone'] ?? '' ) === $phone ) { return new WP_Error( 'exists', 'This number belongs to another team member.', array( 'status' => 409 ) ); }
	}
	$staff = aajii_os_get( 'staff', $sid );
	$uid   = wp_insert_user( array(
		'user_login' => $phone, 'user_pass' => $pw, 'display_name' => $staff['name'] ?? $phone, 'first_name' => $staff['name'] ?? '',
		'user_email' => $phone . '@staff.invalid', 'role' => 'aajii_pending',
	) );
	if ( is_wp_error( $uid ) ) { return $uid; }
	$t = function ( $k, $max = 120 ) use ( $r ) { return mb_substr( sanitize_text_field( (string) $r->get_param( $k ) ), 0, $max ); };
	$join = array(
		'staffId' => $sid, 'name' => $staff['name'] ?? '', 'phone' => $phone, 'uid' => (int) $uid, 'at' => aajii_os_ms(),
		'title' => $t( 'title' ), 'email' => sanitize_email( (string) $r->get_param( 'email' ) ), 'address' => $t( 'address', 200 ),
		'emergencyName' => $t( 'emergencyName' ), 'emergencyPhone' => aajii_os_phone10( $r->get_param( 'emergencyPhone' ) ), 'dob' => $t( 'dob', 10 ),
	);
	aajii_os_put( 'joins', $sid, $join );
	aajii_os_put( 'activity', wp_generate_password( 20, false ), array( 'at' => aajii_os_ms(), 'who' => $join['name'], 'whoId' => $sid, 'brand' => '', 'text' => "{$join['name']} asked to join the Office OS ({$phone}) — waiting for approval", 'kind' => 'warn' ) );
	return array( 'ok' => true, 'name' => $join['name'] );
}

function aajii_os_rest_joindecide( WP_REST_Request $r ) {
	$sid  = (string) $r->get_param( 'staffId' );
	$join = aajii_os_valid_key( $sid ) ? aajii_os_get( 'joins', $sid ) : null;
	if ( ! $join ) { return new WP_Error( 'gone', 'This request was already handled', array( 'status' => 404 ) ); }
	$uid = (int) ( $join['uid'] ?? 0 );
	$who = aajii_os_get( 'staff', (string) aajii_os_staff_id() );
	$by  = is_array( $who ) ? ( $who['name'] ?? 'Admin' ) : 'Admin';
	if ( ! $r->get_param( 'approve' ) ) {
		if ( $uid && get_userdata( $uid ) && ! user_can( $uid, 'aajii_office' ) ) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $uid ); }
		aajii_os_remove( 'joins', $sid );
		aajii_os_put( 'activity', wp_generate_password( 20, false ), array( 'at' => aajii_os_ms(), 'who' => $by, 'whoId' => aajii_os_staff_id(), 'brand' => '', 'text' => "Join request from {$join['name']} rejected", 'kind' => '' ) );
		return array( 'ok' => true );
	}
	$u = $uid ? get_userdata( $uid ) : null;
	if ( ! $u ) { aajii_os_remove( 'joins', $sid ); return new WP_Error( 'gone', 'The login for this request is missing. Ask them to fill the link again.', array( 'status' => 404 ) ); }
	$u->set_role( 'aajii_staff' );
	update_user_meta( $uid, 'aajii_staff_id', $sid );
	$staff = aajii_os_get( 'staff', $sid );
	$staff = is_array( $staff ) ? $staff : array();
	$staff['phone']  = $join['phone'];
	$staff['wpUser'] = $uid;
	$staff['uid']    = 'wp' . $uid;
	foreach ( array( 'title', 'email', 'address', 'emergencyName', 'emergencyPhone', 'dob' ) as $k ) { if ( ! empty( $join[ $k ] ) ) { $staff[ $k ] = $join[ $k ]; } }
	aajii_os_put( 'staff', $sid, $staff );
	aajii_os_sync_email( $uid, $staff['email'] ?? '' );
	aajii_os_remove( 'joins', $sid );
	aajii_os_put( 'activity', wp_generate_password( 20, false ), array( 'at' => aajii_os_ms(), 'who' => $by, 'whoId' => aajii_os_staff_id(), 'brand' => '', 'text' => "{$join['name']} approved — can now log in with {$join['phone']}", 'kind' => 'ok' ) );
	return array( 'ok' => true );
}

function aajii_os_join_page( $code ) {
	header( 'Content-Type: text/html; charset=utf-8' );
	$cfg  = array( 'rest' => esc_url_raw( rest_url( 'aajii/v1/join' ) ), 'code' => $code, 'login' => esc_url_raw( wp_login_url( home_url( '/' . AAJII_OS_SLUG . '/' ) ) ), 'logo' => esc_url_raw( plugins_url( 'assets/aajii-logo.png', AAJII_OS_DIR . 'aajii-office-os.php' ) ) );
	$html = file_get_contents( AAJII_OS_DIR . 'app/join.html' );
	echo str_replace( '/*CFG*/', 'window.JOIN=' . wp_json_encode( $cfg ) . ';', $html ); // phpcs:ignore WordPress.Security.EscapeOutput -- static page shipped with the plugin
}
