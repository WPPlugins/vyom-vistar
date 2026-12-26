<?php
/**
 * WPForms, free and paid.
 *
 * @package VV_Leads
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads WPForms submissions.
 */
class VV_Leads_Adapter_WPForms {

	const ID    = 'wpforms';
	const TITLE = 'WPForms';

	const TYPES = array(
		'name'                 => 'name',
		'email'                => 'email',
		'phone'                => 'phone',
		'select'               => 'choice',
		'radio'                => 'choice',
		'checkbox'             => 'choice',
		'payment-select'       => 'choice',
		'payment-multiple'     => 'choice',
		'payment-checkbox'     => 'choice',
		'ranking'              => 'choice',
		'file-upload'          => 'file',
		'camera'               => 'file',
		'signature'            => 'file',
		'gdpr-checkbox'        => 'consent',
		'password'             => 'secret',
		'credit-card'          => 'secret',
		'stripe-credit-card'   => 'secret',
		'square'               => 'secret',
		'authorize_net'        => 'secret',
		'paypal-commerce'      => 'secret',
		'hidden'               => 'hidden',
		'captcha'              => 'skip',
		'divider'              => 'skip',
		'html'                 => 'skip',
		'content'              => 'skip',
		'pagebreak'            => 'skip',
		'entry-preview'        => 'skip',
		'internal-information' => 'skip',
		'layout'               => 'skip',
		'repeater'             => 'skip',
		'map'                  => 'skip',
	);

	/**
	 * Listen for submissions.
	 */
	public static function init() {
		add_action( 'wpforms_process_complete', array( __CLASS__, 'on_submit' ), 20, 4 );
	}

	/**
	 * Whether the form plugin is active.
	 *
	 * @return bool
	 */
	public static function active() {
		return function_exists( 'wpforms' );
	}

	/**
	 * Forms of this plugin with their fields.
	 *
	 * @return array Form id => array( title, fields ).
	 */
	public static function forms() {
		$forms = array();
		$posts = get_posts(
			array(
				'post_type'        => 'wpforms',
				'post_status'      => 'publish',
				'numberposts'      => 200,
				'suppress_filters' => false,
			)
		);
		foreach ( $posts as $post ) {
			$data   = json_decode( $post->post_content, true );
			$fields = array();
			foreach ( isset( $data['fields'] ) && is_array( $data['fields'] ) ? $data['fields'] : array() as $id => $field ) {
				$fields[] = self::field( $id, $field, array() );
			}
			$forms[ $post->ID ] = array(
				'title'  => $post->post_title,
				'fields' => $fields,
			);
		}
		return $forms;
	}

	/**
	 * A form was submitted. WPForms does not run this hook for entries marked as spam.
	 *
	 * @param array $fields    Fields with formatted values.
	 * @param array $entry     Raw request.
	 * @param array $form_data Form definition.
	 * @param int   $entry_id  Entry id. It is 0 in the free version.
	 */
	public static function on_submit( $fields, $entry, $form_data, $entry_id ) {
		if ( empty( $form_data['id'] ) || ! is_array( $fields ) || ! empty( $form_data['spam_reason'] ) ) {
			return;
		}
		VV_Leads_Queue::capture(
			self::ID,
			(string) $form_data['id'],
			isset( $form_data['settings']['form_title'] ) ? (string) $form_data['settings']['form_title'] : '',
			$entry_id ? (string) $entry_id : '',
			static function () use ( $fields, $form_data ) {
				$out = array();
				foreach ( $fields as $id => $submitted ) {
					if ( is_array( $submitted ) ) {
						$out[] = self::field( $id, isset( $form_data['fields'][ $id ] ) ? (array) $form_data['fields'][ $id ] : array(), $submitted );
					}
				}
				$page = isset( $form_data['entry_meta']['page_url'] ) ? $form_data['entry_meta']['page_url'] : '';
				return array( $out, (string) $page );
			}
		);
	}

	/**
	 * CRM field type for a WPForms field type.
	 *
	 * @param string $kind  WPForms type.
	 * @param array  $setup Field definition.
	 * @return string
	 */
	private static function kind( $kind, $setup ) {
		$map = array(
			'textarea'         => 'textarea',
			'richtext'         => 'textarea',
			'address'          => 'textarea',
			'likert_scale'     => 'textarea',
			'number'           => 'number',
			'number-slider'    => 'number',
			'email'            => 'email',
			'phone'            => 'phone',
			'url'              => 'url',
			'date-time'        => 'date',
			'radio'            => 'radio',
			'payment-multiple' => 'radio',
			'checkbox'         => 'checkbox',
			'payment-checkbox' => 'checkbox',
			'gdpr-checkbox'    => 'boolean',
		);
		if ( in_array( $kind, array( 'select', 'payment-select' ), true ) ) {
			return empty( $setup['multiple'] ) ? 'dropdown' : 'multi-select';
		}
		return isset( $map[ $kind ] ) ? $map[ $kind ] : 'text';
	}

	/**
	 * One field.
	 *
	 * @param int|string $id        Field id.
	 * @param array      $setup     Field definition.
	 * @param array      $submitted Formatted field of the submission, or an empty array.
	 * @return array
	 */
	private static function field( $id, $setup, $submitted ) {
		$kind  = isset( $submitted['type'] ) ? $submitted['type'] : ( isset( $setup['type'] ) ? $setup['type'] : '' );
		$type  = is_string( $kind ) && isset( self::TYPES[ $kind ] ) ? self::TYPES[ $kind ] : 'text';
		$label = isset( $setup['label'] ) && '' !== $setup['label'] ? $setup['label'] : ( isset( $submitted['name'] ) ? $submitted['name'] : '' );
		// The second and later rows of a repeater have ids such as 5_2.
		if ( '' !== $label && preg_match( '/^\d+_(\d+)$/', (string) $id, $match ) ) {
			$label .= ' (' . $match[1] . ')';
		}
		$item = array(
			'key'   => 'field ' . $id,
			'type'  => $type,
			'label' => (string) $label,
			'kind'  => self::kind( (string) $kind, $setup ),
		);
		if ( 'choice' === $type && isset( $setup['choices'] ) && is_array( $setup['choices'] ) ) {
			$item['options'] = array();
			foreach ( $setup['choices'] as $choice ) {
				if ( isset( $choice['label'] ) && is_scalar( $choice['label'] ) ) {
					$item['options'][] = html_entity_decode( (string) $choice['label'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				}
			}
		}
		if ( $submitted ) {
			$value = isset( $submitted['value'] ) ? $submitted['value'] : '';
			// WPForms stores text ready for HTML.
			$value = is_string( $value ) ? html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $value;
			if ( 'consent' === $type ) {
				$value = '' === $value ? '' : 'Yes';
			} elseif ( 'choice' === $type && is_string( $value ) ) {
				$parts = array_values( array_filter( array_map( 'trim', explode( "\n", $value ) ), 'strlen' ) );
				$many  = in_array( $kind, array( 'checkbox', 'payment-checkbox', 'ranking' ), true ) || ! empty( $setup['multiple'] );
				$value = $many ? $parts : implode( ', ', $parts );
			} elseif ( 'richtext' === $kind && is_string( $value ) ) {
				$value = wp_strip_all_tags( preg_replace( '/<(br|\/p|\/li|\/div|\/h[1-6])\b[^>]*>/i', "\n", $value ) );
			}
			$item['value'] = $value;
		}
		return $item;
	}
}
