<?php
/**
 * Admin settings page and option access for the AI concierge.
 *
 * @package TaskTweaky_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the plugin settings page and the id_ai_settings option.
 */
class ID_AI_Settings {

	const PAGE_SLUG = 'id-ai-concierge';
	const GROUP     = 'id_ai_settings_group';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_id_ai_clear_cache', array( $this, 'handle_clear_cache' ) );
		add_action( 'add_option_' . ID_AI_OPTION_SETTINGS, array( $this, 'clear_catalog_cache' ) );
		add_action( 'update_option_' . ID_AI_OPTION_SETTINGS, array( $this, 'clear_catalog_cache' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( ID_AI_PLUGIN_FILE ), array( $this, 'plugin_action_links' ) );
	}

	/**
	 * Stored settings merged over defaults.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$stored = get_option( ID_AI_OPTION_SETTINGS, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array_merge( id_ai_default_settings(), $stored );
	}

	/**
	 * Gemini key from wp-config.php first, then the settings option.
	 *
	 * @return string
	 */
	public static function get_api_key() {
		if ( defined( 'ID_AI_GEMINI_API_KEY' ) && '' !== trim( (string) ID_AI_GEMINI_API_KEY ) ) {
			return trim( (string) ID_AI_GEMINI_API_KEY );
		}

		$settings = self::get_settings();

		return isset( $settings['api_key'] ) ? trim( (string) $settings['api_key'] ) : '';
	}

	/**
	 * Whether the key is supplied by wp-config.php.
	 *
	 * @return bool
	 */
	public static function is_api_key_constant() {
		return defined( 'ID_AI_GEMINI_API_KEY' ) && '' !== trim( (string) ID_AI_GEMINI_API_KEY );
	}

	/**
	 * Absolute URL for a site-relative path setting.
	 *
	 * @param string $path Stored path or URL.
	 * @return string
	 */
	public static function absolute_url( $path ) {
		$path = trim( (string) $path );
		if ( '' === $path ) {
			return '';
		}

		return preg_match( '#^https?://#i', $path ) ? $path : home_url( '/' . ltrim( $path, '/' ) );
	}

	public function register_menu() {
		add_menu_page(
			__( 'TaskTweaky AI', 'tasktweaky-ai-concierge' ),
			__( 'TaskTweaky AI', 'tasktweaky-ai-concierge' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' ),
			'dashicons-format-chat',
			58
		);
	}

	public function register_settings() {
		register_setting(
			self::GROUP,
			ID_AI_OPTION_SETTINGS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => id_ai_default_settings(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Sanitize submitted settings. A blank key field keeps the saved key.
	 *
	 * @param mixed $input Submitted values.
	 * @return array
	 */
	public function sanitize( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$settings = self::get_settings();
		$defaults = id_ai_default_settings();

		if ( self::is_api_key_constant() ) {
			unset( $settings['api_key'] );
		} else {
			$submitted_key = isset( $input['api_key'] ) ? sanitize_text_field( wp_unslash( $input['api_key'] ) ) : '';
			if ( '' !== $submitted_key ) {
				$settings['api_key'] = $submitted_key;
			}
		}

		$model             = isset( $input['model'] ) ? sanitize_text_field( wp_unslash( $input['model'] ) ) : '';
		$settings['model'] = '' !== $model ? $model : $defaults['model'];

		$settings['policies'] = isset( $input['policies'] )
			? sanitize_textarea_field( wp_unslash( $input['policies'] ) )
			: $defaults['policies'];

		$settings['messenger_url'] = isset( $input['messenger_url'] ) ? esc_url_raw( wp_unslash( $input['messenger_url'] ) ) : '';
		$settings['whatsapp_url']  = isset( $input['whatsapp_url'] ) ? esc_url_raw( wp_unslash( $input['whatsapp_url'] ) ) : '';
		$settings['contact_email'] = isset( $input['contact_email'] ) ? sanitize_email( wp_unslash( $input['contact_email'] ) ) : '';

		$submit_url = isset( $input['submit_task_url'] ) ? sanitize_text_field( wp_unslash( $input['submit_task_url'] ) ) : '';
		$settings['submit_task_url'] = '' !== $submit_url ? $submit_url : $defaults['submit_task_url'];

		$submit_label = isset( $input['submit_task_label'] ) ? sanitize_text_field( wp_unslash( $input['submit_task_label'] ) ) : '';
		$settings['submit_task_label'] = '' !== $submit_label ? $submit_label : $defaults['submit_task_label'];

		return $settings;
	}

	public function handle_clear_cache() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tasktweaky-ai-concierge' ) );
		}

		check_admin_referer( 'id_ai_clear_cache' );

		delete_transient( ID_AI_TRANSIENT_CATALOG );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'                => self::PAGE_SLUG,
					'id_ai_cache_cleared' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function clear_catalog_cache() {
		delete_transient( ID_AI_TRANSIENT_CATALOG );
	}

	/**
	 * @param array $links Existing action links.
	 * @return array
	 */
	public function plugin_action_links( $links ) {
		$url = add_query_arg( 'page', self::PAGE_SLUG, admin_url( 'admin.php' ) );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'tasktweaky-ai-concierge' ) . '</a>' );

		return $links;
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings  = self::get_settings();
		$constant  = self::is_api_key_constant();
		$has_key   = '' !== self::get_api_key();
		$catalog   = get_transient( ID_AI_TRANSIENT_CATALOG );
		$cleared   = isset( $_GET['id_ai_cache_cleared'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['id_ai_cache_cleared'] ) );
		$cached_at = is_array( $catalog ) && isset( $catalog['built_at'] ) ? (int) $catalog['built_at'] : 0;
		$counts    = is_array( $catalog ) && isset( $catalog['counts'] ) && is_array( $catalog['counts'] ) ? $catalog['counts'] : array();
		$pages     = isset( $counts['pages'] ) ? (int) $counts['pages'] : 0;
		$posts     = isset( $counts['posts'] ) ? (int) $counts['posts'] : 0;
		$preview   = is_array( $catalog ) && isset( $catalog['text'] ) ? (string) $catalog['text'] : '';
		?>
		<div class="wrap id-ai-wrap">
			<h1><?php esc_html_e( 'TaskTweaky AI Concierge', 'tasktweaky-ai-concierge' ); ?></h1>

			<?php settings_errors(); ?>

			<?php if ( $cleared ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Knowledge snapshot cache cleared.', 'tasktweaky-ai-concierge' ); ?></p></div>
			<?php endif; ?>

			<style>
				.id-ai-wrap .id-ai-status { max-width: 760px; margin: 12px 0 18px; padding: 8px 12px; background: #fff; border: 1px solid #dcdcde; }
				.id-ai-wrap .id-ai-status li { margin: 2px 0; }
				.id-ai-wrap .id-ai-ok { color: #008a20; font-weight: 600; }
				.id-ai-wrap .id-ai-missing { color: #b32d2e; font-weight: 600; }
				.id-ai-wrap .id-ai-preview { max-width: 860px; width: 100%; font-family: Consolas, Monaco, monospace; font-size: 12px; background: #f6f7f7; }
			</style>

			<ul class="id-ai-status">
				<li>
					<?php esc_html_e( 'API key:', 'tasktweaky-ai-concierge' ); ?>
					<?php if ( $constant ) : ?>
						<span class="id-ai-ok"><?php esc_html_e( 'defined in wp-config.php (ID_AI_GEMINI_API_KEY)', 'tasktweaky-ai-concierge' ); ?></span>
					<?php elseif ( $has_key ) : ?>
						<span class="id-ai-ok"><?php esc_html_e( 'saved in settings', 'tasktweaky-ai-concierge' ); ?></span>
					<?php else : ?>
						<span class="id-ai-missing"><?php esc_html_e( 'not configured', 'tasktweaky-ai-concierge' ); ?></span>
					<?php endif; ?>
				</li>
				<li><?php esc_html_e( 'Model:', 'tasktweaky-ai-concierge' ); ?> <code><?php echo esc_html( $settings['model'] ); ?></code></li>
				<li>
					<?php esc_html_e( 'Knowledge snapshot:', 'tasktweaky-ai-concierge' ); ?>
					<?php if ( false === $catalog ) : ?>
						<?php esc_html_e( 'empty (built on the first chat request)', 'tasktweaky-ai-concierge' ); ?>
					<?php elseif ( $cached_at > 0 ) : ?>
						<?php
						printf(
							/* translators: %s: human readable time difference */
							esc_html__( 'cached %s ago', 'tasktweaky-ai-concierge' ),
							esc_html( human_time_diff( $cached_at ) )
						);
						printf(
							/* translators: 1: page count, 2: post count */
							' &middot; ' . esc_html__( '%1$d pages, %2$d posts', 'tasktweaky-ai-concierge' ),
							$pages,
							$posts
						);
						?>
					<?php else : ?>
						<?php esc_html_e( 'cached', 'tasktweaky-ai-concierge' ); ?>
					<?php endif; ?>
				</li>
			</ul>

			<form action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>" method="post">
				<?php settings_fields( self::GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="id-ai-api-key"><?php esc_html_e( 'Gemini API key', 'tasktweaky-ai-concierge' ); ?></label></th>
						<td>
							<?php if ( $constant ) : ?>
								<p><?php esc_html_e( 'The key is read from ID_AI_GEMINI_API_KEY in wp-config.php. Remove the constant to manage it here.', 'tasktweaky-ai-concierge' ); ?></p>
							<?php else : ?>
								<input type="password" class="regular-text" id="id-ai-api-key" name="<?php echo esc_attr( ID_AI_OPTION_SETTINGS ); ?>[api_key]" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( $has_key ? __( 'Saved - leave blank to keep', 'tasktweaky-ai-concierge' ) : 'AIza...' ); ?>">
								<p class="description"><?php esc_html_e( 'Stored only on the server and never sent to the browser. Prefer ID_AI_GEMINI_API_KEY in wp-config.php.', 'tasktweaky-ai-concierge' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="id-ai-model"><?php esc_html_e( 'Model', 'tasktweaky-ai-concierge' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="id-ai-model" name="<?php echo esc_attr( ID_AI_OPTION_SETTINGS ); ?>[model]" value="<?php echo esc_attr( $settings['model'] ); ?>" placeholder="gemini-3.5-flash-lite">
							<p class="description"><?php esc_html_e( 'Gemini model ID used for generateContent requests.', 'tasktweaky-ai-concierge' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="id-ai-policies"><?php esc_html_e( 'Policies & process', 'tasktweaky-ai-concierge' ); ?></label></th>
						<td>
							<textarea class="large-text code" rows="10" id="id-ai-policies" name="<?php echo esc_attr( ID_AI_OPTION_SETTINGS ); ?>[policies]"><?php echo esc_textarea( $settings['policies'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Appended to the site snapshot as AI context. Keep it factual: pricing rules, turnaround, payment, revisions.', 'tasktweaky-ai-concierge' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="id-ai-submit-url"><?php esc_html_e( 'Task form URL', 'tasktweaky-ai-concierge' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="id-ai-submit-url" name="<?php echo esc_attr( ID_AI_OPTION_SETTINGS ); ?>[submit_task_url]" value="<?php echo esc_attr( $settings['submit_task_url'] ); ?>" placeholder="/submit-task">
							<input type="text" class="regular-text" id="id-ai-submit-label" name="<?php echo esc_attr( ID_AI_OPTION_SETTINGS ); ?>[submit_task_label]" value="<?php echo esc_attr( $settings['submit_task_label'] ); ?>" placeholder="Submit a Task" style="margin-top:6px;max-width:220px;">
							<p class="description"><?php esc_html_e( 'Preferred call-to-action: the page URL and the button label the AI should offer when a visitor is ready to start.', 'tasktweaky-ai-concierge' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="id-ai-messenger"><?php esc_html_e( 'Messenger URL', 'tasktweaky-ai-concierge' ); ?></label></th>
						<td>
							<input type="url" class="regular-text" id="id-ai-messenger" name="<?php echo esc_attr( ID_AI_OPTION_SETTINGS ); ?>[messenger_url]" value="<?php echo esc_attr( $settings['messenger_url'] ); ?>" placeholder="https://m.me/...">
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="id-ai-whatsapp"><?php esc_html_e( 'WhatsApp URL', 'tasktweaky-ai-concierge' ); ?></label></th>
						<td>
							<input type="url" class="regular-text" id="id-ai-whatsapp" name="<?php echo esc_attr( ID_AI_OPTION_SETTINGS ); ?>[whatsapp_url]" value="<?php echo esc_attr( $settings['whatsapp_url'] ); ?>" placeholder="https://wa.me/...">
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="id-ai-email"><?php esc_html_e( 'Contact email', 'tasktweaky-ai-concierge' ); ?></label></th>
						<td>
							<input type="email" class="regular-text" id="id-ai-email" name="<?php echo esc_attr( ID_AI_OPTION_SETTINGS ); ?>[contact_email]" value="<?php echo esc_attr( isset( $settings['contact_email'] ) ? $settings['contact_email'] : '' ); ?>" placeholder="hello@tasktweaky.com">
							<p class="description"><?php esc_html_e( 'Used in chat replies and the email button when both Messenger and WhatsApp are empty.', 'tasktweaky-ai-concierge' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<input type="hidden" name="action" value="id_ai_clear_cache">
				<?php wp_nonce_field( 'id_ai_clear_cache' ); ?>
				<?php submit_button( __( 'Rebuild knowledge snapshot', 'tasktweaky-ai-concierge' ), 'secondary', 'submit', false ); ?>
			</form>

			<?php if ( '' !== $preview ) : ?>
				<h2 style="margin-top:24px;"><?php esc_html_e( 'Snapshot preview', 'tasktweaky-ai-concierge' ); ?></h2>
				<textarea class="id-ai-preview" rows="16" readonly><?php echo esc_textarea( $preview ); ?></textarea>
			<?php endif; ?>
		</div>
		<?php
	}
}
