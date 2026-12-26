<?php
/**
 * The settings page.
 *
 * @package VV_Leads
 */

defined( 'ABSPATH' ) || exit;

/**
 * One admin page: connection, forms, test lead and the last deliveries.
 */
class VV_Leads_Settings {

	const OPTION = 'vv_leads_settings';
	const SLUG   = 'vyom-vistar-leads';

	const FORMS_API = 'vv_leads_forms_api';
	const LAST_SYNC = 'vv_leads_last_sync';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'styles' ) );
		add_action( 'admin_post_vv_leads_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_vv_leads_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_vv_leads_sync', array( __CLASS__, 'handle_sync' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( VV_LEADS_FILE ), array( __CLASS__, 'links' ) );
	}

	/**
	 * Saved settings.
	 *
	 * @return array{forms:array,delete_on_uninstall:bool}
	 */
	public static function get() {
		$saved = get_option( self::OPTION );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'forms'               => isset( $saved['forms'] ) && is_array( $saved['forms'] ) ? $saved['forms'] : array(),
			'delete_on_uninstall' => ! isset( $saved['delete_on_uninstall'] ) || ! empty( $saved['delete_on_uninstall'] ),
		);
	}

	/**
	 * Address of the page.
	 *
	 * @param array $args Extra query arguments.
	 * @return string
	 */
	public static function url( $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::SLUG ) );
	}

	/**
	 * Stop unless an administrator sent this form from this site.
	 *
	 * @param string $action Nonce action.
	 */
	public static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'vyom-vistar' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Go back to the page with a message code.
	 *
	 * @param string $message Message code.
	 */
	public static function back( $message ) {
		wp_safe_redirect( self::url( array( 'vv_msg' => $message ) ) );
		exit;
	}

	/**
	 * Menu entry.
	 */
	public static function menu() {
		$hook = add_menu_page( 'Vyom Vistar Leads', 'Vyom Vistar', 'manage_options', self::SLUG, array( __CLASS__, 'render' ), 'dashicons-groups', 80 );
		add_action( 'load-' . $hook, array( 'VV_Leads_Connect', 'handle_return' ) );
	}

	/**
	 * Styles for the settings screen only.
	 *
	 * @param string $hook Current admin screen.
	 */
	public static function styles( $hook ) {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_register_style( 'vv-leads-admin', false, array(), VV_LEADS_VERSION );
		wp_enqueue_style( 'vv-leads-admin' );
		wp_add_inline_style( 'vv-leads-admin', '.vv-leads-inline{display:inline-block;margin:0 8px 8px 0}.vv-leads-picks select{max-width:14em}.vv-leads-picks label{margin-right:12px;display:inline-block}' );
	}

	/**
	 * Settings link on the plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'vyom-vistar' ) . '</a>' );
		return $links;
	}

	/**
	 * Suggested text for the privacy policy.
	 */
	public static function privacy() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			'Vyom Vistar Leads',
			'<p>' . esc_html__( 'When you send a form on this site, your name, phone number, email address and answers are sent to Vyom Vistar (vyomvistar.com), which we use to manage enquiries. Passwords, payment and identity numbers and uploaded files are not sent. Sending a form does not sign you up for WhatsApp marketing.', 'vyom-vistar' ) . '</p>'
		);
	}

	/**
	 * Active form plugins.
	 *
	 * @return array Adapter class names keyed by plugin id.
	 */
	public static function adapters() {
		$out = array();
		foreach ( array( 'VV_Leads_Adapter_Fluent_Forms', 'VV_Leads_Adapter_Contact_Form_7', 'VV_Leads_Adapter_WPForms' ) as $class ) {
			if ( $class::active() ) {
				$out[ $class::ID ] = $class;
			}
		}
		return $out;
	}

	/**
	 * Every detected form.
	 *
	 * @return array Form key => array( plugin, id, title, fields ).
	 */
	private static function all_forms() {
		$out = array();
		foreach ( self::adapters() as $plugin => $class ) {
			foreach ( $class::forms() as $id => $form ) {
				$out[ $plugin . ':' . $id ] = array(
					'plugin' => $class::TITLE,
					'id'     => $id,
					'title'  => $form['title'],
					'fields' => $form['fields'],
				);
			}
		}
		return $out;
	}

	/**
	 * Save the form switches and the field choices.
	 */
	public static function handle_save() {
		self::guard( 'vv_leads_save' );
		$settings = self::get();
		$forms    = self::all_forms();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$all  = isset( $_POST['turn_on_all'] );
		$on   = isset( $_POST['on'] ) && is_array( $_POST['on'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['on'] ) ) : array();
		$pick = isset( $_POST['pick'] ) && is_array( $_POST['pick'] ) ? map_deep( wp_unslash( $_POST['pick'] ), 'sanitize_text_field' ) : array();
		$settings['delete_on_uninstall'] = ! empty( $_POST['delete_on_uninstall'] );
		// phpcs:enable

		$saved = array();
		foreach ( $forms as $key => $form ) {
			$choosable = array();
			foreach ( $form['fields'] as $field ) {
				if ( VV_Leads_Field_Mapper::can_choose( $field ) ) {
					$choosable[] = (string) $field['key'];
				}
			}
			$row = array( 'on' => $all || in_array( $key, $on, true ) );
			foreach ( array( 'name', 'phone', 'email' ) as $role ) {
				$value        = isset( $pick[ $key ][ $role ] ) && is_string( $pick[ $key ][ $role ] ) ? $pick[ $key ][ $role ] : '';
				$row[ $role ] = in_array( $value, $choosable, true ) ? $value : '';
			}
			$saved[ $key ] = $row;
		}
		$settings['forms'] = $saved;
		update_option( self::OPTION, $settings );
		self::sync_fields();
		self::back( 'saved' );
	}

	/**
	 * Sync fields button.
	 */
	public static function handle_sync() {
		self::guard( 'vv_leads_sync' );
		if ( 'ok' !== VV_Leads_Connect::state() ) {
			self::back( 'not_connected' );
		}
		self::sync_fields();
		self::back( 'synced' );
	}

	/**
	 * Send the fields of the switched-on forms, so Vyom Vistar can make matching CRM fields.
	 * The result is kept for the settings screen.
	 */
	public static function sync_fields() {
		$connection = VV_Leads_Connect::get();
		if ( ! $connection || 'ok' !== VV_Leads_Connect::state() ) {
			return;
		}
		$settings = self::get();
		$adapters = self::adapters();
		$forms    = array();
		foreach ( self::all_forms() as $key => $form ) {
			$saved = isset( $settings['forms'][ $key ] ) ? $settings['forms'][ $key ] : array();
			if ( empty( $saved['on'] ) || count( $forms ) >= 30 ) {
				continue;
			}
			list( $plugin ) = explode( ':', $key, 2 );
			if ( ! isset( $adapters[ $plugin ] ) ) {
				continue;
			}
			$title   = VV_Leads_Field_Mapper::clean_label( $form['title'], 200 );
			$forms[] = array(
				'plugin' => $plugin,
				'id'     => (string) $form['id'],
				'name'   => '' !== $title ? $title : 'Form ' . $form['id'],
				'fields' => VV_Leads_Field_Mapper::definitions( $form['fields'], $saved ),
			);
		}
		// Stay under 64 KB: options go first, then whole forms.
		$body = wp_json_encode( array( 'forms' => $forms ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		foreach ( $forms as $f => $form ) {
			if ( strlen( $body ) <= 64000 ) {
				break;
			}
			foreach ( $form['fields'] as $i => $field ) {
				if ( isset( $field['options'] ) ) {
					$forms[ $f ]['fields'][ $i ]['options'] = array_slice( $field['options'], 0, 10 );
				}
			}
			$body = wp_json_encode( array( 'forms' => $forms ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}
		while ( strlen( $body ) > 64000 && $forms ) {
			array_pop( $forms );
			$body = wp_json_encode( array( 'forms' => $forms ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}

		$answer = VV_Leads_Api::request( 'POST', '/forms', $body, $connection['site_key'] );
		$result = array(
			'time'   => time(),
			'status' => 'failed',
		);
		if ( 200 === $answer['status'] ) {
			update_option( self::FORMS_API, 'yes', false );
			$result['status'] = 'ok';
			foreach ( array( 'crmEnabled', 'created', 'linked', 'skipped' ) as $name ) {
				$value            = isset( $answer['body'][ $name ] ) ? $answer['body'][ $name ] : 0;
				$result[ $name ] = 'crmEnabled' === $name ? ! empty( $value ) : absint( $value );
			}
		} elseif ( 404 === $answer['status'] ) {
			update_option( self::FORMS_API, 'no', false );
			$result['status'] = 'old_server';
		} elseif ( 401 === $answer['status'] ) {
			VV_Leads_Connect::mark_refused( $connection['site_key'] );
		}
		update_option( self::LAST_SYNC, $result, false );
	}

	/**
	 * Send a test lead to the administrator's own phone number.
	 */
	public static function handle_test() {
		self::guard( 'vv_leads_test' );
		if ( 'ok' !== VV_Leads_Connect::state() ) {
			self::back( 'not_connected' );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$phone = isset( $_POST['test_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['test_phone'] ) ) : '';
		$count = strlen( (string) preg_replace( '/\D/', '', $phone ) );
		if ( ! preg_match( '/^\+?[0-9\s\-]{10,20}$/', $phone ) || $count < 10 || $count > 15 ) {
			self::back( 'test_phone' );
		}
		$adapters = array_keys( self::adapters() );
		$user     = wp_get_current_user();
		$id       = VV_Leads_Queue::add(
			$adapters ? $adapters[0] : 'fluent-forms',
			'test',
			'Test lead',
			null,
			array(
				'name'    => 'Test lead from ' . VV_Leads_Field_Mapper::clean_label( get_bloginfo( 'name' ), 150 ),
				'phone'   => $phone,
				'email'   => is_email( $user->user_email ) ? $user->user_email : '',
				'answers' => array(
					array(
						'label' => 'Message',
						'value' => 'This is a test lead sent from the WordPress plugin.',
					),
				),
			),
			home_url( '/' ),
			true
		);
		if ( $id ) {
			VV_Leads_Queue::run( $id );
		}
		self::back( 'test_sent' );
	}

	/**
	 * Messages for codes in the address. Only known codes are shown.
	 *
	 * @return array
	 */
	private static function messages() {
		return array(
			'connected'         => array( 'success', __( 'Connected. New enquiries from the forms you switch on will be sent to Vyom Vistar.', 'vyom-vistar' ) ),
			'disconnected'      => array( 'success', __( 'Disconnected. Nothing more will be sent.', 'vyom-vistar' ) ),
			'disconnected_here' => array( 'warning', __( 'Disconnected on this site. Vyom Vistar could not be reached, so also remove the site in your Vyom Vistar project.', 'vyom-vistar' ) ),
			'saved'             => array( 'success', __( 'Saved.', 'vyom-vistar' ) ),
			'check_ok'          => array( 'success', __( 'The connection works.', 'vyom-vistar' ) ),
			'test_sent'         => array( 'info', __( 'Test lead sent. Its result is at the top of Recent deliveries.', 'vyom-vistar' ) ),
			'test_phone'        => array( 'error', __( 'Enter your own phone number with 10 to 15 digits, for example +91 98765 43210.', 'vyom-vistar' ) ),
			'not_connected'     => array( 'error', __( 'Connect to Vyom Vistar first.', 'vyom-vistar' ) ),
			'needs_https'       => array( 'error', __( 'Your site must use https to connect.', 'vyom-vistar' ) ),
			'two_addresses'     => array( 'error', __( 'Your WordPress Address and Site Address use different domains. Make them the same under Settings, General, then try again.', 'vyom-vistar' ) ),
			'bad_state'         => array( 'error', __( 'This sign-in link is not valid or has expired. Click Connect to try again.', 'vyom-vistar' ) ),
			'invalid_code'      => array( 'error', __( 'The sign-in has expired. Click Connect to try again.', 'vyom-vistar' ) ),
			'invalid_key'       => array( 'error', __( 'Vyom Vistar no longer accepts this site. Click Connect again.', 'vyom-vistar' ) ),
			'invalid_request'   => array( 'error', __( 'Vyom Vistar refused the request. Please update the plugin and try again.', 'vyom-vistar' ) ),
			'forbidden'         => array( 'error', __( 'Your Vyom Vistar account cannot connect this site. Check that you are an administrator of the project and that your plan includes it.', 'vyom-vistar' ) ),
			'disabled'          => array( 'error', __( 'Connecting WordPress sites is not available right now.', 'vyom-vistar' ) ),
			'rate_limited'      => array( 'error', __( 'Too many tries. Wait a minute and try again.', 'vyom-vistar' ) ),
			'bad_answer'        => array( 'error', __( 'Vyom Vistar sent an answer this plugin does not understand. Please try again later.', 'vyom-vistar' ) ),
			'bad_address'       => array( 'error', __( 'The VV_LEADS_API_BASE setting in wp-config.php is not a safe address.', 'vyom-vistar' ) ),
			'unavailable'       => array( 'error', __( 'Vyom Vistar could not be reached. Please try again in a few minutes.', 'vyom-vistar' ) ),
			'connect_unavailable' => array( 'error', __( 'Vyom Vistar could not be reached. Connecting WordPress sites may not be available for your account yet. Please try again later or contact Vyom Vistar support.', 'vyom-vistar' ) ),
			'synced'            => array( 'info', __( 'Fields sent to Vyom Vistar. The result is shown under Forms.', 'vyom-vistar' ) ),
		);
	}

	/**
	 * Plain words for a delivery.
	 *
	 * @param array $row Row.
	 * @return string
	 */
	private static function describe( $row ) {
		$reasons = array(
			'duplicate'       => __( 'Already received earlier', 'vyom-vistar' ),
			'no_phone'        => __( 'No phone number in the form', 'vyom-vistar' ),
			'phone_required'  => __( 'Vyom Vistar needs a valid phone number', 'vyom-vistar' ),
			'do_not_store'    => __( 'The form asks that answers are not stored', 'vyom-vistar' ),
			'queue_full'      => __( 'Too many leads waiting', 'vyom-vistar' ),
			'too_large'       => __( 'Too large', 'vyom-vistar' ),
			'invalid_request' => __( 'Refused by Vyom Vistar', 'vyom-vistar' ),
			'invalid_key'     => __( 'Waiting until you connect again', 'vyom-vistar' ),
			'rate_limited'    => __( 'Vyom Vistar is busy, will try again', 'vyom-vistar' ),
			'unavailable'     => __( 'Vyom Vistar not reachable, will try again', 'vyom-vistar' ),
			'forbidden'       => __( 'Not allowed by your plan, will try again', 'vyom-vistar' ),
			'disabled'        => __( 'Switched off at Vyom Vistar, will try again', 'vyom-vistar' ),
			'gave_up'         => __( 'Gave up after many tries', 'vyom-vistar' ),
			'expired'         => __( 'Waited too long', 'vyom-vistar' ),
			'disconnected'    => __( 'Site was disconnected', 'vyom-vistar' ),
		);
		$status  = array(
			'waiting'   => __( 'Waiting', 'vyom-vistar' ),
			'delivered' => __( 'Delivered', 'vyom-vistar' ),
			'skipped'   => __( 'Skipped', 'vyom-vistar' ),
			'failed'    => __( 'Failed', 'vyom-vistar' ),
		);
		$text = isset( $status[ $row['status'] ] ) ? $status[ $row['status'] ] : $row['status'];
		if ( isset( $reasons[ $row['reason'] ] ) ) {
			$text .= ': ' . $reasons[ $row['reason'] ];
		}
		return $text;
	}

	/**
	 * Reminder on the dashboard and the plugins screen when leads cannot be sent.
	 */
	public static function notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! current_user_can( 'manage_options' ) || ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) ) {
			return;
		}
		$state = VV_Leads_Connect::state();
		if ( 'reconnect' === $state || 'moved' === $state ) {
			$text = __( 'Vyom Vistar Leads has stopped sending enquiries. Connect again to continue.', 'vyom-vistar' );
		} elseif ( 'none' === $state && 'plugins' === $screen->id ) {
			$text = __( 'Vyom Vistar Leads is not connected yet.', 'vyom-vistar' );
		} else {
			return;
		}
		printf( '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>', esc_html( $text ), esc_url( self::url() ), esc_html__( 'Open settings', 'vyom-vistar' ) );
	}

	/**
	 * A post button for an admin action.
	 *
	 * @param string $action Action.
	 * @param string $label  Button text.
	 * @param string $class  Button class.
	 * @param string $extra  Extra fields, already escaped.
	 */
	private static function button( $action, $label, $class = 'button', $extra = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="vv-leads-inline">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action );
		echo $extra; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts by the caller.
		submit_button( $label, $class, 'submit', false );
		echo '</form>';
	}

	/**
	 * Draw the page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$state      = VV_Leads_Connect::state();
		$connection = VV_Leads_Connect::get();
		$settings   = self::get();
		$messages   = self::messages();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a fixed message.
		$code = isset( $_GET['vv_msg'] ) ? sanitize_key( wp_unslash( $_GET['vv_msg'] ) ) : '';
		echo '<div class="wrap"><h1>' . esc_html__( 'Vyom Vistar Leads', 'vyom-vistar' ) . '</h1>';
		if ( isset( $messages[ $code ] ) ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $messages[ $code ][0] ), esc_html( $messages[ $code ][1] ) );
		}

		echo '<h2>' . esc_html__( 'Connection', 'vyom-vistar' ) . '</h2>';
		if ( 'ok' === $state ) {
			/* translators: %s: Vyom Vistar project name. */
			echo '<p><span class="dashicons dashicons-yes-alt" aria-hidden="true" style="color:#008a20"></span> ' . esc_html( sprintf( __( 'Connected to the project %s.', 'vyom-vistar' ), $connection['project_name'] ) ) . '</p>';
			self::button( 'vv_leads_check', __( 'Check connection', 'vyom-vistar' ) );
			echo '<details><summary>' . esc_html__( 'Disconnect', 'vyom-vistar' ) . '</summary><p>' . esc_html__( 'New enquiries will no longer be sent. Enquiries still waiting here are dropped. Your forms keep working.', 'vyom-vistar' ) . '</p>';
			self::button( 'vv_leads_disconnect', __( 'Disconnect this site', 'vyom-vistar' ), 'delete' );
			echo '</details>';
		} else {
			if ( 'reconnect' === $state ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Vyom Vistar no longer accepts this site. New enquiries are kept here and sent after you connect again.', 'vyom-vistar' ) . '</p></div>';
			} elseif ( 'moved' === $state ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This site has a new address, or is a copy of another site. Connect again to send enquiries from here.', 'vyom-vistar' ) . '</p></div>';
			} else {
				echo '<p>' . esc_html__( 'Click Connect, sign in to Vyom Vistar and pick a project. That is all.', 'vyom-vistar' ) . '</p>';
			}
			self::button( 'vv_leads_connect', 'none' === $state ? __( 'Connect to Vyom Vistar', 'vyom-vistar' ) : __( 'Connect again', 'vyom-vistar' ), 'primary' );
			if ( 'none' !== $state ) {
				self::button( 'vv_leads_disconnect', __( 'Disconnect', 'vyom-vistar' ), 'delete' );
			}
		}

		self::render_forms( $settings );

		if ( 'ok' === $state ) {
			echo '<h2>' . esc_html__( 'Send a test lead', 'vyom-vistar' ) . '</h2><p>' . esc_html__( 'Use your own number. The lead is marked as a test in Vyom Vistar.', 'vyom-vistar' ) . '</p>';
			$extra = '<label for="vv-test-phone">' . esc_html__( 'Your phone number', 'vyom-vistar' ) . '</label> <input type="tel" id="vv-test-phone" name="test_phone" required autocomplete="tel" placeholder="+91 98765 43210"> ';
			self::button( 'vv_leads_test', __( 'Send test lead', 'vyom-vistar' ), 'secondary', $extra );
		}

		self::render_log();
		echo '</div>';
	}

	/**
	 * Form list.
	 *
	 * @param array $settings Settings.
	 */
	private static function render_forms( $settings ) {
		echo '<h2>' . esc_html__( 'Forms', 'vyom-vistar' ) . '</h2>';
		$forms = self::all_forms();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="vv_leads_save">';
		wp_nonce_field( 'vv_leads_save' );
		if ( ! $forms ) {
			echo '<p>' . esc_html__( 'No forms found. Install Fluent Forms, Contact Form 7 or WPForms and create a form.', 'vyom-vistar' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Switch on the forms whose enquiries should go to Vyom Vistar. New forms stay off until you switch them on. Name, phone and email are found automatically; change them only if they are wrong. Enquiries without a phone number are skipped.', 'vyom-vistar' ) . '</p>';
			echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Send', 'vyom-vistar' ) . '</th><th scope="col">' . esc_html__( 'Form', 'vyom-vistar' ) . '</th><th scope="col">' . esc_html__( 'Fields used', 'vyom-vistar' ) . '</th></tr></thead><tbody>';
			foreach ( $forms as $key => $form ) {
				$saved = isset( $settings['forms'][ $key ] ) ? $settings['forms'][ $key ] : array();
				$id    = 'vv-form-' . md5( $key );
				$title = '' !== trim( (string) $form['title'] ) ? $form['title'] : '#' . $form['id'];
				echo '<tr><td><input type="checkbox" id="' . esc_attr( $id ) . '" name="on[]" value="' . esc_attr( $key ) . '"' . checked( ! empty( $saved['on'] ), true, false ) . '></td>';
				echo '<td><label for="' . esc_attr( $id ) . '"><strong>' . esc_html( $title ) . '</strong></label><br><span class="description">' . esc_html( $form['plugin'] ) . '</span></td><td class="vv-leads-picks">';
				$guess = VV_Leads_Field_Mapper::guess( $form['fields'] );
				$roles = array(
					'name'  => __( 'Name', 'vyom-vistar' ),
					'phone' => __( 'Phone', 'vyom-vistar' ),
					'email' => __( 'Email', 'vyom-vistar' ),
				);
				foreach ( $roles as $role => $label ) {
					$auto = $guess[ $role ] ? implode( ' + ', $guess[ $role ] ) : __( 'not found', 'vyom-vistar' );
					/* translators: %s: field label. */
					$auto_text = sprintf( __( 'Automatic (%s)', 'vyom-vistar' ), $auto );
					echo '<label>' . esc_html( $label ) . ' <select name="pick[' . esc_attr( $key ) . '][' . esc_attr( $role ) . ']"><option value="">' . esc_html( $auto_text ) . '</option>';
					foreach ( $form['fields'] as $field ) {
						if ( VV_Leads_Field_Mapper::can_choose( $field ) ) {
							$value = (string) $field['key'];
							echo '<option value="' . esc_attr( $value ) . '"' . selected( isset( $saved[ $role ] ) ? $saved[ $role ] : '', $value, false ) . '>' . esc_html( VV_Leads_Field_Mapper::field_title( $field ) ) . '</option>';
						}
					}
					echo '</select></label>';
				}
				$synced = VV_Leads_Field_Mapper::definitions( $form['fields'], $saved );
				if ( $synced ) {
					$names = array();
					foreach ( $synced as $one ) {
						$names[] = $one['label'] . ' (' . $one['type'] . ')';
					}
					echo '<br><span class="description">' . esc_html__( 'Other fields sent with every enquiry and kept as CRM fields:', 'vyom-vistar' ) . ' ' . esc_html( implode( ', ', $names ) ) . '</span>';
				}
				if ( ! $guess['phone'] && empty( $saved['phone'] ) ) {
					echo '<br><span class="description">' . esc_html__( 'No phone field found: choose one, or enquiries from this form are skipped.', 'vyom-vistar' ) . '</span>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		self::render_sync();
		echo '<p><label><input type="checkbox" name="delete_on_uninstall" value="1"' . checked( $settings['delete_on_uninstall'], true, false ) . '> ' . esc_html__( 'Delete all settings and history when the plugin is deleted', 'vyom-vistar' ) . '</label></p>';
		submit_button( __( 'Save', 'vyom-vistar' ), 'primary', 'submit', false );
		if ( $forms ) {
			echo ' ';
			submit_button( __( 'Turn on all forms', 'vyom-vistar' ), 'secondary', 'turn_on_all', false );
		}
		echo '</form>';
		if ( $forms && 'ok' === VV_Leads_Connect::state() ) {
			echo '<p>';
			self::button( 'vv_leads_sync', __( 'Sync fields', 'vyom-vistar' ) );
			echo '</p>';
		}
	}

	/**
	 * Result of the last field sync.
	 */
	private static function render_sync() {
		$last = get_option( self::LAST_SYNC );
		if ( ! is_array( $last ) || 'ok' !== VV_Leads_Connect::state() ) {
			return;
		}
		if ( 'ok' === $last['status'] ) {
			$text = empty( $last['crmEnabled'] )
				? __( 'Fields were sent. CRM is not switched on for this project, so no CRM fields were made; answers are still kept with each lead.', 'vyom-vistar' )
				/* translators: 1: created, 2: linked, 3: skipped. */
				: sprintf( __( 'CRM fields: %1$d created, %2$d matched to existing fields, %3$d skipped. You can rename or switch off fields in the CRM settings of Vyom Vistar.', 'vyom-vistar' ), $last['created'], $last['linked'], $last['skipped'] );
		} elseif ( 'old_server' === $last['status'] ) {
			$text = __( 'Vyom Vistar does not make CRM fields from forms yet. Answers are still sent with each lead.', 'vyom-vistar' );
		} else {
			$text = __( 'Fields could not be sent to Vyom Vistar. Answers are still sent with each lead. Try Sync fields later.', 'vyom-vistar' );
		}
		echo '<p class="description">' . esc_html( $text ) . '</p>';
	}

	/**
	 * Last 20 deliveries, without answers or full phone numbers.
	 */
	private static function render_log() {
		echo '<h2>' . esc_html__( 'Recent deliveries', 'vyom-vistar' ) . '</h2>';
		$rows    = VV_Leads_Queue::latest( 20 );
		$waiting = VV_Leads_Queue::count_waiting();
		if ( $waiting ) {
			/* translators: %d: number of leads. */
			echo '<p>' . esc_html( sprintf( _n( '%d enquiry is waiting to be sent.', '%d enquiries are waiting to be sent.', $waiting, 'vyom-vistar' ), $waiting ) ) . '</p>';
		}
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'Nothing sent yet.', 'vyom-vistar' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Time', 'vyom-vistar' ) . '</th><th scope="col">' . esc_html__( 'Form', 'vyom-vistar' ) . '</th><th scope="col">' . esc_html__( 'Phone', 'vyom-vistar' ) . '</th><th scope="col">' . esc_html__( 'Result', 'vyom-vistar' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$when  = get_date_from_gmt( $row['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
			$phone = '' !== $row['phone_end'] ? '••• ' . $row['phone_end'] : '';
			$form  = $row['form_name'] . ( $row['is_test'] ? ' (' . __( 'test', 'vyom-vistar' ) . ')' : '' );
			echo '<tr><td>' . esc_html( $when ) . '</td><td>' . esc_html( $form ) . '</td><td>' . esc_html( $phone ) . '</td><td>' . esc_html( self::describe( $row ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
