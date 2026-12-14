<?php
use Onzite\Payments\Admin\Settings;
use PHPUnit\Framework\TestCase;

final class AdminPresentationTest extends TestCase {
	private function editor(): DOMXPath {
		$before = $_GET;
		$user = get_current_user_id();
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		$_GET = array( 'environment' => 'production', 'language' => 'sv' );
		ob_start();
		try {
			Settings::render();
			$html = ob_get_contents();
		} finally {
			ob_end_clean();
			$_GET = $before;
			wp_set_current_user( $user );
		}
		$document = new DOMDocument();
		$document->loadHTML( '<meta charset="utf-8">' . $html, LIBXML_NOERROR );
		return new DOMXPath( $document );
	}

	public function test_switching_language_keeps_the_return_environment(): void {
		$xpath = $this->editor();
		self::assertSame( 'production', $xpath->evaluate( 'string(//form[@method="get"]/input[@name="environment"]/@value)' ) );
	}

	public function test_swedish_default_remains_available_as_the_field_description(): void {
		$xpath = $this->editor();
		$id = $xpath->evaluate( 'string(//input[@id="onz-payments-text-paid"]/@aria-describedby)' );
		self::assertStringContainsString( 'Betalningen är mottagen.', $xpath->evaluate( "string(//*[@id='$id'])" ) );
	}
}
