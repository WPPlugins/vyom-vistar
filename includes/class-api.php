<?php
/**
 * The only place that talks to Vyom Vistar.
 *
 * @package VV_Leads
 */

defined( 'ABSPATH' ) || exit;

/**
 * Small JSON client for the Vyom Vistar WordPress API.
 */
class VV_Leads_Api {

	const DEFAULT_BASE = 'https://api.vyomvistar.com/api/integrations/wordpress/v1';
	const APP_HOST     = 'app.vyomvistar.com';

	/**
	 * API base address, or an empty string when the override in wp-config.php is not safe.
	 *
	 * @return string
	 */
	public static function base() {
		if ( ! defined( 'VV_LEADS_API_BASE' ) ) {
			return self::DEFAULT_BASE;
		}
		$base = rtrim( (string) VV_LEADS_API_BASE, '/' );
		return self::is_safe_url( $base ) ? $base : '';
	}

	/**
	 * Whether a host is this computer. Plain http is allowed only there.
	 *
	 * @param string $host Host name.
	 * @return bool
	 */
	public static function is_local_host( $host ) {
		return in_array( strtolower( (string) $host ), array( 'localhost', '127.0.0.1' ), true );
	}

	/**
	 * Accept https, or http on this computer, with no user name, password or fragment.
	 *
	 * @param string $url Address to check.
	 * @return bool
	 */
	public static function is_safe_url( $url ) {
		// Backslashes, spaces and control characters are read differently by browsers and by PHP.
		if ( ! is_string( $url ) || preg_match( '/[\\\\\s\x00-\x1f\x7f]/', $url ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}
		$scheme = strtolower( $parts['scheme'] );
		return 'https' === $scheme || ( 'http' === $scheme && self::is_local_host( $parts['host'] ) );
	}

	/**
	 * Whether the browser may be sent to this approval page.
	 *
	 * @param string $url Address returned by the API.
	 * @return bool
	 */
	public static function is_approve_url( $url ) {
		if ( ! self::is_safe_url( $url ) ) {
			return false;
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( self::APP_HOST === $host ) {
			return true;
		}
		return self::is_local_host( $host ) && self::is_local_host( wp_parse_url( self::base(), PHP_URL_HOST ) );
	}

	/**
	 * Send one request.
	 *
	 * @param string       $method HTTP method.
	 * @param string       $path   Path after the base.
	 * @param array|string $body   Array to encode, or JSON that is already encoded.
	 * @param string       $key    Site key, when the call needs one.
	 * @return array{status:int,error:string,body:array,retry_after:int} Status 0 means the network failed.
	 */
	public static function request( $method, $path, $body = null, $key = '' ) {
		$result = array(
			'status'      => 0,
			'error'       => 'unavailable',
			'body'        => array(),
			'retry_after' => 0,
		);
		$base   = self::base();
		if ( '' === $base ) {
			$result['error'] = 'bad_address';
			return $result;
		}

		$args = array(
			'method'              => $method,
			'timeout'             => 10,
			'redirection'         => 0,
			'sslverify'           => true,
			'limit_response_size' => 65536,
			// The WordPress default would add the site address to every request.
			'user-agent'          => 'VyomVistarLeads/' . VV_LEADS_VERSION,
			'headers'             => array( 'Accept' => 'application/json' ),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = is_string( $body ) ? $body : wp_json_encode( $body );
		}
		if ( '' !== $key ) {
			$args['headers']['Authorization'] = 'Bearer ' . $key;
		}

		$response = wp_remote_request( $base . $path, $args );
		if ( is_wp_error( $response ) ) {
			return $result;
		}

		$result['status'] = (int) wp_remote_retrieve_response_code( $response );
		$decoded          = json_decode( wp_remote_retrieve_body( $response ), true );
		$result['body']   = is_array( $decoded ) ? $decoded : array();
		$result['error']  = '';
		if ( $result['status'] < 200 || $result['status'] > 299 ) {
			$code            = isset( $result['body']['error'] ) && is_string( $result['body']['error'] ) ? $result['body']['error'] : '';
			$result['error'] = preg_match( '/^[a-z_]{1,40}$/', $code ) ? $code : 'unavailable';
		}

		$after = wp_remote_retrieve_header( $response, 'retry-after' );
		if ( is_string( $after ) && '' !== $after ) {
			$seconds               = ctype_digit( $after ) ? (int) $after : (int) strtotime( $after ) - time();
			$result['retry_after'] = max( 0, min( DAY_IN_SECONDS, $seconds ) );
		}
		return $result;
	}
}
