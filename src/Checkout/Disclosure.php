<?php
namespace Onzite\Payments\Checkout;

/** The checkout, its signed form and the stored evidence share one link map. */
final class Disclosure {
	public static function evidence( array $resolved, string $language, string $base, ?array $strings = null ): array {
		$mode = in_array( $resolved['mode'], Documents::MODES, true ) ? $resolved['mode'] : 'required';
		$template = 'hidden' === $mode ? '' : $resolved['text'] . ' ' . ( $strings ?? Texts::for_language( $language ) )[ $mode ];
		$links = array();
		$labels = array();
		foreach ( Documents::KEYS as $key ) {
			$doc = $resolved['documents'][ $key ] ?? null;
			if ( ! $doc || ! $doc['visible'] ) {
				continue;
			}
			$local = '' !== $doc['html'];
			$url = $local ? add_query_arg( array(
				'onz_document' => $key, 'onz_language' => $language, 'onz_digest' => $doc['digest'],
			), $base ) : $doc['url'];
			$url = Documents::url( $url );
			if ( '' === $url ) {
				continue;
			}
			$links[ $key ] = array(
				'label' => $doc['label'], 'url' => $url, 'digest' => $doc['digest'], 'local' => $local,
			);
			$labels[ '{' . $key . '}' ] = $doc['label'];
		}
		return array(
			'processor' => 'redsys', 'language' => $language, 'mode' => $mode,
			'template' => $template, 'text' => strtr( $template, $labels ), 'documents' => $links,
			'policy_url' => $links['terms']['url'] ?? '', 'privacy_url' => $links['privacy']['url'] ?? '',
		);
	}

	public static function render( array $ack, string $ids, bool $checked, array $text ): void {
		$links = array();
		$dialog = false;
		foreach ( $ack['documents'] as $key => $doc ) {
			$dialog = $dialog || $doc['local'];
			$links[ '{' . $key . '}' ] = sprintf(
				'<a target="_blank" rel="noopener noreferrer" href="%s"%s>%s</a>',
				esc_url( $doc['url'], array( 'https' ) ),
				$doc['local'] ? ' aria-haspopup="dialog" data-onz-document="' . esc_attr( $ids . '-document' ) . '"' : '',
				esc_html( $doc['label'] )
			);
		}
		?>
		<div class="onz-payments-terms">
			<?php if ( 'hidden' !== $ack['mode'] ) : ?>
				<div class="onz-payments-ack">
					<label>
						<input type="checkbox" name="ack" value="1" autocomplete="off" aria-labelledby="<?php echo esc_attr( $ids . '-wording' ); ?>"
							<?php echo 'required' === $ack['mode'] ? 'required' : ''; ?> <?php checked( $checked ); ?>>
					</label>
					<span id="<?php echo esc_attr( $ids . '-wording' ); ?>"><?php
						// Only the links built above introduce markup. Keep links outside a checkbox label.
						echo strtr( esc_html( $ack['template'] ), $links );
					?></span>
				</div>
			<?php endif; ?>
			<?php foreach ( $links as $token => $link ) : ?>
				<?php if ( ! str_contains( $ack['template'], $token ) ) : ?>
					<?php echo $link; ?>
				<?php endif; ?>
			<?php endforeach; ?>
			<?php if ( $dialog ) : ?>
				<dialog class="onz-payments-document" id="<?php echo esc_attr( $ids . '-document' ); ?>">
					<button type="button" autofocus><?php echo esc_html( $text['close'] ); ?></button>
					<iframe title="" referrerpolicy="no-referrer"></iframe>
				</dialog>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Serve only the selected public fragment, without the theme or checkout context. */
	public static function standalone( array $query, array $resolved, string $language, string $nonce ): ?string {
		$key = $query['onz_document'] ?? null;
		if ( ! in_array( $key, Documents::KEYS, true ) || ( $query['onz_language'] ?? null ) !== $language ) {
			return null;
		}
		$doc = $resolved['documents'][ $key ] ?? null;
		if ( empty( $doc['visible'] ) || '' === $doc['html'] || ( $query['onz_digest'] ?? null ) !== $doc['digest'] ) {
			return null;
		}
		$text = Texts::for_language( $language );
		// Static fragments have already been sanitized by Documents. Keep links safe without scripting.
		$fragment = new \WP_HTML_Tag_Processor( $doc['html'] );
		while ( $fragment->next_tag( 'a' ) ) {
			$fragment->set_attribute( 'target', '_blank' );
			$fragment->set_attribute( 'rel', 'noopener noreferrer' );
		}
		ob_start();
		?>
		<!doctype html>
		<html lang="<?php echo esc_attr( $language ); ?>"><head><meta charset="utf-8">
		<meta name="viewport" content="width=device-width, initial-scale=1">
		<title><?php echo esc_html( $doc['label'] ); ?></title>
		<style nonce="<?php echo esc_attr( $nonce ); ?>">
			body { max-width: 46rem; margin: auto; padding: 1rem; font: 1rem/1.6 system-ui, sans-serif; color: #172433; overflow-wrap: anywhere }
			h1,h2,h3 { line-height: 1.2; break-after: avoid }
			figure { margin: 1em 0 }
			img,table { max-width: 100%; height: auto }
			table { border-collapse: collapse; width: 100%; table-layout: fixed }
			th,td { border: 1px solid #939da6; padding: .3em }
			button { font: inherit; padding: .5em 1em; cursor: pointer; border: 1px solid #00573f; color: #00573f; background: white; border-radius: .375rem }
			@media print { button { display: none } body { padding: 0; font-size: 11pt } img { max-height: 75vh } }
		</style></head><body>
		<button type="button" hidden><?php echo esc_html( $text['print'] ); ?></button>
		<h1><?php echo esc_html( $doc['label'] ); ?></h1>
		<?php echo $fragment->get_updated_html(); ?>
		<script nonce="<?php echo esc_attr( $nonce ); ?>">
			const printButton = document.querySelector('button');
			printButton.hidden = false;
			printButton.addEventListener('click', () => window.print());
		</script></body></html>
		<?php
		return ob_get_clean();
	}
}
