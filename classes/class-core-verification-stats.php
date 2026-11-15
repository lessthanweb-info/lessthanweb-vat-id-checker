<?php
namespace lessthanweb\Vat_ID_Checker\Core;

/**
 * Stores aggregate verification counts and rolling 24-hour outcomes.
 *
 * @author	lessthanweb
 * @package	lessthanweb_VAT_ID_Checker
 * @since	1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tracks verification totals without storing VAT IDs or adding database tables.
 */
class Verification_Stats {
	public const OPTION_NAME = 'lessthanweb_vat_id_checker_verification_stats';

	private const WINDOW_SECONDS = 86400;

	/**
	 * Inject the logger used to report statistics storage problems.
	 *
	 * @param	Logger	$logger	Plugin diagnostic logger.
	 * @return	void
	 * @since	1.0.0
	 */
	public function __construct( private Logger $logger ) {
		// Reuse the plugin's existing privacy-safe operational log.
		add_action( Hooks::ACTION_VERIFICATION_COMPLETED, [ $this, 'record_completed' ], 10, 3 );
	}

	/**
	 * Count a completed verification without retaining its VAT ID.
	 *
	 * @param	string	$country_code	Verified country prefix.
	 * @param	string	$vat_number	Verified VAT number.
	 * @param	Verification_Result	$result	Completed result.
	 * @return	void
	 * @since	1.0.0
	 */
	public function record_completed( string $country_code, string $vat_number, Verification_Result $result ): void {
		// Retain only the outcome; the submitted identifier is intentionally ignored.
		$this->record( $result->status );
	}

	/**
	 * Record one completed verification result in the single aggregate option.
	 *
	 * @param	Verification_Status	$status	Completed verification outcome.
	 * @return	bool	Whether the statistics were saved.
	 * @since	1.0.0
	 */
	public function record( Verification_Status $status ): bool {
		// Use a clean initial state when tracking begins for this installation.
		$stats = get_option( self::OPTION_NAME, false );

		if ( $stats === false ) {
			$stats = [
				'total' => 0,
				'statuses' => [
					Verification_Status::VALID->value => 0,
					Verification_Status::INVALID->value => 0,
					Verification_Status::UNVERIFIED->value => 0,
				],
				'tracking_started_at' => time(),
				'recent' => [],
			];
		}

		// Preserve existing totals if the stored option is malformed.
		if ( ! $this->is_valid_stats( $stats ) ) {
			$this->logger->log( 'error', Log_Event::INVALID_VERIFICATION_STATS );

			return false;
		}

		$now = time();
		$cutoff = $now - self::WINDOW_SECONDS;

		// Keep only rolling-window events so the option remains bounded.
		$stats['recent'] = array_values(
			array_filter(
				$stats['recent'],
				static fn ( array $entry ): bool => $entry['timestamp'] >= $cutoff
			)
		);

		$stats['total']++;
		$stats['statuses'][ $status->value ]++;
		$stats['recent'][] = [
			'timestamp' => $now,
			'status' => $status->value,
		];

		// Avoid autoloading the continually updated counter on unrelated pages.
		$saved = update_option( self::OPTION_NAME, $stats, false );

		if ( $saved || get_option( self::OPTION_NAME, false ) === $stats ) {
			return true;
		}

		// Make an incomplete dashboard count diagnosable without interrupting checkout.
		$this->logger->log( 'error', Log_Event::VERIFICATION_STATS_SAVE_FAILED );

		return false;
	}

	/**
	 * Return validated lifetime and rolling 24-hour verification counts.
	 *
	 * @return	array|null	Counts, or null when stored statistics are malformed.
	 * @since	1.0.0
	 */
	public function get_summary(): ?array {
		// Start at zero until the first completed verification is recorded.
		$stats = get_option(
			self::OPTION_NAME,
			[
				'total' => 0,
				'statuses' => [
					Verification_Status::VALID->value => 0,
					Verification_Status::INVALID->value => 0,
					Verification_Status::UNVERIFIED->value => 0,
				],
				'tracking_started_at' => 0,
				'recent' => [],
			]
		);

		// Do not display plausible zeroes when the saved counters cannot be trusted.
		if ( ! $this->is_valid_stats( $stats ) ) {
			$this->logger->log( 'error', Log_Event::INVALID_VERIFICATION_STATS );

			return null;
		}

		$recent_counts = [
			Verification_Status::VALID->value => 0,
			Verification_Status::INVALID->value => 0,
			Verification_Status::UNVERIFIED->value => 0,
		];
		
		$cutoff = time() - self::WINDOW_SECONDS;

		// Count only events whose timestamps are within the exact rolling window.
		foreach ( $stats['recent'] as $entry ) {
			if ( $entry['timestamp'] >= $cutoff ) {
				$recent_counts[ $entry['status'] ]++;
			}
		}

		return [
			'total' => $stats['total'],
			'statuses' => $stats['statuses'],
			'last_24_hours' => $recent_counts,
			'tracking_started_at' => $stats['tracking_started_at'],
		];
	}

	/**
	 * Validate the persisted counters and their rolling-window events.
	 *
	 * @param	mixed	$stats	Untrusted option value.
	 * @return	bool	Whether the option has the expected data shape.
	 * @since	1.0.0
	 */
	private function is_valid_stats( mixed $stats ): bool {
		// Require all aggregates and event rows before using the option.
		if ( ! is_array( $stats ) || ! isset( $stats['total'], $stats['statuses'], $stats['tracking_started_at'], $stats['recent'] ) ) {
			return false;
		}

		if ( ! is_int( $stats['total'] ) || $stats['total'] < 0 || ! is_int( $stats['tracking_started_at'] ) || $stats['tracking_started_at'] < 0 || ! is_array( $stats['statuses'] ) || ! is_array( $stats['recent'] ) ) {
			return false;
		}

		// Keep the stored status buckets aligned with the verification enum.
		foreach ( Verification_Status::cases() as $status ) {
			if ( ! isset( $stats['statuses'][ $status->value ] ) || ! is_int( $stats['statuses'][ $status->value ] ) || $stats['statuses'][ $status->value ] < 0 ) {
				return false;
			}
		}

		// Keep the total and outcome counters consistent before trusting either view.
		if ( array_sum( $stats['statuses'] ) !== $stats['total'] ) {
			return false;
		}

		// Reject malformed recent rows rather than under-reporting the rolling count.
		foreach ( $stats['recent'] as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['timestamp'], $entry['status'] ) || ! is_int( $entry['timestamp'] ) || ! is_string( $entry['status'] ) || Verification_Status::tryFrom( $entry['status'] ) === null ) {
				return false;
			}
		}

		return true;
	}
}
