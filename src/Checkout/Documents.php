<?php
namespace Onzite\Payments\Checkout;

/** Resolve current sources on every use. Never run the_content, render_block or shortcodes. */
final class Documents {
	public const OPTION = 'onz_payments_documents';
	public const KEYS = array( 'terms', 'cancellation_policy', 'privacy', 'general_info', 'company', 'additional_info' );
	public const MODES = array( 'required', 'optional', 'hidden' );

	public static function url( mixed $value ): string {
		if ( ! is_string( $value ) || strlen( $value ) > 2048 || ! filter_var( $value, FILTER_VALIDATE_URL ) || str_contains( $value, '\\' ) ) {
			return '';
		}
		$parts = wp_parse_url( $value );
		if ( 'https' !== strtolower( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) ||
			isset( $parts['pass'] ) || 0 === ( $parts['port'] ?? 443 ) ) {
			return '';
		}
		$url = sanitize_url( $value, array( 'https' ) );
		return html_entity_decode( esc_url( $url ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) === $url ? $url : '';
	}

	public static function resolve( string $language, array $merchant ): array {
		return self::preview( $language, $merchant, get_option( self::OPTION, array() ) );
	}

	public static function preview( string $language, array $merchant, mixed $option, ?array $strings = null ): array {
		// Only absent settings inherit defaults. A damaged selection must not revive older terms.
		$valid = is_array( $option );
		$option = $valid ? $option : array();
		$option += array( 'processors' => array(), 'languages' => array() );
		$languages = $option['languages'];
		$processors = $option['processors'];
		$mode = is_array( $processors ) ? ( $processors + array( 'redsys' => 'required' ) )['redsys'] : null;
		$valid = $valid && is_array( $languages ) && in_array( $mode, self::MODES, true );
		$mode = $valid ? $mode : 'required';
		$strings ??= Texts::for_language( $language );
		$text = '' !== $strings['acknowledge_redsys'] ? $strings['acknowledge_redsys'] : $strings['acknowledge'];
		$configured = is_array( $languages ) && array_key_exists( $language, $languages );
		$sources = $configured && is_array( $languages[ $language ] ) ? $languages[ $language ] : array();
		$documents = array();
		foreach ( self::KEYS as $key ) {
			$selection = $configured ? ( $sources[ $key ] ?? null ) : array( 'source' => 'default' );
			$source = is_array( $selection ) && is_string( $selection['source'] ?? null ) ? $selection['source'] : '';
			$label = $strings[ $key ];
			$html = '';
			$url = '';
			if ( 'default' === $source && 'cancellation_policy' === $key ) {
				$documents[ $key ] = array( 'label' => $label ) + $documents['terms'];
				continue;
			}
			if ( 'default' === $source ) {
				$target = match ( $key ) {
					'terms' => $merchant['policy_url'] ?? '',
					'privacy' => $merchant['privacy_url'] ?? get_privacy_policy_url(),
					default => '',
				};
				$url = self::url( $target );
				$visible = 'terms' === $key || '' !== $target;
			} else {
				$visible = true;
				if ( 'external' === $source ) {
					$url = self::url( $selection['url'] ?? '' );
				} elseif ( preg_match( '/\Apost:([1-9]\d*)\z/', $source, $matches ) && (string) (int) $matches[1] === $matches[1] ) {
					$post = get_post( (int) $matches[1] );
					if ( $post && self::public_post( $post ) ) {
						$html = self::fragment( $post->post_content );
						if ( '' !== $html ) {
							$url = self::url( get_permalink( $post ) );
						}
					}
				}
			}
			if ( ( $visible || ( 'hidden' !== $mode && str_contains( $text, '{' . $key . '}' ) ) ) && '' === $url ) {
				$valid = false;
			}
			$version = 'terms' === $key && 'default' === $source ? ( $merchant['policy_version'] ?? '' ) : '';
			$digest = hash( 'sha256', wp_json_encode( array( $source, $url, $html, $version ) ) );
			$documents[ $key ] = compact( 'label', 'url', 'html', 'digest', 'visible' );
		}
		return compact( 'valid', 'mode', 'text', 'documents' );
	}

	public static function public_post( \WP_Post $post ): bool {
		return 'publish' === $post->post_status && '' === $post->post_password && 'attachment' !== $post->post_type &&
			! empty( get_post_type_object( $post->post_type )->public ) && is_post_publicly_viewable( $post );
	}

	/** Inspect delimiters directly. The normal block parser recovers incomplete blocks silently. */
	private static function fragment( string $raw ): string {
		$parser = new \WP_Block_Parser();
		$parser->document = $raw;
		$parser->offset = 0;
		$blocks = array();
		$html = '';
		while ( true ) {
			list( $token, $name, , $start, $length ) = $parser->next_token();
			if ( 'no-more-tokens' === $token ) {
				$html .= substr( $raw, $parser->offset );
				break;
			}
			$html .= substr( $raw, $parser->offset, $start - $parser->offset );
			$parser->offset = $start + $length;
			if ( 'block-opener' === $token && in_array( $name, array( 'core/paragraph', 'core/heading', 'core/list', 'core/list-item', 'core/table', 'core/image' ), true ) ) {
				$blocks[] = $name;
			} elseif ( 'block-closer' !== $token || array_pop( $blocks ) !== $name ) {
				return '';
			}
		}
		$html = trim( $html );
		if ( $blocks || str_contains( $html, '<!' ) || preg_match( '/\[\s*\/?[\w-]+[^\]]*\]/u', $html ) ||
			'' === trim( html_entity_decode( wp_strip_all_tags( $html ) ) ) ) {
			return '';
		}

		$allowed = array_fill_keys( explode( ' ', 'p h1 h2 h3 h4 h5 h6 ul ol li table thead tbody tfoot tr th td caption figure figcaption strong em b i s sub sup br a img' ), array() );
		$allowed['a'] = array( 'href' => true, 'title' => true, 'rel' => true );
		$allowed['img'] = array_fill_keys( array( 'src', 'alt', 'width', 'height' ), true );
		$allowed['ol'] = array( 'start' => true, 'reversed' => true, 'type' => true );
		$allowed['th'] = $allowed['td'] = array( 'rowspan' => true, 'colspan' => true, 'scope' => true );
		$tags = new \WP_HTML_Tag_Processor( $html );
		$stack = array();
		while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = strtolower( $tags->get_tag() );
			if ( ! isset( $allowed[ $tag ] ) ) {
				return '';
			}
			if ( $tags->is_tag_closer() ) {
				if ( array_pop( $stack ) !== $tag ) {
					return '';
				}
				continue;
			}
			if ( ! in_array( $tag, array( 'br', 'img' ), true ) ) {
				$stack[] = $tag;
			}
			// Remove theme classes so site styles cannot hide clauses.
			$tags->remove_attribute( 'class' );
			foreach ( $tags->get_attribute_names_with_prefix( '' ) ?? array() as $attr ) {
				if ( 'class' !== $attr && ! isset( $allowed[ $tag ][ $attr ] ) ) {
					return '';
				}
			}
			if ( 'a' === $tag && '' === self::url( $tags->get_attribute( 'href' ) ) ) {
				return '';
			}
			if ( 'img' === $tag ) {
				$src = self::url( $tags->get_attribute( 'src' ) );
				if ( ! str_starts_with( $src, trailingslashit( home_url( '/', 'https' ) ) ) ||
					! preg_match( '/\.(png|jpe?g|gif|webp|avif)\z/i', $src ) || ! wp_attachment_is_image( attachment_url_to_postid( $src ) ) ) {
					return '';
				}
			}
		}
		if ( $stack || $tags->paused_at_incomplete_token() ) {
			return '';
		}
		return wp_kses( $tags->get_updated_html(), $allowed, array( 'https' ) );
	}
}
