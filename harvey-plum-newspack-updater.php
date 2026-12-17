<?php
/**
 * Plugin Name: Harvey Plum Newspack Updater
 * Plugin URI: https://harveyplum.com
 * Description: Updates installed Newspack plugins and themes from legacy component repositories or Automattic/newspack-workspace release tags.
 * Version: 0.2.5
 * Author: Harvey Plum
 * Author URI: https://harveyplum.com
 * GitHub Plugin URI: https://github.com/HarveyPlum/harvey-plum-newspack-updater
 * Update URI: https://github.com/HarveyPlum/harvey-plum-newspack-updater
 * Primary Branch: main
 * Release Asset: true
 * Requires at least: 6.0
 * Requires PHP: 7.4
 *
 * @package HarveyPlumNewspackUpdater
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Harvey_Plum_Newspack_Updater' ) ) {
	/**
	 * Newspack updater integration.
	 */
	final class Harvey_Plum_Newspack_Updater {
		const OPTION_KEY       = 'hpnup_options';
		const CACHE_KEY        = 'hpnup_release_cache';
		const DEBUG_OPTION_KEY = 'hpnup_debug';
		const WORKSPACE_REPO   = 'Automattic/newspack-workspace';
		const VERSION          = '0.2.5';

		/**
		 * Register hooks.
		 */
		public static function init() {
			add_action( 'admin_menu', array( __CLASS__, 'add_settings_page' ) );
			add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
			add_action( 'admin_post_hpnup_clear_cache', array( __CLASS__, 'handle_clear_cache' ) );
			add_action( 'admin_post_hpnup_refresh_cache', array( __CLASS__, 'handle_refresh_cache' ) );

			add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'filter_plugin_updates' ) );
			add_filter( 'pre_set_site_transient_update_themes', array( __CLASS__, 'filter_theme_updates' ) );
			add_filter( 'auto_update_plugin', array( __CLASS__, 'disable_managed_plugin_auto_updates' ), 10, 2 );
			add_filter( 'auto_update_theme', array( __CLASS__, 'disable_managed_theme_auto_updates' ), 10, 2 );
			add_filter( 'plugins_api', array( __CLASS__, 'filter_plugins_api' ), 10, 3 );
			add_action( 'upgrader_process_complete', array( __CLASS__, 'clear_cache' ) );
		}

		/**
		 * Component configuration.
		 *
		 * @return array<string,array<string,mixed>>
		 */
		private static function components() {
			return array(
				'newspack-plugin'      => array(
					'label'                => 'Newspack Plugin',
					'type'                 => 'plugin',
					'legacy_repo'          => 'Automattic/newspack-plugin',
					'workspace_tag_prefix' => 'newspack',
					'plugin_files'         => array( 'newspack-plugin/newspack.php', 'newspack/newspack.php' ),
				),
				'newspack-blocks'      => array(
					'label'                => 'Newspack Blocks',
					'type'                 => 'plugin',
					'legacy_repo'          => 'Automattic/newspack-blocks',
					'workspace_tag_prefix' => 'newspack-blocks',
					'plugin_files'         => array( 'newspack-blocks/newspack-blocks.php' ),
				),
				'newspack-content-blocks' => array(
					'label'                => 'Newspack Content Blocks',
					'type'                 => 'plugin',
					'legacy_repo'          => '',
					'workspace_tag_prefix' => 'newspack-content-blocks',
					'plugin_files'         => array( 'newspack-content-blocks/newspack-content-blocks.php' ),
				),
				'newspack-theme'       => array(
					'label'                => 'Newspack Theme',
					'type'                 => 'theme',
					'legacy_repo'          => 'Automattic/newspack-theme',
					'workspace_tag_prefix' => 'newspack-theme',
					'theme_stylesheets'    => array( 'newspack-theme', 'newspack', 'newspack-joseph', 'newspack-katharine', 'newspack-katherine', 'newspack-nelson', 'newspack-sacha', 'newspack-scott' ),
				),
				'newspack-popups'      => array(
					'label'                => 'Newspack Popups',
					'type'                 => 'plugin',
					'legacy_repo'          => 'Automattic/newspack-popups',
					'workspace_tag_prefix' => 'newspack-popups',
					'plugin_files'         => array( 'newspack-popups/newspack-popups.php' ),
				),
				'newspack-newsletters' => array(
					'label'                => 'Newspack Newsletters',
					'type'                 => 'plugin',
					'legacy_repo'          => 'Automattic/newspack-newsletters',
					'workspace_tag_prefix' => 'newspack-newsletters',
					'plugin_files'         => array( 'newspack-newsletters/newspack-newsletters.php' ),
				),
				'newspack-ads'         => array(
					'label'                => 'Newspack Ads',
					'type'                 => 'plugin',
					'legacy_repo'          => 'Automattic/newspack-ads',
					'workspace_tag_prefix' => 'newspack-ads',
					'plugin_files'         => array( 'newspack-ads/newspack-ads.php' ),
				),
			);
		}

		/**
		 * Default options.
		 *
		 * @return array<string,mixed>
		 */
		private static function default_options() {
			return array(
				'mode'                => 'workspace',
				'manifest_url'        => '',
				'github_token'        => '',
				'cache_ttl'           => HOUR_IN_SECONDS,
				'include_prereleases' => false,
			);
		}

		/**
		 * Read options.
		 *
		 * @return array<string,mixed>
		 */
		private static function options() {
			$options = get_site_option( self::OPTION_KEY, array() );
			if ( ! is_array( $options ) ) {
				$options = array();
			}

			return wp_parse_args( $options, self::default_options() );
		}

		/**
		 * Register admin settings.
		 */
		public static function register_settings() {
			register_setting(
				'hpnup_settings',
				self::OPTION_KEY,
				array(
					'type'              => 'array',
					'sanitize_callback' => array( __CLASS__, 'sanitize_options' ),
					'default'           => self::default_options(),
				)
			);
		}

		/**
		 * Sanitize settings.
		 *
		 * @param mixed $input Raw settings.
		 * @return array<string,mixed>
		 */
		public static function sanitize_options( $input ) {
			$previous = self::options();
			$input    = is_array( $input ) ? $input : array();
			$output   = self::default_options();

			$output['mode']         = isset( $input['mode'] ) && 'legacy' === $input['mode'] ? 'legacy' : 'workspace';
			$output['manifest_url'] = isset( $input['manifest_url'] ) ? self::sanitize_remote_url( $input['manifest_url'] ) : '';
			$output['cache_ttl']    = isset( $input['cache_ttl'] ) ? max( 300, absint( $input['cache_ttl'] ) ) : HOUR_IN_SECONDS;

			$token = isset( $input['github_token'] ) ? trim( (string) $input['github_token'] ) : '';
			if ( ! empty( $input['clear_github_token'] ) ) {
				$output['github_token'] = '';
			} elseif ( '' !== $token ) {
				$output['github_token'] = sanitize_text_field( $token );
			} else {
				$output['github_token'] = isset( $previous['github_token'] ) ? (string) $previous['github_token'] : '';
			}

			$output['include_prereleases'] = ! empty( $input['include_prereleases'] );

			self::clear_cache();

			return $output;
		}

		/**
		 * Add settings page.
		 */
		public static function add_settings_page() {
			add_options_page(
				'Newspack Updater',
				'Newspack Updater',
				'manage_options',
				'harvey-plum-newspack-updater',
				array( __CLASS__, 'render_settings_page' )
			);
		}

		/**
		 * Render settings page.
		 */
		public static function render_settings_page() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			$options = self::options();
			$data    = self::get_release_data();
			$debug   = get_site_option( self::DEBUG_OPTION_KEY, array() );
			?>
			<div class="wrap">
				<h1>Harvey Plum Newspack Updater</h1>

				<form method="post" action="options.php">
					<?php settings_fields( 'hpnup_settings' ); ?>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="hpnup-mode">Source mode</label></th>
							<td>
								<select id="hpnup-mode" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[mode]">
									<option value="workspace" <?php selected( $options['mode'], 'workspace' ); ?>>Unified newspack-workspace</option>
									<option value="legacy" <?php selected( $options['mode'], 'legacy' ); ?>>Legacy individual repositories</option>
								</select>
								<p class="description">Workspace mode reads releases and tags from Automattic/newspack-workspace, then maps component tag prefixes back to installed WordPress packages.</p>
								<p class="description">Newspack Content Blocks uses workspace releases in both modes because it has no legacy repository.</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="hpnup-manifest-url">Prebuilt ZIP manifest URL</label></th>
							<td>
								<input type="url" class="regular-text code" id="hpnup-manifest-url" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[manifest_url]" value="<?php echo esc_attr( $options['manifest_url'] ); ?>" placeholder="https://example.com/newspack-packages.json" />
								<p class="description">Optional JSON fallback for ready-to-use ZIP URLs. The updater never builds npm or Composer assets inside WordPress.</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="hpnup-github-token">GitHub token</label></th>
							<td>
								<input type="password" class="regular-text" id="hpnup-github-token" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[github_token]" value="" autocomplete="new-password" placeholder="<?php echo empty( $options['github_token'] ) ? '' : esc_attr__( 'Token saved', 'harvey-plum-newspack-updater' ); ?>" />
								<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[clear_github_token]" value="1" /> Clear saved token</label>
								<p class="description">Optional. Helps avoid GitHub API rate limits. Leave blank to keep the saved token.</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="hpnup-cache-ttl">Cache TTL</label></th>
							<td>
								<input type="number" min="300" step="60" id="hpnup-cache-ttl" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[cache_ttl]" value="<?php echo esc_attr( (int) $options['cache_ttl'] ); ?>" />
								<p class="description">Seconds to cache GitHub and manifest responses. Minimum: 300.</p>
							</td>
						</tr>
						<tr>
							<th scope="row">Prereleases</th>
							<td>
								<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[include_prereleases]" value="1" <?php checked( ! empty( $options['include_prereleases'] ) ); ?> /> Include GitHub prereleases for plugins</label>
								<p class="description">Theme updates always use non-prerelease GitHub releases only.</p>
							</td>
						</tr>
					</table>
					<?php submit_button( 'Save Settings' ); ?>
				</form>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px;">
					<?php wp_nonce_field( 'hpnup_clear_cache' ); ?>
					<input type="hidden" name="action" value="hpnup_clear_cache" />
					<?php submit_button( 'Clear Cache', 'secondary', 'submit', false ); ?>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;">
					<?php wp_nonce_field( 'hpnup_refresh_cache' ); ?>
					<input type="hidden" name="action" value="hpnup_refresh_cache" />
					<?php submit_button( 'Refresh Now', 'secondary', 'submit', false ); ?>
				</form>

				<h2>Resolved Packages</h2>
				<?php self::render_component_table( $data ); ?>

				<h2>Debug</h2>
				<?php self::render_debug( $data, $debug ); ?>

				<p class="description" style="margin-top:24px;">Need help? Email <a href="mailto:support@harveyplum.com">support@harveyplum.com</a>.</p>
			</div>
			<?php
		}

		/**
		 * Render component table.
		 *
		 * @param array<string,mixed> $data Release data.
		 */
		private static function render_component_table( $data ) {
			$components = self::components();
			$releases   = isset( $data['components'] ) && is_array( $data['components'] ) ? $data['components'] : array();
			?>
			<table class="widefat striped">
				<thead>
					<tr>
						<th>Component</th>
						<th>Installed target</th>
						<th>Installed version</th>
						<th>Latest tag</th>
						<th>Latest version</th>
								<th>Update package</th>
						<th>Source</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $components as $component_key => $component ) : ?>
						<?php
						$release   = isset( $releases[ $component_key ] ) && is_array( $releases[ $component_key ] ) ? $releases[ $component_key ] : array();
						$installed_targets = self::get_installed_components( $component_key, $component );
						if ( empty( $installed_targets ) ) {
							$installed_targets = array( false );
						}
						?>
						<?php foreach ( $installed_targets as $installed ) : ?>
							<?php $package_url = self::package_url_for_installed( $release, $component_key, $installed ); ?>
							<tr>
								<td><?php echo esc_html( $component['label'] ); ?></td>
								<td><?php echo esc_html( $installed ? $installed['target'] : 'Not installed' ); ?></td>
								<td><?php echo esc_html( $installed ? $installed['version'] : '-' ); ?></td>
								<td><?php echo esc_html( isset( $release['tag'] ) ? $release['tag'] : '-' ); ?></td>
								<td><?php echo esc_html( isset( $release['version'] ) ? $release['version'] : '-' ); ?></td>
								<td>
									<?php if ( ! empty( $package_url ) ) : ?>
										<a href="<?php echo esc_url( $package_url ); ?>">Installable ZIP</a>
									<?php else : ?>
										<span style="color:#8a6d3b;">No installable ZIP for this target</span>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( isset( $release['source'] ) ? $release['source'] : '-' ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php
		}

		/**
		 * Render debug details.
		 *
		 * @param array<string,mixed> $data Release data.
		 * @param mixed               $debug Saved debug data.
		 */
		private static function render_debug( $data, $debug ) {
			$debug = is_array( $debug ) ? $debug : array();
			?>
			<p>
				<strong>Mode:</strong> <?php echo esc_html( isset( $data['mode'] ) ? $data['mode'] : '-' ); ?><br />
				<strong>Fetched:</strong> <?php echo esc_html( ! empty( $data['fetched_at'] ) ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $data['fetched_at'] ), 'Y-m-d H:i:s T' ) : '-' ); ?><br />
				<strong>Cache expires:</strong> <?php echo esc_html( ! empty( $data['expires_at'] ) ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $data['expires_at'] ), 'Y-m-d H:i:s T' ) : '-' ); ?>
			</p>
			<?php if ( ! empty( $debug['endpoints'] ) && is_array( $debug['endpoints'] ) ) : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th>Endpoint</th>
							<th>Status</th>
							<th>Message</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $debug['endpoints'] as $endpoint ) : ?>
							<tr>
								<td><code><?php echo esc_html( isset( $endpoint['url'] ) ? $endpoint['url'] : '-' ); ?></code></td>
								<td><?php echo esc_html( isset( $endpoint['status'] ) ? $endpoint['status'] : '-' ); ?></td>
								<td><?php echo esc_html( isset( $endpoint['message'] ) ? $endpoint['message'] : '' ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php else : ?>
				<p>No endpoint debug data recorded yet.</p>
			<?php endif; ?>
			<?php
		}

		/**
		 * Clear cached release data.
		 */
		public static function clear_cache() {
			delete_site_transient( self::CACHE_KEY );
			delete_site_transient( 'update_plugins' );
			delete_site_transient( 'update_themes' );
		}

		/**
		 * Handle clear cache action.
		 */
		public static function handle_clear_cache() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'harvey-plum-newspack-updater' ) );
			}
			check_admin_referer( 'hpnup_clear_cache' );
			self::clear_cache();
			wp_safe_redirect( add_query_arg( 'hpnup_cache', 'cleared', wp_get_referer() ? wp_get_referer() : admin_url( 'options-general.php?page=harvey-plum-newspack-updater' ) ) );
			exit;
		}

		/**
		 * Handle refresh cache action.
		 */
		public static function handle_refresh_cache() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'harvey-plum-newspack-updater' ) );
			}
			check_admin_referer( 'hpnup_refresh_cache' );
			self::get_release_data( true );
			wp_safe_redirect( add_query_arg( 'hpnup_cache', 'refreshed', wp_get_referer() ? wp_get_referer() : admin_url( 'options-general.php?page=harvey-plum-newspack-updater' ) ) );
			exit;
		}

		/**
		 * Add plugin update entries.
		 *
		 * @param object|mixed $transient WordPress update transient.
		 * @return object|mixed
		 */
		public static function filter_plugin_updates( $transient ) {
			if ( ! is_object( $transient ) ) {
				return $transient;
			}

			if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
				$transient->response = array();
			}

			$data       = self::get_release_data();
			$releases   = isset( $data['components'] ) && is_array( $data['components'] ) ? $data['components'] : array();
			$components = self::components();

			foreach ( $components as $component_key => $component ) {
				if ( 'plugin' !== $component['type'] ) {
					continue;
				}

				$installed = self::get_installed_component( $component_key, $component );
				$release   = isset( $releases[ $component_key ] ) && is_array( $releases[ $component_key ] ) ? $releases[ $component_key ] : array();
				$package_url = self::package_url_for_installed( $release, $component_key, $installed );

				if ( ! self::should_offer_update( $installed, $release, $package_url ) ) {
					continue;
				}

				$update              = new stdClass();
				$update->id          = $component_key;
				$update->slug        = $component_key;
				$update->plugin      = $installed['target'];
				$update->new_version = $release['version'];
				$update->url         = isset( $release['html_url'] ) ? $release['html_url'] : '';
				$update->package     = $package_url;
				$update->tested      = get_bloginfo( 'version' );
				$update->requires    = '';
				$update->icons       = array();

				$transient->response[ $installed['target'] ] = $update;
			}

			return $transient;
		}

		/**
		 * Add theme update entries.
		 *
		 * @param object|mixed $transient WordPress update transient.
		 * @return object|mixed
		 */
		public static function filter_theme_updates( $transient ) {
			if ( ! is_object( $transient ) ) {
				return $transient;
			}

			if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
				$transient->response = array();
			}

			$data       = self::get_release_data();
			$releases   = isset( $data['components'] ) && is_array( $data['components'] ) ? $data['components'] : array();
			$components = self::components();

			foreach ( $components as $component_key => $component ) {
				if ( 'theme' !== $component['type'] ) {
					continue;
				}

				$release   = isset( $releases[ $component_key ] ) && is_array( $releases[ $component_key ] ) ? $releases[ $component_key ] : array();
				$installed_targets = self::get_installed_components( $component_key, $component );

				foreach ( $installed_targets as $installed ) {
					$package_url = self::package_url_for_installed( $release, $component_key, $installed );

					if ( ! self::should_offer_update( $installed, $release, $package_url ) ) {
						continue;
					}

					$transient->response[ $installed['target'] ] = array(
						'theme'        => $installed['target'],
						'new_version'  => $release['version'],
						'url'          => isset( $release['html_url'] ) ? $release['html_url'] : '',
						'package'      => $package_url,
						'requires'     => '',
						'requires_php' => '',
					);
				}
			}

			return $transient;
		}

		/**
		 * Keep managed packages manually updatable only.
		 *
		 * @param bool|null    $update Whether to auto-update.
		 * @param object|array $item Update item.
		 * @return bool|null
		 */
		public static function disable_managed_plugin_auto_updates( $update, $item ) {
			$plugin = is_object( $item ) && isset( $item->plugin ) ? (string) $item->plugin : '';
			if ( '' === $plugin && is_array( $item ) && isset( $item['plugin'] ) ) {
				$plugin = (string) $item['plugin'];
			}
			if ( '' === $plugin && is_string( $item ) ) {
				$plugin = $item;
			}

			foreach ( self::components() as $component_key => $component ) {
				if ( 'plugin' !== $component['type'] ) {
					continue;
				}
				foreach ( self::get_installed_components( $component_key, $component ) as $installed ) {
					if ( $plugin === $installed['target'] ) {
						return false;
					}
				}
			}

			return $update;
		}

		/**
		 * Keep managed themes manually updatable only.
		 *
		 * @param bool|null    $update Whether to auto-update.
		 * @param object|array $item Update item.
		 * @return bool|null
		 */
		public static function disable_managed_theme_auto_updates( $update, $item ) {
			$theme = is_object( $item ) && isset( $item->theme ) ? (string) $item->theme : '';
			if ( '' === $theme && is_array( $item ) && isset( $item['theme'] ) ) {
				$theme = (string) $item['theme'];
			}
			if ( '' === $theme && is_string( $item ) ) {
				$theme = $item;
			}

			$component = self::components()['newspack-theme'];
			foreach ( self::get_installed_components( 'newspack-theme', $component ) as $installed ) {
				if ( $theme === $installed['target'] ) {
					return false;
				}
			}

			return $update;
		}

		/**
		 * Provide plugin details modal data.
		 *
		 * @param mixed  $result Current result.
		 * @param string $action API action.
		 * @param object $args   API args.
		 * @return mixed
		 */
		public static function filter_plugins_api( $result, $action, $args ) {
			if ( 'plugin_information' !== $action || empty( $args->slug ) ) {
				return $result;
			}

			$data       = self::get_release_data();
			$releases   = isset( $data['components'] ) && is_array( $data['components'] ) ? $data['components'] : array();
			$components = self::components();

			foreach ( $components as $component_key => $component ) {
				if ( 'plugin' !== $component['type'] || ! self::slug_matches_component( (string) $args->slug, $component_key, $component ) ) {
					continue;
				}

				$release = isset( $releases[ $component_key ] ) && is_array( $releases[ $component_key ] ) ? $releases[ $component_key ] : array();
				if ( empty( $release['version'] ) ) {
					return $result;
				}

				$response                = new stdClass();
				$response->name          = $component['label'];
				$response->slug          = $component_key;
				$response->version       = $release['version'];
				$response->author        = 'Automattic';
				$response->homepage      = isset( $release['html_url'] ) ? $release['html_url'] : '';
				$response->download_link = self::package_url_for_installed( $release, $component_key, self::get_installed_component( $component_key, $component ) );
				$response->sections      = array(
					'description' => 'Managed by Harvey Plum Newspack Updater.',
					'changelog'   => isset( $release['body'] ) && '' !== $release['body'] ? wp_kses_post( wpautop( $release['body'] ) ) : 'No changelog was published for this package.',
				);

				return $response;
			}

			return $result;
		}

		/**
		 * Determine whether to offer an update.
		 *
		 * @param array<string,string>|false $installed Installed target.
		 * @param array<string,mixed>        $release Release data.
		 * @param string                     $package_url Install package URL.
		 * @return bool
		 */
		private static function should_offer_update( $installed, $release, $package_url ) {
			if ( ! $installed || empty( $installed['version'] ) || empty( $release['version'] ) || empty( $package_url ) ) {
				return false;
			}

			return version_compare( (string) $release['version'], (string) $installed['version'], '>' );
		}

		/**
		 * Get installed plugin or theme target.
		 *
		 * @param string              $component_key Component key.
		 * @param array<string,mixed> $component Component config.
		 * @return array<string,string>|false
		 */
		private static function get_installed_component( $component_key, $component ) {
			$installed = self::get_installed_components( $component_key, $component );
			return empty( $installed ) ? false : reset( $installed );
		}

		/**
		 * Get installed plugin or theme targets.
		 *
		 * @param string              $component_key Component key.
		 * @param array<string,mixed> $component Component config.
		 * @return array<int,array<string,string>>
		 */
		private static function get_installed_components( $component_key, $component ) {
			if ( 'plugin' === $component['type'] ) {
				if ( ! function_exists( 'get_plugins' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}

				$plugins = get_plugins();
				foreach ( (array) $component['plugin_files'] as $plugin_file ) {
					if ( isset( $plugins[ $plugin_file ] ) ) {
						return array(
							array(
								'target'  => $plugin_file,
								'version' => isset( $plugins[ $plugin_file ]['Version'] ) ? $plugins[ $plugin_file ]['Version'] : '0',
							),
						);
					}
				}

				foreach ( $plugins as $plugin_file => $plugin_data ) {
					$directory = dirname( $plugin_file );
					$name      = isset( $plugin_data['Name'] ) ? strtolower( $plugin_data['Name'] ) : '';
					if ( $component_key === $directory || false !== strpos( $name, strtolower( $component['label'] ) ) ) {
						return array(
							array(
								'target'  => $plugin_file,
								'version' => isset( $plugin_data['Version'] ) ? $plugin_data['Version'] : '0',
							),
						);
					}
				}

				return array();
			}

			$themes = wp_get_themes();
			$found  = array();
			foreach ( (array) $component['theme_stylesheets'] as $stylesheet ) {
				if ( isset( $themes[ $stylesheet ] ) ) {
					$found[ $stylesheet ] = array(
						'target'       => $stylesheet,
						'version'      => $themes[ $stylesheet ]->get( 'Version' ) ? $themes[ $stylesheet ]->get( 'Version' ) : '0',
						'package_slug' => self::theme_package_slug( $stylesheet, $themes[ $stylesheet ] ),
					);
				}
			}

			foreach ( $themes as $stylesheet => $theme ) {
				$name = strtolower( $theme->get( 'Name' ) );
				$template = strtolower( $theme->get( 'Template' ) );
				if ( $component_key === $stylesheet || false !== strpos( $name, 'newspack theme' ) || in_array( $template, array( 'newspack-theme', 'newspack' ), true ) ) {
					$found[ $stylesheet ] = array(
						'target'       => $stylesheet,
						'version'      => $theme->get( 'Version' ) ? $theme->get( 'Version' ) : '0',
						'package_slug' => self::theme_package_slug( $stylesheet, $theme ),
					);
				}
			}

			return array_values( $found );
		}

		/**
		 * Resolve the release asset slug for an installed Newspack theme.
		 *
		 * @param string   $stylesheet Theme stylesheet.
		 * @param WP_Theme $theme Theme object.
		 * @return string
		 */
		private static function theme_package_slug( $stylesheet, $theme ) {
			$known = array(
				'newspack'           => 'newspack-theme',
				'newspack-theme'     => 'newspack-theme',
				'newspack-joseph'    => 'newspack-joseph',
				'newspack-katharine' => 'newspack-katharine',
				'newspack-katherine' => 'newspack-katharine',
				'newspack-nelson'    => 'newspack-nelson',
				'newspack-sacha'     => 'newspack-sacha',
				'newspack-scott'     => 'newspack-scott',
			);

			$stylesheet = strtolower( (string) $stylesheet );
			if ( isset( $known[ $stylesheet ] ) ) {
				return $known[ $stylesheet ];
			}

			$name = strtolower( (string) $theme->get( 'Name' ) );
			foreach ( $known as $slug => $package_slug ) {
				if ( false !== strpos( $name, str_replace( '-', ' ', $slug ) ) ) {
					return $package_slug;
				}
			}

			return $stylesheet;
		}

		/**
		 * Get cached release data or fetch a fresh copy.
		 *
		 * @param bool $force Force refresh.
		 * @return array<string,mixed>
		 */
		private static function get_release_data( $force = false ) {
			if ( ! $force ) {
				$cached = get_site_transient( self::CACHE_KEY );
				if ( is_array( $cached ) && isset( $cached['cache_version'] ) && self::VERSION === $cached['cache_version'] ) {
					return $cached;
				}
			}

			$options = self::options();
			$debug   = array(
				'endpoints' => array(),
				'matches'   => array(),
				'errors'    => array(),
			);

			$manifest = self::fetch_manifest( $options, $debug );
			$data     = array(
				'mode'          => $options['mode'],
				'cache_version' => self::VERSION,
				'fetched_at'    => time(),
				'expires_at'    => time() + (int) $options['cache_ttl'],
				'components' => 'legacy' === $options['mode']
					? self::discover_legacy_releases( $manifest, $options, $debug )
					: self::discover_workspace_releases( $manifest, $options, $debug ),
			);

			set_site_transient( self::CACHE_KEY, $data, (int) $options['cache_ttl'] );
			update_site_option( self::DEBUG_OPTION_KEY, self::redact_debug( $debug ) );

			return $data;
		}

		/**
		 * Fetch releases and tags from the unified workspace repository.
		 *
		 * @param array<string,array<string,mixed>> $manifest Manifest data.
		 * @param array<string,mixed>               $options Options.
		 * @param array<string,mixed>               $debug Debug collector.
		 * @param string                            $only_component Limit legacy fallback to this component's releases.
		 * @return array<string,array<string,mixed>>
		 */
		private static function discover_workspace_releases( $manifest, $options, &$debug, $only_component = '' ) {
			$releases_url = 'https://api.github.com/repos/' . self::WORKSPACE_REPO . '/releases?per_page=100';
			$tags_url     = 'https://api.github.com/repos/' . self::WORKSPACE_REPO . '/tags?per_page=100';
			$components   = array();

			$releases = self::github_get_json( $releases_url, $options, $debug );
			if ( is_array( $releases ) ) {
				foreach ( $releases as $release ) {
					if ( ! is_array( $release ) || ! empty( $release['draft'] ) ) {
						continue;
					}
					$tag = isset( $release['tag_name'] ) ? (string) $release['tag_name'] : '';
					$component_key = self::component_from_workspace_tag( $tag );
					if ( empty( $component_key ) || ( '' !== $only_component && $component_key !== $only_component ) ) {
						continue;
					}
					if ( ( 'newspack-theme' === $component_key || empty( $options['include_prereleases'] ) ) && ! empty( $release['prerelease'] ) ) {
						continue;
					}

					self::add_candidate_for_tag(
						$components,
						$tag,
						array(
							'tag'         => $tag,
							'html_url'    => isset( $release['html_url'] ) ? $release['html_url'] : '',
							'body'        => isset( $release['body'] ) ? $release['body'] : '',
							'assets'      => isset( $release['assets'] ) && is_array( $release['assets'] ) ? $release['assets'] : array(),
							'source'      => 'workspace release',
							'published_at'=> isset( $release['published_at'] ) ? $release['published_at'] : '',
						),
						$manifest,
						$debug
					);
				}
			}

			// Legacy discovery merges the manifest after collecting all components.
			if ( '' !== $only_component ) {
				return $components;
			}

			$tags = self::github_get_json( $tags_url, $options, $debug );
			if ( is_array( $tags ) ) {
				foreach ( $tags as $tag_data ) {
					if ( ! is_array( $tag_data ) || empty( $tag_data['name'] ) ) {
						continue;
					}
					$tag = (string) $tag_data['name'];
					if ( in_array( self::component_from_workspace_tag( $tag ), array( 'newspack-theme', 'newspack-content-blocks' ), true ) ) {
						continue;
					}
					self::add_candidate_for_tag(
						$components,
						$tag,
						array(
							'tag'      => $tag,
							'html_url' => 'https://github.com/' . self::WORKSPACE_REPO . '/releases/tag/' . rawurlencode( $tag ),
							'assets'   => array(),
							'source'   => 'workspace tag',
						),
						$manifest,
						$debug
					);
				}
			}

			self::merge_manifest_only_releases( $components, $manifest, $debug );

			return $components;
		}

		/**
		 * Fetch releases and tags from legacy component repositories.
		 *
		 * @param array<string,array<string,mixed>> $manifest Manifest data.
		 * @param array<string,mixed>               $options Options.
		 * @param array<string,mixed>               $debug Debug collector.
		 * @return array<string,array<string,mixed>>
		 */
		private static function discover_legacy_releases( $manifest, $options, &$debug ) {
			$components = array();

			foreach ( self::components() as $component_key => $component ) {
				if ( empty( $component['legacy_repo'] ) ) {
					if ( self::get_installed_component( $component_key, $component ) ) {
						$components += self::discover_workspace_releases( $manifest, $options, $debug, $component_key );
					}
					continue;
				}
				$repo         = $component['legacy_repo'];
				$releases_url = 'https://api.github.com/repos/' . $repo . '/releases?per_page=20';
				$tags_url     = 'https://api.github.com/repos/' . $repo . '/tags?per_page=20';

				$releases = self::github_get_json( $releases_url, $options, $debug );
				if ( is_array( $releases ) ) {
					foreach ( $releases as $release ) {
						if ( ! is_array( $release ) || ! empty( $release['draft'] ) ) {
							continue;
						}
						if ( ( 'newspack-theme' === $component_key || empty( $options['include_prereleases'] ) ) && ! empty( $release['prerelease'] ) ) {
							continue;
						}
						$tag     = isset( $release['tag_name'] ) ? (string) $release['tag_name'] : '';
						$version = self::extract_version( $tag, '' );
						if ( '' === $version ) {
							continue;
						}
						self::add_candidate(
							$components,
							$component_key,
							array(
								'tag'          => $tag,
								'version'      => $version,
								'html_url'     => isset( $release['html_url'] ) ? $release['html_url'] : '',
								'body'         => isset( $release['body'] ) ? $release['body'] : '',
								'asset_packages' => self::collect_asset_packages( isset( $release['assets'] ) && is_array( $release['assets'] ) ? $release['assets'] : array() ),
								'package_url'  => self::asset_package_url( isset( $release['assets'] ) && is_array( $release['assets'] ) ? $release['assets'] : array(), $component_key, $component['workspace_tag_prefix'] ),
								'source'       => 'legacy release',
								'published_at' => isset( $release['published_at'] ) ? $release['published_at'] : '',
							),
							$manifest,
							$debug
						);
					}
				}

				$tags = self::github_get_json( $tags_url, $options, $debug );
				if ( is_array( $tags ) ) {
					foreach ( $tags as $tag_data ) {
						if ( 'newspack-theme' === $component_key ) {
							continue;
						}
						if ( ! is_array( $tag_data ) || empty( $tag_data['name'] ) ) {
							continue;
						}
						$tag     = (string) $tag_data['name'];
						$version = self::extract_version( $tag, '' );
						if ( '' === $version ) {
							continue;
						}
						self::add_candidate(
							$components,
							$component_key,
							array(
								'tag'         => $tag,
								'version'     => $version,
								'html_url'    => 'https://github.com/' . $repo . '/releases/tag/' . rawurlencode( $tag ),
								'package_url' => '',
								'source'      => 'legacy tag',
							),
							$manifest,
							$debug
						);
					}
				}
			}

			self::merge_manifest_only_releases( $components, $manifest, $debug );

			return $components;
		}

		/**
		 * Add a workspace candidate by matching its tag to a component.
		 *
		 * @param array<string,array<string,mixed>> $components Components accumulator.
		 * @param string                            $tag Tag name.
		 * @param array<string,mixed>               $candidate Candidate data.
		 * @param array<string,array<string,mixed>> $manifest Manifest data.
		 * @param array<string,mixed>               $debug Debug collector.
		 */
		private static function add_candidate_for_tag( &$components, $tag, $candidate, $manifest, &$debug ) {
			$component_key = self::component_from_workspace_tag( $tag );
			if ( '' === $component_key ) {
				return;
			}

			$component = self::components()[ $component_key ];
			$version   = self::extract_version( $tag, $component['workspace_tag_prefix'] );
			if ( '' === $version ) {
				return;
			}

			$candidate['version']     = $version;
			// Never accept the original Blocks ZIP as a single-asset fallback for Content Blocks.
			if ( 'newspack-content-blocks' === $component_key ) {
				$candidate['assets'] = array_filter(
					$candidate['assets'],
					static function ( $asset ) {
						return isset( $asset['name'] ) && 'newspack-content-blocks.zip' === $asset['name'];
					}
				);
			}
			$candidate['asset_packages'] = self::collect_asset_packages( isset( $candidate['assets'] ) ? $candidate['assets'] : array() );
			$candidate['package_url'] = self::asset_package_url( isset( $candidate['assets'] ) ? $candidate['assets'] : array(), $component_key, $component['workspace_tag_prefix'] );
			unset( $candidate['assets'] );

			self::add_candidate( $components, $component_key, $candidate, $manifest, $debug );
		}

		/**
		 * Add a candidate to a component if it is newer.
		 *
		 * @param array<string,array<string,mixed>> $components Components accumulator.
		 * @param string                            $component_key Component key.
		 * @param array<string,mixed>               $candidate Candidate data.
		 * @param array<string,array<string,mixed>> $manifest Manifest data.
		 * @param array<string,mixed>               $debug Debug collector.
		 */
		private static function add_candidate( &$components, $component_key, $candidate, $manifest, &$debug ) {
			if ( empty( $candidate['version'] ) ) {
				return;
			}

			$candidate = self::apply_manifest_package( $component_key, $candidate, $manifest );

			if ( ! isset( $components[ $component_key ] ) || version_compare( (string) $candidate['version'], (string) $components[ $component_key ]['version'], '>' ) ) {
				$components[ $component_key ] = $candidate;
				$debug['matches'][ $component_key ] = array(
					'tag'     => isset( $candidate['tag'] ) ? $candidate['tag'] : '',
					'version' => $candidate['version'],
					'package' => self::debug_package_label( $candidate ),
					'source'  => isset( $candidate['source'] ) ? $candidate['source'] : '',
				);
			}
		}

		/**
		 * Merge manifest-only entries, used when GitHub data is unavailable or manifest is ahead.
		 *
		 * @param array<string,array<string,mixed>> $components Components accumulator.
		 * @param array<string,array<string,mixed>> $manifest Manifest data.
		 * @param array<string,mixed>               $debug Debug collector.
		 */
		private static function merge_manifest_only_releases( &$components, $manifest, &$debug ) {
			foreach ( $manifest as $component_key => $entry ) {
				if ( 'newspack-theme' === $component_key ) {
					continue;
				}
				if ( empty( $entry['version'] ) || empty( $entry['package_url'] ) || ! isset( self::components()[ $component_key ] ) ) {
					continue;
				}

				self::add_candidate(
					$components,
					$component_key,
					array(
						'tag'         => isset( $entry['tag'] ) ? $entry['tag'] : '',
						'version'     => $entry['version'],
						'html_url'    => isset( $entry['html_url'] ) ? $entry['html_url'] : '',
						'package_url' => $entry['package_url'],
						'source'      => 'manifest',
					),
					array(),
					$debug
				);
			}
		}

		/**
		 * Apply manifest package fallback to a GitHub candidate.
		 *
		 * @param string                            $component_key Component key.
		 * @param array<string,mixed>               $candidate Candidate data.
		 * @param array<string,array<string,mixed>> $manifest Manifest data.
		 * @return array<string,mixed>
		 */
		private static function apply_manifest_package( $component_key, $candidate, $manifest ) {
			if ( ! empty( $candidate['package_url'] ) || empty( $manifest[ $component_key ]['package_url'] ) ) {
				return $candidate;
			}

			$entry             = $manifest[ $component_key ];
			$candidate_tag     = isset( $candidate['tag'] ) ? (string) $candidate['tag'] : '';
			$candidate_version = isset( $candidate['version'] ) ? (string) $candidate['version'] : '';
			$manifest_tag      = isset( $entry['tag'] ) ? (string) $entry['tag'] : '';
			$manifest_version  = isset( $entry['version'] ) ? (string) $entry['version'] : '';

			$matches_tag     = '' !== $manifest_tag && $manifest_tag === $candidate_tag;
			$matches_version = '' !== $manifest_version && $manifest_version === $candidate_version;
			$is_generic      = '' === $manifest_tag && '' === $manifest_version;

			if ( $matches_tag || $matches_version || $is_generic ) {
				$candidate['package_url'] = $entry['package_url'];
				$candidate['source']      = isset( $candidate['source'] ) ? $candidate['source'] . ' + manifest zip' : 'manifest zip';
			}

			return $candidate;
		}

		/**
		 * Fetch and normalize manifest.
		 *
		 * @param array<string,mixed> $options Options.
		 * @param array<string,mixed> $debug Debug collector.
		 * @return array<string,array<string,mixed>>
		 */
		private static function fetch_manifest( $options, &$debug ) {
			if ( empty( $options['manifest_url'] ) ) {
				return array();
			}

			$json = self::remote_get_json( $options['manifest_url'], array(), $debug );
			if ( ! is_array( $json ) ) {
				return array();
			}

			return self::normalize_manifest( $json );
		}

		/**
		 * Normalize supported manifest formats.
		 *
		 * @param array<mixed> $json Manifest JSON.
		 * @return array<string,array<string,mixed>>
		 */
		private static function normalize_manifest( $json ) {
			$components = self::components();
			$raw        = array();

			if ( isset( $json['components'] ) && is_array( $json['components'] ) ) {
				$raw = $json['components'];
			} elseif ( isset( $json['packages'] ) && is_array( $json['packages'] ) ) {
				$raw = $json['packages'];
			} else {
				$raw = $json;
			}

			$manifest = array();
			foreach ( $raw as $key => $entry ) {
				$component_key = is_string( $key ) && isset( $components[ $key ] ) ? $key : '';
				if ( '' === $component_key && is_array( $entry ) && ! empty( $entry['component'] ) && isset( $components[ $entry['component'] ] ) ) {
					$component_key = (string) $entry['component'];
				}
				if ( '' === $component_key || ! isset( $components[ $component_key ] ) ) {
					continue;
				}

				if ( is_string( $entry ) ) {
					$entry = array( 'package_url' => $entry );
				}
				if ( ! is_array( $entry ) ) {
					continue;
				}

				$package_url = self::first_non_empty( $entry, array( 'package_url', 'package', 'zip', 'download_url', 'url' ) );
				if ( '' === $package_url ) {
					continue;
				}

				$tag     = self::first_non_empty( $entry, array( 'tag', 'tag_name' ) );
				$version = self::first_non_empty( $entry, array( 'version', 'new_version' ) );
				if ( '' === $version && '' !== $tag ) {
					$version = self::extract_version( $tag, $components[ $component_key ]['workspace_tag_prefix'] );
				}

				$manifest[ $component_key ] = array(
					'tag'         => $tag,
					'version'     => $version,
					'package_url' => self::sanitize_remote_url( $package_url ),
					'html_url'    => esc_url_raw( self::first_non_empty( $entry, array( 'html_url', 'homepage' ) ), array( 'https' ) ),
				);
			}

			return $manifest;
		}

		/**
		 * Find a ready ZIP asset URL.
		 *
		 * GitHub source-code zipballs are intentionally not used, because they are
		 * not guaranteed to contain built WordPress assets.
		 *
		 * @param array<int,array<string,mixed>> $assets Assets.
		 * @param string                         $component_key Component key.
		 * @param string                         $tag_prefix Tag prefix.
		 * @return string
		 */
		private static function asset_package_url( $assets, $component_key, $tag_prefix ) {
			$asset_packages = self::collect_asset_packages( $assets );
			if ( empty( $asset_packages ) ) {
				return '';
			}

			if ( ! empty( $asset_packages[ $component_key ] ) ) {
				return $asset_packages[ $component_key ];
			}

			if ( ! empty( $asset_packages[ $tag_prefix ] ) ) {
				return $asset_packages[ $tag_prefix ];
			}

			if ( 1 === count( $asset_packages ) ) {
				return reset( $asset_packages );
			}

			return '';
		}

		/**
		 * Collect release ZIP assets by package slug.
		 *
		 * @param array<int,array<string,mixed>> $assets Assets.
		 * @return array<string,string>
		 */
		private static function collect_asset_packages( $assets ) {
			$packages = array();
			foreach ( $assets as $asset ) {
				if ( ! is_array( $asset ) || empty( $asset['browser_download_url'] ) || empty( $asset['name'] ) ) {
					continue;
				}

				$name = strtolower( (string) $asset['name'] );
				if ( '.zip' !== substr( $name, -4 ) ) {
					continue;
				}

				$slug = substr( $name, 0, -4 );
				if ( '' !== $slug ) {
					$package_url = self::sanitize_remote_url( $asset['browser_download_url'] );
					if ( '' !== $package_url ) {
						$packages[ $slug ] = $package_url;
					}
				}
			}

			return $packages;
		}

		/**
		 * Resolve the package URL for the installed plugin or theme target.
		 *
		 * @param array<string,mixed>             $release Release data.
		 * @param string                          $component_key Component key.
		 * @param array<string,string>|false|null $installed Installed target data.
		 * @return string
		 */
		private static function package_url_for_installed( $release, $component_key, $installed ) {
			if ( empty( $release ) || ! is_array( $release ) ) {
				return '';
			}

			$asset_packages = isset( $release['asset_packages'] ) && is_array( $release['asset_packages'] ) ? $release['asset_packages'] : array();
			$target_slug    = '';
			if ( $installed && ! empty( $installed['target'] ) ) {
				$target_slug = false === strpos( $installed['target'], '/' ) ? $installed['target'] : dirname( $installed['target'] );
			}
			$package_slug = $installed && ! empty( $installed['package_slug'] ) ? (string) $installed['package_slug'] : '';

			if ( '' !== $package_slug && ! empty( $asset_packages[ $package_slug ] ) ) {
				return $asset_packages[ $package_slug ];
			}

			if ( '' !== $target_slug && ! empty( $asset_packages[ $target_slug ] ) ) {
				return $asset_packages[ $target_slug ];
			}

			if ( ! empty( $asset_packages[ $component_key ] ) ) {
				return $asset_packages[ $component_key ];
			}

			if ( 'newspack-plugin' === $component_key && ! empty( $asset_packages['newspack-plugin'] ) ) {
				return $asset_packages['newspack-plugin'];
			}

			if ( ! empty( $release['package_url'] ) ) {
				return (string) $release['package_url'];
			}

			if ( 1 === count( $asset_packages ) ) {
				return reset( $asset_packages );
			}

			return '';
		}

		/**
		 * Describe package availability for debug output.
		 *
		 * @param array<string,mixed> $candidate Candidate release.
		 * @return string
		 */
		private static function debug_package_label( $candidate ) {
			$asset_packages = isset( $candidate['asset_packages'] ) && is_array( $candidate['asset_packages'] ) ? $candidate['asset_packages'] : array();
			if ( ! empty( $asset_packages ) ) {
				return count( $asset_packages ) . ' installable asset(s)';
			}
			if ( ! empty( $candidate['package_url'] ) ) {
				return 'manifest installable zip';
			}

			return 'none';
		}

		/**
		 * Match a unified workspace tag to a component.
		 *
		 * @param string $tag Tag.
		 * @return string Component key or empty string.
		 */
		private static function component_from_workspace_tag( $tag ) {
			$tag        = strtolower( trim( $tag ) );
			$components = self::components();
			uasort(
				$components,
				function ( $left, $right ) {
					return strlen( $right['workspace_tag_prefix'] ) - strlen( $left['workspace_tag_prefix'] );
				}
			);

			foreach ( $components as $component_key => $component ) {
				$prefix = strtolower( $component['workspace_tag_prefix'] );
				if ( $tag === $prefix || preg_match( '/^' . preg_quote( $prefix, '/' ) . '(?:[\/_.@-]?v?\d)/', $tag ) ) {
					return $component_key;
				}
			}

			return '';
		}

		/**
		 * Check whether a plugin API slug belongs to a component.
		 *
		 * @param string              $slug Slug.
		 * @param string              $component_key Component key.
		 * @param array<string,mixed> $component Component config.
		 * @return bool
		 */
		private static function slug_matches_component( $slug, $component_key, $component ) {
			if ( $slug === $component_key ) {
				return true;
			}

			foreach ( (array) $component['plugin_files'] as $plugin_file ) {
				if ( $slug === dirname( $plugin_file ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Extract version from a tag.
		 *
		 * @param string $tag Tag.
		 * @param string $prefix Optional component prefix.
		 * @return string
		 */
		private static function extract_version( $tag, $prefix = '' ) {
			$tag       = trim( $tag );
			$remaining = $tag;
			if ( '' !== $prefix && 0 === stripos( $remaining, $prefix ) ) {
				$remaining = substr( $remaining, strlen( $prefix ) );
			}

			if ( preg_match( '/v?(\d+(?:\.\d+){0,3}(?:[-+][0-9A-Za-z.-]+)?)/', $remaining, $matches ) ) {
				return $matches[1];
			}

			if ( preg_match( '/v?(\d+(?:\.\d+){0,3}(?:[-+][0-9A-Za-z.-]+)?)/', $tag, $matches ) ) {
				return $matches[1];
			}

			return '';
		}

		/**
		 * Fetch GitHub JSON.
		 *
		 * @param string              $url URL.
		 * @param array<string,mixed> $options Options.
		 * @param array<string,mixed> $debug Debug collector.
		 * @return array<mixed>|false
		 */
		private static function github_get_json( $url, $options, &$debug ) {
			$headers = array(
				'Accept'               => 'application/vnd.github+json',
				'X-GitHub-Api-Version' => '2022-11-28',
			);
			if ( ! empty( $options['github_token'] ) ) {
				$headers['Authorization'] = 'Bearer ' . $options['github_token'];
			}

			return self::remote_get_json( $url, $headers, $debug );
		}

		/**
		 * Fetch JSON by URL.
		 *
		 * @param string              $url URL.
		 * @param array<string,string> $headers Headers.
		 * @param array<string,mixed> $debug Debug collector.
		 * @return array<mixed>|false
		 */
		private static function remote_get_json( $url, $headers, &$debug ) {
			$url = self::sanitize_remote_url( $url );
			if ( '' === $url ) {
				$debug['errors'][] = 'Rejected an invalid or unsafe remote URL.';
				return false;
			}

			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout' => 15,
					'headers' => array_merge(
						array(
							'User-Agent' => 'Harvey-Plum-Newspack-Updater/' . self::VERSION . '; ' . home_url( '/' ),
						),
						$headers
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				$debug['endpoints'][] = array(
					'url'     => $url,
					'status'  => 'error',
					'message' => $response->get_error_message(),
				);
				return false;
			}

			$status = (int) wp_remote_retrieve_response_code( $response );
			$body   = wp_remote_retrieve_body( $response );
			$debug['endpoints'][] = array(
				'url'     => $url,
				'status'  => $status,
				'message' => 200 === $status ? 'OK' : wp_remote_retrieve_response_message( $response ),
			);

			if ( $status < 200 || $status >= 300 || '' === $body ) {
				return false;
			}

			$json = json_decode( $body, true );
			if ( ! is_array( $json ) ) {
				$debug['errors'][] = 'Invalid JSON from ' . $url;
				return false;
			}

			return $json;
		}

		/**
		 * Allow only valid public HTTPS endpoints for manifests and packages.
		 *
		 * @param mixed $url Candidate URL.
		 * @return string
		 */
		private static function sanitize_remote_url( $url ) {
			$url = esc_url_raw( trim( (string) $url ), array( 'https' ) );

			if ( '' === $url || ! wp_http_validate_url( $url ) ) {
				return '';
			}

			return $url;
		}

		/**
		 * Return first non-empty entry value.
		 *
		 * @param array<string,mixed> $entry Entry.
		 * @param array<int,string>   $keys Keys.
		 * @return string
		 */
		private static function first_non_empty( $entry, $keys ) {
			foreach ( $keys as $key ) {
				if ( isset( $entry[ $key ] ) && '' !== trim( (string) $entry[ $key ] ) ) {
					return trim( (string) $entry[ $key ] );
				}
			}

			return '';
		}

		/**
		 * Redact sensitive debug values.
		 *
		 * @param array<string,mixed> $debug Debug data.
		 * @return array<string,mixed>
		 */
		private static function redact_debug( $debug ) {
			return $debug;
		}
	}

	Harvey_Plum_Newspack_Updater::init();
	register_activation_hook( __FILE__, array( 'Harvey_Plum_Newspack_Updater', 'clear_cache' ) );
}
