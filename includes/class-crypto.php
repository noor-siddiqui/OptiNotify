<?php
/**
 * Cryptography, hybrid credential storage, and HMAC helpers.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

namespace OptiNotify;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles encryption/decryption, token hashing, HMAC event signing, and FCM credential loading.
 */
final class Crypto {

	/**
	 * Option key for encrypted Service Account JSON stored in the database.
	 */
	private const CREDENTIAL_OPTION = 'optinotify_fcm_credentials';

	/**
	 * HKDF info string for symmetric encryption key derivation.
	 */
	private const HKDF_INFO_ENC = 'optinotify-enc-v1';

	/**
	 * HKDF info string for HMAC signing key derivation.
	 */
	private const HKDF_INFO_HMAC = 'optinotify-hmac-v1';

	/**
	 * Ciphertext version prefix for libsodium secretbox payloads.
	 */
	private const PREFIX_SODIUM = 'v1:sodium:';

	/**
	 * Ciphertext version prefix for OpenSSL AES-256-GCM payloads.
	 */
	private const PREFIX_OPENSSL = 'v1:openssl:';

	/**
	 * OpenSSL cipher suite used when libsodium is unavailable.
	 */
	private const OPENSSL_CIPHER = 'aes-256-gcm';

	/**
	 * Initialization vector length in bytes for AES-256-GCM.
	 */
	private const OPENSSL_IV_BYTES = 12;

	/**
	 * Authentication tag length in bytes for AES-256-GCM.
	 */
	private const OPENSSL_TAG_BYTES = 16;

	/**
	 * Encrypt a plaintext string using libsodium (primary) or AES-256-GCM (fallback).
	 *
	 * @param string $plaintext Plaintext value to encrypt.
	 * @return string|\WP_Error Version-prefixed ciphertext on success, or WP_Error on failure.
	 */
	public static function encrypt( string $plaintext ): string|\WP_Error {
		$key = null;

		try {
			$key = self::derive_key( self::HKDF_INFO_ENC );

			if ( function_exists( 'sodium_crypto_secretbox' ) && defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' ) ) {
				$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
				$cipher = sodium_crypto_secretbox( $plaintext, $nonce, $key );

				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required to serialize binary nonce and ciphertext.
				return self::PREFIX_SODIUM . base64_encode( $nonce . $cipher );
			}

			if ( function_exists( 'openssl_encrypt' ) ) {
				$iv     = random_bytes( self::OPENSSL_IV_BYTES );
				$tag    = '';
				$cipher = openssl_encrypt(
					$plaintext,
					self::OPENSSL_CIPHER,
					$key,
					OPENSSL_RAW_DATA,
					$iv,
					$tag,
					'',
					self::OPENSSL_TAG_BYTES
				);

				if ( false === $cipher || self::OPENSSL_TAG_BYTES !== strlen( $tag ) ) {
					return new \WP_Error(
						'optinotify_encrypt_failed',
						__( 'Failed to encrypt data with OpenSSL.', 'optinotify' )
					);
				}

				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required to serialize binary IV, tag, and ciphertext.
				return self::PREFIX_OPENSSL . base64_encode( $iv . $tag . $cipher );
			}

			return new \WP_Error(
				'optinotify_encrypt_unavailable',
				__( 'No supported encryption extension (sodium or openssl) is available.', 'optinotify' )
			);
		} catch ( \Throwable $e ) {
			return new \WP_Error(
				'optinotify_encrypt_failed',
				__( 'Failed to encrypt data.', 'optinotify' )
			);
		} finally {
			self::zero_secret( $key );
		}
	}

	/**
	 * Decrypt a version-prefixed ciphertext string.
	 *
	 * Never throws uncaught exceptions on corrupt payloads or rotated WordPress salts.
	 *
	 * @param string $ciphertext Version-prefixed ciphertext produced by encrypt().
	 * @return string|\WP_Error Decrypted plaintext on success, or WP_Error on failure.
	 */
	public static function decrypt( string $ciphertext ): string|\WP_Error {
		$key = null;

		try {
			if ( str_starts_with( $ciphertext, self::PREFIX_SODIUM ) ) {
				if ( ! function_exists( 'sodium_crypto_secretbox_open' ) || ! defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' ) || ! defined( 'SODIUM_CRYPTO_SECRETBOX_MACBYTES' ) ) {
					return new \WP_Error(
						'optinotify_decrypt_failed',
						__( 'Sodium decryption is unavailable on this server.', 'optinotify' )
					);
				}

				$encoded = substr( $ciphertext, strlen( self::PREFIX_SODIUM ) );
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding serialized binary ciphertext.
				$raw = base64_decode( $encoded, true );

				if ( false === $raw || strlen( $raw ) < ( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) ) {
					return new \WP_Error(
						'optinotify_decrypt_failed',
						__( 'Unable to decrypt stored data. The payload may be corrupt or WordPress security salts may have changed.', 'optinotify' )
					);
				}

				$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
				$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
				$key    = self::derive_key( self::HKDF_INFO_ENC );
				$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, $key );

				if ( false === $plain ) {
					return new \WP_Error(
						'optinotify_decrypt_failed',
						__( 'Unable to decrypt stored data. The payload may be corrupt or WordPress security salts may have changed.', 'optinotify' )
					);
				}

				return $plain;
			}

			if ( str_starts_with( $ciphertext, self::PREFIX_OPENSSL ) ) {
				if ( ! function_exists( 'openssl_decrypt' ) ) {
					return new \WP_Error(
						'optinotify_decrypt_failed',
						__( 'OpenSSL decryption is unavailable on this server.', 'optinotify' )
					);
				}

				$encoded = substr( $ciphertext, strlen( self::PREFIX_OPENSSL ) );
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding serialized binary ciphertext.
				$raw = base64_decode( $encoded, true );

				$min_length = self::OPENSSL_IV_BYTES + self::OPENSSL_TAG_BYTES;
				if ( false === $raw || strlen( $raw ) < $min_length ) {
					return new \WP_Error(
						'optinotify_decrypt_failed',
						__( 'Unable to decrypt stored data. The payload may be corrupt or WordPress security salts may have changed.', 'optinotify' )
					);
				}

				$iv     = substr( $raw, 0, self::OPENSSL_IV_BYTES );
				$tag    = substr( $raw, self::OPENSSL_IV_BYTES, self::OPENSSL_TAG_BYTES );
				$cipher = substr( $raw, $min_length );
				$key    = self::derive_key( self::HKDF_INFO_ENC );
				$plain  = openssl_decrypt( $cipher, self::OPENSSL_CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag );

				if ( false === $plain ) {
					return new \WP_Error(
						'optinotify_decrypt_failed',
						__( 'Unable to decrypt stored data. The payload may be corrupt or WordPress security salts may have changed.', 'optinotify' )
					);
				}

				return $plain;
			}

			return new \WP_Error(
				'optinotify_decrypt_failed',
				__( 'Unsupported or malformed ciphertext format.', 'optinotify' )
			);
		} catch ( \Throwable $e ) {
			return new \WP_Error(
				'optinotify_decrypt_failed',
				__( 'Unable to decrypt stored data.', 'optinotify' )
			);
		} finally {
			self::zero_secret( $key );
		}
	}

	/**
	 * Hash a raw FCM registration token into a fixed 64-character SHA-256 hex digest.
	 *
	 * @param string $token Raw device registration token.
	 * @return string 64-character lowercase hexadecimal SHA-256 hash.
	 */
	public static function hash_token( string $token ): string {
		return hash( 'sha256', $token );
	}

	/**
	 * Generate an HMAC-SHA256 signature for click/attribution event verification.
	 *
	 * @param int $campaign_id   Campaign ID.
	 * @param int $subscriber_id Subscriber ID.
	 * @return string 64-character hexadecimal HMAC signature.
	 */
	public static function sign_event( int $campaign_id, int $subscriber_id ): string {
		$key = self::derive_key( self::HKDF_INFO_HMAC );

		try {
			return hash_hmac( 'sha256', $campaign_id . '.' . $subscriber_id, $key );
		} finally {
			self::zero_secret( $key );
		}
	}

	/**
	 * Verify an HMAC-SHA256 signature in constant time.
	 *
	 * @param int    $campaign_id   Campaign ID.
	 * @param int    $subscriber_id Subscriber ID.
	 * @param string $sig           Candidate HMAC signature.
	 * @return bool True when the signature is valid, false otherwise.
	 */
	public static function verify_event( int $campaign_id, int $subscriber_id, string $sig ): bool {
		if ( '' === $sig ) {
			return false;
		}

		try {
			$expected = self::sign_event( $campaign_id, $subscriber_id );
		} catch ( \Throwable $e ) {
			return false;
		}

		return hash_equals( $expected, $sig );
	}

	/**
	 * Determine the active Firebase Service Account credential source by precedence.
	 *
	 * @return string One of 'constant_path', 'constant_base64', 'database', or 'none'.
	 */
	public static function get_credential_source(): string {
		if ( defined( 'OPTINOTIFY_FCM_JSON_PATH' ) && '' !== trim( (string) OPTINOTIFY_FCM_JSON_PATH ) ) {
			return 'constant_path';
		}

		if ( defined( 'OPTINOTIFY_FCM_JSON_BASE64' ) && '' !== trim( (string) OPTINOTIFY_FCM_JSON_BASE64 ) ) {
			return 'constant_base64';
		}

		$stored = get_option( self::CREDENTIAL_OPTION, '' );
		if ( is_string( $stored ) && '' !== $stored ) {
			return 'database';
		}

		return 'none';
	}

	/**
	 * Resolve and validate the Firebase Service Account JSON credentials.
	 *
	 * Precedence: OPTINOTIFY_FCM_JSON_PATH > OPTINOTIFY_FCM_JSON_BASE64 > encrypted DB option.
	 *
	 * @return array<string, mixed>|\WP_Error Decoded service account payload or WP_Error.
	 */
	public static function get_service_account(): array|\WP_Error {
		$source = self::get_credential_source();

		if ( 'constant_path' === $source ) {
			$path = trim( (string) OPTINOTIFY_FCM_JSON_PATH );
			if ( ! is_file( $path ) || ! is_readable( $path ) ) {
				return new \WP_Error(
					'optinotify_credential_file_unreadable',
					__( 'The Firebase service account file specified by OPTINOTIFY_FCM_JSON_PATH cannot be read.', 'optinotify' )
				);
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local service account file outside web root.
			$raw_json = file_get_contents( $path );
			if ( false === $raw_json ) {
				return new \WP_Error(
					'optinotify_credential_file_unreadable',
					__( 'Failed to read the Firebase service account file.', 'optinotify' )
				);
			}

			return self::parse_service_account_json( $raw_json );
		}

		if ( 'constant_base64' === $source ) {
			$encoded_b64 = preg_replace( '/\s+/', '', (string) OPTINOTIFY_FCM_JSON_BASE64 );
			if ( ! is_string( $encoded_b64 ) || '' === $encoded_b64 ) {
				return new \WP_Error(
					'optinotify_credential_invalid_base64',
					__( 'OPTINOTIFY_FCM_JSON_BASE64 is not valid base64.', 'optinotify' )
				);
			}

			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding base64-encoded service account JSON constant.
			$raw_json = base64_decode( $encoded_b64, true );
			if ( false === $raw_json ) {
				return new \WP_Error(
					'optinotify_credential_invalid_base64',
					__( 'OPTINOTIFY_FCM_JSON_BASE64 is not valid base64.', 'optinotify' )
				);
			}

			return self::parse_service_account_json( $raw_json );
		}

		if ( 'database' === $source ) {
			$encrypted = get_option( self::CREDENTIAL_OPTION, '' );
			$raw_json  = self::decrypt( (string) $encrypted );

			if ( is_wp_error( $raw_json ) ) {
				return $raw_json;
			}

			return self::parse_service_account_json( $raw_json );
		}

		return new \WP_Error(
			'optinotify_credentials_missing',
			__( 'Firebase Service Account credentials are not configured.', 'optinotify' )
		);
	}

	/**
	 * Validate, encrypt, and store the Firebase Service Account JSON in a non-autoloaded option.
	 *
	 * @param string $raw_json Raw Service Account JSON string.
	 * @return true|\WP_Error True on success, or WP_Error on validation/encryption failure.
	 */
	public static function save_service_account( string $raw_json ): bool|\WP_Error {
		$parsed = self::parse_service_account_json( $raw_json );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		$normalized = wp_json_encode( $parsed );
		if ( false === $normalized ) {
			return new \WP_Error(
				'optinotify_credential_encode_failed',
				__( 'Failed to encode Firebase Service Account JSON.', 'optinotify' )
			);
		}

		$encrypted = self::encrypt( $normalized );
		if ( is_wp_error( $encrypted ) ) {
			return $encrypted;
		}

		$updated = update_option( self::CREDENTIAL_OPTION, $encrypted, false );
		if ( ! $updated ) {
			return new \WP_Error(
				'optinotify_credential_save_failed',
				__( 'Failed to save Firebase Service Account credentials to the database.', 'optinotify' )
			);
		}

		return true;
	}

	/**
	 * Parse and validate required fields in a Firebase Service Account JSON string.
	 *
	 * @param string $raw_json Raw JSON string.
	 * @return array<string, mixed>|\WP_Error Validated associative array or WP_Error.
	 */
	private static function parse_service_account_json( string $raw_json ): array|\WP_Error {
		$decoded = json_decode( $raw_json, true );

		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
			return new \WP_Error(
				'optinotify_credential_invalid_json',
				__( 'Firebase Service Account must be valid JSON.', 'optinotify' )
			);
		}

		$required_fields = array( 'project_id', 'client_email', 'private_key' );
		foreach ( $required_fields as $field ) {
			if ( empty( $decoded[ $field ] ) || ! is_string( $decoded[ $field ] ) || '' === trim( $decoded[ $field ] ) ) {
				return new \WP_Error(
					'optinotify_credential_missing_fields',
					__( 'Firebase Service Account JSON must contain non-empty project_id, client_email, and private_key fields.', 'optinotify' )
				);
			}
		}

		return $decoded;
	}

	/**
	 * Derive a 32-byte purpose-separated key using HKDF-SHA256.
	 *
	 * @param string $info Context string separating encryption and HMAC keys.
	 * @return string Raw 32-byte derived key.
	 * @throws \RuntimeException When no key material is configured.
	 */
	private static function derive_key( string $info ): string {
		$secret = self::get_root_secret();
		if ( '' === $secret ) {
			throw new \RuntimeException( 'Missing encryption key material.' );
		}

		return hash_hkdf( 'sha256', $secret, 32, $info );
	}

	/**
	 * Retrieve the root secret used for HKDF key derivation.
	 *
	 * @return string Root secret string.
	 */
	private static function get_root_secret(): string {
		if ( defined( 'OPTINOTIFY_ENCRYPTION_KEY' ) && '' !== (string) OPTINOTIFY_ENCRYPTION_KEY ) {
			return (string) OPTINOTIFY_ENCRYPTION_KEY;
		}

		$auth_key        = defined( 'AUTH_KEY' ) ? (string) AUTH_KEY : '';
		$secure_auth_key = defined( 'SECURE_AUTH_KEY' ) ? (string) SECURE_AUTH_KEY : '';

		return $auth_key . $secure_auth_key;
	}

	/**
	 * Wipe a sensitive string from memory when libsodium is available.
	 *
	 * @param string|null $secret Secret string reference to zero.
	 * @return void
	 */
	private static function zero_secret( ?string &$secret ): void {
		if ( null !== $secret && '' !== $secret && function_exists( 'sodium_memzero' ) ) {
			try {
				sodium_memzero( $secret );
			} catch ( \Throwable $e ) {
				$secret = null;
			}
		}
		$secret = null;
	}
}
