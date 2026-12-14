<?php
namespace Onzite\Payments\Admin;

use Onzite\Payments\Checkout\Documents;
use Onzite\Payments\Checkout\Texts;
use Onzite\Payments\Requests\RequestService;

final class DocumentSettings {
	public static function register(): void {
		register_setting( Documents::OPTION, Documents::OPTION, array( 'type' => 'array' ) );
		add_filter( 'pre_update_option_' . Documents::OPTION, array( self::class, 'validate' ), 10, 2 );
	}

	private static function merchant(): array {
		return RequestService::config()['checkout_merchant'] ?? array();
	}

	public static function validate( mixed $input, mixed $previous ): mixed {
		$nonce = $_POST['_wpnonce'] ?? null;
		$language = $input['language'] ?? '';
		$sources = $input['sources'] ?? null;
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! current_user_can( 'manage_options' ) ||
			Documents::OPTION !== ( $_POST['option_page'] ?? '' ) || ! is_string( $nonce ) || ! wp_verify_nonce( $nonce, Documents::OPTION . '-options' ) ||
			! is_array( $input ) || 3 !== count( $input ) || ! is_string( $language ) || ! isset( GeneralSettings::languages()[ $language ] ) ||
			! in_array( $input['mode'] ?? null, Documents::MODES, true ) || ! is_array( $sources ) || count( Documents::KEYS ) !== count( $sources ) ) {
			return self::reject( $previous );
		}
		$next = is_array( $previous ) ? $previous : array();
		foreach ( array( 'processors', 'languages' ) as $group ) {
			if ( ! is_array( $next[ $group ] ?? null ) ) {
				$next[ $group ] = array();
			}
		}
		$next['languages'][ $language ] = array();
		$next['processors']['redsys'] = $input['mode'];
		foreach ( Documents::KEYS as $key ) {
			$row = $sources[ $key ] ?? null;
			$source = $row['source'] ?? null;
			if ( ! is_array( $row ) || 2 !== count( $row ) || ! is_string( $source ) || ! is_string( $row['url'] ?? null ) ) {
				return self::reject( $previous );
			}
			$next['languages'][ $language ][ $key ] = array(
				'source' => $source, 'url' => 'external' === $source ? Documents::url( $row['url'] ) : '',
			);
		}
		$view = Documents::preview( $language, self::merchant(), $next );
		foreach ( $view['documents'] as $key => $doc ) {
			if ( 'default' !== $sources[ $key ]['source'] && '' === $doc['url'] ) {
				return self::reject( $previous );
			}
		}
		return $next;
	}

	private static function reject( mixed $previous ): mixed {
		add_settings_error( Documents::OPTION, 'invalid_documents', 'Nothing saved. Check Redsys acceptance, public static content and HTTPS links.' );
		return $previous;
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$languages = GeneralSettings::languages();
		$lang = $_GET['doc_language'] ?? '';
		$lang = is_string( $lang ) && isset( $languages[ $lang ] ) ? $lang : 'en';
		$option = (array) get_option( Documents::OPTION, array() );
		$view = Documents::resolve( $lang, self::merchant() );
		$groups = array();
		$types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $types['attachment'] );
		foreach ( get_posts( array( 'post_type' => array_keys( $types ), 'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC', 'has_password' => false ) ) as $post ) {
			if ( Documents::public_post( $post ) ) {
				$groups[ $types[ $post->post_type ]->labels->name ][ 'post:' . $post->ID ] = $post->post_title . ' (#' . $post->ID . ')';
			}
		}
		?>
		<div class="onz-editor">
			<h2>Legal &amp; Information</h2>
			<p>Save before switching languages. Each language has its own documents.</p>
			<?php foreach ( $languages as $code => $name ) : ?>
				<a class="button <?php echo $code === $lang ? 'button-primary' : ''; ?>" href="<?php echo esc_url( Settings::url( array( 'tab' => 'legal', 'doc_language' => $code ) ) ); ?>"><?php echo esc_html( $name ); ?></a>
			<?php endforeach; ?>
			<h3><?php echo esc_html( $languages[ $lang ] ); ?> documents</h3>
			<p>Choose public, password-free posts with static headings, paragraphs, lists, tables and local images, or enter external HTTPS links. Terms must cover payment, cancellation and refunds. Selecting optional documents makes them visible.</p>
			<?php if ( ! $view['valid'] ) : ?>
				<p class="notice notice-warning inline">Checkout is blocked for this language. Check required terms, missing selections and references in Translations.</p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
				<?php settings_fields( Documents::OPTION ); ?>
				<input type="hidden" name="onz_payments_documents[language]" value="<?php echo esc_attr( $lang ); ?>">
				<table class="form-table">
					<?php foreach ( $view['documents'] as $key => $doc ) :
						$row = $option['languages'][ $lang ][ $key ] ?? array();
						$source = is_string( $row['source'] ?? null ) ? $row['source'] : 'default';
						$prefix = Documents::OPTION . '[sources][' . $key . ']';
						$default = match ( $key ) {
							'terms' => 'Existing policy URL',
							'cancellation_policy' => 'Same as terms',
							'privacy' => 'Existing privacy URL or WordPress privacy page',
							default => 'Not displayed',
						};
						$label = Texts::bundled()[ $key ];
						?>
						<tr><th scope="row"><label for="onz-doc-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th><td>
							<select class="regular-text" id="onz-doc-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $prefix ); ?>[source]">
								<?php if ( 'default' !== $source && 'external' !== $source && '' === $doc['url'] ) : ?>
									<option selected disabled>Unavailable selection — choose again</option>
								<?php endif; ?>
								<option value="default" <?php selected( $source, 'default' ); ?>><?php echo esc_html( $default ); ?></option>
								<option value="external" <?php selected( $source, 'external' ); ?>>External HTTPS link</option>
								<?php foreach ( $groups as $type => $choices ) : ?>
									<optgroup label="<?php echo esc_attr( $type ); ?>">
										<?php foreach ( $choices as $id => $title ) : ?>
											<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $source, $id ); ?>><?php echo esc_html( $title ); ?></option>
										<?php endforeach; ?>
									</optgroup>
								<?php endforeach; ?>
							</select>
							<p><input class="regular-text" type="url" aria-label="<?php echo esc_attr( $label . ' external URL' ); ?>" placeholder="https://" name="<?php echo esc_attr( $prefix ); ?>[url]" value="<?php echo esc_attr( Documents::url( $row['url'] ?? '' ) ); ?>"></p>
							<?php if ( '' !== $doc['url'] ) : ?>
								<a href="<?php echo esc_url( $doc['url'] ); ?>" target="_blank" rel="noopener noreferrer">Preview current document</a>
							<?php endif; ?>
							<?php if ( str_starts_with( $source, 'post:' ) && ( $edit = get_edit_post_link( (int) substr( $source, 5 ), 'raw' ) ) ) : ?>
								<a href="<?php echo esc_url( $edit ); ?>">Edit document</a>
							<?php endif; ?>
						</td></tr>
					<?php endforeach; ?>
				</table>
				<h3>Redsys acceptance</h3>
				<label>Checkbox for all languages
					<select name="onz_payments_documents[mode]">
						<?php foreach ( Documents::MODES as $mode ) : ?>
							<option value="<?php echo esc_attr( $mode ); ?>" <?php selected( $mode, $view['mode'] ); ?>><?php echo esc_html( ucfirst( $mode ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<p>Required blocks payment until checked. Optional allows either response. Hidden removes the checkbox. Document links remain available in all modes.</p>
				<p>Redsys preview · <?php
					foreach ( preg_split( '/(\{[a-z_]+\})/', $view['text'], -1, PREG_SPLIT_DELIM_CAPTURE ) as $part ) {
						$link = str_starts_with( $part, '{' ) ? ( $view['documents'][ trim( $part, '{}' ) ] ?? null ) : null;
						if ( ! empty( $link['url'] ) ) {
							printf( '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', esc_url( $link['url'] ), esc_html( $link['label'] ) );
						} else {
							echo esc_html( $part );
						}
					}
				?> <a href="<?php echo esc_url( Settings::url( array( 'language' => $lang ) ) ); ?>">Edit in Translations</a></p>
				<?php submit_button( 'Save legal settings' ); ?>
			</form>
		</div>
		<?php
	}

	public static function editor( string $language, string $key ): void {
		$file = dirname( __DIR__, 2 ) . '/onzite-payments.php';
		wp_enqueue_script( 'onz-document-editor', plugins_url( 'assets/document-editor.js', $file ), array(), (string) filemtime( dirname( $file ) . '/assets/document-editor.js' ), true );
		$view = Documents::resolve( $language, self::merchant() );
		?>
		<div data-ack-editor="<?php echo esc_attr( $key ); ?>" data-missing="<?php echo empty( $view['documents']['terms']['url'] ) ? 'terms' : ''; ?>">
			<?php foreach ( $view['documents'] as $name => $doc ) : ?>
				<button type="button" class="button button-small" data-token="{<?php echo esc_attr( $name ); ?>}" data-url="<?php echo esc_url( $doc['url'] ); ?>">{<?php echo esc_html( $name ); ?>}</button>
			<?php endforeach; ?>
			<p>Preview <span aria-live="polite" data-preview></span></p>
			<p role="status" data-warning></p>
		</div>
		<?php
	}
}
