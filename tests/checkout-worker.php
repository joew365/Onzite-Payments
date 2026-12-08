<?php
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/checkout-fixture.php';

checkout_fixture();
$input = json_decode( fgets( STDIN ), true, 512, JSON_THROW_ON_ERROR );
wp_set_current_user( 0 );
echo $GLOBALS['wpdb']->dbh->thread_id, "\n";
fflush( STDOUT );
fgets( STDIN );
$result = Onzite\Payments\Checkout\Page::resolve( 'POST', true, $input['query'], $input['jar'], registration_config()['checkout_url'], $input['form'] );
echo isset( $result['handoff'] ) ? "handoff\n" : ( $result['view']['access_status'] ?? 'error' ) . "\n";
