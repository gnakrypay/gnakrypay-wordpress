<?php
/**
 * Glue WordPress : réglages, table, shortcodes, formulaire, webhook, écran « Paiements ».
 *
 * @package GnakryPay_WP
 */

namespace GnakryPay_WP;

use Gnakry\GnakryPay\Exception\GnakryPayException;
use Gnakry\GnakryPay\GnakryPay;

defined( 'ABSPATH' ) || exit;

final class Wpdb_Store implements Store {
	public static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'gnakrypay_payments';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE {$t} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			reference varchar(40) NOT NULL,
			kind varchar(20) NOT NULL DEFAULT 'button',
			amount bigint(20) unsigned NOT NULL,
			currency varchar(3) NOT NULL DEFAULT 'GNF',
			status varchar(20) NOT NULL DEFAULT 'pending',
			operator varchar(30) DEFAULT '' ,
			payment_id varchar(64) DEFAULT '',
			payer_email varchar(190) DEFAULT '',
			created_at datetime NOT NULL,
			paid_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY reference (reference),
			KEY status (status)
		) {$wpdb->get_charset_collate()};" );
	}

	public function insert( array $row ): int {
		global $wpdb;
		$wpdb->insert( self::table(), $row );

		return (int) $wpdb->insert_id;
	}

	public function find_by_reference( string $reference ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE reference = %s', $reference ), ARRAY_A ); // phpcs:ignore WordPress.DB

		return $r ?: null;
	}

	public function update( int $id, array $fields ): void {
		global $wpdb;
		$wpdb->update( self::table(), $fields, array( 'id' => $id ) );
	}

	public function all( int $limit, int $offset ): array {
		global $wpdb;

		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' ORDER BY id DESC LIMIT %d OFFSET %d', $limit, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB
	}
}

final class Plugin {
	private const OPT = 'gnakrypay_wp_settings';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_shortcode( 'gnakrypay', array( __CLASS__, 'sc_button' ) );
		add_shortcode( 'gnakrypay_don', array( __CLASS__, 'sc_donation' ) );
		add_action( 'admin_post_nopriv_gnakrypay_pay', array( __CLASS__, 'handle_form' ) );
		add_action( 'admin_post_gnakrypay_pay', array( __CLASS__, 'handle_form' ) );
		add_action( 'admin_post_gnakrypay_csv', array( __CLASS__, 'export_csv' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'init', array( __CLASS__, 'register_block' ) );
		add_action( 'template_redirect', array( __CLASS__, 'return_page' ) );
	}

	/** @return array<string, string> */
	private static function opts(): array {
		$o = get_option( self::OPT, array() );

		return is_array( $o ) ? $o : array();
	}

	private static function key( string $name, string $const ): string {
		return defined( $const ) ? trim( (string) constant( $const ) ) : trim( (string) ( self::opts()[ $name ] ?? '' ) );
	}

	private static function sdk(): ?GnakryPay {
		$key = self::key( 'secret_key', 'GNAKRYPAY_SECRET_KEY' );
		if ( strlen( $key ) < 13 ) {
			return null;
		}
		$o = array( 'secret_key' => $key, 'app_info' => array( 'name' => 'wordpress', 'version' => GNAKRYPAY_WP_VERSION ) );
		$w = self::key( 'webhook_secret', 'GNAKRYPAY_WEBHOOK_SECRET' );
		if ( '' !== $w ) {
			$o['webhook_secret'] = $w;
		}

		return new GnakryPay( $o );
	}

	// ----- Réglages -----
	public static function menu(): void {
		add_menu_page( 'GnakryPay', 'GnakryPay', 'manage_options', 'gnakrypay', array( __CLASS__, 'page_payments' ), 'dashicons-money-alt', 58 );
		add_submenu_page( 'gnakrypay', __( 'Paiements', 'gnakrypay-wordpress' ), __( 'Paiements', 'gnakrypay-wordpress' ), 'manage_options', 'gnakrypay', array( __CLASS__, 'page_payments' ) );
		add_submenu_page( 'gnakrypay', __( 'Réglages', 'gnakrypay-wordpress' ), __( 'Réglages', 'gnakrypay-wordpress' ), 'manage_options', 'gnakrypay-settings', array( __CLASS__, 'page_settings' ) );
	}

	public static function register_settings(): void {
		register_setting( 'gnakrypay_wp', self::OPT, array( 'sanitize_callback' => array( __CLASS__, 'sanitize' ) ) );
	}

	/** @param mixed $in @return array<string, string> */
	public static function sanitize( $in ): array {
		$in = is_array( $in ) ? $in : array();

		return array(
			'secret_key'     => sanitize_text_field( $in['secret_key'] ?? '' ),
			'webhook_secret' => sanitize_text_field( $in['webhook_secret'] ?? '' ),
			'label'          => sanitize_text_field( $in['label'] ?? '' ),
		);
	}

	public static function page_settings(): void {
		$o = self::opts();
		echo '<div class="wrap"><h1>GnakryPay</h1><form method="post" action="options.php">';
		settings_fields( 'gnakrypay_wp' );
		echo '<table class="form-table">';
		printf( '<tr><th>%s</th><td><input type="password" name="%s[secret_key]" value="%s" class="regular-text" autocomplete="off"></td></tr>', esc_html__( 'Clé secrète (sk_test_… / sk_live_…)', 'gnakrypay-wordpress' ), esc_attr( self::OPT ), esc_attr( $o['secret_key'] ?? '' ) );
		printf( '<tr><th>%s</th><td><input type="password" name="%s[webhook_secret]" value="%s" class="regular-text" autocomplete="off"><p class="description">%s <code>%s</code></p></td></tr>', esc_html__( 'Secret webhook', 'gnakrypay-wordpress' ), esc_attr( self::OPT ), esc_attr( $o['webhook_secret'] ?? '' ), esc_html__( 'Adresse à déclarer :', 'gnakrypay-wordpress' ), esc_html( rest_url( 'gnakrypay-wp/v1/webhook' ) ) );
		echo '</table>';
		submit_button();
		echo '<p>' . esc_html__( 'Shortcodes : [gnakrypay amount="10000" label="Payer"] et [gnakrypay_don amounts="5000,10000,25000"]', 'gnakrypay-wordpress' ) . '</p></form></div>';
	}

	// ----- Shortcodes -----
	/** @param array<string, string>|string $atts */
	public static function sc_button( $atts ): string {
		$a      = shortcode_atts( array( 'amount' => '', 'label' => __( 'Payer', 'gnakrypay-wordpress' ), 'description' => '' ), (array) $atts, 'gnakrypay' );
		$amount = Core::parse_amount( $a['amount'] );
		if ( 0 === $amount ) {
			return current_user_can( 'edit_posts' ) ? '<em>[gnakrypay] : montant invalide (minimum 1 000 GNF).</em>' : '';
		}

		return self::form( 'button', $amount, null, $a['label'], $a['description'] );
	}

	/** @param array<string, string>|string $atts */
	public static function sc_donation( $atts ): string {
		$a       = shortcode_atts( array( 'amounts' => '5000,10000,25000', 'label' => __( 'Faire un don', 'gnakrypay-wordpress' ), 'description' => __( 'Don', 'gnakrypay-wordpress' ) ), (array) $atts, 'gnakrypay_don' );
		$amounts = Core::parse_amounts( $a['amounts'] );

		return self::form( 'don', 0, $amounts, $a['label'], $a['description'] );
	}

	/** @param int[]|null $choices */
	private static function form( string $kind, int $amount, ?array $choices, string $label, string $description ): string {
		ob_start();
		echo '<form class="gnakrypay-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'gnakrypay_pay', '_gnk' );
		echo '<input type="hidden" name="action" value="gnakrypay_pay"><input type="hidden" name="kind" value="' . esc_attr( $kind ) . '">';
		echo '<input type="hidden" name="back" value="' . esc_url( get_permalink() ?: home_url( '/' ) ) . '">';
		echo '<input type="hidden" name="description" value="' . esc_attr( $description ) . '">';
		if ( null === $choices ) {
			// Montant porté par le serveur : signé pour ne pas être modifiable côté navigateur.
			echo '<input type="hidden" name="amount" value="' . esc_attr( (string) $amount ) . '"><input type="hidden" name="sig" value="' . esc_attr( self::sign( $amount ) ) . '">';
		} else {
			echo '<select name="amount" aria-label="' . esc_attr__( 'Montant', 'gnakrypay-wordpress' ) . '">';
			foreach ( $choices as $c ) {
				echo '<option value="' . esc_attr( (string) $c ) . '">' . esc_html( number_format_i18n( $c ) ) . ' GNF</option>';
			}
			echo '</select> <input type="text" name="custom" inputmode="numeric" placeholder="' . esc_attr__( 'Autre montant', 'gnakrypay-wordpress' ) . '">';
			echo '<input type="hidden" name="sigs" value="' . esc_attr( implode( ',', array_map( array( __CLASS__, 'sign' ), $choices ) ) ) . '">';
		}
		echo '<button type="submit" class="gnakrypay-button">' . esc_html( $label ) . '</button></form>';

		return (string) ob_get_clean();
	}

	private static function sign( int $amount ): string {
		return hash_hmac( 'sha256', (string) $amount, wp_salt( 'auth' ) );
	}

	// ----- Création du paiement -----
	public static function handle_form(): void {
		if ( ! isset( $_POST['_gnk'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_gnk'] ) ), 'gnakrypay_pay' ) ) {
			wp_die( esc_html__( 'Session expirée, rechargez la page.', 'gnakrypay-wordpress' ), '', array( 'response' => 403 ) );
		}
		$kind   = 'don' === ( $_POST['kind'] ?? '' ) ? 'don' : 'button';
		$amount = Core::parse_amount( wp_unslash( $_POST['amount'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( 'don' === $kind && ! empty( $_POST['custom'] ) ) {
			$amount = Core::parse_amount( wp_unslash( $_POST['custom'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		} elseif ( 'button' === $kind ) {
			// Le montant d'un bouton doit correspondre à la signature émise par le serveur.
			$sig = sanitize_text_field( wp_unslash( $_POST['sig'] ?? '' ) );
			if ( ! hash_equals( self::sign( $amount ), $sig ) ) {
				$amount = 0;
			}
		}
		$back = esc_url_raw( wp_unslash( $_POST['back'] ?? home_url( '/' ) ) );
		$back = wp_validate_redirect( $back, home_url( '/' ) );
		if ( 0 === $amount ) {
			wp_safe_redirect( add_query_arg( 'gnakrypay', 'amount', $back ) );
			exit;
		}
		$sdk = self::sdk();
		if ( null === $sdk ) {
			wp_safe_redirect( add_query_arg( 'gnakrypay', 'config', $back ) );
			exit;
		}
		$store = new Wpdb_Store();
		$ref   = Core::reference( $kind );
		$store->insert( array( 'reference' => $ref, 'kind' => $kind, 'amount' => $amount, 'currency' => 'GNF', 'status' => 'pending', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		try {
			$checkout = $sdk->payments->createCheckout( array(
				'amount'      => $amount,
				'currency'    => 'GNF',
				'reference'   => $ref,
				'return_url'  => add_query_arg( 'gnakrypay_ref', $ref, $back ),
				'cancel_url'  => $back,
				'description' => mb_substr( sanitize_text_field( wp_unslash( $_POST['description'] ?? '' ) ), 0, 200 ),
			) );
		} catch ( GnakryPayException $e ) {
			wp_safe_redirect( add_query_arg( 'gnakrypay', 'error', $back ) );
			exit;
		}
		// L'adresse de paiement vient de l'API GnakryPay : redirection externe volontaire.
		wp_redirect( $checkout->url ); // phpcs:ignore WordPress.Security.SafeRedirect
		exit;
	}

	/** Retour du payeur : relit le statut chez GnakryPay (jamais l'URL) et affiche un message. */
	public static function return_page(): void {
		if ( empty( $_GET['gnakrypay_ref'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$ref = sanitize_text_field( wp_unslash( $_GET['gnakrypay_ref'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$sdk = self::sdk();
		if ( null !== $sdk ) {
			try {
				$p = $sdk->payments->findByReference( $ref );
				if ( null !== $p ) {
					Core::apply( new Wpdb_Store(), $p );
				}
			} catch ( GnakryPayException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
			}
		}
		$row = ( new Wpdb_Store() )->find_by_reference( $ref );
		$msg = 'paid' === ( $row['status'] ?? '' ) ? __( 'Merci, votre paiement est confirmé.', 'gnakrypay-wordpress' ) : __( 'Paiement en cours de confirmation. Vous pouvez actualiser la page.', 'gnakrypay-wordpress' );
		add_filter( 'the_content', static function ( $c ) use ( $msg ) {
			return '<p class="gnakrypay-notice" role="status">' . esc_html( $msg ) . '</p>' . $c;
		} );
	}

	// ----- Webhook -----
	public static function routes(): void {
		register_rest_route( 'gnakrypay-wp/v1', '/webhook', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'webhook' ), 'permission_callback' => '__return_true' ) );
	}

	public static function webhook( \WP_REST_Request $req ): \WP_REST_Response {
		$sdk = self::sdk();
		if ( null === $sdk ) {
			return new \WP_REST_Response( array( 'status' => 'error' ), 503 );
		}
		$headers = array();
		foreach ( $req->get_headers() as $k => $v ) {
			$headers[ strtolower( str_replace( '_', '-', $k ) ) ] = is_array( $v ) ? (string) reset( $v ) : (string) $v;
		}
		try {
			$event   = $sdk->webhooks->constructEvent( $req->get_body(), $headers );
			$payment = $event->payment();
			if ( null !== $payment ) {
				// Source de vérité : on relit le paiement avant de l'appliquer.
				Core::apply( new Wpdb_Store(), $sdk->payments->retrieve( $payment->id ) );
			}
		} catch ( \Gnakry\GnakryPay\Exception\InvalidConfigException $e ) {
			return new \WP_REST_Response( array( 'status' => 'error' ), 500 );
		} catch ( \Gnakry\GnakryPay\Exception\SignatureVerificationException $e ) {
			return new \WP_REST_Response( array( 'status' => 'error' ), 400 );
		} catch ( \Gnakry\GnakryPay\Exception\InvalidPayloadException $e ) {
			return new \WP_REST_Response( array( 'status' => 'error' ), 400 );
		} catch ( GnakryPayException $e ) {
			return new \WP_REST_Response( array( 'status' => 'error' ), 500 ); // GnakryPay rejouera
		}

		return new \WP_REST_Response( array( 'status' => 'ok' ), 200 );
	}

	// ----- Écran « Paiements » + CSV -----
	public static function page_payments(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$rows = ( new Wpdb_Store() )->all( 100, 0 );
		echo '<div class="wrap"><h1>' . esc_html__( 'Paiements', 'gnakrypay-wordpress' ) . '</h1>';
		echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=gnakrypay_csv' ), 'gnakrypay_csv' ) ) . '">' . esc_html__( 'Exporter en CSV', 'gnakrypay-wordpress' ) . '</a></p>';
		echo '<table class="widefat striped"><thead><tr><th>Date</th><th>Référence</th><th>Type</th><th>Montant</th><th>Statut</th><th>Opérateur</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			printf( '<tr><td>%s</td><td>%s</td><td>%s</td><td>%s GNF</td><td>%s</td><td>%s</td></tr>', esc_html( $r['created_at'] ), esc_html( $r['reference'] ), esc_html( $r['kind'] ), esc_html( number_format_i18n( (int) $r['amount'] ) ), esc_html( $r['status'] ), esc_html( $r['operator'] ?: '—' ) );
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="6">' . esc_html__( 'Aucun paiement pour le moment.', 'gnakrypay-wordpress' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	public static function export_csv(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'gnakrypay_csv' ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="gnakrypay-paiements-' . gmdate( 'Ymd' ) . '.csv"' );
		echo Core::csv( ( new Wpdb_Store() )->all( 10000, 0 ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	// ----- Bloc Gutenberg (rendu serveur, sans étape de build) -----
	public static function register_block(): void {
		register_block_type( GNAKRYPAY_WP_DIR . 'blocks/payer', array( 'render_callback' => array( __CLASS__, 'render_block' ) ) );
	}

	/** @param array<string, mixed> $attrs */
	public static function render_block( array $attrs ): string {
		return self::sc_button( array( 'amount' => (string) ( $attrs['amount'] ?? '' ), 'label' => (string) ( $attrs['label'] ?? '' ) ) );
	}
}
