<?php
/**
 * Passerelle Easy Digital Downloads 3.x : GnakryPay comme moyen de paiement.
 * Une vente passe à « Terminée » (et le fichier devient téléchargeable) uniquement après confirmation
 * relue chez GnakryPay, jamais sur la foi de l'adresse de retour.
 *
 * @package GnakryPay_WP
 */

namespace GnakryPay_WP;

use Gnakry\GnakryPay\Exception\GnakryPayException;
use Gnakry\GnakryPay\GnakryPay;
use Gnakry\GnakryPay\Model\Payment;

defined( 'ABSPATH' ) || exit;

final class Edd {
	public const GATEWAY   = 'gnakrypay';
	public const META_REF  = '_gnakrypay_reference';
	public const REF_PREFIX = 'EDD-';

	public static function init(): void {
		if ( ! function_exists( 'edd_get_option' ) ) {
			return;
		}
		add_filter( 'edd_payment_gateways', array( __CLASS__, 'register' ) );
		add_filter( 'edd_settings_sections_gateways', array( __CLASS__, 'section' ) );
		add_filter( 'edd_settings_gateways', array( __CLASS__, 'settings' ) );
		add_filter( 'edd_currencies', array( __CLASS__, 'currencies' ) );
		add_filter( 'edd_currency_decimal_count', array( __CLASS__, 'decimals' ), 10, 2 );
		add_filter( 'edd_enabled_payment_gateways', array( __CLASS__, 'only_in_gnf' ) );
		add_action( 'edd_gateway_' . self::GATEWAY, array( __CLASS__, 'process' ) );
		add_action( 'edd_' . self::GATEWAY . '_cc_form', '__return_false' );
		add_action( 'template_redirect', array( __CLASS__, 'on_success_page' ) );
		add_action( 'gnakrypay_wp_reconcile', array( __CLASS__, 'reconcile' ) );
	}

	/** @param array<string, array<string, string>> $gateways @return array<string, array<string, string>> */
	public static function register( array $gateways ): array {
		$label                     = (string) edd_get_option( 'gnakrypay_label', '' );
		$gateways[ self::GATEWAY ] = array(
			'admin_label'    => 'GnakryPay',
			'checkout_label' => '' !== $label ? $label : __( 'Mobile money et carte (GnakryPay)', 'gnakrypay-wordpress' ),
		);

		return $gateways;
	}

	/** @param array<string, string> $sections @return array<string, string> */
	public static function section( array $sections ): array {
		$sections[ self::GATEWAY ] = 'GnakryPay';

		return $sections;
	}

	/** @param array<string, array<string, mixed>> $settings @return array<string, array<string, mixed>> */
	public static function settings( array $settings ): array {
		$settings[ self::GATEWAY ] = array(
			'gnakrypay_info'  => array( 'id' => 'gnakrypay_info', 'name' => '', 'type' => 'descriptive_text', 'desc' => esc_html__( 'La clé secrète et le secret webhook se règlent dans GnakryPay › Réglages. La boutique doit être en francs guinéens (GNF).', 'gnakrypay-wordpress' ) . ' ' . esc_html( rest_url( 'gnakrypay-wp/v1/webhook' ) ) ),
			'gnakrypay_label' => array( 'id' => 'gnakrypay_label', 'name' => __( 'Libellé au paiement', 'gnakrypay-wordpress' ), 'type' => 'text', 'std' => '' ),
		);

		return $settings;
	}

	/** @param array<string, string> $currencies @return array<string, string> */
	public static function currencies( array $currencies ): array {
		$currencies['GNF'] = __( 'Franc guinéen (GNF)', 'gnakrypay-wordpress' );

		return $currencies;
	}

	/** @param int|string $decimals */
	public static function decimals( $decimals, $currency = '' ) {
		return 'GNF' === $currency ? 0 : $decimals;
	}

	/** GnakryPay n'encaisse qu'en GNF : jamais proposé dans une autre devise (pas de conversion silencieuse). @param array<string, mixed> $gateways @return array<string, mixed> */
	public static function only_in_gnf( array $gateways ): array {
		if ( 'GNF' !== edd_get_currency() ) {
			unset( $gateways[ self::GATEWAY ] );
		}

		return $gateways;
	}

	/** @param array<string, mixed> $purchase_data */
	public static function process( $purchase_data ): void {
		$sdk = Plugin::sdk_instance();
		if ( null === $sdk || 'GNF' !== edd_get_currency() ) {
			edd_set_error( 'gnakrypay_config', __( 'Le paiement GnakryPay est momentanément indisponible.', 'gnakrypay-wordpress' ) );
			edd_send_back_to_checkout( '?payment-mode=' . self::GATEWAY );

			return;
		}
		$amount   = (int) round( (float) $purchase_data['price'] );
		$payment_id = edd_insert_payment( array(
			'price'        => $purchase_data['price'],
			'date'         => $purchase_data['date'],
			'user_email'   => $purchase_data['user_email'],
			'purchase_key' => $purchase_data['purchase_key'],
			'currency'     => 'GNF',
			'downloads'    => $purchase_data['downloads'],
			'cart_details' => $purchase_data['cart_details'],
			'user_info'    => $purchase_data['user_info'],
			'status'       => 'pending',
			'gateway'      => self::GATEWAY,
		) );
		if ( ! $payment_id || $amount < Core::MIN_AMOUNT ) {
			edd_set_error( 'gnakrypay_amount', __( 'Le montant est inférieur au minimum accepté (1 000 GNF).', 'gnakrypay-wordpress' ) );
			edd_send_back_to_checkout( '?payment-mode=' . self::GATEWAY );

			return;
		}
		$reference = self::REF_PREFIX . $payment_id . '-' . bin2hex( random_bytes( 3 ) );
		edd_update_payment_meta( $payment_id, self::META_REF, $reference );
		try {
			$checkout = $sdk->payments->createCheckout( array(
				'amount'      => $amount,
				'currency'    => 'GNF',
				'reference'   => $reference,
				'return_url'  => add_query_arg( 'gnakrypay_ref', $reference, edd_get_success_page_uri() ),
				'cancel_url'  => edd_get_checkout_uri(),
				'expires_in_minutes' => Plugin::link_expiry(),
				'description' => mb_substr( sprintf( /* translators: %s: order number */ __( 'Commande %s', 'gnakrypay-wordpress' ), $payment_id ), 0, 200 ),
			) );
		} catch ( GnakryPayException $e ) {
			edd_update_payment_status( $payment_id, 'failed' );
			edd_insert_payment_note( $payment_id, sprintf( /* translators: %s: reason */ __( 'Création du paiement GnakryPay impossible : %s', 'gnakrypay-wordpress' ), $e->getMessage() ) );
			edd_set_error( 'gnakrypay_api', __( 'Le paiement n\'a pas pu être lancé. Merci de réessayer dans un instant.', 'gnakrypay-wordpress' ) );
			edd_send_back_to_checkout( '?payment-mode=' . self::GATEWAY );

			return;
		}
		edd_insert_payment_note( $payment_id, sprintf( /* translators: %s: reference */ __( 'Lien de paiement GnakryPay créé (%s).', 'gnakrypay-wordpress' ), $reference ) );
		// L'adresse de paiement vient de l'API GnakryPay : redirection externe volontaire.
		wp_redirect( $checkout->url ); // phpcs:ignore WordPress.Security.SafeRedirect
		exit;
	}

	/** Retrouve l'ID de commande EDD d'une référence GnakryPay (« EDD-<id>-<aléa> »), sinon 0. */
	public static function order_id_from_reference( string $reference ): int {
		if ( 1 !== preg_match( '/^' . self::REF_PREFIX . '(\d+)-[0-9a-f]{6}$/', $reference, $m ) ) {
			return 0;
		}
		$id = (int) $m[1];

		return ( $id > 0 && edd_get_payment_meta( $id, self::META_REF, true ) === $reference ) ? $id : 0;
	}

	/** Applique un paiement relu chez GnakryPay à la commande EDD. Retourne 'complete', 'failed', 'mismatch', 'ignore' ou 'unknown'. */
	public static function apply( Payment $p ): string {
		$id = self::order_id_from_reference( (string) $p->reference );
		if ( 0 === $id ) {
			return 'unknown';
		}
		$status = (string) edd_get_payment_status( $id, false );
		if ( in_array( $status, array( 'complete', 'publish', 'refunded' ), true ) ) {
			return 'ignore'; // jamais de rétrogradation ni de double traitement
		}
		$decision = Core::decide( $p->status, $p->amount, $p->currency, (int) round( (float) edd_get_payment_amount( $id ) ), 'GNF' );
		if ( 'complete' === $decision ) {
			edd_update_payment_meta( $id, '_gnakrypay_payment_id', $p->id );
			edd_insert_payment_note( $id, sprintf( /* translators: 1: id, 2: operator */ __( 'Paiement GnakryPay confirmé (%1$s). Opérateur : %2$s.', 'gnakrypay-wordpress' ), $p->id, (string) $p->operator ) );
			edd_update_payment_status( $id, 'complete' );
		} elseif ( 'mismatch' === $decision ) {
			edd_insert_payment_note( $id, __( 'Montant ou devise payés différents de la commande : commande laissée en attente, à vérifier.', 'gnakrypay-wordpress' ) );
		} elseif ( 'failed' === $decision ) {
			edd_update_payment_status( $id, 'failed' );
		}

		return $decision;
	}

	/** Retour du client : relit le paiement avant d'afficher la page de confirmation. */
	public static function on_success_page(): void {
		if ( empty( $_GET['gnakrypay_ref'] ) || ! function_exists( 'edd_is_success_page' ) || ! edd_is_success_page() ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$ref = sanitize_text_field( wp_unslash( $_GET['gnakrypay_ref'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$sdk = Plugin::sdk_instance();
		if ( null === $sdk || 0 === self::order_id_from_reference( $ref ) ) {
			return;
		}
		try {
			$p = $sdk->payments->findByReference( $ref );
			if ( null !== $p ) {
				self::apply( $p );
			}
		} catch ( GnakryPayException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
		}
	}

	/** Tâche planifiée : relit les commandes EDD GnakryPay restées en attente. */
	public static function reconcile(): void {
		$sdk = Plugin::sdk_instance();
		if ( null === $sdk ) {
			return;
		}
		$orders = edd_get_payments( array( 'status' => 'pending', 'gateway' => self::GATEWAY, 'number' => 50, 'output' => 'payments' ) );
		foreach ( (array) $orders as $order ) {
			$ref = (string) edd_get_payment_meta( $order->ID, self::META_REF, true );
			if ( '' === $ref ) {
				continue;
			}
			try {
				$p = $sdk->payments->findByReference( $ref );
				if ( null !== $p ) {
					self::apply( $p );
				}
			} catch ( GnakryPayException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
			}
		}
	}
}
