<?php
namespace Onzite\Payments\Delivery;

final class RetryPolicy {
	// Seconds after each one-based send. The fifth send ends automatic delivery.
	private const DELAYS = array( 1 => 60, 2 => 300, 3 => 900, 4 => 3600 );
	private const MAX_WAIT = 86400;

	/**
	 * Only HTTP 200 confirms receipt. Blocked and deferred jobs consume no attempt.
	 * Retry-After is a minimum in seconds. Longer than a day needs staff review.
	 *
	 * @return array{outcome: string, delay: int} Delay applies only to retries.
	 */
	public static function decide( int $status, int $attempt, ?int $retry_after ): array {
		$delay = self::DELAYS[ $attempt ] ?? null;
		$outcome = match ( $status ) {
			200 => 'delivered',
			-1 => 'blocked',
			-2 => 'deferred',
			0, 429, 500, 502, 503, 504 => null !== $delay && ( $retry_after ?? 0 ) <= self::MAX_WAIT ? 'retry' : 'failed',
			default => 'failed',
		};

		return array(
			'outcome' => $outcome,
			'delay'   => 'retry' === $outcome ? max( $delay, $retry_after ?? 0 ) : 0,
		);
	}
}
