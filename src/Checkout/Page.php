<?php
namespace Onzite\Payments\Checkout;

use DateTimeImmutable;
use Onzite\Payments\Requests\RequestService;

final class Page {
	private static ?array $view = null;
	private static array $merchant = array();

	public static function hooks( string $plugin_file ): void {
		add_shortcode( 'onz_payments', static fn() => null === self::$view ? '' : self::render( self::$view, self::$merchant ) );
		add_action( 'template_redirect', static fn() => self::prepare( $plugin_file ), 0 );
	}

	/**
	 * Only a POST on the configured checkout page may claim an attempt.
	 */
	public static function resolve( string $method, bool $https, array $query, array $cookies, string $url, array $form = array() ): array {
		if ( ! $https ) {
			return array( 'status' => 403 );
		}
		if ( ! in_array( $method, array( 'GET', 'HEAD', 'POST' ), true ) ) {
			return array( 'status' => 405 );
		}
		if ( array_key_exists( 'token', $query ) || array_key_exists( 'rt', $query ) ) {
			$exchange = null;
			if ( 'GET' === $method && ! ( array_key_exists( 'rt', $query ) && array_key_exists( 'token', $query ) ) ) {
				$exchange = array_key_exists( 'rt', $query ) ? ReturnStatus::exchange( $query['rt'] ) : Access::exchange( $query['token'] );
			}
			if ( null === $exchange ) {
				return array( 'status' => 302, 'location' => $url );
			}
			return array( 'status' => 302, 'location' => add_query_arg( 'r', $exchange['locator'], $url ), 'cookie' => $exchange['cookie'] );
		}
		if ( 'POST' === $method ) {
			return AttemptService::start( $query['r'] ?? null, $cookies, $form );
		}
		return array( 'status' => 200, 'view' => Access::payer_view( $query['r'] ?? null, $cookies ) );
	}

	private static function prepare( string $plugin_file ): void {
		$config = RequestService::config();
		$url = RequestService::checkout_base( $config );
		$query = wp_unslash( $_GET );
		$request_path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
		if ( null === $url || ! is_string( $request_path ) ||
			untrailingslashit( rawurldecode( $request_path ) ) !== untrailingslashit( rawurldecode( wp_parse_url( $url, PHP_URL_PATH ) ?? '/' ) ) ) {
			return;
		}
		// Also support a WordPress page selected by a plain permalink such as /?page_id=42.
		wp_parse_str( wp_parse_url( $url, PHP_URL_QUERY ) ?? '', $route_query );
		foreach ( $route_query as $key => $value ) {
			if ( ( $query[ $key ] ?? null ) !== $value ) {
				return;
			}
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		header( 'Cache-Control: no-store, private, max-age=0' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );

		$page_id = url_to_postid( wp_make_link_relative( $url ) );
		if ( ! $page_id || ! is_page( $page_id ) ) {
			// Strip credentials before a query override can hand them to another page's theme.
			if ( array_key_exists( 'token', $query ) || array_key_exists( 'rt', $query ) ) {
				wp_safe_redirect( $url, 302, 'Onzite Payments' );
				exit;
			}
			return;
		}
		$result = self::resolve( $_SERVER['REQUEST_METHOD'] ?? '', is_ssl(), $query, wp_unslash( $_COOKIE ), $url, wp_unslash( $_POST ) );
		if ( 302 === $result['status'] ) {
			if ( isset( $result['cookie'] ) ) {
				$cookie = $result['cookie'];
				setcookie( $cookie['name'], $cookie['value'], $cookie['options'] );
			}
			wp_safe_redirect( $result['location'], 302, 'Onzite Payments' );
			exit;
		}
		if ( isset( $result['handoff'] ) ) {
			self::hosted_form( $result['handoff'] );
			exit;
		}
		if ( ! isset( $result['view'] ) ) {
			if ( 405 === $result['status'] ) {
				header( 'Allow: GET, HEAD, POST' );
			}
			status_header( $result['status'] );
			exit;
		}
		status_header( $result['status'] );
		self::$view = $result['view'];
		self::$merchant = (array) ( $config['checkout_merchant'] ?? array() );
		wp_enqueue_style( 'onz-payments-checkout', plugins_url( 'assets/checkout.css', $plugin_file ), array(), '0.2.1' );
		wp_enqueue_script( 'onz-payments-checkout', plugins_url( 'assets/checkout.js', $plugin_file ), array(), '0.3.1', true );
	}

	/** Isolate the signed browser instruction from theme markup and third-party scripts. */
	private static function hosted_form( array $handoff ): void {
		$text = Texts::for_language( $handoff['locale'] );
		$nonce = base64_encode( random_bytes( 18 ) );
		header( "Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; form-action " . $handoff['url'] . "; base-uri 'none'; frame-ancestors 'none'" );
		?>
		<!doctype html>
		<html lang="<?php echo esc_attr( $handoff['locale'] ); ?>"><head><meta charset="utf-8">
		<meta name="viewport" content="width=device-width, initial-scale=1">
		<title><?php echo esc_html( $text['opening'] ); ?></title></head><body>
		<p role="status"><?php echo esc_html( $text['opening'] ); ?></p>
		<form id="onz-payments-handoff" action="<?php echo esc_url( $handoff['url'] ); ?>" method="post" target="_self">
			<?php foreach ( $handoff['fields'] as $name => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>">
			<?php endforeach; ?>
			<button type="submit"><?php echo esc_html( $text['continue'] ); ?></button>
		</form>
		<script nonce="<?php echo esc_attr( $nonce ); ?>">
			const form = document.getElementById('onz-payments-handoff');
			form.addEventListener('submit', () => { form.querySelector('button').disabled = true; });
			form.requestSubmit();
		</script>
		</body></html>
		<?php
	}

	/** Render an already authorized, minimal view. */
	public static function render( array $view, array $merchant = array() ): string {
		$language = Texts::language( $view['locale'] ?? 'en' );
		$text = Texts::for_language( $language );
		$status = $view['access_status'] ?? 'missing';
		$title = $merchant['name'] ?? $text['title'];
		$ids = wp_unique_id( 'onz-payments-' );
		ob_start();
		?>
		<div class="onz-payments-root" lang="<?php echo esc_attr( $language ); ?>">
			<section class="onz-payments-card" aria-labelledby="<?php echo esc_attr( $ids . '-title' ); ?>">
				<h2 class="onz-payments-title" id="<?php echo esc_attr( $ids . '-title' ); ?>"><?php echo esc_html( $title ); ?></h2>
				<?php if ( 'active' === $status ) : ?>
					<?php self::form( $view, $merchant, $text, $language, $ids ); ?>
				<?php elseif ( 'retry_or_abort' === $status && isset( $view['decision_key'] ) ) : ?>
					<p><?php echo esc_html( $text['unpaid'] ); ?></p>
					<form class="onz-payments-decisions" method="post" action="<?php echo esc_url( $view['form_url'] ); ?>">
						<input type="hidden" name="decision_key" value="<?php echo esc_attr( $view['decision_key'] ); ?>">
						<button class="onz-payments-pay" name="action" value="retry"><?php echo esc_html( $text['retry'] ); ?></button>
						<button class="onz-payments-pay onz-payments-abort" name="action" value="abort"><?php echo esc_html( $text['abort'] ); ?></button>
					</form>
				<?php elseif ( 'receipt' === $status ) : ?>
					<h3><?php echo esc_html( $text['receipt'] ); ?></h3>
					<p><?php echo esc_html( $text['reference'] . ' ' . $view['reference'] ); ?></p>
					<p><?php echo esc_html( $merchant['address'] ?? '' ); ?><br><?php echo esc_html( $merchant['tax_id'] ?? '' ); ?></p>
					<?php foreach ( $view['receipts'] as $receipt ) : ?>
						<dl class="onz-payments-facts">
							<div><dt><?php echo esc_html( $text['order'] ); ?></dt><dd><?php echo esc_html( $receipt['merchant_order'] ); ?></dd></div>
							<div><dt><?php echo esc_html( $text['received'] ); ?></dt><dd><?php echo esc_html( self::amount( $receipt['amount_cents'], $language ) ); ?></dd></div>
							<div><dt><?php echo esc_html( $text['verified'] ); ?></dt><dd><?php echo esc_html( $receipt['verified_at'] ); ?></dd></div>
							<?php if ( null !== $receipt['authorization_code'] ) : ?>
								<div><dt><?php echo esc_html( $text['authorization'] ); ?></dt><dd><?php echo esc_html( $receipt['authorization_code'] ); ?></dd></div>
							<?php endif; ?>
						</dl>
					<?php endforeach; ?>
				<?php else : ?>
					<div class="onz-payments-notice">
						<svg class="onz-payments-icon" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M12 11v6m0-10v2"/></svg>
						<?php if ( 'pending' === $status ) : ?>
							<p role="status" data-onz-payments-pending-message="<?php echo esc_attr( $text['still_pending'] ); ?>"><?php echo esc_html( $text['pending'] ); ?></p>
						<?php else : ?>
							<p><?php echo esc_html( $text[ 'retry_or_abort' === $status ? 'unpaid' : $status ] ); ?></p>
						<?php endif; ?>
					</div>
					<?php if ( 'aborted' === $status ) : ?>
						<a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php echo esc_html( $text['home'] ); ?></a>
					<?php elseif ( 'unpaid' === $status ) : ?>
						<p><?php echo esc_html( $text['missing'] ); ?></p>
					<?php endif; ?>
					<?php if ( isset( $view['reference'] ) ) : ?>
						<p><?php echo esc_html( $text['reference'] ); ?> <strong class="onz-payments-number"><?php echo esc_html( $view['reference'] ); ?></strong></p>
						<p><?php echo esc_html( $text['support'] ); ?></p>
						<?php if ( is_email( $merchant['support_email'] ?? '' ) ) : ?>
							<a href="<?php echo esc_url( 'mailto:' . $merchant['support_email'] ); ?>"><?php echo esc_html( $merchant['support_email'] ); ?></a>
						<?php endif; ?>
						<?php if ( ! empty( $merchant['support_phone'] ) ) : ?>
							<p><?php echo esc_html( $merchant['support_phone'] ); ?></p>
						<?php endif; ?>
					<?php endif; ?>
				<?php endif; ?>
			</section>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function form( array $view, array $merchant, array $text, string $language, string $ids ): void {
		$amount = self::amount( (int) $view['total_cents'], $language );
		// Registration preserves arbitrary fractional precision. Display the local time to the minute.
		$date = new DateTimeImmutable( substr( $view['expires_at'], 0, 19 ) . 'Z' );
		$format = match ( $language ) {
			'sv'    => 'Y-m-d H:i T',
			'de'    => 'd.m.Y H:i T',
			default => 'j M Y, H:i T',
		};
		$expires = $date->setTimezone( wp_timezone() )->format( $format );
		$policy = $view['acknowledgement']['policy_url'] ?? '';
		$privacy = esc_url( $merchant['privacy_url'] ?? get_privacy_policy_url(), array( 'https' ) );
		?>
		<dl class="onz-payments-facts">
			<div><dt><?php echo esc_html( $text['reference'] ); ?></dt><dd class="onz-payments-number"><?php echo esc_html( $view['reference'] ); ?></dd></div>
			<?php if ( '' !== $view['description'] ) : ?>
				<div><dt><?php echo esc_html( $text['description'] ); ?></dt><dd><?php echo esc_html( $view['description'] ); ?></dd></div>
			<?php endif; ?>
			<div><dt><?php echo esc_html( $text['valid_until'] ); ?></dt><dd class="onz-payments-number"><time datetime="<?php echo esc_attr( $date->format( DATE_RFC3339 ) ); ?>"><?php echo esc_html( $expires ); ?></time></dd></div>
			<div><dt><?php echo esc_html( $text['amount'] ); ?></dt><dd class="onz-payments-amount onz-payments-number"><?php echo esc_html( $amount ); ?></dd></div>
		</dl>
		<form class="onz-payments-fields" method="post" target="_self" action="<?php echo esc_url( $view['form_url'] ); ?>" data-onz-payments-opening="<?php echo esc_attr( $text['opening'] ); ?>">
			<input type="hidden" name="submission" value="<?php echo esc_attr( $view['submission'] ?? '' ); ?>">
			<?php if ( ! empty( $view['invalid'] ) ) : ?>
				<p role="alert"><?php echo esc_html( $text['invalid'] ); ?></p>
			<?php endif; ?>
			<div class="onz-payments-field">
				<label for="<?php echo esc_attr( $ids . '-email' ); ?>"><?php echo esc_html( $text['email'] . ' ' . $text['required'] ); ?></label>
				<input class="onz-payments-input" id="<?php echo esc_attr( $ids . '-email' ); ?>" type="email" name="email" inputmode="email" autocomplete="email" maxlength="254" required value="<?php echo esc_attr( $view['email'] ?? '' ); ?>" placeholder="<?php echo esc_attr( $text['email_placeholder'] ); ?>">
			</div>
			<div class="onz-payments-field">
				<label for="<?php echo esc_attr( $ids . '-comment' ); ?>"><?php echo esc_html( $text['comment'] . ' ' . $text['optional'] ); ?></label>
				<textarea class="onz-payments-input" id="<?php echo esc_attr( $ids . '-comment' ); ?>" name="comment" rows="3" maxlength="500" placeholder="<?php echo esc_attr( $text['comment_placeholder'] ); ?>"><?php echo esc_textarea( $view['comment'] ?? '' ); ?></textarea>
				<span class="onz-payments-counter onz-payments-number" aria-hidden="true" hidden></span>
			</div>
			<div class="onz-payments-terms">
				<label class="onz-payments-ack">
					<input type="checkbox" name="ack" value="1" required <?php checked( ! empty( $view['acknowledged'] ) ); ?>>
					<span><?php echo esc_html( $text['acknowledge'] . ' ' . $text['required'] ); ?></span>
				</label>
				<?php if ( $policy ) : ?>
					<a href="<?php echo esc_url( $policy ); ?>"><?php echo esc_html( $text['policy'] ); ?></a>
				<?php endif; ?>
				<?php if ( $privacy ) : ?>
					<a href="<?php echo esc_url( $privacy ); ?>"><?php echo esc_html( $text['privacy'] ); ?></a>
				<?php endif; ?>
			</div>
			<div class="onz-payments-actions">
				<button class="onz-payments-pay" type="submit" <?php disabled( empty( $view['configured'] ) ); ?>>
					<svg class="onz-payments-icon" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>
					<?php echo esc_html( str_replace( '{amount}', $amount, $text['pay'] ) ); ?>
				</button>
				<p class="onz-payments-caption" role="status"><?php echo empty( $view['configured'] ) ? esc_html( $text['unavailable'] ) : ''; ?></p>
			</div>
		</form>
		<?php
	}

	private static function amount( int $cents, string $language ): string {
		$fraction = sprintf( '%02d', $cents % 100 );
		$whole = intdiv( $cents, 100 );
		return match ( $language ) {
			'sv'    => number_format( $whole, 0, '', "\u{00A0}" ) . ',' . $fraction . "\u{00A0}€",
			'de'    => number_format( $whole, 0, '', '.' ) . ',' . $fraction . "\u{00A0}€",
			default => '€' . number_format( $whole, 0, '', ',' ) . '.' . $fraction,
		};
	}
}
