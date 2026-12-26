<?php
/**
 * Connecting this site to a Vyom Vistar project, and disconnecting it.
 *
 * @package VV_Leads
 */

defined( 'ABSPATH' ) || exit;

/**
 * Connection storage and the sign-in round trip.
 */
class VV_Leads_Connect {

	const OPTION  = 'vv_leads_connection';
	const PENDING = 'vv_leads_connect_';

	/**
	 * Register the admin actions.
	 */
	public static function init() {
		add_action( 'admin_post_vv_leads_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_vv_leads_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_action( 'admin_post_vv_leads_check', array( __CLASS__, 'handle_check' ) );
	}

	/**
	 * The saved connection. Never print it: it holds the site key.
	 *
	 * @return array
	 */
	public static function get() {
		$saved = get_option( self::OPTION );
		return is_array( $saved ) && ! empty( $saved['site_key'] ) ? $saved : array();
	}

	/**
	 * Connection state: none, ok, reconnect (key refused) or moved (the database was copied to another address).
	 *
	 * @return string
	 */
	public static function state() {
		$saved = self::get();
		if ( ! $saved ) {
			return 'none';
		}
		if ( self::site_host() !== $saved['host'] ) {
			return 'moved';
		}
		return 'ok' === $saved['state'] ? 'ok' : 'reconnect';
	}

	/**
	 * Host name of this site.
	 *
	 * @return string
	 */
	private static function site_host() {
		return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Save the connection without autoloading it.
	 *
	 * The key stays inside an array so that the "All Settings" screen of WordPress does not show it.
	 *
	 * @param array $connection Connection.
	 */
	private static function save( $connection ) {
		delete_option( self::OPTION );
		add_option( self::OPTION, $connection, '', false );
	}

	/**
	 * Pause sending because the key was refused. Waiting leads are kept.
	 *
	 * @param string $key The key that was refused.
	 */
	public static function mark_refused( $key ) {
		// The administrator may have connected again while this request was running.
		wp_cache_delete( self::OPTION, 'options' );
		$saved = self::get();
		if ( $saved && hash_equals( $saved['site_key'], $key ) ) {
			$saved['state'] = 'reconnect';
			self::save( $saved );
		}
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $bytes Raw bytes.
	 * @return string
	 */
	private static function base64url( $bytes ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE needs base64url.
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	/**
	 * Step 1: ask Vyom Vistar for an approval page and send the administrator there.
	 */
	public static function handle_connect() {
		VV_Leads_Settings::guard( 'vv_leads_connect' );

		$site_url   = home_url( '/' );
		$return_url = VV_Leads_Settings::url();
		if ( ! VV_Leads_Api::is_safe_url( $site_url ) || ! VV_Leads_Api::is_safe_url( $return_url ) ) {
			VV_Leads_Settings::back( 'needs_https' );
		}
		if ( self::site_host() !== strtolower( (string) wp_parse_url( $return_url, PHP_URL_HOST ) ) ) {
			VV_Leads_Settings::back( 'two_addresses' );
		}

		$state    = self::base64url( random_bytes( 32 ) );
		$verifier = self::base64url( random_bytes( 32 ) );
		$name     = VV_Leads_Field_Mapper::clean_label( get_bloginfo( 'name' ), 100 );
		$answer   = VV_Leads_Api::request(
			'POST',
			'/connect/start',
			array(
				'siteUrl'       => $site_url,
				'returnUrl'     => $return_url,
				'siteName'      => '' !== $name ? $name : self::site_host(),
				'state'         => $state,
				'codeChallenge' => self::base64url( hash( 'sha256', $verifier, true ) ),
				'pluginVersion' => VV_LEADS_VERSION,
			)
		);
		if ( 201 !== $answer['status'] ) {
			$message = self::message_for( $answer );
			VV_Leads_Settings::back( 'unavailable' === $message ? 'connect_unavailable' : $message );
		}

		$request_id  = isset( $answer['body']['requestId'] ) ? $answer['body']['requestId'] : '';
		$approve_url = isset( $answer['body']['approveUrl'] ) ? $answer['body']['approveUrl'] : '';
		if ( ! is_string( $request_id ) || ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $request_id ) || ! VV_Leads_Api::is_approve_url( $approve_url ) ) {
			VV_Leads_Settings::back( 'bad_answer' );
		}

		set_transient(
			self::PENDING . get_current_user_id(),
			array(
				'state'      => $state,
				'verifier'   => $verifier,
				'request_id' => $request_id,
				'expires'    => time() + 10 * MINUTE_IN_SECONDS,
			),
			10 * MINUTE_IN_SECONDS
		);

		$host = (string) wp_parse_url( $approve_url, PHP_URL_HOST );
		add_filter(
			'allowed_redirect_hosts',
			static function ( $hosts ) use ( $host ) {
				$hosts[] = $host;
				return $hosts;
			}
		);
		wp_safe_redirect( $approve_url, 302, 'Vyom Vistar Leads' );
		exit;
	}

	/**
	 * Step 2: the administrator is back from Vyom Vistar with a one-time code.
	 *
	 * There is no WordPress nonce here because the visit starts at Vyom Vistar. The random state,
	 * stored for this administrator only, does the same job.
	 */
	public static function handle_return() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Checked with the state below.
		if ( ! isset( $_GET['vv_state'] ) && ! isset( $_GET['vv_code'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'vyom-vistar' ), '', array( 'response' => 403 ) );
		}
		$state = isset( $_GET['vv_state'] ) && is_string( $_GET['vv_state'] ) ? sanitize_text_field( wp_unslash( $_GET['vv_state'] ) ) : '';
		$code  = isset( $_GET['vv_code'] ) && is_string( $_GET['vv_code'] ) ? sanitize_text_field( wp_unslash( $_GET['vv_code'] ) ) : '';
		// phpcs:enable

		$slot    = self::PENDING . get_current_user_id();
		$pending = get_transient( $slot );
		if ( ! is_array( $pending ) || $pending['expires'] < time() || ! hash_equals( $pending['state'], $state ) ) {
			VV_Leads_Settings::back( 'bad_state' );
		}
		delete_transient( $slot );
		if ( ! preg_match( '/^[A-Za-z0-9_.-]{1,256}$/', $code ) ) {
			VV_Leads_Settings::back( 'invalid_code' );
		}

		$answer = VV_Leads_Api::request(
			'POST',
			'/connect/exchange',
			array(
				'requestId'    => $pending['request_id'],
				'code'         => $code,
				'codeVerifier' => $pending['verifier'],
			)
		);
		if ( 200 !== $answer['status'] ) {
			VV_Leads_Settings::back( self::message_for( $answer ) );
		}
		$key = isset( $answer['body']['siteKey'] ) ? $answer['body']['siteKey'] : '';
		if ( ! is_string( $key ) || ! preg_match( '/^vvwp_[A-Za-z0-9_.-]{16,256}$/', $key ) ) {
			VV_Leads_Settings::back( 'bad_answer' );
		}

		// Waiting leads were meant for the earlier project and site: never send them somewhere else.
		$before  = self::get();
		$project = self::text( $answer['body'], 'projectName' );
		$drop    = $before && ( 'moved' === self::state() || $before['project_name'] !== $project );
		if ( $drop ) {
			VV_Leads_Queue::drop_waiting( 'disconnected' );
		}

		self::save(
			array(
				'site_key'      => $key,
				'connection_id' => self::text( $answer['body'], 'connectionId' ),
				'project_name'  => $project,
				'host'          => self::site_host(),
				'state'         => 'ok',
			)
		);
		VV_Leads_Queue::resume();
		VV_Leads_Settings::sync_fields();
		VV_Leads_Settings::back( 'connected' );
	}

	/**
	 * Disconnect button.
	 */
	public static function handle_disconnect() {
		VV_Leads_Settings::guard( 'vv_leads_disconnect' );
		$told = self::disconnect();
		VV_Leads_Queue::drop_waiting( 'disconnected' );
		VV_Leads_Settings::back( $told ? 'disconnected' : 'disconnected_here' );
	}

	/**
	 * Revoke the key at Vyom Vistar when possible, and always forget it here.
	 *
	 * @return bool Whether Vyom Vistar confirmed it.
	 */
	public static function disconnect() {
		$state = self::state();
		$saved = self::get();
		$told  = true;
		// A copied site must not cut off the original one.
		if ( $saved && 'moved' !== $state ) {
			$answer = VV_Leads_Api::request( 'POST', '/disconnect', null, $saved['site_key'] );
			$told   = in_array( $answer['status'], array( 200, 401 ), true );
		}
		delete_option( self::OPTION );
		return $told;
	}

	/**
	 * Check connection button.
	 */
	public static function handle_check() {
		VV_Leads_Settings::guard( 'vv_leads_check' );
		$saved = self::get();
		if ( ! $saved || 'moved' === self::state() ) {
			VV_Leads_Settings::back( 'not_connected' );
		}
		$answer = VV_Leads_Api::request( 'GET', '/status', null, $saved['site_key'] );
		if ( 401 === $answer['status'] ) {
			self::mark_refused( $saved['site_key'] );
			VV_Leads_Settings::back( 'invalid_key' );
		}
		if ( 200 !== $answer['status'] || empty( $answer['body']['connected'] ) ) {
			VV_Leads_Settings::back( self::message_for( $answer ) );
		}
		$saved['project_name'] = self::text( $answer['body'], 'projectName' );
		$saved['state']        = 'ok';
		self::save( $saved );
		VV_Leads_Queue::resume();
		VV_Leads_Settings::back( 'check_ok' );
	}

	/**
	 * A short plain text value from an API answer.
	 *
	 * @param array  $body Answer.
	 * @param string $name Field.
	 * @return string
	 */
	private static function text( $body, $name ) {
		return isset( $body[ $name ] ) && is_scalar( $body[ $name ] ) ? VV_Leads_Field_Mapper::clean_label( (string) $body[ $name ], 200 ) : '';
	}

	/**
	 * Which message to show for a failed call.
	 *
	 * @param array $answer Result of VV_Leads_Api::request().
	 * @return string
	 */
	private static function message_for( $answer ) {
		if ( 404 === $answer['status'] ) {
			return 'disabled';
		}
		if ( 429 === $answer['status'] ) {
			return 'rate_limited';
		}
		$known = array( 'bad_address', 'invalid_code', 'invalid_request', 'forbidden' );
		return in_array( $answer['error'], $known, true ) ? $answer['error'] : 'unavailable';
	}
}
