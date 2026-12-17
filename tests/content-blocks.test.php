<?php
/**
 * Exercise the WordPress update hooks offline with representative GitHub responses.
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );

function add_action() {}
function add_filter() {}
function register_activation_hook() {}
function update_site_option() {}
function get_site_option() { return array( 'mode' => $GLOBALS['mode'] ); }
function wp_parse_args( $args, $defaults ) { return $args + $defaults; }
function get_site_transient() { return $GLOBALS['cache']; }
function set_site_transient( $key, $data ) { $GLOBALS['cache'] = $data; }
function get_plugins() { return $GLOBALS['installed']; }
function get_bloginfo() { return '6.9'; }
function home_url() { return 'https://example.org/'; }
function esc_url_raw( $url ) { return $url; }
function wp_http_validate_url( $url ) { return 0 === strpos( $url, 'https://' ); }
function is_wp_error() { return false; }
function wp_remote_retrieve_response_code() { return 200; }
function wp_remote_retrieve_body( $response ) { return json_encode( $response ); }
function wpautop( $text ) { return $text; }
function wp_kses_post( $text ) { return $text; }

function wp_safe_remote_get( $url ) {
	if ( false !== strpos( $url, '/newspack-workspace/' ) ) {
		return false !== strpos( $url, '/releases?' ) ? $GLOBALS['releases'] : $GLOBALS['tags'];
	}
	if ( 'legacy' === $GLOBALS['mode'] && preg_match( '~^https://api.github.com/repos/Automattic/newspack-(plugin|blocks|theme|popups|newsletters|ads)/~', $url ) ) {
		return array();
	}
	throw new RuntimeException( 'Unexpected API call: ' . $url );
}

require dirname( __DIR__ ) . '/harvey-plum-newspack-updater.php';

function check_update( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function updates() {
	return Harvey_Plum_Newspack_Updater::filter_plugin_updates( new stdClass() )->response;
}

function release_fixture( $slug, $version ) {
	$tag = $slug . '@' . $version;
	return array(
		'tag_name' => $tag,
		'assets'   => array(
			array(
				'name'                 => $slug . '.zip',
				'browser_download_url' => 'https://github.com/Automattic/newspack-workspace/releases/download/' . rawurlencode( $tag ) . '/' . $slug . '.zip',
			),
		),
	);
}

$mode      = 'workspace';
$cache     = array( 'cache_version' => '0.2.4', 'components' => array() );
$content   = 'newspack-content-blocks/newspack-content-blocks.php';
$original  = 'newspack-blocks/newspack-blocks.php';
$installed = array( $content => array( 'Name' => 'Newspack Content Blocks', 'Version' => '1.0.3' ) );
$stable    = release_fixture( 'newspack-content-blocks', '1.0.4' );
$blocks    = release_fixture( 'newspack-blocks', '4.38.1' );
$releases  = array(
	$blocks,
	$stable,
	release_fixture( 'newspack-content-blocks', '1.0.5-alpha.1' ) + array( 'prerelease' => true ),
);
$tags      = array( array( 'name' => 'newspack-content-blocks@1.0.5-alpha.1' ) );

$result = updates();
check_update( array( $content ) === array_keys( $result ), 'Expected only the installed Content Blocks plugin.' );
check_update( '1.0.4' === $result[ $content ]->new_version, 'Expected stable Content Blocks update.' );
check_update( $stable['assets'][0]['browser_download_url'] === $result[ $content ]->package, 'Wrong Content Blocks package.' );
check_update( ! Harvey_Plum_Newspack_Updater::disable_managed_plugin_auto_updates( true, $result[ $content ] ), 'Update should be manual.' );
$info = Harvey_Plum_Newspack_Updater::filter_plugins_api( false, 'plugin_information', $result[ $content ] );
check_update( $info->download_link === $result[ $content ]->package, 'Plugin details should show the same ZIP.' );

$installed[ $original ] = array( 'Name' => 'Newspack Blocks', 'Version' => '4.38.0' );
$result = updates();
check_update( 2 === count( $result ) && $blocks['assets'][0]['browser_download_url'] === $result[ $original ]->package, 'Keep original Blocks separate.' );
$installed[ $content ]['Version'] = '1.0.4';
check_update( array( $original ) === array_keys( updates() ), 'Do not reoffer an installed version.' );
unset( $installed[ $content ] );
check_update( array( $original ) === array_keys( updates() ), 'Do not migrate original Blocks.' );

$mode                    = 'legacy';
$cache                   = false;
$installed[ $content ]   = array( 'Name' => 'Newspack Content Blocks', 'Version' => '1.0.3' );
$result                  = updates();
check_update( array( $content ) === array_keys( $result ) && '1.0.4' === $result[ $content ]->new_version, 'Limit legacy fallback to Content Blocks.' );

$mode      = 'workspace';
$cache     = false;
$installed = array( $content => array( 'Name' => 'Newspack Content Blocks', 'Version' => '1.0.3' ) );
$releases  = array( array( 'tag_name' => $stable['tag_name'], 'assets' => $blocks['assets'] ) );
check_update( ! updates(), 'Do not offer an unrelated ZIP for Content Blocks.' );
echo "Content Blocks update checks passed.\n";
