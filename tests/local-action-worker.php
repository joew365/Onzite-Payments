<?php
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/verification-fixture.php';
verification_fixture();

if ( 'callback' === $argv[1] ) {
	add_action( 'onz_payments_v1_payment_verified', static function () {
		echo "listener entered\n";
		fflush( STDOUT );
		fgets( STDIN );
	} );
	$fields = json_decode( fgets( STDIN ), true, 512, JSON_THROW_ON_ERROR );
	echo verification_post( $fields )->get_status(), "\n";
} elseif ( 'crash' === $argv[1] ) {
	wp_set_current_user( 0 );
	// This bootstrap loads the plugin after core init. Register the normal recurring job in this process.
	wp_clear_scheduled_hook( 'onz_payments_dispatch_local_actions' );
	do_action( 'init' );
	$scheduled = wp_get_scheduled_event( 'onz_payments_dispatch_local_actions' );
	if ( ! $scheduled || MINUTE_IN_SECONDS !== $scheduled->interval ) {
		exit( 2 );
	}
	add_action( 'onz_payments_v1_payment_verified', static function ( $event ) {
		echo $event['event_id'], "\n";
		exit( 23 ); // Simulate process loss after listener entry and before the worker records completion.
	} );
	do_action_ref_array( $scheduled->hook, $scheduled->args );
}
