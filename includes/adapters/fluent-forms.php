<?php
/**
 * Fluent Forms.
 *
 * @package VV_Leads
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads Fluent Forms submissions.
 */
class VV_Leads_Adapter_Fluent_Forms {

	const ID    = 'fluent-forms';
	const TITLE = 'Fluent Forms';

	const TYPES = array(
		'input_name'              => 'name',
		'input_email'             => 'email',
		'phone'                   => 'phone',
		'select'                  => 'choice',
		'input_radio'             => 'choice',
		'input_checkbox'          => 'choice',
		'multi_payment_component' => 'choice',
		'input_file'              => 'file',
		'input_image'             => 'file',
		'featured_image'          => 'file',
		'signature'               => 'file',
		'terms_and_condition'     => 'consent',
		'gdpr_agreement'          => 'consent',
		'input_password'          => 'secret',
		'input_hidden'            => 'hidden',
		'recaptcha'               => 'skip',
		'hcaptcha'                => 'skip',
		'turnstile'               => 'skip',
	);

	/**
	 * Listen for submissions.
	 */
	public static function init() {
		add_action( 'fluentform/submission_inserted', array( __CLASS__, 'on_submit' ), 20, 3 );
	}

	/**
	 * Whether the form plugin is active.
	 *
	 * @return bool
	 */
	public static function active() {
		return defined( 'FLUENTFORM' );
	}

	/**
	 * Forms of this plugin with their fields.
	 *
	 * @return array Form id => array( title, fields ).
	 */
	public static function forms() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Fluent Forms has no function that returns titles and fields together.
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, title, form_fields FROM %i ORDER BY id DESC LIMIT 200', $wpdb->prefix . 'fluentform_forms' ) );
		$forms = array();
		foreach ( (array) $rows as $row ) {
			$forms[ $row->id ] = array(
				'title'  => $row->title,
				'fields' => self::fields( $row->form_fields, null ),
			);
		}
		return $forms;
	}

	/**
	 * A submission was saved.
	 *
	 * @param int    $submission_id Submission id.
	 * @param array  $form_data     Submitted values.
	 * @param object $form          Form.
	 */
	public static function on_submit( $submission_id, $form_data, $form ) {
		if ( ! is_object( $form ) || empty( $form->id ) ) {
			return;
		}
		VV_Leads_Queue::capture(
			self::ID,
			(string) $form->id,
			isset( $form->title ) ? (string) $form->title : '',
			(string) $submission_id,
			static function () use ( $submission_id, $form_data, $form ) {
				global $wpdb;
				// This hook also runs for entries marked as spam, so look at the saved entry.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The entry was written a moment ago.
				$entry = $wpdb->get_row( $wpdb->prepare( 'SELECT status, source_url FROM %i WHERE id = %d', $wpdb->prefix . 'fluentform_submissions', $submission_id ) );
				if ( $entry && 'spam' === $entry->status ) {
					return null;
				}
				return array( self::fields( $form->form_fields, (array) $form_data ), $entry ? (string) $entry->source_url : '' );
			}
		);
	}

	/**
	 * Fields of a form, with the submitted values when they are given.
	 *
	 * @param string     $json Form definition.
	 * @param array|null $data Submitted values.
	 * @return array
	 */
	private static function fields( $json, $data ) {
		$decoded = json_decode( (string) $json, true );
		$out     = array();
		self::walk( isset( $decoded['fields'] ) && is_array( $decoded['fields'] ) ? $decoded['fields'] : array(), $data, $out );
		return $out;
	}

	/**
	 * Go through fields and the columns that hold more fields.
	 *
	 * @param array      $fields Field definitions.
	 * @param array|null $data   Submitted values.
	 * @param array      $out    Result.
	 */
	private static function walk( $fields, $data, &$out ) {
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$element = isset( $field['element'] ) ? (string) $field['element'] : '';
			if ( isset( $field['columns'] ) && is_array( $field['columns'] ) && 'repeater_container' !== $element ) {
				foreach ( $field['columns'] as $column ) {
					self::walk( isset( $column['fields'] ) && is_array( $column['fields'] ) ? $column['fields'] : array(), $data, $out );
				}
				continue;
			}
			$name = isset( $field['attributes']['name'] ) ? (string) $field['attributes']['name'] : '';
			if ( '' === $name ) {
				continue;
			}
			$type = isset( self::TYPES[ $element ] ) ? self::TYPES[ $element ] : 'text';
			$item = array(
				'key'   => $name,
				'type'  => $type,
				'label' => self::label( $field, $type ),
				'kind'  => self::kind( $field, $element ),
			);
			if ( in_array( $item['kind'], array( 'dropdown', 'multi-select', 'checkbox', 'radio' ), true ) ) {
				$item['options'] = array_values( array_map( 'strval', self::options( $field ) ) );
			}
			if ( null !== $data ) {
				if ( ! isset( $data[ $name ] ) ) {
					continue;
				}
				$item['value'] = self::value( $field, $element, $type, $data[ $name ] );
			}
			$out[] = $item;
		}
	}

	/**
	 * CRM field type for a field.
	 *
	 * @param array  $field   Field definition.
	 * @param string $element Fluent Forms element.
	 * @return string
	 */
	private static function kind( $field, $element ) {
		$map = array(
			'textarea'            => 'textarea',
			'rich_text_input'     => 'textarea',
			'address'             => 'textarea',
			'tabular_grid'        => 'textarea',
			'input_repeat'        => 'textarea',
			'repeater_field'      => 'textarea',
			'repeater_container'  => 'textarea',
			'input_number'        => 'number',
			'input_email'         => 'email',
			'phone'               => 'phone',
			'input_url'           => 'url',
			'input_date'          => 'date',
			'input_radio'         => 'radio',
			'input_checkbox'      => 'checkbox',
			'terms_and_condition' => 'boolean',
			'gdpr_agreement'      => 'boolean',
		);
		if ( 'select' === $element ) {
			return empty( $field['attributes']['multiple'] ) ? 'dropdown' : 'multi-select';
		}
		return isset( $map[ $element ] ) ? $map[ $element ] : 'text';
	}

	/**
	 * The question as the visitor saw it.
	 *
	 * @param array  $field Field definition.
	 * @param string $type  Normalized type.
	 * @return string
	 */
	private static function label( $field, $type ) {
		$settings = isset( $field['settings'] ) && is_array( $field['settings'] ) ? $field['settings'] : array();
		$keys     = 'consent' === $type ? array( 'tnc_html', 'label', 'admin_field_label' ) : array( 'label', 'admin_field_label' );
		foreach ( $keys as $key ) {
			if ( isset( $settings[ $key ] ) && is_string( $settings[ $key ] ) && '' !== trim( wp_strip_all_tags( $settings[ $key ] ) ) ) {
				return $settings[ $key ];
			}
		}
		return isset( $field['attributes']['placeholder'] ) && is_string( $field['attributes']['placeholder'] ) ? $field['attributes']['placeholder'] : '';
	}

	/**
	 * Submitted value in readable form.
	 *
	 * @param array  $field   Field definition.
	 * @param string $element Fluent Forms element.
	 * @param string $type    Normalized type.
	 * @param mixed  $value   Submitted value.
	 * @return string|array
	 */
	private static function value( $field, $element, $type, $value ) {
		$settings = isset( $field['settings'] ) && is_array( $field['settings'] ) ? $field['settings'] : array();

		if ( 'consent' === $type ) {
			return empty( $value ) ? '' : 'Yes';
		}
		if ( 'name' === $type && is_array( $value ) ) {
			$parts = array();
			foreach ( array( 'first_name', 'middle_name', 'last_name' ) as $part ) {
				if ( isset( $value[ $part ] ) && is_scalar( $value[ $part ] ) && '' !== trim( (string) $value[ $part ] ) ) {
					$parts[] = trim( (string) $value[ $part ] );
				}
			}
			return implode( ' ', $parts );
		}
		if ( 'address' === $element && is_array( $value ) ) {
			if ( isset( $value['country'] ) ) {
				$value['country'] = self::country( $value['country'] );
			}
			unset( $value['latitude'], $value['longitude'] );
			return VV_Leads_Field_Mapper::flatten( array_values( $value ) );
		}
		if ( 'select_country' === $element ) {
			return self::country( $value );
		}
		if ( 'tabular_grid' === $element && is_array( $value ) ) {
			$rows    = self::pairs( $settings, 'grid_rows' );
			$columns = self::pairs( $settings, 'grid_columns' );
			$out     = array();
			foreach ( $value as $row => $picked ) {
				$names = array();
				foreach ( (array) $picked as $column ) {
					$names[] = self::pick_label( $columns, $column );
				}
				$text = VV_Leads_Field_Mapper::flatten( $names );
				if ( '' !== $text ) {
					$out[] = self::pick_label( $rows, $row ) . ': ' . $text;
				}
			}
			return $out;
		}
		if ( in_array( $element, array( 'input_repeat', 'repeater_field', 'repeater_container' ), true ) && is_array( $value ) ) {
			return self::repeater( $field, $value );
		}
		if ( 'rich_text_input' === $element && is_string( $value ) ) {
			return wp_strip_all_tags( preg_replace( '/<(br|\/p|\/li|\/div|\/h[1-6])\b[^>]*>/i', "\n", $value ) );
		}

		$options = self::options( $field );
		if ( 'ratings' === $element && is_scalar( $value ) ) {
			$label = self::pick_label( $options, $value );
			return $label === (string) $value ? $label : $value . ' (' . $label . ')';
		}
		if ( $options ) {
			if ( is_array( $value ) ) {
				$out = array();
				foreach ( $value as $item ) {
					$out[] = self::pick_label( $options, $item );
				}
				return $out;
			}
			return self::pick_label( $options, $value );
		}
		return $value;
	}

	/**
	 * Every row of a repeater as one line.
	 *
	 * @param array $field Field definition.
	 * @param array $value Rows.
	 * @return array
	 */
	private static function repeater( $field, $value ) {
		$columns = isset( $field['fields'] ) && is_array( $field['fields'] ) ? array_values( $field['fields'] ) : array();
		if ( ! $columns && isset( $field['columns'] ) && is_array( $field['columns'] ) ) {
			foreach ( $field['columns'] as $column ) {
				foreach ( isset( $column['fields'] ) ? (array) $column['fields'] : array() as $inner ) {
					$columns[] = $inner;
				}
			}
		}
		$out = array();
		foreach ( $value as $row ) {
			$cells = array();
			foreach ( array_values( (array) $row ) as $index => $cell ) {
				$column = isset( $columns[ $index ] ) && is_array( $columns[ $index ] ) ? $columns[ $index ] : array();
				$label  = $column ? VV_Leads_Field_Mapper::clean_label( self::label( $column, 'text' ), 100 ) : '';
				$kind   = isset( $column['element'], self::TYPES[ $column['element'] ] ) ? self::TYPES[ $column['element'] ] : 'text';
				if ( in_array( $kind, array( 'secret', 'hidden', 'skip' ), true ) || VV_Leads_Field_Mapper::is_secret_label( $label ) ) {
					continue;
				}
				$options = $column ? self::options( $column ) : array();
				$parts   = array();
				foreach ( (array) $cell as $part ) {
					$parts[] = is_scalar( $part ) ? self::pick_label( $options, $part ) : $part;
				}
				$text = VV_Leads_Field_Mapper::flatten( $parts );
				if ( '' !== $text ) {
					$cells[] = '' !== $label ? $label . ': ' . $text : $text;
				}
			}
			if ( $cells ) {
				$out[] = implode( ', ', $cells );
			}
		}
		return $out;
	}

	/**
	 * Option labels of a choice field: value => label.
	 *
	 * @param array $field Field definition.
	 * @return array
	 */
	private static function options( $field ) {
		$out = isset( $field['options'] ) && is_array( $field['options'] ) ? $field['options'] : array();
		if ( isset( $field['settings']['advanced_options'] ) && is_array( $field['settings']['advanced_options'] ) ) {
			foreach ( $field['settings']['advanced_options'] as $option ) {
				$inner = isset( $option['options'] ) && is_array( $option['options'] ) ? $option['options'] : array( $option );
				foreach ( $inner as $one ) {
					if ( isset( $one['value'], $one['label'] ) && is_scalar( $one['value'] ) ) {
						$out[ (string) $one['value'] ] = $one['label'];
					}
				}
			}
		}
		return $out;
	}

	/**
	 * A value => label setting.
	 *
	 * @param array  $settings Field settings.
	 * @param string $name     Setting.
	 * @return array
	 */
	private static function pairs( $settings, $name ) {
		return isset( $settings[ $name ] ) && is_array( $settings[ $name ] ) ? $settings[ $name ] : array();
	}

	/**
	 * Label for a value. Fluent Forms cleans submitted values, so compare cleaned values too.
	 *
	 * @param array $labels Value => label.
	 * @param mixed $value  Value.
	 * @return string
	 */
	private static function pick_label( $labels, $value ) {
		$value = is_scalar( $value ) ? (string) $value : '';
		foreach ( $labels as $key => $label ) {
			if ( is_scalar( $label ) && '' !== (string) $label && ( (string) $key === $value || trim( sanitize_text_field( (string) $key ) ) === $value ) ) {
				return VV_Leads_Field_Mapper::clean_label( $label, 200 );
			}
		}
		return $value;
	}

	/**
	 * Country name for a country code.
	 *
	 * @param mixed $code Code.
	 * @return string
	 */
	private static function country( $code ) {
		$code = is_scalar( $code ) ? (string) $code : '';
		$list = function_exists( 'getFluentFormCountryList' ) ? (array) getFluentFormCountryList() : array();
		return isset( $list[ $code ] ) ? (string) $list[ $code ] : $code;
	}
}
