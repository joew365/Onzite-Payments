<?php
namespace Onzite\Payments\Checkout;

use DateTimeImmutable;
use Onzite\Payments\Requests\RequestService;

final class Page {
	private static ?array $view = null;
	private static array $merchant = array();

	public static function hooks( string $plugin_file ): void {
		add_shortcode( 'onzite_payments', static fn() => null === self::$view ? '' : self::render( self::$view, self::$merchant ) );
		add_action( 'template_redirect', static fn() => self::prepare( $plugin_file ), 0 );
	}

	/**
	 * Resolve the checkout request before template output. No HTTP method can start or save a payment.
	 */
	public static function resolve( string $method, bool $https, array $query, array $cookies, string $url ): array {
		if ( ! $https ) {
			return array( 'status' => 403 );
		}
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return array( 'status' => 405 );
		}
		if ( array_key_exists( 'token', $query ) || array_key_exists( 'rt', $query ) ) {
			// Return tokens require a persisted attempt and are reserved for the next task.
			$exchange = 'GET' === $method && ! array_key_exists( 'rt', $query ) ? Access::exchange( $query['token'] ) : null;
			if ( null === $exchange ) {
				return array( 'status' => 302, 'location' => $url );
			}
			return array( 'status' => 302, 'location' => add_query_arg( 'r', $exchange['locator'], $url ), 'cookie' => $exchange['cookie'] );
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

		$result = self::resolve( $_SERVER['REQUEST_METHOD'] ?? '', is_ssl(), $query, wp_unslash( $_COOKIE ), $url );
		if ( 302 === $result['status'] ) {
			if ( isset( $result['cookie'] ) ) {
				$cookie = $result['cookie'];
				setcookie( $cookie['name'], $cookie['value'], $cookie['options'] );
			}
			wp_safe_redirect( $result['location'], 302, 'Onzite Payments' );
			exit;
		}
		if ( 200 !== $result['status'] ) {
			if ( 405 === $result['status'] ) {
				header( 'Allow: GET, HEAD' );
			}
			status_header( $result['status'] );
			exit;
		}
		// WordPress query variables can select a different page even at the configured path.
		$page_id = url_to_postid( wp_make_link_relative( $url ) );
		if ( $page_id && is_page( $page_id ) ) {
			self::$view = $result['view'];
			self::$merchant = (array) ( $config['checkout_merchant'] ?? array() );
			wp_enqueue_style( 'onzp-checkout', plugins_url( 'assets/checkout.css', $plugin_file ), array(), '0.1.0' );
			wp_enqueue_script( 'onzp-checkout', plugins_url( 'assets/checkout.js', $plugin_file ), array(), '0.1.0', true );
		}
	}

	/** Render an already authorized, minimal view. The form controls remain local to the page. */
	public static function render( array $view, array $merchant = array() ): string {
		$language = Texts::language( $view['locale'] ?? 'en' );
		$text = Texts::for_language( $language );
		$status = $view['access_status'] ?? 'missing';
		$title = $merchant['name'] ?? $text['title'];
		$ids = wp_unique_id( 'onzp-' );
		ob_start();
		?>
		<div class="onzp-root" lang="<?php echo esc_attr( $language ); ?>">
			<section class="onzp-card" aria-labelledby="<?php echo esc_attr( $ids . '-title' ); ?>">
				<h2 class="onzp-title" id="<?php echo esc_attr( $ids . '-title' ); ?>"><?php echo esc_html( $title ); ?></h2>
				<?php if ( 'active' === $status ) : ?>
					<?php self::form( $view, $merchant, $text, $language, $ids ); ?>
				<?php else : ?>
					<div class="onzp-notice">
						<svg class="onzp-icon" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M12 11v6m0-10v2"/></svg>
						<p><?php echo esc_html( $text[ $status ] ); ?></p>
					</div>
					<?php if ( isset( $view['reference'] ) ) : ?>
						<p><?php echo esc_html( $text['reference'] ); ?> <strong class="onzp-number"><?php echo esc_html( $view['reference'] ); ?></strong></p>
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
		$policy = esc_url( $merchant['policy_url'] ?? '', array( 'https' ) );
		$privacy = esc_url( $merchant['privacy_url'] ?? get_privacy_policy_url(), array( 'https' ) );
		?>
		<dl class="onzp-facts">
			<div><dt><?php echo esc_html( $text['reference'] ); ?></dt><dd class="onzp-number"><?php echo esc_html( $view['reference'] ); ?></dd></div>
			<?php if ( '' !== $view['description'] ) : ?>
				<div><dt><?php echo esc_html( $text['description'] ); ?></dt><dd><?php echo esc_html( $view['description'] ); ?></dd></div>
			<?php endif; ?>
			<div><dt><?php echo esc_html( $text['valid_until'] ); ?></dt><dd class="onzp-number"><time datetime="<?php echo esc_attr( $date->format( DATE_RFC3339 ) ); ?>"><?php echo esc_html( $expires ); ?></time></dd></div>
			<div><dt><?php echo esc_html( $text['amount'] ); ?></dt><dd class="onzp-amount onzp-number"><?php echo esc_html( $amount ); ?></dd></div>
		</dl>
		<div class="onzp-fields">
			<div class="onzp-field">
				<label for="<?php echo esc_attr( $ids . '-email' ); ?>"><?php echo esc_html( $text['email'] . ' ' . $text['required'] ); ?></label>
				<input class="onzp-input" id="<?php echo esc_attr( $ids . '-email' ); ?>" type="email" inputmode="email" autocomplete="email" required placeholder="<?php echo esc_attr( $text['email_placeholder'] ); ?>">
			</div>
			<div class="onzp-field">
				<label for="<?php echo esc_attr( $ids . '-comment' ); ?>"><?php echo esc_html( $text['comment'] . ' ' . $text['optional'] ); ?></label>
				<textarea class="onzp-input" id="<?php echo esc_attr( $ids . '-comment' ); ?>" rows="3" maxlength="500" placeholder="<?php echo esc_attr( $text['comment_placeholder'] ); ?>"></textarea>
				<span class="onzp-counter onzp-number" aria-hidden="true" hidden></span>
			</div>
			<div class="onzp-terms">
				<label class="onzp-ack">
					<input type="checkbox" required>
					<span><?php echo esc_html( $text['acknowledge'] . ' ' . $text['required'] ); ?></span>
				</label>
				<?php if ( $policy ) : ?>
					<a href="<?php echo esc_url( $policy ); ?>"><?php echo esc_html( $text['policy'] ); ?></a>
				<?php endif; ?>
				<?php if ( $privacy ) : ?>
					<a href="<?php echo esc_url( $privacy ); ?>"><?php echo esc_html( $text['privacy'] ); ?></a>
				<?php endif; ?>
			</div>
			<div class="onzp-actions">
				<button class="onzp-pay" type="button" disabled aria-describedby="<?php echo esc_attr( $ids . '-unavailable' ); ?>">
					<svg class="onzp-icon" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>
					<?php echo esc_html( str_replace( '{amount}', $amount, $text['pay'] ) ); ?>
				</button>
				<p class="onzp-caption" id="<?php echo esc_attr( $ids . '-unavailable' ); ?>"><?php echo esc_html( $text['unavailable'] ); ?></p>
			</div>
		</div>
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
