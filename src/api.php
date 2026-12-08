<?php
/**
 * Register a payment request from an installed plugin.
 *
 * The deployment binds the source to an eligibility check for the specified user.
 *
 * @return array|WP_Error Registration receipt or a stable contract error.
 */
function onzite_payments_v1_register_request( $source, $terms ): array|WP_Error {
	if ( ! is_string( $source ) || ! is_array( $terms ) ) {
		return Onzite\Payments\Requests\RequestTerms::invalid();
	}
	$result = ( new Onzite\Payments\Requests\RequestService() )->register( $source, 'php', $terms );
	return is_wp_error( $result ) ? $result : $result['receipt'];
}
