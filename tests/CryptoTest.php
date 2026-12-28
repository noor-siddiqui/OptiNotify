<?php
/**
 * Unit tests for OptiNotify\Crypto.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class CryptoTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['optinotify_test_options']             = array();
		$GLOBALS['optinotify_test_option_autoloads']    = array();
		$GLOBALS['optinotify_test_fail_update_options'] = array();
		$GLOBALS['optinotify_test_transients']          = array();
	}

	public function test_encrypt_decrypt_roundtrip_sodium_and_openssl_fallback(): void {
		$plaintext = wp_json_encode(
			array(
				'project_id'   => 'optinotify-test',
				'client_email' => 'push@optinotify-test.iam.gserviceaccount.com',
				'private_key'  => "-----BEGIN PRIVATE KEY-----\nTEST\n-----END PRIVATE KEY-----\n",
			)
		);

		$encrypted = \OptiNotify\Crypto::encrypt( (string) $plaintext );
		$this->assertIsString( $encrypted );
		$this->assertStringStartsWith( 'v1:sodium:', $encrypted );

		$decrypted = \OptiNotify\Crypto::decrypt( $encrypted );
		$this->assertSame( $plaintext, $decrypted );

		// Also verify OpenSSL AES-256-GCM decrypt path.
		$key = hash_hkdf( 'sha256', AUTH_KEY . SECURE_AUTH_KEY, 32, 'optinotify-enc-v1' );
		$iv  = random_bytes( 12 );
		$tag = '';
		$raw = openssl_encrypt( (string) $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16 );

		$this->assertIsString( $raw );
		$this->assertSame( 16, strlen( $tag ) );

		$openssl_payload   = 'v1:openssl:' . base64_encode( $iv . $tag . $raw );
		$openssl_decrypted = \OptiNotify\Crypto::decrypt( $openssl_payload );
		$this->assertSame( $plaintext, $openssl_decrypted );
	}

	public function test_decrypt_returns_wp_error_on_corrupt_ciphertext_or_salt_rotation(): void {
		$encrypted = \OptiNotify\Crypto::encrypt( 'sensitive-fcm-token' );
		$this->assertIsString( $encrypted );

		// 1. Corrupt ciphertext (flipped byte in payload).
		$corrupted = substr( $encrypted, 0, -4 ) . 'AAAA';
		$result    = \OptiNotify\Crypto::decrypt( $corrupted );
		$this->assertTrue( is_wp_error( $result ) );

		// 2. Unknown version / malformed prefix / non-base64.
		$this->assertTrue( is_wp_error( \OptiNotify\Crypto::decrypt( 'v1:sodium:!!!not-base64!!!' ) ) );
		$this->assertTrue( is_wp_error( \OptiNotify\Crypto::decrypt( 'v2:unknown:abc' ) ) );
		$this->assertTrue( is_wp_error( \OptiNotify\Crypto::decrypt( 'v1:openssl:' . base64_encode( 'too-short' ) ) ) );

		// 3. Simulated WordPress salt rotation (ciphertext encrypted under old key).
		$old_key     = hash_hkdf( 'sha256', 'rotated-old-auth-key-and-secure-auth-key', 32, 'optinotify-enc-v1' );
		$nonce       = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$old_cipher  = sodium_crypto_secretbox( 'sensitive-fcm-token', $nonce, $old_key );
		$old_payload = 'v1:sodium:' . base64_encode( $nonce . $old_cipher );

		$rotated_result = \OptiNotify\Crypto::decrypt( $old_payload );
		$this->assertTrue( is_wp_error( $rotated_result ) );
		$this->assertSame( 'optinotify_decrypt_failed', $rotated_result->get_error_code() );
	}

	public function test_token_hash_is_64_char_sha256(): void {
		$token = 'fcm-device-token-example-1234567890';
		$hash  = \OptiNotify\Crypto::hash_token( $token );

		$this->assertSame( 64, strlen( $hash ) );
		$this->assertSame( hash( 'sha256', $token ), $hash );
	}

	public function test_hmac_sign_and_verify_rejects_tampered_values(): void {
		$sig = \OptiNotify\Crypto::sign_event( 42, 99 );

		$this->assertSame( 64, strlen( $sig ) );
		$this->assertTrue( \OptiNotify\Crypto::verify_event( 42, 99, $sig ) );

		$this->assertFalse( \OptiNotify\Crypto::verify_event( 43, 99, $sig ) );
		$this->assertFalse( \OptiNotify\Crypto::verify_event( 42, 100, $sig ) );
		$this->assertFalse( \OptiNotify\Crypto::verify_event( 42, 99, substr( $sig, 0, -1 ) . ( 'a' === substr( $sig, -1 ) ? 'b' : 'a' ) ) );
		$this->assertFalse( \OptiNotify\Crypto::verify_event( 42, 99, '' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_service_account_resolution_precedence(): void {
		$this->assertSame( 'none', \OptiNotify\Crypto::get_credential_source() );
		$this->assertTrue( is_wp_error( \OptiNotify\Crypto::get_service_account() ) );

		// Invalid JSON is rejected before saving.
		$invalid = \OptiNotify\Crypto::save_service_account( '{"project_id":"only-one-field"}' );
		$this->assertTrue( is_wp_error( $invalid ) );

		// 3. Lowest precedence: encrypted database option (autoload = false).
		$db_account = array(
			'project_id'   => 'db-project',
			'client_email' => 'db@db-project.iam.gserviceaccount.com',
			'private_key'  => "-----BEGIN PRIVATE KEY-----\nDBKEY\n-----END PRIVATE KEY-----\n",
		);
		$saved      = \OptiNotify\Crypto::save_service_account( (string) wp_json_encode( $db_account ) );
		$this->assertTrue( $saved );
		$this->assertFalse( $GLOBALS['optinotify_test_option_autoloads']['optinotify_fcm_credentials'] );
		$this->assertStringStartsWith( 'v1:', (string) get_option( 'optinotify_fcm_credentials' ) );
		$this->assertSame( 'database', \OptiNotify\Crypto::get_credential_source() );
		$this->assertSame( $db_account, \OptiNotify\Crypto::get_service_account() );

		// 2. Middle precedence: OPTINOTIFY_FCM_JSON_BASE64 overrides database.
		$b64_account = array(
			'project_id'   => 'b64-project',
			'client_email' => 'b64@b64-project.iam.gserviceaccount.com',
			'private_key'  => "-----BEGIN PRIVATE KEY-----\nB64KEY\n-----END PRIVATE KEY-----\n",
		);
		define( 'OPTINOTIFY_FCM_JSON_BASE64', base64_encode( (string) wp_json_encode( $b64_account ) ) );
		$this->assertSame( 'constant_base64', \OptiNotify\Crypto::get_credential_source() );
		$this->assertSame( $b64_account, \OptiNotify\Crypto::get_service_account() );

		// 1. Highest precedence: OPTINOTIFY_FCM_JSON_PATH overrides both base64 and database.
		$path_account = array(
			'project_id'   => 'path-project',
			'client_email' => 'path@path-project.iam.gserviceaccount.com',
			'private_key'  => "-----BEGIN PRIVATE KEY-----\nPATHKEY\n-----END PRIVATE KEY-----\n",
		);
		$temp_file    = tempnam( sys_get_temp_dir(), 'optinotify_sa_' );
		$this->assertIsString( $temp_file );
		file_put_contents( $temp_file, (string) wp_json_encode( $path_account ) );

		try {
			define( 'OPTINOTIFY_FCM_JSON_PATH', $temp_file );
			$this->assertSame( 'constant_path', \OptiNotify\Crypto::get_credential_source() );
			$this->assertSame( $path_account, \OptiNotify\Crypto::get_service_account() );
		} finally {
			if ( file_exists( $temp_file ) ) {
				unlink( $temp_file );
			}
		}
	}

	public function test_save_service_account_returns_wp_error_when_update_option_fails(): void {
		$GLOBALS['optinotify_test_fail_update_options'] = array( 'optinotify_fcm_credentials' );

		$account = array(
			'project_id'   => 'fail-db-project',
			'client_email' => 'fail@fail-db-project.iam.gserviceaccount.com',
			'private_key'  => "-----BEGIN PRIVATE KEY-----\nFAILKEY\n-----END PRIVATE KEY-----\n",
		);

		$result = \OptiNotify\Crypto::save_service_account( (string) wp_json_encode( $account ) );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'optinotify_credential_save_failed', $result->get_error_code() );
		$this->assertSame( 'none', \OptiNotify\Crypto::get_credential_source() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_multiline_base64_constant_decodes_cleanly(): void {
		$account = array(
			'project_id'   => 'multiline-b64-project',
			'client_email' => 'multiline@multiline-b64-project.iam.gserviceaccount.com',
			'private_key'  => "-----BEGIN PRIVATE KEY-----\nMULTILINEKEYWITHENOUGHLENGTHTOWRAP76CHARS\n-----END PRIVATE KEY-----\n",
		);

		// Simulate standard 76-char line-wrapped `base64` CLI output with leading/trailing whitespace.
		$wrapped = "  \n" . chunk_split( base64_encode( (string) wp_json_encode( $account ) ), 76, "\n" ) . "  ";
		define( 'OPTINOTIFY_FCM_JSON_BASE64', $wrapped );

		$this->assertSame( 'constant_base64', \OptiNotify\Crypto::get_credential_source() );
		$this->assertSame( $account, \OptiNotify\Crypto::get_service_account() );
	}
}
