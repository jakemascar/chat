<?php
/**
 * Admin settings page and option access for the AI concierge.
 *
 * @package Concierge_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the plugin settings page and the csync_settings option.
 */
class CSYNC_Settings {

	const PAGE_SLUG = 'csync-concierge';
	const GROUP     = 'csync_settings_group';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_csync_clear_cache', array( $this, 'handle_clear_cache' ) );
		add_action( 'add_option_' . CSYNC_OPTION_SETTINGS, array( $this, 'clear_catalog_cache' ) );
		add_action( 'update_option_' . CSYNC_OPTION_SETTINGS, array( $this, 'clear_catalog_cache' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CSYNC_PLUGIN_FILE ), array( $this, 'plugin_action_links' ) );
	}

	/**
	 * Stored settings merged over defaults.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$stored = get_option( CSYNC_OPTION_SETTINGS, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array_merge( csync_default_settings(), $stored );
	}

	/**
	 * Gemini key from wp-config.php first, then the settings option.
	 *
	 * @return string
	 */
	public static function get_api_key() {
		$constant = self::constant_key();
		if ( '' !== $constant ) {
			return $constant;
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
		return '' !== self::constant_key();
	}

	/**
	 * Key defined in wp-config.php. The Scout constant and the old constant name
	 * are also accepted so one definition can serve both plugins.
	 *
	 * @return string
	 */
	private static function constant_key() {
		foreach ( array( 'CSYNC_GEMINI_API_KEY', 'CNS_GEMINI_API_KEY', 'ID_AI_GEMINI_API_KEY' ) as $name ) {
			if ( defined( $name ) && '' !== trim( (string) constant( $name ) ) ) {
				return trim( (string) constant( $name ) );
			}
		}

		return '';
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

		return preg_match( '#^https?://#i', $path ) ? esc_url_raw( $path ) : esc_url_raw( home_url( '/' . ltrim( $path, '/' ) ) );
	}

	public function register_menu() {
		add_menu_page(
			__( 'Concierge Sync', 'concierge-sync' ),
			__( 'Concierge Sync', 'concierge-sync' ),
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
			CSYNC_OPTION_SETTINGS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => csync_default_settings(),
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
		$defaults = csync_default_settings();

		delete_transient( 'csync_models_available' );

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

		$settings['brand_name'] = isset( $input['brand_name'] )
			? $this->clean_line( wp_unslash( $input['brand_name'] ), 60 )
			: '';

		$settings['business_description'] = isset( $input['business_description'] )
			? $this->clean_line( wp_unslash( $input['business_description'] ), 300 )
			: '';

		$settings['font_family'] = isset( $input['font_family'] )
			? $this->sanitize_font( wp_unslash( $input['font_family'] ) )
			: $defaults['font_family'];

		$settings['accent_color'] = $this->sanitize_color(
			isset( $input['accent_color'] ) ? wp_unslash( $input['accent_color'] ) : '',
			$defaults['accent_color']
		);
		$settings['hover_color']  = $this->sanitize_color(
			isset( $input['hover_color'] ) ? wp_unslash( $input['hover_color'] ) : '',
			$defaults['hover_color']
		);
		$settings['header_color'] = $this->sanitize_color(
			isset( $input['header_color'] ) ? wp_unslash( $input['header_color'] ) : '',
			$defaults['header_color']
		);

		$settings['greeting'] = isset( $input['greeting'] ) ? $this->clean_line( wp_unslash( $input['greeting'] ), 200 ) : '';
		$settings['teaser']   = isset( $input['teaser'] ) ? $this->clean_line( wp_unslash( $input['teaser'] ), 200 ) : '';
		$settings['chips']    = isset( $input['chips'] ) ? $this->sanitize_chips( wp_unslash( $input['chips'] ) ) : '';

		$settings['policies'] = isset( $input['policies'] )
			? sanitize_textarea_field( wp_unslash( $input['policies'] ) )
			: $defaults['policies'];

		$settings['knowledge'] = isset( $input['knowledge'] )
			? $this->clean_textarea( wp_unslash( $input['knowledge'] ), 6000 )
			: '';

		$settings['messenger_url'] = isset( $input['messenger_url'] ) ? esc_url_raw( wp_unslash( $input['messenger_url'] ) ) : '';
		$settings['whatsapp_url']  = isset( $input['whatsapp_url'] ) ? esc_url_raw( wp_unslash( $input['whatsapp_url'] ) ) : '';
		$settings['contact_email'] = isset( $input['contact_email'] ) ? sanitize_email( wp_unslash( $input['contact_email'] ) ) : '';

		$submit_url = isset( $input['submit_task_url'] ) ? sanitize_text_field( wp_unslash( $input['submit_task_url'] ) ) : '';
		$settings['submit_task_url'] = '' !== $submit_url ? $submit_url : '';

		$submit_label = isset( $input['submit_task_label'] ) ? $this->clean_line( wp_unslash( $input['submit_task_label'] ), 40 ) : '';
		$settings['submit_task_label'] = $submit_label;

		$settings['daily_token_budget'] = isset( $input['daily_token_budget'] ) ? (int) $input['daily_token_budget'] : 250000;
		$settings['daily_token_budget'] = max( 0, min( 10000000, $settings['daily_token_budget'] ) );

		$settings['remove_data_on_uninstall'] = empty( $input['remove_data_on_uninstall'] ) ? 0 : 1;

		return $settings;
	}

	/**
	 * Multi-line text: tags stripped, blank lines kept, capped.
	 *
	 * @param string $value Raw value.
	 * @param int    $limit Max characters.
	 * @return string
	 */
	private function clean_textarea( $value, $limit ) {
		$value = trim( sanitize_textarea_field( (string) $value ) );

		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, $limit );
		}

		return substr( $value, 0, $limit );
	}

	/**
	 * Single-line text trimmed to a character budget.
	 *
	 * @param string $value Raw value.
	 * @param int    $limit Max characters.
	 * @return string
	 */
	private function clean_line( $value, $limit ) {
		$value = trim( preg_replace( '/\s+/u', ' ', sanitize_text_field( (string) $value ) ) );

		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, $limit );
		}

		return substr( $value, 0, $limit );
	}

	/**
	 * One chip per line, up to four, each capped.
	 *
	 * @param string $value Raw textarea value.
	 * @return string
	 */
	private function sanitize_chips( $value ) {
		$lines = preg_split( '/[\r\n]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY );
		$out   = array();

		foreach ( (array) $lines as $line ) {
			$line = $this->clean_line( $line, 80 );
			if ( '' !== $line ) {
				$out[] = $line;
			}
			if ( count( $out ) >= 4 ) {
				break;
			}
		}

		return implode( "\n", $out );
	}

	/**
	 * Font stack restricted to names, commas and hyphens so it cannot break
	 * out of the inline CSS variable it is injected into.
	 *
	 * @param string $value Raw font family.
	 * @return string
	 */
	private function sanitize_font( $value ) {
		$defaults = csync_default_settings();
		$value    = trim( (string) $value );

		if ( '' === $value || ! preg_match( '/^[A-Za-z0-9 ,\-]+$/', $value ) ) {
			return $defaults['font_family'];
		}

		return substr( $value, 0, 80 );
	}

	/**
	 * Valid hex colour, else the default for that token.
	 *
	 * @param string $value    Raw value.
	 * @param string $fallback Default colour.
	 * @return string
	 */
	private function sanitize_color( $value, $fallback ) {
		$color = sanitize_hex_color( (string) $value );
		if ( ! $color ) {
			return $fallback;
		}

		$hex = ltrim( $color, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}

		return '#' . strtolower( $hex );
	}

	/**
	 * Rebuild the snapshot now and report the entry count.
	 */
	public function handle_clear_cache() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'concierge-sync' ) );
		}

		check_admin_referer( 'csync_clear_cache' );

		delete_transient( CSYNC_TRANSIENT_CATALOG );

		$catalog = CSYNC_Context_Builder::get_catalog();
		$count   = isset( $catalog['items'] ) ? (int) $catalog['items'] : 0;

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'               => self::PAGE_SLUG,
					'csync_rebuilt'      => $count,
					'csync_cache_cleared' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function clear_catalog_cache() {
		delete_transient( CSYNC_TRANSIENT_CATALOG );
	}

	/**
	 * @param array $links Existing action links.
	 * @return array
	 */
	public function plugin_action_links( $links ) {
		$url = add_query_arg( 'page', self::PAGE_SLUG, admin_url( 'admin.php' ) );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'concierge-sync' ) . '</a>' );

		return $links;
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = self::get_settings();
		$constant = self::is_api_key_constant();
		$has_key  = '' !== self::get_api_key();
		$catalog  = get_transient( CSYNC_TRANSIENT_CATALOG );
		$cleared  = isset( $_GET['csync_cache_cleared'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['csync_cache_cleared'] ) );
		$rebuilt  = isset( $_GET['csync_rebuilt'] ) ? (int) $_GET['csync_rebuilt'] : -1;

		$built_at = is_array( $catalog ) && isset( $catalog['built_at'] ) ? (int) $catalog['built_at'] : 0;
		$counts   = is_array( $catalog ) && isset( $catalog['counts'] ) && is_array( $catalog['counts'] ) ? $catalog['counts'] : array();
		$entries  = isset( $catalog['items'] ) ? (int) $catalog['items'] : 0;
		$pages    = isset( $counts['pages'] ) ? (int) $counts['pages'] : 0;
		$posts    = isset( $counts['posts'] ) ? (int) $counts['posts'] : 0;
		$preview  = is_array( $catalog ) && isset( $catalog['text'] ) ? (string) $catalog['text'] : '';

		$usage       = self::token_usage();
		$budget      = (int) $settings['daily_token_budget'];
		$model_check = $this->model_status( $settings );
		$cta_check   = $this->cta_status( $settings );

		$snapshot_line = __( 'Not built yet', 'concierge-sync' );
		if ( is_array( $catalog ) && $built_at > 0 ) {
			/* translators: %s: human readable time difference. */
			$snapshot_line = sprintf( __( 'Built %s ago', 'concierge-sync' ), human_time_diff( $built_at ) );
		} elseif ( is_array( $catalog ) ) {
			$snapshot_line = __( 'Cached', 'concierge-sync' );
		}
		?>
		<div class="wrap csync-wrap">
			<h1><?php esc_html_e( 'Concierge Sync', 'concierge-sync' ); ?></h1>
			<p class="description"><?php esc_html_e( 'Answers visitor questions from the site\'s published pages and posts plus the policies and knowledge you write. Only the Site Profile is site-specific.', 'concierge-sync' ); ?></p>

			<?php settings_errors(); ?>

			<?php if ( $cleared ) : ?>
				<div class="notice notice-success is-dismissible">
					<p>
						<?php
						if ( $rebuilt >= 0 ) {
							printf(
								/* translators: %d: entry count. */
								esc_html__( 'Knowledge snapshot rebuilt: %d entries.', 'concierge-sync' ),
								$rebuilt
							);
						} else {
							esc_html_e( 'Knowledge snapshot cache cleared.', 'concierge-sync' );
						}
						?>
					</p>
				</div>
			<?php endif; ?>

			<style>
				.csync-wrap .csync-status{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:8px;max-width:1100px;margin:14px 0 16px}
				.csync-wrap .csync-stat{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:8px 10px}
				.csync-wrap .csync-stat span{display:block;color:#646970;font-size:11px;text-transform:uppercase;letter-spacing:.04em}
				.csync-wrap .csync-stat strong{display:block;font-size:15px;line-height:1.4;overflow-wrap:anywhere}
				.csync-wrap .csync-ok{color:#007017}
				.csync-wrap .csync-bad{color:#b32d2e}
				.csync-wrap .form-table th{width:190px}
				.csync-wrap .form-table td{padding:8px 10px 8px 0}
				.csync-wrap .form-table td p{margin:4px 0 0}
				.csync-wrap h2{font-size:15px;margin:22px 0 4px}
				.csync-wrap .csync-color{width:44px;height:30px;padding:0;border:1px solid #8c8f94;border-radius:4px;vertical-align:middle}
				.csync-wrap .csync-hint{max-width:720px}
				.csync-wrap .csync-actions{display:flex;gap:8px;flex-wrap:wrap;margin:6px 0 16px;align-items:center}
				.csync-wrap .csync-preview{max-width:860px;width:100%;font-family:Consolas,Monaco,monospace;font-size:12px;background:#f6f7f7}
			</style>

			<div class="csync-status">
				<div class="csync-stat"><span><?php esc_html_e( 'Snapshot', 'concierge-sync' ); ?></span><strong><?php echo esc_html( $snapshot_line ); ?></strong></div>
				<div class="csync-stat"><span><?php esc_html_e( 'Entries', 'concierge-sync' ); ?></span><strong><?php echo esc_html( $entries > 0 ? sprintf( '%1$d (%2$d pages, %3$d posts)', $entries, $pages, $posts ) : '0' ); ?></strong></div>
				<div class="csync-stat"><span><?php esc_html_e( 'Model', 'concierge-sync' ); ?></span><strong><?php echo esc_html( $settings['model'] ); ?></strong></div>
				<div class="csync-stat"><span><?php esc_html_e( 'API key', 'concierge-sync' ); ?></span><strong class="<?php echo $has_key ? 'csync-ok' : 'csync-bad'; ?>"><?php echo $has_key ? esc_html( $constant ? __( 'From wp-config.php', 'concierge-sync' ) : __( 'Saved', 'concierge-sync' ) ) : esc_html__( 'Missing', 'concierge-sync' ); ?></strong></div>
				<div class="csync-stat"><span><?php esc_html_e( 'AI tokens today', 'concierge-sync' ); ?></span><strong><?php echo esc_html( number_format_i18n( $usage['total'] ) ); ?><?php echo $budget > 0 ? ' / ' . esc_html( number_format_i18n( $budget ) ) : ' · ' . esc_html__( 'no cap', 'concierge-sync' ); ?></strong></div>
			</div>

			<?php if ( ! $has_key ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'No Gemini API key is configured, so the chat cannot answer.', 'concierge-sync' ); ?></p></div>
			<?php endif; ?>

			<?php if ( is_array( $model_check ) ) : ?>
				<div class="notice notice-warning inline"><p><?php echo esc_html( $model_check['message'] ); ?></p></div>
			<?php endif; ?>

			<?php if ( is_array( $cta_check ) && 'ok' !== $cta_check['level'] ) : ?>
				<div class="notice notice-<?php echo esc_attr( 'error' === $cta_check['level'] ? 'error' : 'warning' ); ?> inline"><p><?php echo esc_html( $cta_check['message'] ); ?></p></div>
			<?php endif; ?>

			<div class="csync-actions">
				<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
					<input type="hidden" name="action" value="csync_clear_cache">
					<?php wp_nonce_field( 'csync_clear_cache' ); ?>
					<?php submit_button( __( 'Rebuild knowledge snapshot', 'concierge-sync' ), 'secondary', 'submit', false ); ?>
				</form>
				<span class="description"><?php esc_html_e( 'Rebuilds from published pages and posts; recent edits are picked up automatically.', 'concierge-sync' ); ?></span>
			</div>

			<form action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>" method="post">
				<?php settings_fields( self::GROUP ); ?>

				<h2><?php esc_html_e( 'AI service', 'concierge-sync' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php if ( $constant ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'API key', 'concierge-sync' ); ?></th>
							<td><p class="description csync-hint"><?php esc_html_e( 'Provided by a constant in wp-config.php. No key is stored here and nothing needs to be entered.', 'concierge-sync' ); ?></p></td>
						</tr>
					<?php else : ?>
						<tr>
							<th scope="row"><label for="csync-api-key"><?php esc_html_e( 'Gemini API key', 'concierge-sync' ); ?></label></th>
							<td>
								<input type="password" class="regular-text" id="csync-api-key" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[api_key]" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( $has_key ? __( 'Saved — leave blank to keep', 'concierge-sync' ) : 'AIza...' ); ?>">
								<p class="description csync-hint"><?php esc_html_e( 'Stored only on the server and never sent to the browser. A key can also be supplied from wp-config.php to keep it out of the database.', 'concierge-sync' ); ?></p>
							</td>
						</tr>
					<?php endif; ?>
					<tr>
						<th scope="row"><label for="csync-model"><?php esc_html_e( 'Gemini model', 'concierge-sync' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="csync-model" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[model]" value="<?php echo esc_attr( $settings['model'] ); ?>" placeholder="gemini-3.5-flash-lite">
							<p class="description csync-hint"><?php esc_html_e( 'Any Gemini model that supports generateContent. The name is checked against your API key automatically: if it is unavailable a warning appears here and replies use the built-in fallback.', 'concierge-sync' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="csync-budget"><?php esc_html_e( 'Daily token budget', 'concierge-sync' ); ?></label></th>
						<td>
							<input type="number" min="0" max="10000000" step="10000" id="csync-budget" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[daily_token_budget]" value="<?php echo esc_attr( $budget ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'Assistant replies stop for the rest of the day after this many Gemini tokens, protecting the key from runaway cost. 0 removes the cap.', 'concierge-sync' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Site profile', 'concierge-sync' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="csync-brand"><?php esc_html_e( 'Brand name', 'concierge-sync' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="csync-brand" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[brand_name]" value="<?php echo esc_attr( $settings['brand_name'] ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" />
							<p class="description"><?php esc_html_e( 'Used in the assistant prompt and the widget header. Blank uses the site title.', 'concierge-sync' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="csync-description"><?php esc_html_e( 'Business description', 'concierge-sync' ); ?></label></th>
						<td>
							<input type="text" class="large-text" id="csync-description" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[business_description]" value="<?php echo esc_attr( $settings['business_description'] ); ?>" />
							<p class="description"><?php esc_html_e( 'One sentence the assistant is told about the business, e.g. what it sells and how it works.', 'concierge-sync' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Colours', 'concierge-sync' ); ?></th>
						<td>
							<label><?php esc_html_e( 'Accent', 'concierge-sync' ); ?> <input type="color" class="csync-color" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[accent_color]" value="<?php echo esc_attr( $settings['accent_color'] ); ?>" /></label>
							&nbsp;&nbsp;
							<label><?php esc_html_e( 'Accent hover', 'concierge-sync' ); ?> <input type="color" class="csync-color" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[hover_color]" value="<?php echo esc_attr( $settings['hover_color'] ); ?>" /></label>
							&nbsp;&nbsp;
							<label><?php esc_html_e( 'Header', 'concierge-sync' ); ?> <input type="color" class="csync-color" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[header_color]" value="<?php echo esc_attr( $settings['header_color'] ); ?>" /></label>
							<p class="description"><?php esc_html_e( 'Launcher, send button and link buttons follow the accent; the header gradient starts at the header colour.', 'concierge-sync' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="csync-font"><?php esc_html_e( 'Font family', 'concierge-sync' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="csync-font" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[font_family]" value="<?php echo esc_attr( $settings['font_family'] ); ?>" />
							<p class="description"><?php esc_html_e( 'A web-safe stack such as Inter, Arial, sans-serif. The font must already be loaded by the site or the browser.', 'concierge-sync' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="csync-greeting"><?php esc_html_e( 'Greeting', 'concierge-sync' ); ?></label></th>
						<td>
							<input type="text" class="large-text" id="csync-greeting" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[greeting]" value="<?php echo esc_attr( $settings['greeting'] ); ?>" />
							<p class="description"><?php esc_html_e( 'First assistant message. Blank uses a generic greeting built from the brand name.', 'concierge-sync' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="csync-teaser"><?php esc_html_e( 'Teaser bubble', 'concierge-sync' ); ?></label></th>
						<td>
							<input type="text" class="large-text" id="csync-teaser" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[teaser]" value="<?php echo esc_attr( $settings['teaser'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Nudge shown next to the launcher. Blank uses a generic message.', 'concierge-sync' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="csync-chips"><?php esc_html_e( 'Quick questions', 'concierge-sync' ); ?></label></th>
						<td>
							<textarea id="csync-chips" class="large-text code" rows="4" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[chips]"><?php echo esc_textarea( $settings['chips'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One starter question per line, up to four. Blank uses the defaults.', 'concierge-sync' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="csync-submit-label"><?php esc_html_e( 'CTA button', 'concierge-sync' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="csync-submit-label" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[submit_task_label]" value="<?php echo esc_attr( $settings['submit_task_label'] ); ?>" placeholder="<?php esc_attr_e( 'Get started', 'concierge-sync' ); ?>" style="max-width:200px" />
							<input type="text" class="regular-text" id="csync-submit-url" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[submit_task_url]" value="<?php echo esc_attr( $settings['submit_task_url'] ); ?>" placeholder="<?php esc_attr_e( '/contact/', 'concierge-sync' ); ?>" />
							<p class="description"><?php esc_html_e( 'Label and page the assistant offers when a visitor is ready to act. The page is accepted even when it is not in the snapshot. Leave blank to offer no CTA.', 'concierge-sync' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="csync-policies"><?php esc_html_e( 'Policies & process', 'concierge-sync' ); ?></label></th>
						<td>
							<textarea class="large-text code" rows="8" id="csync-policies" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[policies]"><?php echo esc_textarea( $settings['policies'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Facts the pages do not state: opening hours, response times, payment or delivery terms. Always sent to the assistant.', 'concierge-sync' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="csync-knowledge"><?php esc_html_e( 'Knowledge base', 'concierge-sync' ); ?></label></th>
						<td>
							<textarea class="large-text code" rows="8" id="csync-knowledge" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[knowledge]"><?php echo esc_textarea( $settings['knowledge'] ); ?></textarea>
							<p class="description csync-hint"><?php esc_html_e( 'Facts the assistant always gets, before any page content: one fact per line, and FAQ pairs as "Question? Answer." Use it for prices, guarantees or answers the pages state badly.', 'concierge-sync' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="csync-messenger"><?php esc_html_e( 'Messenger URL', 'concierge-sync' ); ?></label></th>
						<td><input type="url" class="regular-text" id="csync-messenger" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[messenger_url]" value="<?php echo esc_attr( $settings['messenger_url'] ); ?>" placeholder="https://m.me/..."></td>
					</tr>
					<tr>
						<th scope="row"><label for="csync-whatsapp"><?php esc_html_e( 'WhatsApp URL', 'concierge-sync' ); ?></label></th>
						<td><input type="url" class="regular-text" id="csync-whatsapp" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[whatsapp_url]" value="<?php echo esc_attr( $settings['whatsapp_url'] ); ?>" placeholder="https://wa.me/..."></td>
					</tr>
					<tr>
						<th scope="row"><label for="csync-email"><?php esc_html_e( 'Contact email', 'concierge-sync' ); ?></label></th>
						<td>
							<input type="email" class="regular-text" id="csync-email" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[contact_email]" value="<?php echo esc_attr( $settings['contact_email'] ); ?>" placeholder="hello@example.com">
							<p class="description"><?php esc_html_e( 'Used in chat replies and the email button when both Messenger and WhatsApp are empty.', 'concierge-sync' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'On uninstall', 'concierge-sync' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( CSYNC_OPTION_SETTINGS ); ?>[remove_data_on_uninstall]" value="1" <?php checked( ! empty( $settings['remove_data_on_uninstall'] ) ); ?> /> <?php esc_html_e( 'Delete settings, snapshot cache and usage data when the plugin is deleted', 'concierge-sync' ); ?></label>
							<p class="description"><?php esc_html_e( 'Off by default: deleting the plugin keeps your settings so a reinstall resumes where it left off.', 'concierge-sync' ); ?></p>
						</td>
					</tr>
				</table>

				<?php submit_button( __( 'Save settings', 'concierge-sync' ) ); ?>
			</form>

			<?php if ( '' !== $preview ) : ?>
				<details style="max-width:1100px;margin-top:10px">
					<summary style="cursor:pointer"><?php esc_html_e( 'Preview knowledge sent to Gemini', 'concierge-sync' ); ?></summary>
					<textarea class="csync-preview" rows="16" readonly style="margin-top:8px"><?php echo esc_textarea( $preview ); ?></textarea>
				</details>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Today's Gemini token usage recorded by the chat endpoint.
	 *
	 * @return array{day:string,total:int}
	 */
	private static function token_usage() {
		$today = gmdate( 'Y-m-d' );
		$usage = get_option( 'csync_token_usage', array() );

		if ( ! is_array( $usage ) || ! isset( $usage['day'] ) || $today !== (string) $usage['day'] ) {
			return array(
				'day'   => $today,
				'total' => 0,
			);
		}

		return array(
			'day'   => $today,
			'total' => isset( $usage['total'] ) ? (int) $usage['total'] : 0,
		);
	}

	/**
	 * Whether the configured CTA page resolves. Cached for 12h on success, 1h
	 * on problems so a fixed page clears the warning quickly.
	 *
	 * @param array $settings Site profile.
	 * @return array{level:string,message:string}
	 */
	private function cta_status( $settings ) {
		$url = self::absolute_url( isset( $settings['submit_task_url'] ) ? $settings['submit_task_url'] : '' );
		if ( '' === $url ) {
			return array(
				'level'   => 'warning',
				'message' => __( 'No CTA page is set, so chat replies cannot offer a next step.', 'concierge-sync' ),
			);
		}

		$cache_key = 'csync_cta_check_' . md5( $url );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$response = wp_remote_head(
			$url,
			array(
				'timeout'     => 6,
				'redirection' => 2,
				'headers'     => array( 'User-Agent' => 'ConciergeSync/' . CSYNC_VERSION ),
			)
		);

		if ( is_wp_error( $response ) ) {
			$status = array(
				'level'   => 'warning',
				/* translators: 1: URL, 2: error message. */
				'message' => sprintf( __( 'The CTA page %1$s could not be verified: %2$s', 'concierge-sync' ), $url, $response->get_error_message() ),
			);
		} else {
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 400 && 405 !== $code && 501 !== $code ) {
				$status = array(
					'level'   => 'error',
					/* translators: 1: URL, 2: HTTP status. */
					'message' => sprintf( __( 'The CTA page %1$s returns HTTP %2$d, so chat links lead to a broken page.', 'concierge-sync' ), $url, $code ),
				);
			} else {
				$status = array(
					'level'   => 'ok',
					'message' => '',
				);
			}
		}

		set_transient( $cache_key, $status, 'ok' === $status['level'] ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );

		return $status;
	}

	/**
	 * Warning when the configured model is not offered to this API key.
	 *
	 * @param array $settings Site profile.
	 * @return array|null
	 */
	private function model_status( $settings ) {
		if ( '' === self::get_api_key() ) {
			return null;
		}

		$models = self::available_models();
		if ( ! is_array( $models ) || empty( $models ) ) {
			return array(
				'level'   => 'warning',
				'message' => __( 'The Gemini model list could not be verified. If replies fail, check the API key.', 'concierge-sync' ),
			);
		}

		$model = isset( $settings['model'] ) ? (string) $settings['model'] : '';
		if ( in_array( $model, $models, true ) ) {
			return null;
		}

		return array(
			'level'   => 'warning',
			/* translators: 1: configured model, 2: fallback model. */
			'message' => sprintf( __( 'Model "%1$s" is not available to this API key. Replies will use "%2$s" instead.', 'concierge-sync' ), $model, CSYNC_Gemini_Client::FALLBACK_MODEL ),
		);
	}

	/**
	 * Model IDs that support generateContent, cached for 12 hours.
	 *
	 * @return array|null Null when the request failed.
	 */
	private static function available_models() {
		$cached = get_transient( 'csync_models_available' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$key = self::get_api_key();
		if ( '' === $key ) {
			return null;
		}

		$response = wp_remote_get(
			'https://generativelanguage.googleapis.com/v1beta/models',
			array(
				'timeout' => 8,
				'headers' => array( 'x-goog-api-key' => $key ),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['models'] ) || ! is_array( $data['models'] ) ) {
			return null;
		}

		$models = array();
		foreach ( $data['models'] as $model ) {
			if ( empty( $model['name'] ) ) {
				continue;
			}
			if ( ! empty( $model['supportedGenerationMethods'] ) && ! in_array( 'generateContent', (array) $model['supportedGenerationMethods'], true ) ) {
				continue;
			}
			$name = preg_replace( '#^models/#', '', (string) $model['name'] );
			if ( '' !== $name ) {
				$models[] = $name;
			}
		}

		set_transient( 'csync_models_available', $models, 12 * HOUR_IN_SECONDS );

		return $models;
	}
}
