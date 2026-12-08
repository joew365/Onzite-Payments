<?php
require __DIR__ . '/bootstrap.php';

registration_configure( registration_user( 'invoice-service' ) );
$terms = json_decode( fgets( STDIN ), true, 512, JSON_THROW_ON_ERROR );
fwrite( STDOUT, "ready\n" );
fflush( STDOUT );
fgets( STDIN );
$response = registration_post( $terms );
echo wp_json_encode( array( $response->get_status(), $response->get_data() ) ), "\n";
