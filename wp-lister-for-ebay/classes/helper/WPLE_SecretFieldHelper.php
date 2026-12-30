<?php
/**
 * WPLE_SecretFieldHelper
 *
 * Keeps saved credentials (OAuth access/refresh tokens, legacy tokens) out of the
 * account edit screen. The value is never rendered into the page: the field stays
 * empty, an empty submit keeps the saved value, an explicit checkbox removes it,
 * and the screen only shows a short fingerprint so support can tell two tokens apart
 * without seeing either.
 *
 * Plain PHP, no WordPress calls, so tests/stub can load it directly.
 */
class WPLE_SecretFieldHelper {

	/**
	 * Short, non-reversible fingerprint of a secret: first 8 hex chars of its sha256.
	 * Empty string when nothing is saved.
	 */
	static public function fingerprint( $value ) {
		$value = (string) $value;
		if ( $value === '' ) return '';
		return 'sha256:' . substr( hash( 'sha256', $value ), 0, 8 );
	}

	/**
	 * Decide the value to store after a form submit.
	 *
	 * @param string      $current The value saved before the submit.
	 * @param string|null $posted  What the field sent (null when not in the form).
	 * @param bool        $remove  The "Remove saved token" checkbox.
	 */
	static public function resolve( $current, $posted, $remove ) {
		if ( $remove ) return '';
		$posted = is_scalar( $posted ) ? trim( (string) $posted ) : '';
		if ( $posted === '' ) return (string) $current;
		return $posted;
	}

	/**
	 * Copy of an object/array with the given fields replaced by their fingerprint,
	 * for debug dumps.
	 */
	static public function redact( $data, $fields ) {
		if ( is_object( $data ) ) {
			$copy = clone $data;
			foreach ( $fields as $f ) {
				if ( isset( $copy->$f ) && $copy->$f !== '' ) $copy->$f = '[redacted ' . self::fingerprint( $copy->$f ) . ']';
			}
			return $copy;
		}
		if ( is_array( $data ) ) {
			foreach ( $fields as $f ) {
				if ( isset( $data[ $f ] ) && $data[ $f ] !== '' ) $data[ $f ] = '[redacted ' . self::fingerprint( $data[ $f ] ) . ']';
			}
		}
		return $data;
	}

}
