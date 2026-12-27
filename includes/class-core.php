<?php
/**
 * Logique métier (sans WordPress) : montants, références, application d'un paiement.
 *
 * @package GnakryPay_WP
 */

namespace GnakryPay_WP;

defined( 'ABSPATH' ) || defined( 'GNAKRYPAY_WP_TESTING' ) || exit;

interface Store {
	/** @param array<string, mixed> $row */
	public function insert( array $row ): int;
	/** @return array<string, mixed>|null */
	public function find_by_reference( string $reference ): ?array;
	/** @param array<string, mixed> $fields */
	public function update( int $id, array $fields ): void;
	/** @return array<int, array<string, mixed>> */
	public function all( int $limit, int $offset ): array;
}

final class Core {

	public const MIN_AMOUNT = 1000;

	/** Montant entier en GNF, ou 0 si invalide. Accepte « 10 000 », « 10000 », « 10.000 ». */
	public static function parse_amount( $raw ): int {
		$clean = preg_replace( '/[\s.,\x{00A0}]/u', '', (string) $raw );
		if ( null === $clean || '' === $clean || ! ctype_digit( $clean ) || strlen( $clean ) > 12 ) {
			return 0;
		}
		$n = (int) $clean;

		return $n >= self::MIN_AMOUNT ? $n : 0;
	}

	/** @return int[] montants proposés (« 5000,10000 »), invalides écartés, dédoublonnés. */
	public static function parse_amounts( string $csv ): array {
		$out = array();
		foreach ( explode( ',', $csv ) as $part ) {
			$n = self::parse_amount( $part );
			if ( $n > 0 ) {
				$out[ $n ] = $n;
			}
		}

		return array_values( $out );
	}

	public static function reference( string $kind ): string {
		$kind = strtoupper( preg_replace( '/[^a-z]/i', '', $kind ) ?: 'WP' );

		return substr( $kind, 0, 4 ) . '-' . bin2hex( random_bytes( 6 ) );
	}

	/**
	 * Applique un paiement relu chez GnakryPay à la ligne locale. Retourne le statut local
	 * ('paid', 'failed', 'expired', 'mismatch', 'ignored', 'unknown').
	 */
	public static function apply( Store $store, \Gnakry\GnakryPay\Model\Payment $payment ): string {
		$row = $store->find_by_reference( (string) $payment->reference );
		if ( null === $row ) {
			return 'unknown';
		}
		if ( 'paid' === $row['status'] ) {
			return 'ignored'; // jamais de rétrogradation
		}
		$s = $payment->status;
		if ( 'SUCCESS' === $s ) {
			if ( (int) $row['amount'] !== $payment->amount || strtoupper( (string) $row['currency'] ) !== strtoupper( $payment->currency ) ) {
				$store->update( (int) $row['id'], array( 'status' => 'mismatch', 'payment_id' => $payment->id ) );

				return 'mismatch';
			}
			$store->update( (int) $row['id'], array( 'status' => 'paid', 'payment_id' => $payment->id, 'operator' => (string) $payment->operator, 'paid_at' => gmdate( 'Y-m-d H:i:s' ) ) );

			return 'paid';
		}
		if ( 'FAILED' === $s || 'EXPIRED' === $s ) {
			$status = 'FAILED' === $s ? 'failed' : 'expired';
			$store->update( (int) $row['id'], array( 'status' => $status, 'payment_id' => $payment->id ) );

			return $status;
		}

		return 'ignored';
	}

	/** Une cellule CSV sûre : neutralise l'injection de formule (=, +, -, @) et échappe les guillemets. */
	public static function csv_cell( $value ): string {
		$v = (string) $value;
		if ( '' !== $v && in_array( $v[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			$v = "'" . $v;
		}

		return '"' . str_replace( '"', '""', $v ) . '"';
	}

	/** @param array<int, array<string, mixed>> $rows */
	public static function csv( array $rows ): string {
		$cols = array( 'id', 'reference', 'kind', 'amount', 'currency', 'status', 'operator', 'payment_id', 'payer_email', 'created_at', 'paid_at' );
		$out  = implode( ';', $cols ) . "\r\n";
		foreach ( $rows as $r ) {
			$out .= implode( ';', array_map( static function ( $c ) use ( $r ) { return self::csv_cell( $r[ $c ] ?? '' ); }, $cols ) ) . "\r\n";
		}

		return "\xEF\xBB\xBF" . $out;
	}
}
