<?php
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/verification-fixture.php';
verification_fixture();
if ( 'sharepoint' === ( $argv[1] ?? '' ) ) {
	sharepoint_fixture( 'enabled' );
}
$fields = json_decode( fgets( STDIN ), true, 512, JSON_THROW_ON_ERROR );
echo $GLOBALS['wpdb']->dbh->thread_id, "\n";
fflush( STDOUT );
fgets( STDIN );
echo verification_post( $fields )->get_status(), "\n";
