<?php
// Always use the isolated database on loopback. Never load a site's wp-config.php.
define( 'ABSPATH', rtrim( getenv( 'ONZITE_TEST_WP' ) ?: dirname( __DIR__ ) . '/.test-runtime/wp/wordpress', '/\\' ) . '/' );
define( 'DB_NAME', 'onzite_registration_test' );
define( 'DB_HOST', '127.0.0.1:34973' );
define( 'DB_USER', getenv( 'ONZITE_TEST_DB_USER' ) ?: 'root' );
define( 'DB_PASSWORD', getenv( 'ONZITE_TEST_DB_PASSWORD' ) ?: '' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_INSTALLING', true );
define( 'DISABLE_WP_CRON', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_SITEURL', 'https://example.test' );
define( 'WP_HOME', WP_SITEURL );
$_SERVER['HTTPS'] = 'on';
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
// Exercise activation with a long WordPress site prefix.
$GLOBALS['table_prefix'] = 'onzite_payments_install_review_';
require ABSPATH . 'wp-settings.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
if ( ! is_blog_installed() ) {
	// WordPress sends its installation notice before the per-test mail interceptors exist.
	add_filter( 'pre_wp_mail', '__return_true' );
	try {
		wp_install( 'Registration tests', 'fixture-admin', 'admin@example.test', false, '', wp_generate_password( 40 ) );
	} finally {
		remove_filter( 'pre_wp_mail', '__return_true' );
	}
}
wp_installing( false );
/** A WordPress HTML error must never exit PHPUnit successfully during fixture setup. */
function onz_payments_test_die_handler(): Closure {
	return static function ( $message ): never {
		throw new RuntimeException( wp_strip_all_tags( (string) $message ) );
	};
}

$plugin = dirname( __DIR__ ) . '/onzite-payments.php';
if ( file_exists( $plugin ) ) {
	require_once $plugin;
	add_filter( 'wp_die_handler', 'onz_payments_test_die_handler' );
	try {
		if ( ! get_option( 'onz_payments_schema_version' ) ) {
			do_action( 'activate_' . plugin_basename( $plugin ) );
		} else {
			Onzite\Payments\Storage\Schema::upgrade();
		}
	} finally {
		remove_filter( 'wp_die_handler', 'onz_payments_test_die_handler' );
	}
}
/** A new test prefix shares WordPress options with the main fixture. Model first activation explicitly. */
function fresh_payments_install(): void {
	$version = get_option( 'onz_payments_schema_version' );
	delete_option( 'onz_payments_schema_version' );
	add_filter( 'wp_die_handler', 'onz_payments_test_die_handler' );
	try {
		Onzite\Payments\Storage\Schema::install();
	} catch ( Throwable $error ) {
		if ( false !== $version ) {
			update_option( 'onz_payments_schema_version', $version );
		}
		throw $error;
	} finally {
		remove_filter( 'wp_die_handler', 'onz_payments_test_die_handler' );
	}
}

function registration_user( $name ) {
	return (int) ( username_exists( $name ) ?: wp_create_user( $name, wp_generate_password( 40 ) ) );
}
function registration_configure( $user ) {
	$GLOBALS['registration_config'] = array(
		'sources' => array(
			'invoice' => array( 'environment' => 'sandbox', 'transport' => 'rest', 'operations' => array( 'register' ), 'user_id' => $user ),
			'local' => array( 'environment' => 'sandbox', 'transport' => 'php', 'operations' => array( 'register' ), 'eligible' => static fn( $id ) => $id === $user ),
		),
		'environments' => array( 'sandbox' => array( 'merchant_limit' => 99999999, 'active_key' => 'first', 'keys' => array( 'first' => hash( 'sha256', 'disposable-test-key', true ) ) ) ),
	);

	add_filter( 'onz_payments_registration_config', 'registration_config' );
	wp_set_current_user( $user );
	$GLOBALS['wp_rest_application_password_uuid'] = wp_generate_uuid4();
}
function registration_config() {
	return $GLOBALS['registration_config'];
}
function registration_terms() {
	return array(
		'source_request_id' => wp_generate_uuid4(), 'reference' => 'Invoice 1', 'total_cents' => 1250,
		'currency' => 'EUR', 'expires_at' => gmdate( 'c', time() + HOUR_IN_SECONDS ),
		'access' => array( 'type' => 'invoice_link', 'token' => rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ) ),
	);
}
function registration_post( $terms ) {
	$request = new WP_REST_Request( 'POST', '/onzite-payments/v1/requests' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( wp_json_encode( $terms, JSON_PRESERVE_ZERO_FRACTION ) );
	return rest_do_request( $request );
}
