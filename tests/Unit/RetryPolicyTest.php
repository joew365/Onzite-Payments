<?php
use Onzite\Payments\Delivery\RetryPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Delivery/RetryPolicy.php';

final class RetryPolicyTest extends TestCase {
	#[DataProvider( 'responses' )]
	public function test_delivery_decision( int $status, int $attempt, ?int $retry_after, string $outcome, int $delay ): void {
		self::assertSame(
			array( 'outcome' => $outcome, 'delay' => $delay ),
			RetryPolicy::decide( $status, $attempt, $retry_after )
		);
	}

	public static function responses(): iterable {
		yield 'acknowledgement on last send' => array( 200, 5, 600, 'delivered', 0 );
		yield 'invalid configuration' => array( -1, 5, null, 'blocked', 0 );
		yield 'off or paused' => array( -2, 5, null, 'deferred', 0 );
		yield 'throttled without hint' => array( 429, 2, null, 'retry', 300 );
		yield 'short hint cannot accelerate retries' => array( 429, 3, 10, 'retry', 900 );
		yield 'last automatic retry' => array( 503, 4, null, 'retry', 3600 );
		yield 'longer throttle' => array( 429, 1, 120, 'retry', 120 );
		yield 'maximum wait' => array( 503, 2, 86400, 'retry', 86400 );
		yield 'excessive wait requires review' => array( 429, 1, 86401, 'failed', 0 );
		yield 'invalid hint' => array( 503, 1, -1, 'retry', 60 );
		yield 'invalid attempt' => array( 0, 0, null, 'failed', 0 );
		yield 'past budget' => array( 0, 6, null, 'failed', 0 );
		foreach ( array( 0, 429, 500, 502, 503, 504 ) as $status ) {
			yield "transient $status" => array( $status, 1, null, 'retry', 60 );
			yield "exhausted $status" => array( $status, 5, 600, 'failed', 0 );
		}
		foreach ( array( -3, 100, 201, 202, 204, 302, 400, 401, 403, 404, 409, 422, 501, 505, 600 ) as $status ) {
			yield "review $status" => array( $status, 1, 600, 'failed', 0 );
		}
	}
}
