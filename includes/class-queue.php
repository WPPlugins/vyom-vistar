<?php
/**
 * Waiting list of leads and the background sender.
 *
 * @package VV_Leads
 */

defined( 'ABSPATH' ) || exit;

/**
 * Queue. A form request only writes one row here; sending happens later in WP-Cron.
 */
class VV_Leads_Queue {

	const DB_VERSION  = '1';
	const SEND_HOOK   = 'vv_leads_send';
	const DAILY_HOOK  = 'vv_leads_cleanup';
	const LOCK        = 'vv_leads_lock';
	const PAUSE       = 'vv_leads_pause_until';
	const MAX_WAITING = 5000;
	const MAX_DONE    = 500;
	const KEEP_DAYS   = 30;
	const MAX_BYTES   = 32000;

	/**
	 * Seconds to wait after each failed try.
	 *
	 * @var int[]
	 */
	const DELAYS = array( 60, 300, 900, 3600, 10800, 21600, 43200, 86400, 86400, 86400 );

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'install' ) );
		add_action( self::SEND_HOOK, array( __CLASS__, 'run' ) );
		add_action( self::DAILY_HOOK, array( __CLASS__, 'cleanup' ) );
	}

	/**
	 * Table name of the current site.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'vv_leads_queue';
	}

	/**
	 * Create the table and the daily cleanup once.
	 */
	public static function install() {
		global $wpdb;
		if ( get_option( 'vv_leads_db_version' ) !== self::DB_VERSION ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$table = self::table();
			dbDelta(
				"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				submission_id char(36) NOT NULL,
				source_key varchar(150) DEFAULT NULL,
				form_key varchar(80) NOT NULL DEFAULT '',
				form_name varchar(200) NOT NULL DEFAULT '',
				status varchar(12) NOT NULL DEFAULT 'waiting',
				reason varchar(40) NOT NULL DEFAULT '',
				phone_end varchar(4) NOT NULL DEFAULT '',
				is_test tinyint(1) NOT NULL DEFAULT 0,
				attempts smallint(5) unsigned NOT NULL DEFAULT 0,
				next_try datetime NOT NULL,
				created_at datetime NOT NULL,
				payload longtext,
				PRIMARY KEY  (id),
				UNIQUE KEY submission_id (submission_id),
				UNIQUE KEY source_key (source_key),
				KEY status_next (status,next_try)
				) {$wpdb->get_charset_collate()};"
			);
			update_option( 'vv_leads_db_version', self::DB_VERSION );
		}
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::DAILY_HOOK );
		}
	}

	/**
	 * Stop the background jobs.
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::SEND_HOOK );
		wp_clear_scheduled_hook( self::DAILY_HOOK );
	}

	/**
	 * Called by the adapters for every real submission. Never throws and never prints.
	 *
	 * @param string   $plugin    Form plugin id of the contract.
	 * @param string   $form_id   Form id.
	 * @param string   $form_name Form title.
	 * @param string   $entry_id  Entry id in the form plugin, or an empty string when it has none.
	 * @param callable $collect   Returns array( fields, page_url ) or a string with the reason to skip. Runs only when the form is on.
	 */
	public static function capture( $plugin, $form_id, $form_name, $entry_id, $collect ) {
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true );
		try {
			$form_key = $plugin . ':' . $form_id;
			$settings = VV_Leads_Settings::get();
			$form     = isset( $settings['forms'][ $form_key ] ) ? $settings['forms'][ $form_key ] : array();
			if ( ! empty( $form['on'] ) && in_array( VV_Leads_Connect::state(), array( 'ok', 'reconnect' ), true ) ) {
				$result = call_user_func( $collect );
				$source = '' !== (string) $entry_id ? $form_key . ':' . $entry_id : null;
				if ( is_string( $result ) ) {
					self::add_row( $form_key, $form_name, $source, '', null, $result );
				} elseif ( is_array( $result ) ) {
					$lead = VV_Leads_Field_Mapper::map( $result[0], $form );
					self::add( $plugin, $form_id, $form_name, $source, $lead, $result[1], false );
				}
			}
		} catch ( \Throwable $error ) {
			// The visitor's form must work even if this plugin does not.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'Vyom Vistar Leads: ' . get_class( $error ) . ' in ' . basename( $error->getFile() ) . ':' . $error->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only; no form data.
			}
		}
		$wpdb->suppress_errors( $quiet );
	}

	/**
	 * Build the request body and store it.
	 *
	 * @param string      $plugin    Form plugin id.
	 * @param string      $form_id   Form id.
	 * @param string      $form_name Form title.
	 * @param string|null $source    Unique name of the entry.
	 * @param array       $lead      Result of the field mapper.
	 * @param string      $page_url  Page with the form.
	 * @param bool        $test      Test lead.
	 * @return int Row id, or 0.
	 */
	public static function add( $plugin, $form_id, $form_name, $source, $lead, $page_url, $test ) {
		$form_name = VV_Leads_Field_Mapper::clean_label( $form_name, 200 );
		$form_name = '' !== $form_name ? $form_name : 'Form ' . $form_id;
		$form_key  = $plugin . ':' . $form_id;
		if ( '' === $lead['phone'] ) {
			return self::add_row( $form_key, $form_name, $source, '', null, 'no_phone' );
		}

		$body = array(
			'submissionId' => self::uuid(),
			'form'         => array(
				'plugin' => $plugin,
				'id'     => (string) $form_id,
				'name'   => $form_name,
			),
			'submittedAt'  => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'phone'        => $lead['phone'],
		);
		if ( '' !== $lead['name'] ) {
			$body['name'] = $lead['name'];
		}
		if ( '' !== $lead['email'] ) {
			$body['email'] = $lead['email'];
		}
		$page_url = self::clean_page_url( $page_url );
		if ( '' !== $page_url ) {
			$body['pageUrl'] = $page_url;
		}
		if ( $test ) {
			$body['test'] = true;
		}
		$body['answers'] = $lead['answers'];

		$payload = self::encode( $body );
		// Shorten long answers step by step until the request fits.
		foreach ( array( 1000, 500, 250, 120, 60, 20 ) as $limit ) {
			if ( strlen( $payload ) <= self::MAX_BYTES ) {
				break;
			}
			foreach ( $body['answers'] as $index => $answer ) {
				$body['answers'][ $index ]['value'] = VV_Leads_Field_Mapper::limit_value( $answer['value'], $limit );
			}
			$payload = self::encode( $body );
		}
		while ( strlen( $payload ) > self::MAX_BYTES && $body['answers'] ) {
			array_pop( $body['answers'] );
			$payload = self::encode( $body );
		}

		$digits = (string) preg_replace( '/\D/', '', $lead['phone'] );
		return self::add_row( $form_key, $form_name, $source, substr( $digits, -3 ), $payload, '', $body['submissionId'], $test );
	}

	/**
	 * Random UUID version 4 from the system's secure random source.
	 *
	 * @return string
	 */
	public static function uuid() {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ord( $bytes[6] ) & 0x0f | 0x40 );
		$bytes[8] = chr( ord( $bytes[8] ) & 0x3f | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
	}

	/**
	 * JSON without escaping Indian languages into six times their length.
	 *
	 * @param array $body Body.
	 * @return string
	 */
	private static function encode( $body ) {
		return (string) wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Page address on this site, keeping only campaign tags from the query.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private static function clean_page_url( $url ) {
		$url   = esc_url_raw( is_string( $url ) ? $url : '', array( 'http', 'https' ) );
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) || strtolower( $parts['host'] ) !== strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
			return '';
		}
		$query = array();
		wp_parse_str( isset( $parts['query'] ) ? $parts['query'] : '', $query );
		$clean = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . ( isset( $parts['path'] ) ? $parts['path'] : '/' );
		foreach ( array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content' ) as $tag ) {
			if ( isset( $query[ $tag ] ) && is_string( $query[ $tag ] ) ) {
				$clean = add_query_arg( $tag, rawurlencode( $query[ $tag ] ), $clean );
			}
		}
		return strlen( $clean ) <= 2000 ? $clean : '';
	}

	/**
	 * Insert a row. A repeated source key is refused by the table, so one entry is sent once.
	 *
	 * @param string      $form_key      Form key.
	 * @param string      $form_name     Form title.
	 * @param string|null $source        Unique name of the entry.
	 * @param string      $phone_end     Last digits of the phone number.
	 * @param string|null $payload       Request body, or null when the lead is skipped.
	 * @param string      $reason        Reason for skipping.
	 * @param string      $submission_id UUID.
	 * @param bool        $test          Test lead.
	 * @return int Row id, or 0.
	 */
	private static function add_row( $form_key, $form_name, $source, $phone_end, $payload, $reason, $submission_id = '', $test = false ) {
		global $wpdb;
		if ( null !== $payload && self::count_waiting() >= self::MAX_WAITING ) {
			$payload = null;
			$reason  = 'queue_full';
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Own table.
		$done = $wpdb->insert(
			self::table(),
			array(
				'submission_id' => '' !== $submission_id ? $submission_id : self::uuid(),
				'source_key'    => null === $source ? null : substr( $source, 0, 150 ),
				'form_key'      => substr( $form_key, 0, 80 ),
				'form_name'     => VV_Leads_Field_Mapper::clean_label( $form_name, 200 ),
				'status'        => null === $payload ? 'skipped' : 'waiting',
				'reason'        => $reason,
				'phone_end'     => $phone_end,
				'is_test'       => $test ? 1 : 0,
				'next_try'      => $now,
				'created_at'    => $now,
				'payload'       => $payload,
			)
		);
		if ( ! $done ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG && $wpdb->last_error ) {
				error_log( 'Vyom Vistar Leads: could not save a lead: ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only.
			}
			return 0;
		}
		$id = (int) $wpdb->insert_id;
		if ( null !== $payload && 'ok' === VV_Leads_Connect::state() ) {
			self::schedule( time() );
			add_action( 'shutdown', array( __CLASS__, 'nudge' ) );
		}
		return $id;
	}

	/**
	 * Start WP-Cron now, so a lead does not wait for the next visitor. Does not wait for an answer.
	 */
	public static function nudge() {
		if ( wp_doing_cron() || ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) || ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ) ) {
			return;
		}
		spawn_cron();
	}

	/**
	 * Make sure the sender runs at this time or earlier.
	 *
	 * @param int $when Unix time.
	 */
	private static function schedule( $when ) {
		$when = max( $when, (int) get_option( self::PAUSE ) );
		$next = wp_next_scheduled( self::SEND_HOOK );
		if ( $next && $next <= $when ) {
			return;
		}
		if ( $next ) {
			wp_unschedule_event( $next, self::SEND_HOOK );
		}
		wp_schedule_single_event( $when, self::SEND_HOOK );
	}

	/**
	 * Number of waiting rows.
	 *
	 * @return int
	 */
	public static function count_waiting() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table; the number must be current.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', self::table(), 'waiting' ) );
	}

	/**
	 * The last deliveries, without answers.
	 *
	 * @param int $limit Number of rows.
	 * @return array
	 */
	public static function latest( $limit = 20 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table; the list must be current.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT form_name, status, reason, phone_end, is_test, attempts, next_try, created_at FROM %i ORDER BY id DESC LIMIT %d', self::table(), $limit ), ARRAY_A );
	}

	/**
	 * Take the lock. The insert and the update both succeed for one process only.
	 *
	 * @return string Token, or an empty string when another process holds the lock.
	 */
	private static function lock() {
		global $wpdb;
		$token = ( time() + 120 ) . ':' . self::uuid();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- add_option() is not atomic.
		$got = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK, $token ) );
		if ( ! $got ) {
			$old = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) );
			if ( (int) $old < time() ) {
				$got = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $token, self::LOCK, $old ) );
			}
		}
		// phpcs:enable
		return $got ? $token : '';
	}

	/**
	 * Release the lock if it is still ours.
	 *
	 * @param string $token Token.
	 */
	private static function unlock( $token ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See lock().
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK, $token ) );
	}

	/**
	 * Send waiting leads for up to 25 seconds.
	 *
	 * @param int $only Send only this row, for the test button.
	 */
	public static function run( $only = 0 ) {
		global $wpdb;
		$only = (int) $only;
		if ( 'ok' !== VV_Leads_Connect::state() ) {
			return;
		}
		if ( (int) get_option( self::PAUSE ) > time() ) {
			self::schedule_next();
			return;
		}
		$token = self::lock();
		if ( '' === $token ) {
			self::schedule( time() + MINUTE_IN_SECONDS );
			return;
		}

		$stop = time() + 25;
		do {
			$now = gmdate( 'Y-m-d H:i:s' );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Own table.
			if ( $only ) {
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND status = 'waiting'", self::table(), $only ) );
			} else {
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'waiting' AND next_try <= %s ORDER BY next_try, id LIMIT 1", self::table(), $now ) );
			}
			// phpcs:enable
		} while ( $row && self::send( $row ) && ! $only && time() < $stop );

		self::unlock( $token );
		self::schedule_next();
	}

	/**
	 * Schedule the sender for the next waiting lead.
	 */
	private static function schedule_next() {
		global $wpdb;
		if ( 'ok' !== VV_Leads_Connect::state() ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
		$next = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(next_try) FROM %i WHERE status = 'waiting'", self::table() ) );
		if ( $next ) {
			self::schedule( max( time() + 1, (int) strtotime( $next . ' UTC' ) ) );
		}
	}

	/**
	 * Send one row and store what happened.
	 *
	 * @param object $row Row.
	 * @return bool Whether to go on with the next row.
	 */
	private static function send( $row ) {
		$connection = VV_Leads_Connect::get();
		if ( ! $connection ) {
			return false;
		}
		// Count the try first: if PHP stops in the middle, this row waits its turn instead of blocking the others.
		$attempts = (int) $row->attempts + 1;
		$delay    = self::DELAYS[ min( $attempts, count( self::DELAYS ) ) - 1 ];
		self::update(
			$row->id,
			array(
				'attempts' => $attempts,
				'next_try' => gmdate( 'Y-m-d H:i:s', time() + $delay ),
			)
		);

		$answer = VV_Leads_Api::request( 'POST', '/leads', self::for_server( (string) $row->payload ), $connection['site_key'] );
		$status = $answer['status'];

		if ( 202 === $status && ! empty( $answer['body']['accepted'] ) ) {
			self::finish( $row->id, 'delivered', empty( $answer['body']['duplicate'] ) ? '' : 'duplicate' );
			return true;
		}
		if ( 401 === $status ) {
			self::update(
				$row->id,
				array(
					'attempts' => (int) $row->attempts,
					'next_try' => gmdate( 'Y-m-d H:i:s' ),
					'reason'   => 'invalid_key',
				)
			);
			VV_Leads_Connect::mark_refused( $connection['site_key'] );
			return false;
		}
		if ( 422 === $status ) {
			self::finish( $row->id, 'skipped', 'phone_required' );
			return true;
		}
		if ( 413 === $status ) {
			self::finish( $row->id, 'failed', 'too_large' );
			return true;
		}
		if ( 400 === $status ) {
			self::finish( $row->id, 'failed', 'invalid_request' );
			return true;
		}

		// Everything else may work later: 429, 5xx, no network, 403 and 404 while the service or the plan is switched off.
		$reason = 'unavailable';
		if ( 429 === $status ) {
			$reason = 'rate_limited';
		} elseif ( 403 === $status ) {
			$reason = 'forbidden';
		} elseif ( 404 === $status ) {
			$reason = 'disabled';
		}
		if ( $attempts > count( self::DELAYS ) ) {
			self::finish( $row->id, 'failed', 'gave_up' );
			return false;
		}
		// A little randomness, so that many sites do not come back in the same second.
		$delay = max( $delay + wp_rand( 0, (int) ( $delay / 10 ) ), $answer['retry_after'] );
		self::update(
			$row->id,
			array(
				'next_try' => gmdate( 'Y-m-d H:i:s', time() + $delay ),
				'reason'   => $reason,
			)
		);
		// The service asked everybody to wait, or is down: leave the other leads alone for now as well.
		update_option( self::PAUSE, time() + max( MINUTE_IN_SECONDS, $answer['retry_after'] ), false );
		return false;
	}

	/**
	 * A server older than plugin 1.1.0 refuses the answer keys, so leave them out until POST /forms has worked.
	 *
	 * @param string $payload Stored body.
	 * @return string
	 */
	private static function for_server( $payload ) {
		if ( 'yes' === get_option( VV_Leads_Settings::FORMS_API ) ) {
			return $payload;
		}
		$body = json_decode( $payload, true );
		if ( ! is_array( $body ) || empty( $body['answers'] ) ) {
			return $payload;
		}
		foreach ( $body['answers'] as $index => $answer ) {
			unset( $body['answers'][ $index ]['key'] );
		}
		return self::encode( $body );
	}

	/**
	 * Close a row and delete its answers.
	 *
	 * @param int    $id     Row id.
	 * @param string $status Final status.
	 * @param string $reason Reason code.
	 */
	private static function finish( $id, $status, $reason ) {
		self::update(
			$id,
			array(
				'status'  => $status,
				'reason'  => $reason,
				'payload' => null,
			)
		);
	}

	/**
	 * Update one row.
	 *
	 * @param int   $id   Row id.
	 * @param array $data Columns.
	 */
	private static function update( $id, $data ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
		$wpdb->update( self::table(), $data, array( 'id' => (int) $id ) );
	}

	/**
	 * Continue after connecting again: everything that waits is due now.
	 */
	public static function resume() {
		global $wpdb;
		delete_option( self::PAUSE );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
		$wpdb->update(
			self::table(),
			array(
				'next_try' => gmdate( 'Y-m-d H:i:s' ),
				'reason'   => '',
			),
			array( 'status' => 'waiting' )
		);
		self::schedule_next();
	}

	/**
	 * Give up on waiting leads and delete their answers, so they cannot reach another project later.
	 *
	 * @param string $reason Reason code.
	 */
	public static function drop_waiting( $reason ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
		$wpdb->update(
			self::table(),
			array(
				'status'  => 'failed',
				'reason'  => $reason,
				'payload' => null,
			),
			array( 'status' => 'waiting' )
		);
		wp_clear_scheduled_hook( self::SEND_HOOK );
		delete_option( self::PAUSE );
	}

	/**
	 * Delete old rows, and restart the sender if its job was lost.
	 */
	public static function cleanup() {
		global $wpdb;
		$table = self::table();
		$old   = gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Own table.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'failed', reason = 'expired', payload = NULL WHERE status = 'waiting' AND created_at < %s", $table, $old ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE status <> 'waiting' AND created_at < %s", $table, gmdate( 'Y-m-d H:i:s', time() - 2 * self::KEEP_DAYS * DAY_IN_SECONDS ) ) );
		$edge = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE status <> 'waiting' ORDER BY id DESC LIMIT 1 OFFSET %d", $table, self::MAX_DONE ) );
		if ( $edge ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE status <> 'waiting' AND id <= %d", $table, $edge ) );
		}
		// phpcs:enable
		self::schedule_next();
	}
}
