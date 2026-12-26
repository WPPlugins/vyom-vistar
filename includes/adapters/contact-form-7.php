<?php
/**
 * Contact Form 7.
 *
 * @package VV_Leads
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads Contact Form 7 submissions.
 */
class VV_Leads_Adapter_Contact_Form_7 {

	const ID    = 'contact-form-7';
	const TITLE = 'Contact Form 7';

	const TYPES = array(
		'email'      => 'email',
		'tel'        => 'phone',
		'select'     => 'choice',
		'checkbox'   => 'choice',
		'radio'      => 'choice',
		'file'       => 'file',
		'acceptance' => 'consent',
		'password'   => 'secret',
		'hidden'     => 'hidden',
		'quiz'       => 'skip',
		'captchac'   => 'skip',
		'captchar'   => 'skip',
		'count'      => 'skip',
		'submit'     => 'skip',
		'reflection' => 'skip',
		'output'     => 'skip',
		'honeypot'   => 'skip',
	);

	/**
	 * Listen for submissions.
	 */
	public static function init() {
		add_action( 'wpcf7_submit', array( __CLASS__, 'on_submit' ), 20, 2 );
	}

	/**
	 * Whether the form plugin is active.
	 *
	 * @return bool
	 */
	public static function active() {
		return class_exists( 'WPCF7_ContactForm' );
	}

	/**
	 * Forms of this plugin with their fields.
	 *
	 * @return array Form id => array( title, fields ).
	 */
	public static function forms() {
		$forms = array();
		foreach ( WPCF7_ContactForm::find( array( 'posts_per_page' => 200 ) ) as $form ) {
			$forms[ $form->id() ] = array(
				'title'  => $form->title(),
				'fields' => self::fields( $form, null ),
			);
		}
		return $forms;
	}

	/**
	 * A form was submitted. The status says whether it was accepted, refused or marked as spam.
	 *
	 * @param WPCF7_ContactForm $form   Form.
	 * @param array             $result Result.
	 */
	public static function on_submit( $form, $result ) {
		$status = isset( $result['status'] ) ? $result['status'] : '';
		// A lead counts even when the site could not send its email.
		if ( ! in_array( $status, array( 'mail_sent', 'mail_failed' ), true ) || ! is_object( $form ) ) {
			return;
		}
		VV_Leads_Queue::capture(
			self::ID,
			(string) $form->id(),
			(string) $form->title(),
			'',
			static function () use ( $form ) {
				$submission = WPCF7_Submission::get_instance();
				if ( ! $submission ) {
					return null;
				}
				// The form, or the visitor by not ticking a storage consent box, asked that answers are not kept.
				if ( $submission->get_meta( 'do_not_store' ) ) {
					return 'do_not_store';
				}
				return array( self::fields( $form, $submission ), (string) $submission->get_meta( 'url' ) );
			}
		);
	}

	/**
	 * Fields of a form, with the submitted values when a submission is given.
	 *
	 * @param WPCF7_ContactForm     $form       Form.
	 * @param WPCF7_Submission|null $submission Submission.
	 * @return array
	 */
	private static function fields( $form, $submission ) {
		$out  = array();
		$html = (string) $form->prop( 'form' );
		foreach ( $form->scan_form_tags() as $tag ) {
			if ( empty( $tag->name ) || isset( $out[ $tag->name ] ) ) {
				continue;
			}
			$type = isset( self::TYPES[ $tag->basetype ] ) ? self::TYPES[ $tag->basetype ] : 'text';
			$item = array(
				'key'   => (string) $tag->name,
				'type'  => $type,
				'label' => self::label( $html, $tag, $type ),
				'kind'  => self::kind( $tag ),
			);
			if ( 'choice' === $type ) {
				$item['options'] = array_values( array_map( 'strval', (array) $tag->labels ) );
			}
			if ( $submission ) {
				$value = $submission->get_posted_data( $tag->name );
				if ( 'file' === $type ) {
					$files = $submission->uploaded_files();
					$value = empty( $files[ $tag->name ] ) ? '' : 'File';
				} elseif ( 'consent' === $type ) {
					$value = empty( $value ) ? '' : 'Yes';
				} elseif ( 'choice' === $type ) {
					$value = self::visible_choices( $form, $tag, (array) $value );
					$value = 1 === count( $value ) && ! self::is_multiple( $tag ) ? $value[0] : $value;
				}
				$item['value'] = $value;
			}
			$out[ $tag->name ] = $item;
		}
		return array_values( $out );
	}

	/**
	 * CRM field type for a tag.
	 *
	 * @param WPCF7_FormTag $tag Tag.
	 * @return string
	 */
	private static function kind( $tag ) {
		$map = array(
			'textarea'   => 'textarea',
			'number'     => 'number',
			'range'      => 'number',
			'email'      => 'email',
			'tel'        => 'phone',
			'url'        => 'url',
			'date'       => 'date',
			'radio'      => 'radio',
			'acceptance' => 'boolean',
		);
		if ( 'select' === $tag->basetype ) {
			return self::is_multiple( $tag ) ? 'multi-select' : 'dropdown';
		}
		if ( 'checkbox' === $tag->basetype ) {
			return self::is_multiple( $tag ) ? 'checkbox' : 'radio';
		}
		return isset( $map[ $tag->basetype ] ) ? $map[ $tag->basetype ] : 'text';
	}

	/**
	 * Whether the visitor may pick several options.
	 *
	 * @param WPCF7_FormTag $tag Tag.
	 * @return bool
	 */
	private static function is_multiple( $tag ) {
		return ( 'checkbox' === $tag->basetype && ! $tag->has_option( 'exclusive' ) ) || ( 'select' === $tag->basetype && $tag->has_option( 'multiple' ) );
	}

	/**
	 * Contact Form 7 can swap the visible option for a private one ("Sales|sales@example.com"). Send the visible one.
	 *
	 * @param WPCF7_ContactForm $form   Form.
	 * @param WPCF7_FormTag     $tag    Tag.
	 * @param array             $values Posted values.
	 * @return array
	 */
	private static function visible_choices( $form, $tag, $values ) {
		$visible = array();
		foreach ( $form->get_pipes( $tag->name )->to_array() as $pipe ) {
			$visible[ (string) $pipe[1] ][] = (string) $pipe[0];
		}
		// Contact Form 7 has already checked this request.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by map_deep().
		$posted = isset( $_POST[ $tag->name ] ) ? map_deep( (array) wp_unslash( $_POST[ $tag->name ] ), 'sanitize_text_field' ) : array();
		$out    = array();
		foreach ( $values as $value ) {
			$value = is_scalar( $value ) ? (string) $value : '';
			$names = isset( $visible[ $value ] ) ? $visible[ $value ] : array( $value );
			if ( count( $names ) > 1 ) {
				// Two options share one private value: look at what was picked.
				$picked = array_filter(
					$names,
					function ( $name ) use ( $posted ) {
						return in_array( sanitize_text_field( $name ), $posted, true );
					}
				);
				$both   = array_values( array_diff( $picked, $out ) );
				$names = $both ? $both : $names;
			}
			if ( '' !== $names[0] ) {
				$out[] = $names[0];
			}
		}
		return $out;
	}

	/**
	 * The question next to a field. Contact Form 7 forms are free HTML, so look for, in this order:
	 * the text of the label around the field, a label that points at it, the text just before it, its placeholder.
	 *
	 * @param string        $html Form template.
	 * @param WPCF7_FormTag $tag  Tag.
	 * @param string        $type Normalized type.
	 * @return string
	 */
	private static function label( $html, $tag, $type ) {
		if ( 'consent' === $type ) {
			$text = $tag->content ? $tag->content : (string) reset( $tag->values );
			if ( '' !== trim( wp_strip_all_tags( $text ) ) ) {
				return $text;
			}
		}

		$pattern = '/\[' . preg_quote( $tag->type, '/' ) . '\s+' . preg_quote( $tag->raw_name, '/' ) . '(?=[\s\]])/';
		if ( preg_match( $pattern, $html, $match, PREG_OFFSET_CAPTURE ) ) {
			$before = substr( $html, 0, $match[0][1] );
			$open   = strripos( $before, '<label' );
			if ( false !== $open && false === stripos( substr( $before, $open ), '</label' ) ) {
				$end  = stripos( $html, '</label', $open );
				$text = self::text( substr( $html, $open, ( false === $end ? strlen( $html ) : $end ) - $open ) );
				if ( '' !== $text ) {
					return $text;
				}
			}
			$id = $tag->get_id_option();
			if ( $id && preg_match( '/<label[^>]*\bfor\s*=\s*["\']?' . preg_quote( $id, '/' ) . '["\'\s>][^>]*>?(.*?)<\/label/is', $html, $match ) ) {
				$text = self::text( $match[1] );
				if ( '' !== $text ) {
					return $text;
				}
			}
			// The field's own placeholder is more reliable than nearby text, which may belong to another field.
			if ( ( $tag->has_option( 'placeholder' ) || $tag->has_option( 'watermark' ) ) && $tag->values && '' !== self::text( (string) reset( $tag->values ) ) ) {
				return (string) reset( $tag->values );
			}
			// Text after the previous field, and only the last line of it.
			$last  = strrpos( $before, ']' );
			$piece = false === $last ? $before : substr( $before, $last + 1 );
			$piece = preg_replace( '/<(br|p|div|li|tr|td|th|h[1-6]|legend|fieldset|\/p|\/div|\/li|\/tr|\/h[1-6]|\/legend|\/label)\b[^>]*>/i', "\n", $piece );
			$lines = array_filter( array_map( array( __CLASS__, 'text' ), explode( "\n", $piece ) ), 'strlen' );
			if ( $lines ) {
				return end( $lines );
			}
		}

		if ( ( $tag->has_option( 'placeholder' ) || $tag->has_option( 'watermark' ) ) && $tag->values ) {
			return (string) reset( $tag->values );
		}
		return '';
	}

	/**
	 * Text without HTML and form tags.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function text( $html ) {
		return VV_Leads_Field_Mapper::clean_label( preg_replace( '/\[[^\]]*\]/', ' ', $html ), 200 );
	}
}
