<?php
require_once __DIR__ . '/checkout-fixture.php';

function verification_fixture(): void {
	checkout_fixture();
	$config = &$GLOBALS['registration_config'];
	$config['environments']['sandbox']['redsys']['order_prefix'] = '0012';
	$config['environments']['sandbox']['redsys']['sale_identity'] = 'single_sale_per_order';
	$config['sources']['local']['operations'][] = 'status';
	$config['sources']['local']['local_action_fields'] = array( 'source', 'event_id', 'merchant_order', 'customer_comment', 'email' );
}

/** Sign the exact pretty-printed test message, independently of the plugin's serializer and signer. */
function verification_fields( array $params ): array {
	$payload = rtrim( strtr( base64_encode( json_encode( $params, JSON_PRETTY_PRINT ) ), '+/', '-_' ), '=' );
	$key = openssl_encrypt( $params['Ds_Order'], 'aes-128-cbc', 'synthetic1234567', 0, str_repeat( "\0", 16 ) );
	return array( 'Ds_SignatureVersion' => 'HMAC_SHA512_V2', 'Ds_MerchantParameters' => $payload,
		'Ds_Signature' => rtrim( strtr( base64_encode( hash_hmac( 'sha512', $payload, $key, true ) ), '+/', '-_' ), '=' ) );
}

function verification_post( array $fields, string $suffix = 'sandbox/999000123/1' ): WP_REST_Response {
	$request = new WP_REST_Request( 'POST', '/onzite-payments/v1/redsys/' . $suffix );
	$request->set_header( 'Content-Type', 'application/x-www-form-urlencoded' );
	$request->set_body( http_build_query( $fields ) );
	wp_set_current_user( 0 );
	return rest_do_request( $request );
}
