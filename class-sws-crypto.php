<?php
/**
 * SWS_Crypto — encrypt/decrypt the Stripe API key for storage in wp_options.
 *
 * AES-256-GCM (authenticated encryption): a tampered ciphertext fails to
 * decrypt instead of silently producing garbage (the previous CBC version
 * had no integrity check at all).
 *
 * The encryption key is DERIVED from WordPress's own AUTH_KEY/SECURE_AUTH_KEY
 * constants (defined in wp-config.php, outside the database). If those
 * constants are missing/empty, we REFUSE to encrypt (no guessable fallback
 * like DB_NAME — a prior version of this file had one, and it was
 * demonstrated to be crackable in a security review).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SWS_Crypto {

	const CIPHER = 'aes-256-gcm';
	const TAG_LENGTH = 16;

	/**
	 * @return string|false 32 raw bytes, or false if wp-config.php doesn't
	 *                      define proper secret constants.
	 */
	private static function derive_key() {
		$auth   = defined( 'AUTH_KEY' ) ? AUTH_KEY : '';
		$secure = defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : '';

		// WordPress ships with a literal placeholder string in wp-config
		// ("put your unique phrase here") on installs that were never
		// properly salted — treat that the same as "missing".
		if ( '' === $auth || '' === $secure
			|| false !== strpos( $auth, 'put your unique phrase here' )
			|| false !== strpos( $secure, 'put your unique phrase here' )
		) {
			return false;
		}

		return hash( 'sha256', $auth . $secure, true );
	}

	/**
	 * @return bool Whether encryption is currently possible at all.
	 */
	public static function is_available() {
		return false !== self::derive_key();
	}

	/**
	 * @param string $plaintext
	 * @return string Base64-encoded "iv:tag:ciphertext", or '' if encryption
	 *                isn't available (see is_available()).
	 */
	public static function encrypt( $plaintext ) {
		if ( '' === $plaintext ) {
			return '';
		}
		$key = self::derive_key();
		if ( false === $key ) {
			return '';
		}
		$iv  = openssl_random_pseudo_bytes( openssl_cipher_iv_length( self::CIPHER ) );
		$tag = '';
		$ct  = openssl_encrypt( $plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LENGTH );
		if ( false === $ct ) {
			return '';
		}
		return base64_encode( $iv . $tag . $ct );
	}

	/**
	 * @param string $stored Value as returned by encrypt().
	 * @return string Decrypted plaintext, or '' if it can't be decrypted
	 *                (wrong/missing key material, corrupt/tampered value).
	 */
	public static function decrypt( $stored ) {
		if ( '' === $stored ) {
			return '';
		}
		$key = self::derive_key();
		if ( false === $key ) {
			return '';
		}
		$raw = base64_decode( $stored, true );
		if ( false === $raw ) {
			return '';
		}
		$iv_len = openssl_cipher_iv_length( self::CIPHER );
		if ( strlen( $raw ) <= $iv_len + self::TAG_LENGTH ) {
			return '';
		}
		$iv  = substr( $raw, 0, $iv_len );
		$tag = substr( $raw, $iv_len, self::TAG_LENGTH );
		$ct  = substr( $raw, $iv_len + self::TAG_LENGTH );
		$plaintext = openssl_decrypt( $ct, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag );
		return false === $plaintext ? '' : $plaintext;
	}
}

/**
 * Convenience accessor used everywhere the plugin needs the ACTUAL Stripe
 * key (never read the raw option directly elsewhere).
 *
 * @return string
 */
function sws_get_stripe_api_key() {
	return SWS_Crypto::decrypt( get_option( SWS_OPTION_API_KEY, '' ) );
}

/**
 * Validate the shape of a Stripe key before we ever try to use/store it.
 * Stripe secret keys: sk_live_/sk_test_. Restricted keys: rk_live_/rk_test_.
 * Rejects anything else outright (including whitespace/newlines, which
 * would otherwise be a header-injection vector once this key is used in
 * outgoing HTTP requests).
 *
 * @param string $key
 * @return bool
 */
function sws_is_valid_key_format( $key ) {
	return (bool) preg_match( '/^(sk|rk)_(live|test)_[A-Za-z0-9]{10,}$/', $key );
}

/**
 * True for both full secret keys (sk_test_) and restricted keys (rk_test_).
 *
 * @param string $key
 * @return bool
 */
function sws_is_test_key( $key ) {
	return (bool) $key && ( 0 === strpos( $key, 'sk_test_' ) || 0 === strpos( $key, 'rk_test_' ) );
}

/**
 * Sanitize callback for the settings field: encrypts before storage.
 *
 * Two WordPress quirks handled here:
 * - `options.php` can invoke a registered sanitize_callback TWICE for the
 *   very first save of a brand-new option (once during the add_option()
 *   path's own sanitize_option() call, once again via the filter WordPress
 *   attaches for register_setting()). A static cache keyed by the raw
 *   input makes this function idempotent within a single request
 *   regardless of how many times WordPress calls it with the same input.
 * - An EMPTY submission means "leave the existing key untouched" (the
 *   field is never pre-filled with the real key in the form, see
 *   sws_render_tab_connection()), so a blank save must not wipe it out.
 *
 * @param string $submitted
 * @return string Value to actually store in the option.
 */
function sws_sanitize_api_key( $submitted ) {
	static $cache = array();

	$submitted = trim( (string) preg_replace( '/[\r\n	\x00-\x1F]/', '', (string) $submitted ) );

	$cache_key = md5( $submitted );
	if ( array_key_exists( $cache_key, $cache ) ) {
		return $cache[ $cache_key ];
	}

	if ( '' === $submitted ) {
		$result = get_option( SWS_OPTION_API_KEY, '' ); // keep existing encrypted value
		$cache[ $cache_key ] = $result;
		return $result;
	}

	// WordPress can invoke this sanitize_callback a SECOND time within the
	// same save (a core quirk around register_setting()'s first-ever save
	// of a brand-new option), and critically the second call is passed the
	// ALREADY-ENCRYPTED value from the first call, not the original
	// plaintext again. A value that successfully decrypts to something
	// non-empty IS therefore already our own correctly-encrypted ciphertext
	// — pass it through unchanged instead of running it through the format
	// check (an encrypted blob will never match the sk_/rk_ key pattern)
	// or re-encrypting it (which would double-wrap it into something that
	// decrypts to garbage, requiring a second manual save to fix, which is
	// exactly the bug this guards against).
	if ( '' !== SWS_Crypto::decrypt( $submitted ) ) {
		$cache[ $cache_key ] = $submitted;
		return $submitted;
	}

	if ( ! sws_is_valid_key_format( $submitted ) ) {
		add_settings_error(
			SWS_OPTION_API_KEY,
			'sws_invalid_key_format',
			'This does not look like a valid Stripe API key (expected sk_live_/sk_test_/rk_live_/rk_test_ followed by the key body). Nothing was saved.'
		);
		$result = get_option( SWS_OPTION_API_KEY, '' ); // keep existing value, reject the bad input
		$cache[ $cache_key ] = $result;
		return $result;
	}

	if ( ! SWS_Crypto::is_available() ) {
		add_settings_error(
			SWS_OPTION_API_KEY,
			'sws_no_encryption_keys',
			'wp-config.php is missing proper AUTH_KEY/SECURE_AUTH_KEY secrets (or they still contain the WordPress placeholder text). Refusing to save the Stripe key until those are set to real unique values — storing it unencrypted, or with a guessable fallback key, is not safe.'
		);
		$result = get_option( SWS_OPTION_API_KEY, '' );
		$cache[ $cache_key ] = $result;
		return $result;
	}

	$result = SWS_Crypto::encrypt( $submitted );
	$cache[ $cache_key ] = $result;
	return $result;
}
