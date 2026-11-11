<?php
namespace lessthanweb\Vat_ID_Checker\Core;

/**
 * Carries one resolved VIES outcome without conflating faults with invalid IDs.
 *
 * @author	lessthanweb
 * @package	lessthanweb_VAT_ID_Checker
 * @since	1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Immutable result returned by the VIES client.
 */
final readonly class Verification_Result {
	/**
	 * Create a result while keeping definitive and indeterminate states distinct.
	 *
	 * @param	Verification_Status	$status	Resolved verification status.
	 * @param	Verification_Reason|null	$reason	Reason for an unverified result.
	 * @param	string|null	$request_date	VIES request date in YYYY-MM-DD format.
	 * @return	void
	 * @since	1.0.0
	 */
	public function __construct(
		public Verification_Status $status,
		public ?Verification_Reason $reason = null,
		public ?string $request_date = null,
		public ?string $company_name = null,
		public ?string $company_address = null
	) {
		// Require a reason only when VIES did not return a definitive validity result.
		if ( ( $this->status === Verification_Status::UNVERIFIED ) !== ( $this->reason !== null ) ) {
			throw new \InvalidArgumentException( 'Only unverified results must include a reason.' );
		}

		// Keep any returned VIES date in its documented shape.
		if ( $this->request_date !== null && preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $this->request_date ) !== 1 ) {
			throw new \InvalidArgumentException( 'The VIES request date must use YYYY-MM-DD format.' );
		}
	}
}
