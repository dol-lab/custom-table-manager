<?php
/**
 * Version-keyed updates that run in one request at a time.
 *
 * @package DolLab\CustomTableManager
 */

declare(strict_types=1);

namespace DolLab\CustomTableManager;

use Psr\Log\LoggerInterface;

/**
 * Runs a plugin's update once, however many requests boot with the new code at the same time.
 *
 * Every request compares the stored version with the code's at boot, so all requests that boot
 * before the version is bumped would run the update side by side (dozens on a deploy under
 * traffic): a data migration runs as often, and the second ALTER of a rename fails as "unknown
 * column". MySQL's GET_LOCK makes them take turns, and a request that dies frees it. A waiting
 * request then reads the version from the database, past the option cache, which still holds
 * what it read at request start.
 */
final class UpdateLock {

	/** Seconds a request waits for another request's update before it answers 503. */
	public const WAIT = 30;

	/**
	 * Run $update when the version stored in $option is behind $new_version, in one request at a time.
	 *
	 * The version is a site option (network-wide on multisite, a regular option on single-site), and a
	 * missing one reaches $update as false. $update returns true once the schema is at $new_version,
	 * which is then stored; false leaves the version as it was, so the next request tries again. A
	 * request that does not get the lock within WAIT seconds dies with a 503 instead of running the
	 * new code against a schema that is still being updated.
	 *
	 * @param \wpdb                $wpdb        WordPress database object.
	 * @param string               $option      Site option holding the installed version.
	 * @param string               $new_version The code's version.
	 * @param callable             $update      fn( string|false $installed ): bool.
	 * @param LoggerInterface|null $logger      Gets the lock timeout; error_log() by default.
	 * @return bool Whether this request ran $update and stored $new_version.
	 */
	public static function run_once( \wpdb $wpdb, string $option, string $new_version, callable $update, ?LoggerInterface $logger = null ): bool {
		if ( ! self::is_behind( get_site_option( $option ), $new_version ) ) {
			return false;
		}

		// Lock names are server-wide, and several sites may share the server.
		$lock = 'ctm_update_' . md5( $wpdb->dbname . $wpdb->base_prefix . $option );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $lock, self::WAIT ) ) ) {
			$logger ??= InterpolatingLogger::wrap( new LoggerErrorLog() );
			$logger->warning(
				'Answering 503: another request has been updating {option} to {version} for over {wait} s.',
				array(
					'option'  => $option,
					'version' => $new_version,
					'wait'    => self::WAIT,
				)
			);
			if ( ! headers_sent() ) {
				header( 'Retry-After: ' . self::WAIT );
			}
			// phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- core's maintenance strings, translated already.
			wp_die( esc_html__( 'Briefly unavailable for scheduled maintenance. Check back in a minute.' ), esc_html__( 'Maintenance' ), array( 'response' => 503 ) );
			return false; // Only reached with a wp_die handler that returns.
		}

		try {
			$installed = self::read_uncached( $wpdb, $option );
			if ( ! self::is_behind( $installed, $new_version ) || ! $update( $installed ) ) {
				return false; // Another request finished the update meanwhile, or $update failed.
			}
			update_site_option( $option, $new_version );
			return true;
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
		}
	}

	/**
	 * Whether an installed version (false: none) is behind the code's.
	 *
	 * @param mixed  $installed   The stored version, false when there is none.
	 * @param string $new_version The code's version.
	 * @return bool
	 */
	private static function is_behind( $installed, string $new_version ): bool {
		return false === $installed || version_compare( (string) $installed, $new_version, '<' );
	}

	/**
	 * Read a site option straight from the database.
	 *
	 * @param \wpdb  $wpdb   WordPress database object.
	 * @param string $option Option name.
	 * @return string|false The stored value, false when there is none.
	 */
	private static function read_uncached( \wpdb $wpdb, string $option ) {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bypassing the cache is the point.
		$value = is_multisite()
			? $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d", $option, get_current_network_id() ) )
			: $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
		// phpcs:enable
		return null === $value ? false : (string) $value;
	}
}
