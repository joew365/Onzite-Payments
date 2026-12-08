<?php
function checkout_fixture(): void {
	registration_configure( registration_user( 'task4-invoice' ) );
	$config = &$GLOBALS['registration_config'];
	$config['checkout_url'] = 'https://example.test/betala/';
	$config['checkout_merchant']['policy_url'] = 'https://example.test/booking-policy?lang=sv&revision=2#refunds';
	$config['checkout_limits'] = array( 'ip' => 100000 );
	$config['sources']['invoice']['operations'] = array( 'register', 'status', 'revoke' );
	$config['environments']['sandbox']['redsys'] = array(
		'merchant' => '999000123', 'terminal' => '1', 'order_prefix' => '7720',
		'key_id' => 'fixture-v1', 'secret' => 'synthetic1234567', 'signature_version' => 'HMAC_SHA512_V2',
	);
}
