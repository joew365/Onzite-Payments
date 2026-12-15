<?php
namespace Onzite\Payments\Checkout;

final class Texts {
	public const OPTION = 'onz_payments_checkout_texts';
	private const BUNDLED = array(
		'en' => array(
			'paid'                => 'Payment received.',
			'still_pending'       => 'The payment status does not refresh automatically.',
			'pending_help'        => 'Do not pay again, even if you cancelled, closed the payment page or ran out of time. Check again in a few minutes. If the status has not changed, contact us using the details on your invoice or booking confirmation.',
			'check_again'         => 'Check again',
			'unpaid'              => 'This payment attempt was closed without payment.',
			'retry'               => 'Try again',
			'abort'               => 'Abort',
			'aborted'             => 'Checkout ended. Your invoice is still unpaid.',
			'home'                => 'Return to the site',
			'title'               => 'Payment',
			'receipt'             => 'Payment receipt',
			'order'               => 'Order number',
			'received'            => 'Amount paid',
			'verified'            => 'Verified at (UTC)',
			'authorization'       => 'Authorization code',
			'reference'           => 'Reference',
			'description'         => 'Description',
			'valid_until'         => 'Valid until',
			'amount'              => 'Amount due',
			'email'               => 'Email address',
			'email_placeholder'   => 'name@example.com',
			'comment'             => 'Comment',
			'comment_placeholder' => 'Add a message',
			'required'            => '(required)',
			'optional'            => '(optional)',
			'acknowledge'         => 'I accept the cancellation and refund policy.',
			'policy'              => 'Cancellation and refund policy',
			'terms'                => 'Terms and conditions',
			'general_info'         => 'General information',
			'company'              => 'About the company',
			'additional_info'      => 'Additional information',
			'print'                => 'Print / Save as PDF',
			'close'                => 'Close',
			'sandbox'              => 'SANDBOX · Test payments only',
			'licence'              => 'Licence',
			'tax_id'               => 'Tax ID / VAT',
			'website'              => 'Website',
			'cancellation_policy'  => 'Cancellation and refund policy',
			'acknowledge_redsys'   => '',
			'privacy'             => 'Privacy policy',
			'pay'                 => 'Pay {amount}',
			'opening'             => 'Opening secure payment…',
			'limited'             => 'Too many payments have been started. Please try again in ten minutes.',
			'continue'            => 'Continue to Redsys',
			'pending'             => 'We cannot yet confirm whether your payment went through.',
			'invalid'             => 'Check your email, comment and acknowledgement before continuing.',
			'invalid_fields'      => 'Check your email address and any comment you entered before continuing.',
			'unavailable'         => 'Online payment is currently unavailable.',
			'missing'             => 'Open the link from your invoice or sign in with the account used for your purchase.',
			'expired'             => 'This payment link has expired.',
			'revoked'             => 'This payment link has been closed.',
			'support'             => 'Contact the merchant for help with this payment.',
		),
		'sv' => array(
			'paid'                => 'Betalningen är mottagen.',
			'still_pending'       => 'Betalningsstatusen uppdateras inte automatiskt.',
			'pending_help'        => 'Betala inte igen, även om du avbröt betalningen, stängde betalsidan eller om tiden gick ut. Kontrollera igen om några minuter. Om statusen är oförändrad, kontakta oss via uppgifterna på fakturan eller i bokningsbekräftelsen.',
			'check_again'         => 'Kontrollera igen',
			'unpaid'              => 'Betalningsförsöket avslutades utan betalning.',
			'retry'               => 'Försök igen',
			'abort'               => 'Avbryt',
			'aborted'             => 'Betalningen avbröts. Din faktura är fortfarande obetald.',
			'home'                => 'Tillbaka till webbplatsen',
			'title'               => 'Betalning',
			'receipt'             => 'Betalningskvitto',
			'order'               => 'Ordernummer',
			'received'            => 'Betalt belopp',
			'verified'            => 'Verifierad (UTC)',
			'authorization'       => 'Auktorisationskod',
			'reference'           => 'Referens',
			'description'         => 'Beskrivning',
			'valid_until'         => 'Giltig till',
			'amount'              => 'Belopp att betala',
			'email'               => 'E-postadress',
			'email_placeholder'   => 'namn@exempel.se',
			'comment'             => 'Meddelande',
			'comment_placeholder' => 'Skriv ett meddelande',
			'required'            => '(obligatoriskt)',
			'optional'            => '(valfritt)',
			'acknowledge'         => 'Jag godkänner avboknings- och återbetalningsvillkoren.',
			'policy'              => 'Avboknings- och återbetalningsvillkor',
			'terms'                => 'Allmänna villkor',
			'general_info'         => 'Allmän information',
			'company'              => 'Om företaget',
			'additional_info'      => 'Ytterligare information',
			'print'                => 'Skriv ut / Spara som PDF',
			'close'                => 'Stäng',
			'sandbox'              => 'TESTMILJÖ · Endast testbetalningar',
			'licence'              => 'Licens',
			'tax_id'               => 'Skatte-ID / momsnummer',
			'website'              => 'Webbplats',
			'cancellation_policy'  => 'Avboknings- och återbetalningsvillkor',
			'acknowledge_redsys'   => '',
			'privacy'             => 'Integritetspolicy',
			'pay'                 => 'Betala {amount}',
			'opening'             => 'Öppnar säker betalning…',
			'limited'             => 'För många betalningar har påbörjats. Försök igen om tio minuter.',
			'continue'            => 'Fortsätt till Redsys',
			'pending'             => 'Vi kan ännu inte bekräfta om betalningen gick igenom.',
			'invalid'             => 'Kontrollera din e-postadress, ditt meddelande och godkännandet innan du fortsätter.',
			'invalid_fields'      => 'Kontrollera din e-postadress och eventuellt meddelande innan du fortsätter.',
			'unavailable'         => 'Det går för närvarande inte att betala online.',
			'missing'             => 'Öppna länken i fakturan eller logga in med kontot som användes för köpet.',
			'expired'             => 'Den här betalningslänken har gått ut.',
			'revoked'             => 'Den här betalningslänken har stängts.',
			'support'             => 'Kontakta företaget om du behöver hjälp med den här betalningen.',
		),
		'de' => array(
			'paid'                => 'Zahlung eingegangen.',
			'still_pending'       => 'Der Zahlungsstatus wird nicht automatisch aktualisiert.',
			'pending_help'        => 'Bitte zahlen Sie nicht erneut, auch wenn Sie abgebrochen haben, die Seite geschlossen wurde oder die Zeit abgelaufen ist. Prüfen Sie den Status in einigen Minuten erneut. Bleibt er unverändert, kontaktieren Sie uns über die Angaben auf Ihrer Rechnung oder Buchungsbestätigung.',
			'check_again'         => 'Erneut prüfen',
			'unpaid'              => 'Dieser Zahlungsversuch wurde ohne Zahlung beendet.',
			'retry'               => 'Erneut versuchen',
			'abort'               => 'Abbrechen',
			'aborted'             => 'Der Zahlungsvorgang wurde beendet. Ihre Rechnung ist weiterhin offen.',
			'home'                => 'Zurück zur Website',
			'title'               => 'Zahlung',
			'receipt'             => 'Zahlungsbeleg',
			'order'               => 'Bestellnummer',
			'received'            => 'Gezahlter Betrag',
			'verified'            => 'Bestätigt am (UTC)',
			'authorization'       => 'Autorisierungscode',
			'reference'           => 'Referenz',
			'description'         => 'Beschreibung',
			'valid_until'         => 'Gültig bis',
			'amount'              => 'Fälliger Betrag',
			'email'               => 'E-Mail-Adresse',
			'email_placeholder'   => 'name@beispiel.de',
			'comment'             => 'Nachricht',
			'comment_placeholder' => 'Nachricht hinzufügen',
			'required'            => '(erforderlich)',
			'optional'            => '(optional)',
			'acknowledge'         => 'Ich akzeptiere die Stornierungs- und Rückerstattungsbedingungen.',
			'policy'              => 'Stornierungs- und Rückerstattungsbedingungen',
			'terms'                => 'Allgemeine Geschäftsbedingungen',
			'general_info'         => 'Allgemeine Informationen',
			'company'              => 'Über das Unternehmen',
			'additional_info'      => 'Weitere Informationen',
			'print'                => 'Drucken / Als PDF speichern',
			'close'                => 'Schließen',
			'sandbox'              => 'TESTUMGEBUNG · Nur Testzahlungen',
			'licence'              => 'Lizenz',
			'tax_id'               => 'Steuernummer / USt-IdNr.',
			'website'              => 'Website',
			'cancellation_policy'  => 'Stornierungs- und Rückerstattungsbedingungen',
			'acknowledge_redsys'   => '',
			'privacy'             => 'Datenschutzerklärung',
			'pay'                 => '{amount} bezahlen',
			'opening'             => 'Sichere Zahlung wird geöffnet…',
			'limited'             => 'Es wurden zu viele Zahlungen gestartet. Bitte versuchen Sie es in zehn Minuten erneut.',
			'continue'            => 'Weiter zu Redsys',
			'pending'             => 'Wir können noch nicht bestätigen, ob Ihre Zahlung erfolgreich war.',
			'invalid'             => 'Prüfen Sie Ihre E-Mail-Adresse, Ihre Nachricht und die Bestätigung, bevor Sie fortfahren.',
			'invalid_fields'      => 'Prüfen Sie Ihre E-Mail-Adresse und gegebenenfalls Ihre Nachricht, bevor Sie fortfahren.',
			'unavailable'         => 'Online-Zahlungen sind derzeit nicht möglich.',
			'missing'             => 'Öffnen Sie den Link in Ihrer Rechnung oder melden Sie sich mit dem Konto an, das Sie für den Kauf verwendet haben.',
			'expired'             => 'Dieser Zahlungslink ist abgelaufen.',
			'revoked'             => 'Dieser Zahlungslink wurde geschlossen.',
			'support'             => 'Wenden Sie sich bei Fragen zu dieser Zahlung an das Unternehmen.',
		),
	);

	public static function overrides(): array {
		return (array) get_option( self::OPTION, array() );
	}

	public static function language( string $language ): string {
		return isset( self::BUNDLED[ $language ] ) || isset( self::overrides()[ $language ] ) ? $language : 'en';
	}

	public static function bundled( string $language = 'en' ): array {
		return self::BUNDLED[ $language ] ?? self::BUNDLED['en'];
	}

	public static function bundled_languages(): array {
		return array_keys( self::BUNDLED );
	}

	/** Values used when an editor clears an override, including custom-language inheritance. */
	public static function defaults( string $language ): array {
		return self::BUNDLED[ $language ] ?? self::for_language( 'en' );
	}

	public static function for_language( string $language ): array {
		return self::resolve( $language, self::overrides() );
	}

	/** Resolve one consistent snapshot, including unsaved edits in a translation preview. */
	public static function resolve( string $language, array $overrides ): array {
		$base = self::BUNDLED[ $language ] ?? self::resolve( 'en', $overrides );
		// Presets share the revision and option, but are never translatable copy.
		$text = array_replace( $base, array_intersect_key( $overrides[ $language ] ?? array(), $base ) );
		if ( ! isset( $overrides[ $language ]['cancellation_policy'] ) && isset( $overrides[ $language ]['policy'] ) ) {
			$text['cancellation_policy'] = $text['policy'];
		}
		return $text;
	}
}
