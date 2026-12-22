<?php
/**
 * Ads data, collected automatically:
 *  - Meta (Facebook / Instagram): Marketing API with a System User token, every 3 hours.
 *  - Google Ads: a Google Ads Script posts the numbers to this site every hour.
 *  - ChatGPT Ads: typed spend for now (or the same webhook later).
 * Token and keys live only in WordPress options; they are never sent to the app.
 */
defined( 'ABSPATH' ) || exit;

function aajii_os_ads_cfg() {
	$c = get_option( 'aajii_os_ads_cfg', array() );
	$c = is_array( $c ) ? $c : array();
	$c += array( 'meta_token' => '', 'meta_accounts' => array( 'AAJII' => '', 'GHARBANOW' => '' ), 'ver' => 'v26.0', 'in_key' => '', 'status' => array() );
	if ( ! $c['in_key'] ) { $c['in_key'] = wp_generate_password( 28, false ); update_option( 'aajii_os_ads_cfg', $c, false ); }
	return $c;
}
function aajii_os_ads_save( $c ) { update_option( 'aajii_os_ads_cfg', $c, false ); }
function aajii_os_ads_in_url() { return add_query_arg( 'key', aajii_os_ads_cfg()['in_key'], rest_url( 'aajii/v1/adsin' ) ); }

function aajii_os_meta_get( $path, $args, $token, $ver ) {
	$args['access_token'] = $token;
	$url = 'https://graph.facebook.com/' . $ver . '/' . ltrim( $path, '/' ) . '?' . http_build_query( $args );
	$res = wp_remote_get( $url, array( 'timeout' => 30 ) );
	if ( is_wp_error( $res ) ) { return $res; }
	$j = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( ! empty( $j['error'] ) ) { return new WP_Error( 'meta', $j['error']['message'] ?? 'Meta error' ); }
	return is_array( $j ) ? $j : array();
}
function aajii_os_meta_actions( $row ) {
	$a = array();
	foreach ( (array) ( $row['actions'] ?? array() ) as $x ) { $a[ $x['action_type'] ] = (float) $x['value']; }
	$leads = max( $a['lead'] ?? 0, $a['onsite_conversion.lead_grouped'] ?? 0, $a['leadgen_grouped'] ?? 0, $a['offsite_conversion.fb_pixel_lead'] ?? 0 );
	$conv  = $a['onsite_conversion.messaging_conversation_started_7d'] ?? 0;
	return array( (int) $leads, (int) $conv );
}
function aajii_os_put_spend( $brand, $platform, $mk, $spend ) {
	$doc = aajii_os_get( 'adspend', $mk ); $doc = is_array( $doc ) ? $doc : array();
	$doc[ $brand ] = isset( $doc[ $brand ] ) && is_array( $doc[ $brand ] ) ? $doc[ $brand ] : array();
	$doc[ $brand ][ $platform ] = array( 'spend' => round( (float) $spend ), 'auto' => true );
	$doc['updatedAt'] = aajii_os_ms(); $doc['updatedBy'] = 'auto';
	aajii_os_put( 'adspend', $mk, $doc );
}

/** Pull Meta numbers for every connected brand. */
function aajii_os_meta_fetch() {
	$c = aajii_os_ads_cfg();
	if ( ! $c['meta_token'] ) { return array( 'ok' => false, 'msg' => 'No Meta token yet' ); }
	$mk  = wp_date( 'Y-m' );
	$out = array();
	foreach ( $c['meta_accounts'] as $brand => $acts ) {
		$list = array_filter( array_map( 'trim', explode( ',', (string) $acts ) ) );
		if ( ! $list ) { continue; }
		$summary = array( 'spend' => 0, 'impressions' => 0, 'reach' => 0, 'clicks' => 0, 'leads' => 0, 'conversations' => 0 );
		$days = array(); $camps = array(); $errs = array(); $cur = 'INR';
		foreach ( $list as $act ) {
			$act = 0 === strpos( $act, 'act_' ) ? $act : 'act_' . preg_replace( '/\D/', '', $act );
			$sum = aajii_os_meta_get( "$act/insights", array( 'fields' => 'spend,impressions,reach,clicks,actions,account_currency', 'date_preset' => 'this_month', 'level' => 'account' ), $c['meta_token'], $c['ver'] );
			if ( is_wp_error( $sum ) ) { $errs[] = $act . ': ' . $sum->get_error_message(); continue; }
			$r = $sum['data'][0] ?? array();
			list( $leads, $conv ) = aajii_os_meta_actions( $r );
			$cur = $r['account_currency'] ?? $cur;
			$summary['spend'] += (float) ( $r['spend'] ?? 0 ); $summary['impressions'] += (int) ( $r['impressions'] ?? 0 ); $summary['reach'] += (int) ( $r['reach'] ?? 0 );
			$summary['clicks'] += (int) ( $r['clicks'] ?? 0 ); $summary['leads'] += $leads; $summary['conversations'] += $conv;
			$d = aajii_os_meta_get( "$act/insights", array( 'fields' => 'spend,impressions,clicks,actions', 'date_preset' => 'last_30d', 'time_increment' => 1, 'level' => 'account', 'limit' => 40 ), $c['meta_token'], $c['ver'] );
			if ( ! is_wp_error( $d ) ) { foreach ( (array) ( $d['data'] ?? array() ) as $x ) { list( $l ) = aajii_os_meta_actions( $x ); $k = $x['date_start']; $days[ $k ] = $days[ $k ] ?? array( 'd' => $k, 'spend' => 0, 'clicks' => 0, 'impr' => 0, 'leads' => 0 ); $days[ $k ]['spend'] += (float) ( $x['spend'] ?? 0 ); $days[ $k ]['clicks'] += (int) ( $x['clicks'] ?? 0 ); $days[ $k ]['impr'] += (int) ( $x['impressions'] ?? 0 ); $days[ $k ]['leads'] += $l; } }
			$status = array();
			$st = aajii_os_meta_get( "$act/campaigns", array( 'fields' => 'id,name,effective_status,daily_budget', 'limit' => 200 ), $c['meta_token'], $c['ver'] );
			if ( ! is_wp_error( $st ) ) { foreach ( (array) ( $st['data'] ?? array() ) as $x ) { $status[ $x['id'] ] = array( $x['effective_status'] ?? '', isset( $x['daily_budget'] ) ? (float) $x['daily_budget'] / 100 : null ); } }
			$cp = aajii_os_meta_get( "$act/insights", array( 'fields' => 'campaign_id,campaign_name,spend,impressions,reach,clicks,ctr,actions', 'date_preset' => 'this_month', 'level' => 'campaign', 'limit' => 200 ), $c['meta_token'], $c['ver'] );
			if ( ! is_wp_error( $cp ) ) {
				foreach ( (array) ( $cp['data'] ?? array() ) as $x ) {
					list( $l, $cv ) = aajii_os_meta_actions( $x ); $sp = (float) ( $x['spend'] ?? 0 );
					$camps[] = array( 'id' => $x['campaign_id'], 'name' => $x['campaign_name'], 'status' => $status[ $x['campaign_id'] ][0] ?? '', 'budget' => $status[ $x['campaign_id'] ][1] ?? null, 'spend' => $sp, 'impr' => (int) ( $x['impressions'] ?? 0 ), 'reach' => (int) ( $x['reach'] ?? 0 ), 'clicks' => (int) ( $x['clicks'] ?? 0 ), 'ctr' => (float) ( $x['ctr'] ?? 0 ), 'leads' => $l, 'conv' => $cv, 'cpl' => $l ? round( $sp / $l ) : null );
				}
			}
		}
		if ( $errs && count( $errs ) === count( $list ) ) { $out[ $brand ] = implode( ' | ', $errs ); continue; }
		$summary['ctr'] = $summary['impressions'] ? $summary['clicks'] / $summary['impressions'] * 100 : 0;
		$summary['cpc'] = $summary['clicks'] ? $summary['spend'] / $summary['clicks'] : 0;
		$summary['cpm'] = $summary['impressions'] ? $summary['spend'] / $summary['impressions'] * 1000 : 0;
		ksort( $days );
		aajii_os_put( 'adsdata', "{$brand}_meta_{$mk}", array( 'brand' => $brand, 'platform' => 'meta', 'month' => $mk, 'currency' => $cur, 'summary' => $summary, 'daily' => array_values( $days ), 'campaigns' => $camps, 'fetchedAt' => aajii_os_ms() ) );
		aajii_os_put_spend( $brand, 'meta', $mk, $summary['spend'] );
		$out[ $brand ] = $errs ? 'ok (some accounts failed: ' . implode( ' | ', $errs ) . ')' : 'ok';
	}
	$c['status']['meta'] = array( 'at' => aajii_os_ms(), 'result' => $out );
	aajii_os_ads_save( $c );
	return array( 'ok' => $out && ! array_filter( $out, function ( $v ) { return 0 !== strpos( $v, 'ok' ); } ), 'result' => $out );
}

add_filter( 'cron_schedules', function ( $s ) { $s['aajii_3h'] = array( 'interval' => 3 * HOUR_IN_SECONDS, 'display' => 'Every 3 hours' ); return $s; } );
add_action( 'init', function () { if ( ! wp_next_scheduled( 'aajii_os_ads_fetch' ) ) { wp_schedule_event( time() + 300, 'aajii_3h', 'aajii_os_ads_fetch' ); } } );
add_action( 'aajii_os_ads_fetch', 'aajii_os_meta_fetch' );

add_action( 'rest_api_init', function () {
	$admin = function () { return aajii_os_is_member() && ( aajii_os_is_founder() || aajii_os_is_os_admin() ); };
	$see   = function () { return aajii_os_is_member() && aajii_os_can_see( 'ads' ); };
	register_rest_route( 'aajii/v1', '/adsconfig', array( 'methods' => array( 'GET', 'POST' ), 'permission_callback' => $admin, 'callback' => 'aajii_os_rest_adsconfig' ) );
	register_rest_route( 'aajii/v1', '/adsrefresh', array( 'methods' => 'POST', 'permission_callback' => $see, 'callback' => function () { return aajii_os_meta_fetch(); } ) );
	register_rest_route( 'aajii/v1', '/adsin', array( 'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => 'aajii_os_rest_adsin' ) );
} );

function aajii_os_rest_adsconfig( WP_REST_Request $r ) {
	$c = aajii_os_ads_cfg();
	if ( 'POST' === $r->get_method() ) {
		$acc = (array) $r->get_param( 'accounts' );
		foreach ( array( 'AAJII', 'GHARBANOW' ) as $b ) { if ( isset( $acc[ $b ] ) ) { $c['meta_accounts'][ $b ] = preg_replace( '/[^0-9a-z_,]/i', '', (string) $acc[ $b ] ); } }
		$tok = trim( (string) $r->get_param( 'token' ) );
		if ( '' !== $tok ) { $c['meta_token'] = $tok; }
		if ( $r->get_param( 'removeToken' ) ) { $c['meta_token'] = ''; }
		if ( $r->get_param( 'newKey' ) ) { $c['in_key'] = wp_generate_password( 28, false ); }
		aajii_os_ads_save( $c );
		$test = $c['meta_token'] ? aajii_os_meta_fetch() : null;
		$c    = aajii_os_ads_cfg();
		return array( 'saved' => true, 'test' => $test ) + aajii_os_ads_public( $c );
	}
	return aajii_os_ads_public( $c );
}
function aajii_os_ads_public( $c ) {
	return array( 'tokenSet' => (bool) $c['meta_token'], 'tokenEnd' => $c['meta_token'] ? substr( $c['meta_token'], -4 ) : '', 'accounts' => $c['meta_accounts'], 'status' => $c['status'], 'googleUrl' => aajii_os_ads_in_url(), 'googleScript' => array( 'AAJII' => aajii_os_google_script( 'AAJII' ), 'GHARBANOW' => aajii_os_google_script( 'GHARBANOW' ) ) );
}

/** Google Ads Script (and any other platform) posts numbers here. */
function aajii_os_rest_adsin( WP_REST_Request $r ) {
	$c = aajii_os_ads_cfg();
	if ( ! hash_equals( $c['in_key'], (string) $r->get_param( 'key' ) ) ) { return new WP_Error( 'key', 'Wrong key', array( 'status' => 401 ) ); }
	$p        = $r->get_json_params(); $p = is_array( $p ) ? $p : array();
	$brand    = in_array( $p['brand'] ?? '', array( 'AAJII', 'GHARBANOW' ), true ) ? $p['brand'] : 'AAJII';
	$platform = in_array( $p['platform'] ?? '', array( 'google', 'chatgpt' ), true ) ? $p['platform'] : 'google';
	if ( 'meta' === ( $p['platform'] ?? '' ) && isset( $p['account'] ) ) { return aajii_os_adsin_meta( $brand, $p, $c ); }
	if ( 'meta' === ( $p['platform'] ?? '' ) && ( isset( $p['rows'] ) || isset( $p['days'] ) ) ) { return aajii_os_adsin_meta_rows( $brand, $p, $c ); }
	$mk       = preg_match( '/^\d{4}-\d{2}$/', (string) ( $p['month'] ?? '' ) ) ? $p['month'] : wp_date( 'Y-m' );
	$s        = (array) ( $p['summary'] ?? array() );
	$num      = function ( $v ) { return is_numeric( $v ) ? $v + 0 : 0; };
	$summary  = array( 'spend' => $num( $s['spend'] ?? 0 ), 'impressions' => (int) $num( $s['impressions'] ?? 0 ), 'clicks' => (int) $num( $s['clicks'] ?? 0 ), 'ctr' => $num( $s['ctr'] ?? 0 ), 'cpc' => $num( $s['cpc'] ?? 0 ), 'leads' => (int) round( $num( $s['conversions'] ?? ( $s['leads'] ?? 0 ) ) ), 'reach' => 0 );
	$daily    = array_slice( array_map( function ( $x ) use ( $num ) { return array( 'd' => substr( sanitize_text_field( (string) ( $x['d'] ?? '' ) ), 0, 10 ), 'spend' => $num( $x['spend'] ?? 0 ), 'clicks' => (int) $num( $x['clicks'] ?? 0 ), 'impr' => (int) $num( $x['impr'] ?? 0 ), 'leads' => (int) round( $num( $x['leads'] ?? 0 ) ) ); }, (array) ( $p['daily'] ?? array() ) ), 0, 40 );
	$camps    = array_slice( array_map( function ( $x ) use ( $num ) { $sp = $num( $x['spend'] ?? 0 ); $l = (int) round( $num( $x['leads'] ?? 0 ) ); return array( 'id' => sanitize_text_field( (string) ( $x['id'] ?? '' ) ), 'name' => mb_substr( sanitize_text_field( (string) ( $x['name'] ?? '' ) ), 0, 120 ), 'status' => sanitize_text_field( (string) ( $x['status'] ?? '' ) ), 'spend' => $sp, 'impr' => (int) $num( $x['impr'] ?? 0 ), 'clicks' => (int) $num( $x['clicks'] ?? 0 ), 'ctr' => $num( $x['ctr'] ?? 0 ), 'leads' => $l, 'cpl' => $l ? round( $sp / $l ) : null ); }, (array) ( $p['campaigns'] ?? array() ) ), 0, 200 );
	aajii_os_put( 'adsdata', "{$brand}_{$platform}_{$mk}", array( 'brand' => $brand, 'platform' => $platform, 'month' => $mk, 'currency' => sanitize_text_field( (string) ( $p['currency'] ?? 'INR' ) ), 'summary' => $summary, 'daily' => $daily, 'campaigns' => $camps, 'fetchedAt' => aajii_os_ms() ) );
	aajii_os_put_spend( $brand, $platform, $mk, $summary['spend'] );
	$c['status'][ $platform . '_' . $brand ] = array( 'at' => aajii_os_ms() ); aajii_os_ads_save( $c );
	return array( 'ok' => true );
}

function aajii_os_google_script( $brand ) {
	$url = aajii_os_ads_in_url();
	return <<<JS
/* AAJII Office OS: sends this Google Ads account's numbers to the Office OS.
   Google Ads → Tools → Bulk actions → Scripts → + → paste → Authorize → Run once → Frequency: Hourly. */
var OS_URL = '$url';
var BRAND  = '$brand';   // AAJII or GHARBANOW

function main() {
  var num = function (v) { return Number(v || 0); };
  var summary = { spend: 0, impressions: 0, clicks: 0, conversions: 0 };
  var campaigns = [];
  var it = AdsApp.search("SELECT campaign.id, campaign.name, campaign.status, metrics.cost_micros, metrics.impressions, metrics.clicks, metrics.ctr, metrics.conversions FROM campaign WHERE segments.date DURING THIS_MONTH AND metrics.impressions > 0");
  while (it.hasNext()) {
    var r = it.next(), sp = num(r.metrics.costMicros) / 1e6;
    campaigns.push({ id: String(r.campaign.id), name: r.campaign.name, status: r.campaign.status, spend: sp, impr: num(r.metrics.impressions), clicks: num(r.metrics.clicks), ctr: num(r.metrics.ctr) * 100, leads: num(r.metrics.conversions) });
    summary.spend += sp; summary.impressions += num(r.metrics.impressions); summary.clicks += num(r.metrics.clicks); summary.conversions += num(r.metrics.conversions);
  }
  summary.ctr = summary.impressions ? summary.clicks / summary.impressions * 100 : 0;
  summary.cpc = summary.clicks ? summary.spend / summary.clicks : 0;
  var daily = [];
  var d = AdsApp.search("SELECT segments.date, metrics.cost_micros, metrics.clicks, metrics.impressions, metrics.conversions FROM customer WHERE segments.date DURING LAST_30_DAYS");
  while (d.hasNext()) { var x = d.next(); daily.push({ d: x.segments.date, spend: num(x.metrics.costMicros) / 1e6, clicks: num(x.metrics.clicks), impr: num(x.metrics.impressions), leads: num(x.metrics.conversions) }); }
  var tz = AdsApp.currentAccount().getTimeZone();
  var payload = { brand: BRAND, platform: 'google', month: Utilities.formatDate(new Date(), tz, 'yyyy-MM'), currency: AdsApp.currentAccount().getCurrencyCode(), summary: summary, daily: daily, campaigns: campaigns };
  var res = UrlFetchApp.fetch(OS_URL, { method: 'post', contentType: 'application/json', payload: JSON.stringify(payload), muteHttpExceptions: true });
  Logger.log('Office OS: ' + res.getResponseCode() + ' ' + res.getContentText());
}
JS;
}

/** Meta numbers forwarded raw by Make.com (Facebook Ads "Make an API Call" → Transform to JSON → HTTP). */
function aajii_os_adsin_meta( $brand, $p, $c ) {
	$dec = function ( $v ) { if ( is_string( $v ) ) { $v = json_decode( $v, true ); } return is_array( $v ) ? $v : array(); };
	$acc   = $dec( $p['account'] ?? array() );
	$daily = $dec( $p['daily'] ?? array() );
	$mk    = wp_date( 'Y-m' );
	$r     = $acc['insights']['data'][0] ?? array();
	list( $leads, $conv ) = aajii_os_meta_actions( $r );
	$summary = array( 'spend' => (float) ( $r['spend'] ?? 0 ), 'impressions' => (int) ( $r['impressions'] ?? 0 ), 'reach' => (int) ( $r['reach'] ?? 0 ), 'clicks' => (int) ( $r['clicks'] ?? 0 ), 'leads' => $leads, 'conversations' => $conv );
	$summary['ctr'] = $summary['impressions'] ? $summary['clicks'] / $summary['impressions'] * 100 : 0;
	$summary['cpc'] = $summary['clicks'] ? $summary['spend'] / $summary['clicks'] : 0;
	$summary['cpm'] = $summary['impressions'] ? $summary['spend'] / $summary['impressions'] * 1000 : 0;
	$camps = array();
	foreach ( (array) ( $acc['campaigns']['data'] ?? array() ) as $x ) {
		$i = $x['insights']['data'][0] ?? null; if ( ! $i ) { continue; }
		list( $l, $cv ) = aajii_os_meta_actions( $i ); $sp = (float) ( $i['spend'] ?? 0 );
		$camps[] = array( 'id' => (string) ( $x['id'] ?? '' ), 'name' => mb_substr( sanitize_text_field( (string) ( $x['name'] ?? '' ) ), 0, 120 ), 'status' => sanitize_text_field( (string) ( $x['effective_status'] ?? '' ) ), 'spend' => $sp, 'impr' => (int) ( $i['impressions'] ?? 0 ), 'reach' => (int) ( $i['reach'] ?? 0 ), 'clicks' => (int) ( $i['clicks'] ?? 0 ), 'ctr' => (float) ( $i['ctr'] ?? 0 ), 'leads' => $l, 'conv' => $cv, 'cpl' => $l ? round( $sp / $l ) : null );
	}
	$days = array();
	foreach ( (array) ( $daily['data'] ?? array() ) as $x ) { list( $l ) = aajii_os_meta_actions( $x ); $days[] = array( 'd' => substr( (string) ( $x['date_start'] ?? '' ), 0, 10 ), 'spend' => (float) ( $x['spend'] ?? 0 ), 'clicks' => (int) ( $x['clicks'] ?? 0 ), 'impr' => (int) ( $x['impressions'] ?? 0 ), 'leads' => $l ); }
	aajii_os_put( 'adsdata', "{$brand}_meta_{$mk}", array( 'brand' => $brand, 'platform' => 'meta', 'month' => $mk, 'currency' => sanitize_text_field( (string) ( $acc['currency'] ?? 'INR' ) ), 'summary' => $summary, 'daily' => $days, 'campaigns' => $camps, 'fetchedAt' => aajii_os_ms(), 'via' => 'make' ) );
	aajii_os_put_spend( $brand, 'meta', $mk, $summary['spend'] );
	$c['status']['meta_' . $brand] = array( 'at' => aajii_os_ms(), 'via' => 'make' ); aajii_os_ads_save( $c );
	return array( 'ok' => true, 'spend' => $summary['spend'], 'campaigns' => count( $camps ) );
}

/** Meta rows from Make.com "Facebook Insights → Get Insights" (+ Array aggregator → Transform to JSON). Campaign rows and/or daily rows; each part may arrive alone. */
function aajii_os_adsin_meta_rows( $brand, $p, $c ) {
	$dec = function ( $v ) { if ( is_string( $v ) ) { $v = json_decode( $v, true ); } if ( isset( $v['array'] ) && is_array( $v['array'] ) ) { $v = $v['array']; } return is_array( $v ) ? array_values( $v ) : array(); };
	$flat = function ( $x ) { return isset( $x['data'] ) && is_array( $x['data'] ) && isset( $x['data'][0] ) ? $x['data'][0] : $x; };
	$mk  = wp_date( 'Y-m' ); $id = "{$brand}_meta_{$mk}";
	$doc = aajii_os_get( 'adsdata', $id ); $doc = is_array( $doc ) ? $doc : array( 'brand' => $brand, 'platform' => 'meta', 'month' => $mk, 'currency' => 'INR', 'summary' => array(), 'daily' => array(), 'campaigns' => array() );
	if ( isset( $p['rows'] ) ) {
		$camps = array(); $sum = array( 'spend' => 0, 'impressions' => 0, 'reach' => 0, 'clicks' => 0, 'leads' => 0, 'conversations' => 0 );
		foreach ( $dec( $p['rows'] ) as $x ) {
			$x = $flat( (array) $x ); list( $l, $cv ) = aajii_os_meta_actions( $x ); $sp = (float) ( $x['spend'] ?? 0 );
			$camps[] = array( 'id' => (string) ( $x['campaign_id'] ?? '' ), 'name' => mb_substr( sanitize_text_field( (string) ( $x['campaign_name'] ?? ( $x['name'] ?? 'Campaign' ) ) ), 0, 120 ), 'status' => '', 'spend' => $sp, 'impr' => (int) ( $x['impressions'] ?? 0 ), 'reach' => (int) ( $x['reach'] ?? 0 ), 'clicks' => (int) ( $x['clicks'] ?? 0 ), 'ctr' => (float) ( $x['ctr'] ?? 0 ), 'leads' => $l, 'conv' => $cv, 'cpl' => $l ? round( $sp / $l ) : null );
			$sum['spend'] += $sp; $sum['impressions'] += (int) ( $x['impressions'] ?? 0 ); $sum['reach'] += (int) ( $x['reach'] ?? 0 ); $sum['clicks'] += (int) ( $x['clicks'] ?? 0 ); $sum['leads'] += $l; $sum['conversations'] += $cv;
		}
		$sum['ctr'] = $sum['impressions'] ? $sum['clicks'] / $sum['impressions'] * 100 : 0; $sum['cpc'] = $sum['clicks'] ? $sum['spend'] / $sum['clicks'] : 0; $sum['cpm'] = $sum['impressions'] ? $sum['spend'] / $sum['impressions'] * 1000 : 0;
		$doc['campaigns'] = $camps; $doc['summary'] = $sum;
		aajii_os_put_spend( $brand, 'meta', $mk, $sum['spend'] );
	}
	if ( isset( $p['days'] ) ) {
		$days = array();
		foreach ( $dec( $p['days'] ) as $x ) { $x = $flat( (array) $x ); list( $l ) = aajii_os_meta_actions( $x ); $days[] = array( 'd' => substr( (string) ( $x['date_start'] ?? '' ), 0, 10 ), 'spend' => (float) ( $x['spend'] ?? 0 ), 'clicks' => (int) ( $x['clicks'] ?? 0 ), 'impr' => (int) ( $x['impressions'] ?? 0 ), 'leads' => $l ); }
		usort( $days, function ( $a, $b ) { return strcmp( $a['d'], $b['d'] ); } );
		$doc['daily'] = $days;
	}
	$doc['fetchedAt'] = aajii_os_ms(); $doc['via'] = 'make';
	aajii_os_put( 'adsdata', $id, $doc );
	$c['status'][ 'meta_' . $brand ] = array( 'at' => aajii_os_ms(), 'via' => 'make' ); aajii_os_ads_save( $c );
	return array( 'ok' => true, 'campaigns' => count( $doc['campaigns'] ), 'days' => count( $doc['daily'] ), 'spend' => $doc['summary']['spend'] ?? 0 );
}
