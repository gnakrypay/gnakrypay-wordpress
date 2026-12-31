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
			payer_name varchar(120) DEFAULT '',
			payer_email varchar(190) DEFAULT '',
			page_url varchar(500) DEFAULT '',
			months smallint(5) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			paid_at datetime NULL,
			expires_at datetime NULL,
			reminded tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY reference (reference),
			KEY status (status)
		) {$wpdb->get_charset_collate()};" );
	}

	public function pending( string $since, int $limit ): array {
		global $wpdb;

		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE status = 'pending' AND created_at >= %s ORDER BY id ASC LIMIT %d", $since, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	public function due_reminders( string $before, int $limit ): array {
		global $wpdb;

		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE kind = 'adhesion' AND status = 'paid' AND reminded = 0 AND payer_email <> '' AND expires_at IS NOT NULL AND expires_at <= %s ORDER BY id ASC LIMIT %d", $before, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB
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
		add_action( 'init', array( __CLASS__, 'maybe_upgrade_db' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( 'gnakrypay_wp_reconcile', array( __CLASS__, 'reconcile' ) );
		add_action( 'gnakrypay_wp_reminders', array( __CLASS__, 'send_reminders' ) );
		add_action( 'admin_post_gnakrypay_test', array( __CLASS__, 'test_connection' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );
		add_shortcode( 'gnakrypay_adhesion', array( __CLASS__, 'sc_membership' ) );
	}

	private const DB_VERSION = '2';

	/** Met la table à jour quand le plugin est mis à jour sans être réactivé. */
	public static function maybe_upgrade_db(): void {
		if ( get_option( 'gnakrypay_wp_db' ) !== self::DB_VERSION ) {
			Wpdb_Store::install();
			update_option( 'gnakrypay_wp_db', self::DB_VERSION );
		}
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( 'gnakrypay_wp_reconcile' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'gnakrypay_wp_reconcile' );
		}
		if ( ! wp_next_scheduled( 'gnakrypay_wp_reminders' ) ) {
			wp_schedule_event( time() + 600, 'daily', 'gnakrypay_wp_reminders' );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'gnakrypay_wp_reconcile' );
		wp_clear_scheduled_hook( 'gnakrypay_wp_reminders' );
	}

	/** Tâche planifiée : relit chez GnakryPay les paiements restés « en attente » (webhook manqué, retour jamais fait). */
	public static function reconcile(): void {
		$sdk = self::sdk();
		if ( null === $sdk ) {
			return;
		}
		$store = new Wpdb_Store();
		foreach ( $store->pending( gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ), 50 ) as $row ) {
			try {
				$p = $sdk->payments->findByReference( (string) $row['reference'] );
				if ( null !== $p && 'paid' === Core::apply( $store, $p ) ) {
					self::alert_owner( $row );
				}
			} catch ( GnakryPayException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
				// Réseau ou API indisponible : la prochaine exécution réessaiera.
			}
		}
	}

	/** Tâche quotidienne : rappelle aux adhérents que leur adhésion expire bientôt (une seule fois). */
	public static function send_reminders(): void {
		$store = new Wpdb_Store();
		foreach ( $store->due_reminders( gmdate( 'Y-m-d H:i:s', time() + 7 * DAY_IN_SECONDS ), 50 ) as $row ) {
			$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
			$date = wp_date( get_option( 'date_format' ), strtotime( $row['expires_at'] . ' UTC' ) );
			$msg  = sprintf( /* translators: 1: name, 2: date, 3: URL */ __( "Bonjour %1\$s,\n\nVotre adhésion expire le %2\$s. Pour la renouveler : %3\$s\n\nMerci.", 'gnakrypay-wordpress' ), '' !== $row['payer_name'] ? $row['payer_name'] : '', $date, '' !== $row['page_url'] ? $row['page_url'] : home_url( '/' ) );
			if ( wp_mail( $row['payer_email'], sprintf( /* translators: %s: site */ __( 'Votre adhésion à %s arrive à échéance', 'gnakrypay-wordpress' ), $site ), $msg ) ) {
				$store->update( (int) $row['id'], array( 'reminded' => 1 ) );
			}
		}
	}

	/** Prévient le propriétaire du site qu'un paiement vient d'être confirmé. */
	private static function alert_owner( array $row ): void {
		if ( '0' === ( self::opts()['alert'] ?? '1' ) ) {
			return;
		}
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		wp_mail(
			get_option( 'admin_email' ),
			sprintf( /* translators: 1: amount, 2: site */ __( 'Paiement reçu : %1$s GNF (%2$s)', 'gnakrypay-wordpress' ), number_format_i18n( (int) $row['amount'] ), $site ),
			sprintf( "%s\n%s : %s\n%s : %s\n%s : %s", __( 'Un paiement GnakryPay vient d\'être confirmé.', 'gnakrypay-wordpress' ), __( 'Référence', 'gnakrypay-wordpress' ), $row['reference'], __( 'Montant', 'gnakrypay-wordpress' ), number_format_i18n( (int) $row['amount'] ) . ' GNF', __( 'Payeur', 'gnakrypay-wordpress' ), trim( ( $row['payer_name'] ?? '' ) . ' ' . ( $row['payer_email'] ?? '' ) ) ?: '—' )
		);
	}

	/** @return array<string, string> */
	private static function opts(): array {
		$o = get_option( self::OPT, array() );

		return is_array( $o ) ? $o : array();
	}

	private static function key( string $name, string $const ): string {
		return defined( $const ) ? trim( (string) constant( $const ) ) : trim( (string) ( self::opts()[ $name ] ?? '' ) );
	}

	/** Durée de validité du lien de paiement, en minutes (5 à 1440, défaut 60). */
	public static function link_expiry(): int {
		$n = (int) ( self::opts()['link_expiry'] ?? 60 );

		return ( $n >= 5 && $n <= 1440 ) ? $n : 60;
	}

	/** Accès au SDK configuré pour les extensions du plugin (EDD). */
	public static function sdk_instance(): ?GnakryPay {
		return self::sdk();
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
			'alert'          => empty( $in['alert'] ) ? '0' : '1',
			'link_expiry'    => (string) max( 5, min( 1440, (int) ( $in['link_expiry'] ?? 60 ) ) ),
		);
	}

	public static function page_settings(): void {
		$o = self::opts();
		echo '<div class="wrap"><h1>GnakryPay</h1><form method="post" action="options.php">';
		settings_fields( 'gnakrypay_wp' );
		echo '<table class="form-table">';
		printf( '<tr><th>%s</th><td><input type="password" name="%s[secret_key]" value="%s" class="regular-text" autocomplete="off"></td></tr>', esc_html__( 'Clé secrète (sk_test_… / sk_live_…)', 'gnakrypay-wordpress' ), esc_attr( self::OPT ), esc_attr( $o['secret_key'] ?? '' ) );
		printf( '<tr><th>%s</th><td><input type="password" name="%s[webhook_secret]" value="%s" class="regular-text" autocomplete="off"><p class="description">%s <code>%s</code></p></td></tr>', esc_html__( 'Secret webhook', 'gnakrypay-wordpress' ), esc_attr( self::OPT ), esc_attr( $o['webhook_secret'] ?? '' ), esc_html__( 'Adresse à déclarer :', 'gnakrypay-wordpress' ), esc_html( rest_url( 'gnakrypay-wp/v1/webhook' ) ) );
		printf( '<tr><th>%s</th><td><label><input type="checkbox" name="%s[alert]" value="1" %s> %s</label></td></tr>', esc_html__( 'Alerte', 'gnakrypay-wordpress' ), esc_attr( self::OPT ), checked( '0' !== ( $o['alert'] ?? '1' ), true, false ), esc_html__( 'M\'envoyer un e-mail à chaque paiement confirmé', 'gnakrypay-wordpress' ) );
		printf( '<tr><th>%s</th><td><input type="number" min="5" max="1440" name="%s[link_expiry]" value="%s" class="small-text"> <span class="description">%s</span></td></tr>', esc_html__( 'Durée du lien (minutes)', 'gnakrypay-wordpress' ), esc_attr( self::OPT ), esc_attr( (string) self::link_expiry() ), esc_html__( 'Temps laissé au client pour payer.', 'gnakrypay-wordpress' ) );
		echo '</table>';
		submit_button();
		$key = self::key( 'secret_key', 'GNAKRYPAY_SECRET_KEY' );
		if ( '' !== $key ) {
			echo '<p><strong>' . esc_html( 0 === strpos( $key, 'sk_test_' ) ? __( 'Mode test (bac à sable) : aucun vrai argent ne circule.', 'gnakrypay-wordpress' ) : __( 'Mode réel (live).', 'gnakrypay-wordpress' ) ) . '</strong> <a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=gnakrypay_test' ), 'gnakrypay_test' ) ) . '">' . esc_html__( 'Tester la connexion', 'gnakrypay-wordpress' ) . '</a></p>';
		}
		echo '<p>' . esc_html__( 'Shortcodes : [gnakrypay amount="10000" label="Payer"], [gnakrypay_don amounts="5000,10000,25000"] et [gnakrypay_adhesion amount="50000" months="12"]', 'gnakrypay-wordpress' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Le site doit être en HTTPS et son domaine déclaré dans votre compte GnakryPay : sinon l\'adresse de retour est refusée.', 'gnakrypay-wordpress' ) . '</p></form></div>';
	}

	public static function test_connection(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'gnakrypay_test' ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		$sdk = self::sdk();
		if ( null === $sdk ) {
			$res = array( 'error', __( 'Clé secrète absente ou trop courte.', 'gnakrypay-wordpress' ) );
		} else {
			try {
				$sdk->payments->all( array( 'limit' => 1 ) );
				$res = array( 'success', __( 'Connexion à GnakryPay réussie : la clé est valide.', 'gnakrypay-wordpress' ) );
			} catch ( GnakryPayException $e ) {
				$res = array( 'error', sprintf( /* translators: %s: reason */ __( 'Connexion impossible : %s', 'gnakrypay-wordpress' ), $e->getMessage() ) );
			}
		}
		set_transient( 'gnakrypay_wp_test_' . get_current_user_id(), $res, 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=gnakrypay-settings' ) );
		exit;
	}

	public static function admin_notices(): void {
		$res = get_transient( 'gnakrypay_wp_test_' . get_current_user_id() );
		if ( is_array( $res ) ) {
			delete_transient( 'gnakrypay_wp_test_' . get_current_user_id() );
			printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $res[0] ), esc_html( $res[1] ) );
		}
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

	/** @param array<string, string>|string $atts */
	public static function sc_membership( $atts ): string {
		$a      = shortcode_atts( array( 'amount' => '', 'months' => '12', 'label' => __( 'Adhérer', 'gnakrypay-wordpress' ), 'description' => __( 'Adhésion', 'gnakrypay-wordpress' ) ), (array) $atts, 'gnakrypay_adhesion' );
		$amount = Core::parse_amount( $a['amount'] );
		if ( 0 === $amount ) {
			return current_user_can( 'edit_posts' ) ? '<em>[gnakrypay_adhesion] : montant invalide (minimum 1 000 GNF).</em>' : '';
		}

		return self::form( 'adhesion', $amount, null, $a['label'], $a['description'], Core::parse_months( $a['months'] ) );
	}

	/** @param int[]|null $choices */
	private static function form( string $kind, int $amount, ?array $choices, string $label, string $description, int $months = 0 ): string {
		ob_start();
		echo '<form class="gnakrypay-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'gnakrypay_pay', '_gnk' );
		echo '<input type="hidden" name="action" value="gnakrypay_pay"><input type="hidden" name="kind" value="' . esc_attr( $kind ) . '">';
		echo '<input type="hidden" name="back" value="' . esc_url( get_permalink() ?: home_url( '/' ) ) . '">';
		echo '<input type="hidden" name="description" value="' . esc_attr( $description ) . '">';
		if ( null === $choices ) {
			// Montant porté par le serveur : signé pour ne pas être modifiable côté navigateur.
			echo '<input type="hidden" name="amount" value="' . esc_attr( (string) $amount ) . '"><input type="hidden" name="sig" value="' . esc_attr( self::sign( $amount, $months ) ) . '">';
			if ( 'adhesion' === $kind ) {
				echo '<input type="hidden" name="months" value="' . esc_attr( (string) $months ) . '">';
				echo '<p><label>' . esc_html__( 'Nom', 'gnakrypay-wordpress' ) . ' <input type="text" name="payer_name" required maxlength="120"></label></p>';
				echo '<p><label>' . esc_html__( 'E-mail', 'gnakrypay-wordpress' ) . ' <input type="email" name="payer_email" required maxlength="190"></label></p>';
			}
		} else {
			echo '<select name="amount" aria-label="' . esc_attr__( 'Montant', 'gnakrypay-wordpress' ) . '">';
			foreach ( $choices as $c ) {
				echo '<option value="' . esc_attr( (string) $c ) . '">' . esc_html( number_format_i18n( $c ) ) . ' GNF</option>';
			}
			echo '</select> <input type="text" name="custom" inputmode="numeric" placeholder="' . esc_attr__( 'Autre montant', 'gnakrypay-wordpress' ) . '">';
			echo '<p><label>' . esc_html__( 'Nom (facultatif)', 'gnakrypay-wordpress' ) . ' <input type="text" name="payer_name" maxlength="120"></label></p>';
			echo '<p><label>' . esc_html__( 'E-mail (facultatif)', 'gnakrypay-wordpress' ) . ' <input type="email" name="payer_email" maxlength="190"></label></p>';
		}
		echo '<button type="submit" class="gnakrypay-button">' . esc_html( $label ) . '</button></form>';

		return (string) ob_get_clean();
	}

	private static function sign( int $amount, int $months = 0 ): string {
		return hash_hmac( 'sha256', $amount . ':' . $months, wp_salt( 'auth' ) );
	}

	// ----- Création du paiement -----
	public static function handle_form(): void {
		if ( ! isset( $_POST['_gnk'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_gnk'] ) ), 'gnakrypay_pay' ) ) {
			wp_die( esc_html__( 'Session expirée, rechargez la page.', 'gnakrypay-wordpress' ), '', array( 'response' => 403 ) );
		}
		$posted = (string) ( $_POST['kind'] ?? '' );
		$kind   = in_array( $posted, array( 'don', 'adhesion' ), true ) ? $posted : 'button';
		$months = 'adhesion' === $kind ? Core::parse_months( wp_unslash( $_POST['months'] ?? '' ) ) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$amount = Core::parse_amount( wp_unslash( $_POST['amount'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( 'don' === $kind && ! empty( $_POST['custom'] ) ) {
			$amount = Core::parse_amount( wp_unslash( $_POST['custom'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		} elseif ( 'don' !== $kind ) {
			// Le montant (et la durée) d'un bouton ou d'une adhésion doivent correspondre à la signature émise par le serveur.
			$sig = sanitize_text_field( wp_unslash( $_POST['sig'] ?? '' ) );
			if ( ! hash_equals( self::sign( $amount, $months ), $sig ) ) {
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
		$name  = mb_substr( sanitize_text_field( wp_unslash( $_POST['payer_name'] ?? '' ) ), 0, 120 );
		$email = Core::clean_email( sanitize_email( wp_unslash( $_POST['payer_email'] ?? '' ) ) );
		if ( 'adhesion' === $kind && ( '' === $name || '' === $email ) ) {
			wp_safe_redirect( add_query_arg( 'gnakrypay', 'identity', $back ) );
			exit;
		}
		$store = new Wpdb_Store();
		$ref   = Core::reference( $kind );
		$id    = $store->insert( array( 'reference' => $ref, 'kind' => $kind, 'amount' => $amount, 'currency' => 'GNF', 'status' => 'pending', 'payer_name' => $name, 'payer_email' => $email, 'page_url' => mb_substr( $back, 0, 500 ), 'months' => $months, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		try {
			$checkout = $sdk->payments->createCheckout( array(
				'amount'      => $amount,
				'currency'    => 'GNF',
				'reference'   => $ref,
				'return_url'  => add_query_arg( 'gnakrypay_ref', $ref, $back ),
				'cancel_url'  => $back,
				'description' => mb_substr( sanitize_text_field( wp_unslash( $_POST['description'] ?? '' ) ), 0, 200 ),
				'expires_in_minutes' => self::link_expiry(),
			) );
		} catch ( GnakryPayException $e ) {
			// La ligne locale ne doit pas rester « en attente » : aucun paiement n'existe chez GnakryPay.
			$store->update( $id, array( 'status' => 'failed' ) );
			// Le motif réel n'est montré qu'à l'administrateur (jamais au payeur).
			set_transient( 'gnakrypay_wp_last_error', $e->getMessage(), HOUR_IN_SECONDS );
			wp_safe_redirect( add_query_arg( 'gnakrypay', 'error', $back ) );
			exit;
		}
		// L'adresse de paiement vient de l'API GnakryPay : redirection externe volontaire.
		wp_redirect( $checkout->url ); // phpcs:ignore WordPress.Security.SafeRedirect
		exit;
	}

	/** Message affiché au payeur après un refus (montant, configuration, erreur). */
	public static function notice_for( string $code, bool $is_admin, string $detail ): string {
		switch ( $code ) {
			case 'amount':
				return __( 'Montant invalide. Merci de réessayer.', 'gnakrypay-wordpress' );
			case 'identity':
				return __( 'Merci d\'indiquer votre nom et une adresse e-mail valide.', 'gnakrypay-wordpress' );
			case 'config':
				return $is_admin ? __( 'GnakryPay n\'est pas configuré : renseignez la clé secrète dans GnakryPay › Réglages.', 'gnakrypay-wordpress' ) : __( 'Le paiement est momentanément indisponible. Merci de réessayer plus tard.', 'gnakrypay-wordpress' );
			case 'error':
				$msg = __( 'Le paiement n\'a pas pu être lancé. Merci de réessayer dans un instant.', 'gnakrypay-wordpress' );

				return ( $is_admin && '' !== $detail ) ? $msg . ' (' . $detail . ')' : $msg;
		}

		return '';
	}

	private static function show_notice( string $text ): void {
		if ( '' === $text ) {
			return;
		}
		add_filter( 'the_content', static function ( $c ) use ( $text ) {
			return '<p class="gnakrypay-notice gnakrypay-notice--error" role="alert">' . esc_html( $text ) . '</p>' . $c;
		} );
	}

	/** Retour du payeur : relit le statut chez GnakryPay (jamais l'URL) et affiche un message. */
	public static function return_page(): void {
		if ( ! empty( $_GET['gnakrypay'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$admin = current_user_can( 'manage_options' );
			self::show_notice( self::notice_for( sanitize_key( wp_unslash( $_GET['gnakrypay'] ) ), $admin, $admin ? (string) get_transient( 'gnakrypay_wp_last_error' ) : '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		}
		if ( empty( $_GET['gnakrypay_ref'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$ref = sanitize_text_field( wp_unslash( $_GET['gnakrypay_ref'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$sdk = self::sdk();
		if ( null !== $sdk ) {
			try {
				$p = $sdk->payments->findByReference( $ref );
				if ( null !== $p ) {
					$store = new Wpdb_Store();
					$row   = $store->find_by_reference( $ref );
					if ( 'paid' === Core::apply( $store, $p ) && null !== $row ) {
						self::alert_owner( $row );
					}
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
				$store = new Wpdb_Store();
				$paid  = $sdk->payments->retrieve( $payment->id );
				if ( class_exists( __NAMESPACE__ . '\\Edd' ) && 0 === strpos( (string) $paid->reference, Edd::REF_PREFIX ) ) {
					Edd::apply( $paid );

					return new \WP_REST_Response( array( 'status' => 'ok' ), 200 );
				}
				$row   = $store->find_by_reference( (string) $paid->reference );
				if ( 'paid' === Core::apply( $store, $paid ) && null !== $row ) {
					self::alert_owner( $row );
				}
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
		echo '<table class="widefat striped"><thead><tr><th>Date</th><th>Référence</th><th>Type</th><th>Montant</th><th>Statut</th><th>Opérateur</th><th>Payeur</th><th>Expire</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			printf( '<tr><td>%s</td><td>%s</td><td>%s</td><td>%s GNF</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>', esc_html( $r['created_at'] ), esc_html( $r['reference'] ), esc_html( $r['kind'] ), esc_html( number_format_i18n( (int) $r['amount'] ) ), esc_html( $r['status'] ), esc_html( $r['operator'] ?: '—' ), esc_html( trim( $r['payer_name'] . ' ' . $r['payer_email'] ) ?: '—' ), esc_html( $r['expires_at'] ?: '—' ) );
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="8">' . esc_html__( 'Aucun paiement pour le moment.', 'gnakrypay-wordpress' ) . '</td></tr>';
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
