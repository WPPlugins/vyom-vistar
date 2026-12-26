<?php
/**
 * Turns the fields of any form into a name, a phone number, an email address and answers.
 *
 * @package VV_Leads
 */

defined( 'ABSPATH' ) || exit;

/**
 * Field mapper.
 *
 * Adapters describe every field as array( key, type, label, value, parts ) where type is one of
 * name, first_name, last_name, email, phone, text, choice, file, consent, secret, hidden or skip.
 */
class VV_Leads_Field_Mapper {

	const MAX_ANSWERS = 60;
	const MAX_LABEL   = 200;
	const MAX_VALUE   = 2000;
	const MAX_LIST    = 20;

	/**
	 * Map submitted fields.
	 *
	 * @param array $fields   Normalized fields.
	 * @param array $override Field keys chosen by the administrator for name, phone and email.
	 * @return array{name:string,phone:string,email:string,answers:array}
	 */
	public static function map( $fields, $override = array() ) {
		$kept = array();
		foreach ( $fields as $field ) {
			if ( self::never_sent( $field ) ) {
				continue;
			}
			if ( 'file' === $field['type'] ) {
				$field['value'] = self::is_empty( $field['value'] ) ? '' : 'File attached';
			}
			$field['value'] = self::clean_value( $field['value'] );
			if ( ! self::is_empty( $field['value'] ) ) {
				$kept[] = $field;
			}
		}

		$picked = self::pick( $kept, $override, true );
		$names  = array();
		foreach ( $picked['name'] as $index ) {
			$names[] = self::one_line( $kept[ $index ]['value'] );
		}

		$answers = array();
		$used    = array_merge( $picked['name'], $picked['phone'], $picked['email'] );
		foreach ( $kept as $index => $field ) {
			if ( in_array( $index, $used, true ) ) {
				continue;
			}
			$label     = self::clean_label( $field['label'], self::MAX_LABEL );
			$answers[] = array(
				'label' => '' !== $label ? $label : self::label_from_key( $field['key'] ),
				'value' => self::limit_value( $field['value'] ),
				'key'   => substr( (string) $field['key'], 0, 100 ),
			);
		}

		return array(
			'name'    => self::shorten( implode( ' ', $names ), 200 ),
			'phone'   => $picked['phone'] ? self::shorten( self::one_line( $kept[ $picked['phone'][0] ]['value'] ), 40 ) : '',
			'email'   => $picked['email'] ? self::shorten( self::one_line( $kept[ $picked['email'][0] ]['value'] ), 254 ) : '',
			'answers' => self::limit_answers( $answers ),
		);
	}

	/**
	 * Which fields would be used, judged by type and label only. For the settings screen.
	 *
	 * @param array $fields Normalized fields without values.
	 * @return array{name:string[],phone:string[],email:string[]} Field labels.
	 */
	public static function guess( $fields ) {
		$fields = array_values( array_filter( $fields, array( __CLASS__, 'can_choose' ) ) );
		$out    = array();
		foreach ( self::pick( $fields, array(), false ) as $role => $indexes ) {
			$out[ $role ] = array();
			foreach ( $indexes as $index ) {
				$out[ $role ][] = self::field_title( $fields[ $index ] );
			}
		}
		return $out;
	}

	/**
	 * Whether the administrator may choose this field as name, phone or email.
	 *
	 * @param array $field Field.
	 * @return bool
	 */
	public static function can_choose( $field ) {
		return ! in_array( $field['type'], array( 'file', 'consent' ), true ) && ! self::never_sent( $field );
	}

	/**
	 * Label to show for a field.
	 *
	 * @param array $field Field.
	 * @return string
	 */
	public static function field_title( $field ) {
		$label = self::clean_label( $field['label'], 80 );
		return '' !== $label ? $label : self::label_from_key( $field['key'] );
	}

	/**
	 * Choose the name, phone and email fields.
	 *
	 * @param array $fields       Fields.
	 * @param array $override     Administrator's choice.
	 * @param bool  $check_values Whether values are present and must look right.
	 * @return array{name:int[],phone:int[],email:int[]}
	 */
	private static function pick( $fields, $override, $check_values ) {
		$picked = array(
			'name'  => array(),
			'phone' => array(),
			'email' => array(),
		);
		$taken  = array();

		foreach ( array_keys( $picked ) as $role ) {
			$wanted = isset( $override[ $role ] ) ? (string) $override[ $role ] : '';
			foreach ( $fields as $index => $field ) {
				if ( '' !== $wanted && (string) $field['key'] === $wanted && ! isset( $taken[ $index ] ) ) {
					$picked[ $role ] = array( $index );
					$taken[ $index ] = true;
					break;
				}
			}
		}

		foreach ( array( 'email', 'phone' ) as $role ) {
			if ( $picked[ $role ] || ! empty( $override[ $role ] ) ) {
				continue;
			}
			// Best rank wins; the first field wins between equals.
			$best      = null;
			$best_rank = 0;
			foreach ( $fields as $index => $field ) {
				if ( isset( $taken[ $index ] ) ) {
					continue;
				}
				$rank = 'email' === $role ? self::email_rank( $field, $check_values ) : self::phone_rank( $field, $check_values );
				if ( $rank > $best_rank ) {
					$best      = $index;
					$best_rank = $rank;
				}
			}
			if ( null !== $best ) {
				$picked[ $role ] = array( $best );
				$taken[ $best ]  = true;
			}
		}

		if ( ! $picked['name'] && empty( $override['name'] ) ) {
			$picked['name'] = self::pick_name( $fields, $taken );
		}
		return $picked;
	}

	/**
	 * How well a field fits as the email address. 0 means not at all.
	 *
	 * @param array $field Field.
	 * @param bool  $check Check the value too.
	 * @return int
	 */
	private static function email_rank( $field, $check ) {
		if ( $check && ( ! is_string( $field['value'] ) || ! is_email( $field['value'] ) ) ) {
			return 0;
		}
		// A text field counts only when its question asks for an email; a field name alone can be wrong.
		if ( 'email' !== $field['type'] && ( 'text' !== $field['type'] || ! preg_match( '/\be ?mail\b|ईमेल/u', self::own_words( $field ) ) ) ) {
			return 0;
		}
		return ( 'email' === $field['type'] ? 2 : 1 ) + ( self::is_someone_else( $field ) ? 0 : 2 );
	}

	/**
	 * How well a field fits as the phone number. 0 means not at all.
	 *
	 * @param array $field Field.
	 * @param bool  $check Check the value too.
	 * @return int
	 */
	private static function phone_rank( $field, $check ) {
		if ( $check && ! self::looks_like_phone( $field['value'] ) ) {
			return 0;
		}
		if ( 'phone' !== $field['type'] && ( 'text' !== $field['type'] || ! self::is_phone_label( $field, true ) ) ) {
			return 0;
		}
		return ( 'phone' === $field['type'] ? 2 : 1 ) + ( self::is_someone_else( $field ) ? 0 : 2 );
	}

	/**
	 * Find the name: one name field, or first plus last.
	 *
	 * @param array $fields Fields.
	 * @param array $taken  Indexes already used.
	 * @return int[]
	 */
	private static function pick_name( $fields, $taken ) {
		$whole    = '/^((your|full|my|the|customer|client|contact|person|applicant|student|patient|guest|candidate|parent|visitor|lead) )*names?$|^(पूरा |आपका )*नाम$/u';
		$first_re = '/^(your )?(first|given|f) ?name$/';
		$last_re  = '/^(your )?(last|family|l|sur) ?name$/';
		$not_me   = '/\b(company|business|organi[sz]ation|firm|shop|store|brand|school|college|university|institute|user|login|father|mother|spouse|husband|wife|child|kid|pet|product|project|property|building|city|town|village|state|street|country|bank|file|domain|website|site|event|course|team|hospital|doctor|middle|nick|display)\b/';

		$found = array();
		foreach ( $fields as $index => $field ) {
			if ( isset( $taken[ $index ] ) ) {
				continue;
			}
			if ( in_array( $field['type'], array( 'name', 'first_name', 'last_name' ), true ) ) {
				$kind = $field['type'];
			} elseif ( 'text' === $field['type'] ) {
				$label = self::normal( $field['label'] );
				$key   = self::normal( $field['key'] );
				if ( preg_match( $first_re, $label ) || ( '' === $label && preg_match( $first_re, $key ) ) ) {
					$kind = 'first_name';
				} elseif ( preg_match( $last_re, $label ) || ( '' === $label && preg_match( $last_re, $key ) ) ) {
					$kind = 'last_name';
				} elseif ( preg_match( $whole, $label ) ) {
					$kind = 'label';
				} elseif ( preg_match( $not_me, $label ) || self::is_someone_else( $field ) ) {
					continue;
				} elseif ( preg_match( $first_re, $key ) ) {
					$kind = 'first_name';
				} elseif ( preg_match( $last_re, $key ) ) {
					$kind = 'last_name';
				} elseif ( preg_match( $whole, $key ) ) {
					$kind = 'key';
				} elseif ( preg_match( '/\bname\b/', $label ) ) {
					$kind = 'loose';
				} else {
					continue;
				}
			} else {
				continue;
			}
			if ( ! isset( $found[ $kind ] ) ) {
				$found[ $kind ] = $index;
			}
		}

		if ( isset( $found['name'] ) ) {
			return array( $found['name'] );
		}
		if ( isset( $found['first_name'] ) ) {
			return isset( $found['last_name'] ) ? array( $found['first_name'], $found['last_name'] ) : array( $found['first_name'] );
		}
		// "Name" followed by "Surname" is the same person too.
		foreach ( array( 'label', 'key', 'loose' ) as $kind ) {
			if ( isset( $found[ $kind ] ) ) {
				return isset( $found['last_name'] ) ? array( $found[ $kind ], $found['last_name'] ) : array( $found[ $kind ] );
			}
		}
		return isset( $found['last_name'] ) ? array( $found['last_name'] ) : array();
	}

	/**
	 * Fields that must never leave the site.
	 *
	 * @param array $field Field.
	 * @return bool
	 */
	private static function never_sent( $field ) {
		if ( in_array( $field['type'], array( 'secret', 'hidden', 'skip' ), true ) ) {
			return true;
		}
		if ( in_array( $field['type'], array( 'name', 'email', 'file', 'consent' ), true ) ) {
			return false;
		}
		// "Do you have a passport?" with Yes and No is harmless, unless a number was typed as "Other".
		$picks = 'choice' === $field['type'] && ! preg_match( '/\d{6}/', str_replace( array( ' ', '-' ), '', isset( $field['value'] ) ? self::flatten( $field['value'] ) : '' ) );
		if ( ! self::is_secret_label( (string) $field['label'], $picks ) && ! self::is_secret_label( (string) $field['key'], $picks ) ) {
			return false;
		}
		// "Mobile number (we will send an OTP)" is a phone number, not a code.
		if ( in_array( $field['type'], array( 'text', 'phone' ), true ) && self::is_phone_label( $field ) ) {
			if ( ! isset( $field['value'] ) ) {
				return false;
			}
			$value = is_string( $field['value'] ) ? trim( $field['value'] ) : '';
			return ! ( self::looks_like_phone( $value ) && ( '+' === substr( $value, 0, 1 ) || 10 === strlen( preg_replace( '/\D/', '', $value ) ) ) );
		}
		return true;
	}

	/**
	 * Whether a label or field name asks for a secret or an identity number.
	 *
	 * @param string $text  Label or field name.
	 * @param bool   $picks The visitor only picks from fixed options, so bank and identity questions are harmless.
	 * @return bool
	 */
	public static function is_secret_label( $text, $picks = false ) {
		$words = self::normal( $text );
		$rules = array(
			// Passwords and codes.
			'\b(pass ?words?|pass ?codes?|pass ?phrase|passwd|pwd)\b',
			'\botps?\b|\bone time (pin|code)\b|\b(verification|security|authentication|auth|2fa|sms) code\b|\b(secret|api|private|license) key\b',
			'\b(atm|upi|card|m|t|login|secret|security) ?pin\b|\bmpin\b',
			// Cards.
			'\b(credit|debit|atm|bank) card\b|\bcard (number|no|num|details?|holder|expiry|expiration|security)\b|\bcard ?number\b',
			'\bcvv2?\b|\bcvc2?\b|\b(expiry|expiration) (date|month|year)? ?(of|on)? ?(the )?card\b',
			// Technical.
			'\bre ?captcha\b|\bh ?captcha\b|\bcaptcha\b|\bturnstile\b|\bnonce\b|\bhoney ?pot\b|\bcsrf\b',
		);
		$ids   = array(
			// Bank.
			'\bbank (account|a c|ac|details?)\b|\b(savings|current) account\b|\b(account|a c|acct) (number|no|num)\b|\bifsc\b|\biban\b|\bswift (code|bic)\b|\brouting (number|no)\b|\bsort code\b|\bupi (id|address)\b|\bnet ?banking\b',
			// Identity numbers.
			'\baa?dhaa?r\b|\buidai\b|\bpan (card|number|no|num|id|details?)\b|^((your|enter|enter your) )?pan$|\bpan(card|number|no)\b',
			'\b(ssn|social security|national insurance|tax (id|payer)|tin (number|no)|national id|nric|passport)\b',
			'\b(voter|epic|ration|government|govt|identity|id) ?(id )?(card|proof|number|no|num)\b|\bvoter id\b|\b(driving|driver|drivers|driver s) licen[cs]e\b|\bdl (number|no)\b|\bgstin\b',
			// Hindi.
			'पासवर्ड|ओटीपी|आधार|पैन (कार्ड|नंबर)|खाता (संख्या|नंबर)|पासपोर्ट',
		);
		foreach ( $picks ? $rules : array_merge( $rules, $ids ) as $rule ) {
			if ( preg_match( '/' . $rule . '/u', $words ) ) {
				return true;
			}
		}
		// The acronym in capitals, but not "PAN India delivery".
		return ! $picks && preg_match( '/\bPAN\b(?![ -]*(india|indian|asia|size))/', (string) preg_replace( '/[_]+/', ' ', $text ) )
			&& ! preg_match( '/\bpan[ -]+(india|asia)/i', $text );
	}

	/**
	 * Phone words in a label or field name.
	 *
	 * @param array $field Field.
	 * @return bool
	 */
	private static function is_phone_label( $field, $own = false ) {
		return (bool) preg_match( '/\b(phone|telephone|tel|mobile|mob|cell|cellphone|whats ?app|contact (number|no|num)|calling number)\b|(^|\| )contact( \||$)|मोबाइल|फोन|फ़ोन|व्हाट्सएप/u', $own ? self::own_words( $field ) : self::words( $field ) );
	}

	/**
	 * A second number or somebody else's details, used only when nothing better is there.
	 *
	 * @param array $field Field.
	 * @return bool
	 */
	private static function is_someone_else( $field ) {
		return (bool) preg_match( '/\b(alternate|alternative|alt|secondary|second|other|emergency|office|work|landline|fax|friend|friend s|friends|guardian|father|father s|mother|mother s|spouse|referr?al|referr?er|reference|referred|nominee|manager|company)\b/', self::words( $field ) );
	}

	/**
	 * Whether a value is written like a phone number.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function looks_like_phone( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/^[0-9+().\-\/\s]{7,40}$/', $value ) ) {
			return false;
		}
		$digits = strlen( preg_replace( '/\D/', '', $value ) );
		return $digits >= 7 && $digits <= 16;
	}

	/**
	 * Label and field name together, in plain lower case words.
	 *
	 * @param array $field Field.
	 * @return string
	 */
	private static function words( $field ) {
		return self::normal( $field['label'] ) . ' | ' . self::normal( $field['key'] );
	}

	/**
	 * The label, or the field name when there is no label.
	 *
	 * @param array $field Field.
	 * @return string
	 */
	private static function own_words( $field ) {
		$label = self::normal( $field['label'] );
		return '' !== $label ? $label : self::normal( $field['key'] );
	}

	/**
	 * Field definitions for POST /forms: every field that is sent as an answer, with its CRM type.
	 *
	 * @param array $fields   Normalized fields without values.
	 * @param array $override Administrator's choice for name, phone and email.
	 * @return array
	 */
	public static function definitions( $fields, $override = array() ) {
		$fields = array_values( array_filter( $fields, array( __CLASS__, 'can_sync' ) ) );
		$picked = self::pick( $fields, $override, false );
		$used   = array_merge( $picked['name'], $picked['phone'], $picked['email'] );
		$out    = array();
		$seen   = array();
		foreach ( $fields as $index => $field ) {
			$key = substr( (string) $field['key'], 0, 100 );
			if ( in_array( $index, $used, true ) || '' === $key || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$label        = self::clean_label( $field['label'], 100 );
			$item         = array(
				'key'   => $key,
				'label' => '' !== $label ? $label : self::shorten( self::label_from_key( $key ), 100 ),
				'type'  => isset( $field['kind'] ) ? $field['kind'] : 'text',
			);
			if ( in_array( $item['type'], array( 'dropdown', 'multi-select', 'checkbox', 'radio' ), true ) ) {
				$options = array();
				foreach ( isset( $field['options'] ) ? (array) $field['options'] : array() as $option ) {
					$option = self::clean_label( $option, 100 );
					if ( '' !== $option && ! in_array( $option, $options, true ) && count( $options ) < 50 ) {
						$options[] = $option;
					}
				}
				if ( $options ) {
					$item['options'] = $options;
				} else {
					$item['type'] = 'text';
				}
			}
			$out[] = $item;
			if ( count( $out ) >= 60 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Whether a field becomes a CRM field: sent as an answer and not a file.
	 *
	 * @param array $field Field.
	 * @return bool
	 */
	private static function can_sync( $field ) {
		return 'file' !== $field['type'] && ! self::never_sent( $field );
	}

	/**
	 * Lower case words without punctuation. "panNumber", "pan_number" and "PAN number:*" become the same text.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function normal( $text ) {
		$text = self::clean_label( $text, 300 );
		$text = (string) preg_replace( '/([a-z])([A-Z])/', '$1 $2', $text );
		$text = (string) preg_replace( '/\((required|optional|mandatory)\)/i', ' ', $text );
		$text = (string) preg_replace( '/[^\p{L}\p{M}\p{N}]+/u', ' ', $text );
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
		return trim( $text );
	}

	/**
	 * Plain, single line label.
	 *
	 * @param mixed $text  Label, possibly with HTML.
	 * @param int   $limit Longest length.
	 * @return string
	 */
	public static function clean_label( $text, $limit ) {
		$text = is_scalar( $text ) ? (string) $text : '';
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = self::one_line( self::clean_text( wp_strip_all_tags( $text ) ) );
		$text = trim( (string) preg_replace( '/[\s:*]+$/u', '', $text ) );
		return self::shorten( $text, $limit );
	}

	/**
	 * "your-phone_2" becomes "Your phone 2".
	 *
	 * @param string $key Field name.
	 * @return string
	 */
	public static function label_from_key( $key ) {
		$text = self::normal( $key );
		return '' === $text ? 'Question' : ucfirst( self::shorten( $text, self::MAX_LABEL ) );
	}

	/**
	 * Valid UTF-8 without control characters, except new lines and tabs.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function clean_text( $text ) {
		$text = wp_check_invalid_utf8( $text, true );
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		return trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text ) );
	}

	/**
	 * Text on one line. Lists are joined with commas.
	 *
	 * @param string|array $value Value.
	 * @return string
	 */
	private static function one_line( $value ) {
		$value = is_array( $value ) ? implode( ', ', $value ) : $value;
		return trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
	}

	/**
	 * Clean a string, or every string of a list, and leave out empty ones.
	 *
	 * @param mixed $value Value.
	 * @return string|array
	 */
	private static function clean_value( $value ) {
		if ( is_object( $value ) ) {
			$value = (array) $value;
		}
		if ( ! is_array( $value ) ) {
			return is_scalar( $value ) && ! is_bool( $value ) ? self::clean_text( (string) $value ) : '';
		}
		$list = array();
		foreach ( $value as $key => $item ) {
			$text = self::flatten( $item );
			if ( '' !== $text ) {
				$list[] = is_string( $key ) ? self::label_from_key( $key ) . ': ' . $text : $text;
			}
		}
		return $list;
	}

	/**
	 * Any nested value as one readable line.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Protection against endless nesting.
	 * @return string
	 */
	public static function flatten( $value, $depth = 0 ) {
		if ( is_object( $value ) ) {
			$value = (array) $value;
		}
		if ( ! is_array( $value ) ) {
			return is_scalar( $value ) && ! is_bool( $value ) ? self::clean_text( (string) $value ) : '';
		}
		$out = array();
		if ( $depth < 5 ) {
			foreach ( $value as $key => $item ) {
				$text = self::flatten( $item, $depth + 1 );
				if ( '' !== $text ) {
					$out[] = is_string( $key ) ? self::label_from_key( $key ) . ': ' . $text : $text;
				}
			}
		}
		return implode( ', ', $out );
	}

	/**
	 * Whether there is nothing to send. "0" is an answer.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function is_empty( $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( ! self::is_empty( $item ) ) {
					return false;
				}
			}
			return true;
		}
		return null === $value || false === $value || ( is_scalar( $value ) && '' === trim( (string) $value ) );
	}

	/**
	 * Shorten text. The server counts emoji as two characters, so this does too.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Longest length.
	 * @return string
	 */
	public static function shorten( $text, $limit ) {
		$wide = (int) preg_match_all( '/[\x{10000}-\x{10FFFF}]/u', $text );
		if ( mb_strlen( $text, 'UTF-8' ) + $wide <= $limit ) {
			return $text;
		}
		$cut = mb_substr( $text, 0, $limit - 1, 'UTF-8' );
		while ( mb_strlen( $cut, 'UTF-8' ) + (int) preg_match_all( '/[\x{10000}-\x{10FFFF}]/u', $cut ) > $limit - 1 ) {
			$over = mb_strlen( $cut, 'UTF-8' ) + (int) preg_match_all( '/[\x{10000}-\x{10FFFF}]/u', $cut ) - $limit + 1;
			$cut  = mb_substr( $cut, 0, mb_strlen( $cut, 'UTF-8' ) - (int) ceil( $over / 2 ), 'UTF-8' );
		}
		return $cut . '…';
	}

	/**
	 * Keep a value inside the limits of the API. Extra list items are joined into the last one.
	 *
	 * @param string|array $value Value.
	 * @param int          $limit Longest string.
	 * @return string|array
	 */
	public static function limit_value( $value, $limit = self::MAX_VALUE ) {
		if ( ! is_array( $value ) ) {
			return self::shorten( $value, $limit );
		}
		if ( count( $value ) > self::MAX_LIST ) {
			$rest    = array_splice( $value, self::MAX_LIST - 1 );
			$value[] = implode( ', ', $rest );
		}
		foreach ( $value as $index => $item ) {
			$value[ $index ] = self::shorten( $item, $limit );
		}
		return array_values( $value );
	}

	/**
	 * Keep the number of answers inside the limit. Extra ones are joined into the last one.
	 *
	 * @param array $answers Answers.
	 * @return array
	 */
	private static function limit_answers( $answers ) {
		if ( count( $answers ) <= self::MAX_ANSWERS ) {
			return $answers;
		}
		$rest  = array_splice( $answers, self::MAX_ANSWERS - 1 );
		$lines = array();
		foreach ( $rest as $answer ) {
			$lines[] = $answer['label'] . ': ' . self::one_line( $answer['value'] );
		}
		$answers[] = array(
			'label' => 'More answers',
			'value' => self::limit_value( $lines ),
		);
		return $answers;
	}
}
