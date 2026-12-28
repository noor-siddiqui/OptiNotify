<?php
/**
 * Per-post and per-product trigger override metabox.
 *
 * @package OptiNotify
 */

declare( strict_types=1 );

namespace OptiNotify\Admin;

use OptiNotify\Triggers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and saves the "OptiNotify Push Notification" metabox on post and product edit screens.
 */
final class Metabox {

	/**
	 * Post meta key storing the per-post trigger override.
	 */
	public const META_KEY = Triggers::OVERRIDE_META_KEY;

	/**
	 * Nonce action name for the metabox form.
	 */
	public const NONCE_ACTION = 'optinotify_save_metabox';

	/**
	 * Nonce field name rendered inside the metabox form.
	 */
	public const NONCE_FIELD = 'optinotify_metabox_nonce';

	/**
	 * Form field name for the override selector.
	 */
	private const INPUT_FIELD = 'optinotify_send_override';

	/**
	 * Allowed override values.
	 *
	 * @var array<int, string>
	 */
	private const VALID_OVERRIDES = array(
		'default',
		'force_on',
		'force_off',
	);

	/**
	 * Register WordPress metabox hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_meta_boxes' ) );
		add_action( 'save_post', array( __CLASS__, 'save_meta_box' ), 10, 2 );
	}

	/**
	 * Register the OptiNotify override metabox on supported post types.
	 *
	 * @return void
	 */
	public static function register_meta_boxes(): void {
		foreach ( self::get_supported_post_types() as $post_type ) {
			add_meta_box(
				'optinotify-trigger-override',
				__( 'OptiNotify Push Notification', 'optinotify' ),
				array( __CLASS__, 'render_meta_box' ),
				$post_type,
				'side',
				'default'
			);
		}
	}

	/**
	 * Render the metabox override selector and nonce field.
	 *
	 * @param object $post Current post object.
	 * @return void
	 */
	public static function render_meta_box( object $post ): void {
		$post_id  = isset( $post->ID ) ? (int) $post->ID : 0;
		$current  = self::get_override( $post_id );
		$options  = array(
			'default'   => __( 'Use global trigger settings', 'optinotify' ),
			'force_on'  => __( 'Force send push notification', 'optinotify' ),
			'force_off' => __( 'Do not send push notification', 'optinotify' ),
		);
		$field_id = 'optinotify-send-override';

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		?>
		<p>
			<label for="<?php echo esc_attr( $field_id ); ?>">
				<?php esc_html_e( 'Automated push notification behavior for this item:', 'optinotify' ); ?>
			</label>
		</p>
		<p>
			<select id="<?php echo esc_attr( $field_id ); ?>" name="<?php echo esc_attr( self::INPUT_FIELD ); ?>" class="widefat">
				<?php foreach ( $options as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>"<?php selected( $current, $value ); ?>>
						<?php echo esc_html( $label ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</p>
		<?php
	}

	/**
	 * Persist the per-post override meta when saving a supported post or product.
	 *
	 * @param int         $post_id Post ID.
	 * @param object|null $post    Optional post object.
	 * @return void
	 */
	public static function save_meta_box( int $post_id, ?object $post = null ): void {
		if ( $post_id <= 0 ) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		$post_type = ( is_object( $post ) && isset( $post->post_type ) )
			? (string) $post->post_type
			: (string) get_post_type( $post_id );

		if ( ! in_array( $post_type, self::get_supported_post_types(), true ) ) {
			return;
		}

		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE_FIELD ] ) );
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$raw_override = isset( $_POST[ self::INPUT_FIELD ] )
			? sanitize_key( wp_unslash( (string) $_POST[ self::INPUT_FIELD ] ) )
			: 'default';

		$override = self::normalize_override( $raw_override );
		update_post_meta( $post_id, self::META_KEY, $override );
	}

	/**
	 * Read the stored override value for a post or product.
	 *
	 * @param int $post_id Post or product ID.
	 * @return string Normalized override ('default', 'force_on', or 'force_off').
	 */
	public static function get_override( int $post_id ): string {
		if ( $post_id <= 0 ) {
			return 'default';
		}

		$stored = get_post_meta( $post_id, self::META_KEY, true );
		return self::normalize_override( is_string( $stored ) ? $stored : '' );
	}

	/**
	 * Read the override submitted in the current POST request if nonce-verified, else fall back to post meta.
	 *
	 * Ensures first-time publishes in Classic/WooCommerce editors honor the selected override
	 * even though `transition_post_status` fires before `save_post`.
	 *
	 * @param int $post_id Post or product ID.
	 * @return string Normalized override ('default', 'force_on', or 'force_off').
	 */
	public static function resolve_effective_override( int $post_id ): string {
		if ( $post_id <= 0 ) {
			return 'default';
		}

		if ( isset( $_POST[ self::NONCE_FIELD ], $_POST[ self::INPUT_FIELD ] ) ) {
			$nonce = sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE_FIELD ] ) );
			if ( wp_verify_nonce( $nonce, self::NONCE_ACTION ) && current_user_can( 'edit_post', $post_id ) ) {
				$submitted = sanitize_key( wp_unslash( (string) $_POST[ self::INPUT_FIELD ] ) );
				return self::normalize_override( $submitted );
			}
		}

		return self::get_override( $post_id );
	}

	/**
	 * Normalize an override string to one of the valid values.
	 *
	 * @param string $override Raw override string.
	 * @return string
	 */
	public static function normalize_override( string $override ): string {
		$normalized = sanitize_key( $override );
		return in_array( $normalized, self::VALID_OVERRIDES, true ) ? $normalized : 'default';
	}

	/**
	 * Return post types eligible for the OptiNotify trigger override metabox.
	 *
	 * @return array<int, string>
	 */
	public static function get_supported_post_types(): array {
		return array( 'post', 'product' );
	}
}
