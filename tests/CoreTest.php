<?php
namespace GnakryPay_WP\Tests;

use Gnakry\GnakryPay\Model\Payment;
use GnakryPay_WP\Core;
use GnakryPay_WP\Store;
use PHPUnit\Framework\TestCase;

final class MemStore implements Store {
	public $rows = array();
	public function insert( array $row ): int { $row['id'] = count( $this->rows ) + 1; $this->rows[ $row['id'] ] = $row; return $row['id']; }
	public function find_by_reference( string $reference ): ?array { foreach ( $this->rows as $r ) { if ( $r['reference'] === $reference ) { return $r; } } return null; }
	public function update( int $id, array $fields ): void { $this->rows[ $id ] = array_merge( $this->rows[ $id ], $fields ); }
	public function all( int $limit, int $offset ): array { return array_slice( array_values( $this->rows ), $offset, $limit ); }
	public function pending( string $since, int $limit ): array { return array(); }
	public function due_reminders( string $before, int $limit ): array { return array(); }
}

final class CoreTest extends TestCase {

	private function pay( string $status, array $o = array() ): Payment {
		return Payment::fromArray( array_merge( array( 'status' => 'success', 'payment_id' => 'P1', 'amount' => '10000', 'fee' => '190', 'net_amount' => '9810', 'currency' => 'GNF', 'operator' => 'MTN_GN', 'reference' => 'BTN-abc', 'payment_status' => $status ), $o ) );
	}

	private function store(): MemStore {
		$s = new MemStore();
		$s->insert( array( 'reference' => 'BTN-abc', 'amount' => 10000, 'currency' => 'GNF', 'status' => 'pending' ) );
		return $s;
	}

	public function test_parse_amount(): void {
		$this->assertSame( 10000, Core::parse_amount( '10 000' ) );
		$this->assertSame( 10000, Core::parse_amount( '10.000' ) );
		$this->assertSame( 0, Core::parse_amount( '999' ) );
		$this->assertSame( 0, Core::parse_amount( '-5000' ) );
		$this->assertSame( 0, Core::parse_amount( '5000abc' ) );
		$this->assertSame( 0, Core::parse_amount( '' ) );
		$this->assertSame( array( 5000, 10000 ), Core::parse_amounts( '5000, 10000, 5000, 3' ) );
	}

	public function test_reference_unique_and_safe(): void {
		$a = Core::reference( 'btn' );
		$this->assertMatchesRegularExpression( '/^BTN-[0-9a-f]{12}$/', $a );
		$this->assertNotSame( $a, Core::reference( 'btn' ) );
	}

	public function test_success_marks_paid(): void {
		$s = $this->store();
		$this->assertSame( 'paid', Core::apply( $s, $this->pay( 'SUCCESS' ) ) );
		$this->assertSame( 'paid', $s->rows[1]['status'] );
	}

	public function test_amount_mismatch_not_paid(): void {
		$s = $this->store();
		$this->assertSame( 'mismatch', Core::apply( $s, $this->pay( 'SUCCESS', array( 'amount' => '1000' ) ) ) );
		$this->assertSame( 'mismatch', $s->rows[1]['status'] );
	}

	public function test_paid_never_downgraded(): void {
		$s = $this->store();
		Core::apply( $s, $this->pay( 'SUCCESS' ) );
		$this->assertSame( 'ignored', Core::apply( $s, $this->pay( 'FAILED' ) ) );
		$this->assertSame( 'paid', $s->rows[1]['status'] );
	}

	public function test_failed_expired_pending_unknown(): void {
		$s = $this->store();
		$this->assertSame( 'ignored', Core::apply( $s, $this->pay( 'PENDING' ) ) );
		$this->assertSame( 'expired', Core::apply( $s, $this->pay( 'EXPIRED' ) ) );
		$this->assertSame( 'unknown', Core::apply( $s, $this->pay( 'SUCCESS', array( 'reference' => 'nope' ) ) ) );
	}

	public function test_csv_neutralizes_formulas_and_quotes(): void {
		$this->assertSame( '"\'=SUM(A1)"', Core::csv_cell( '=SUM(A1)' ) );
		$this->assertSame( '"a ""b"""', Core::csv_cell( 'a "b"' ) );
		$csv = Core::csv( array( array( 'id' => 1, 'reference' => 'X', 'payer_email' => '@evil' ) ) );
		$this->assertStringStartsWith( "\xEF\xBB\xBFid;reference", $csv );
		$this->assertStringContainsString( '"\'@evil"', $csv );
	}

	public function test_months_and_expiry(): void {
		$this->assertSame( 12, Core::parse_months( '' ) );
		$this->assertSame( 12, Core::parse_months( '0' ) );
		$this->assertSame( 12, Core::parse_months( '99' ) );
		$this->assertSame( 6, Core::parse_months( '6' ) );
		$this->assertSame( '2027-12-31 10:00:00', Core::expiry( '2026-12-31 10:00:00', 12 ) );
		$this->assertSame( '2027-03-03 00:00:00', Core::expiry( '2026-12-31 00:00:00', 2 ) );
	}

	public function test_clean_email(): void {
		$this->assertSame( 'a@b.co', Core::clean_email( ' a@b.co ' ) );
		$this->assertSame( '', Core::clean_email( 'pas un mail' ) );
		$this->assertSame( '', Core::clean_email( str_repeat( 'a', 200 ) . '@b.co' ) );
	}

	public function test_membership_gets_expiry_when_paid(): void {
		$s = new MemStore();
		$s->insert( array( 'reference' => 'BTN-abc', 'kind' => 'adhesion', 'months' => 6, 'amount' => 10000, 'currency' => 'GNF', 'status' => 'pending' ) );
		$this->assertSame( 'paid', Core::apply( $s, $this->pay( 'SUCCESS' ) ) );
		$this->assertNotEmpty( $s->rows[1]['expires_at'] );
		$this->assertSame( Core::expiry( $s->rows[1]['paid_at'], 6 ), $s->rows[1]['expires_at'] );
	}

	public function test_simple_payment_has_no_expiry(): void {
		$s = $this->store();
		Core::apply( $s, $this->pay( 'SUCCESS' ) );
		$this->assertArrayNotHasKey( 'expires_at', $s->rows[1] );
	}

	public function test_decide_for_third_party_orders(): void {
		$this->assertSame( 'complete', Core::decide( 'SUCCESS', 5000, 'GNF', 5000, 'GNF' ) );
		$this->assertSame( 'mismatch', Core::decide( 'SUCCESS', 4000, 'GNF', 5000, 'GNF' ) );
		$this->assertSame( 'mismatch', Core::decide( 'SUCCESS', 5000, 'USD', 5000, 'GNF' ) );
		$this->assertSame( 'failed', Core::decide( 'FAILED', 5000, 'GNF', 5000, 'GNF' ) );
		$this->assertSame( 'failed', Core::decide( 'EXPIRED', 5000, 'GNF', 5000, 'GNF' ) );
		$this->assertSame( 'ignore', Core::decide( 'PENDING', 5000, 'GNF', 5000, 'GNF' ) );
	}
}
