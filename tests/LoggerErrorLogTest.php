<?php
declare(strict_types=1);

namespace DolLab\CustomTableManager\Tests;

use PHPUnit\Framework\TestCase;
use DolLab\CustomTableManager\LoggerErrorLog;
use Psr\Log\LogLevel;

class LoggerErrorLogTest extends TestCase {

	/** @var string */
	private $log_file;

	/** @var string|false */
	private $prev_ini;

	public function setUp(): void {
		parent::setUp();
		// Route error_log() to a temp file so we can assert on what gets written.
		$this->log_file = tempnam( sys_get_temp_dir(), 'ctm-log-' );
		$this->prev_ini = ini_get( 'error_log' );
		ini_set( 'error_log', $this->log_file );
	}

	public function tearDown(): void {
		ini_set( 'error_log', false === $this->prev_ini ? '' : $this->prev_ini );
		if ( file_exists( $this->log_file ) ) {
			unlink( $this->log_file );
		}
		parent::tearDown();
	}

	private function logContents(): string {
		return (string) file_get_contents( $this->log_file );
	}

	public function test_logs_error_by_default(): void {
		$logger = new LoggerErrorLog();
		$logger->error( 'Something broke' );

		$this->assertStringContainsString( 'ERROR: Something broke', $this->logContents() );
	}

	public function test_suppresses_below_threshold(): void {
		$logger = new LoggerErrorLog();
		$logger->info( 'Just chatter' ); // Below default ERROR threshold.

		$this->assertStringNotContainsString( 'Just chatter', $this->logContents() );
	}

	public function test_set_log_level_lowers_threshold(): void {
		$logger = new LoggerErrorLog();
		$logger->set_log_level( LogLevel::DEBUG );
		$logger->debug( 'Now visible' );

		$this->assertStringContainsString( 'DEBUG: Now visible', $this->logContents() );
	}

	public function test_invalid_log_level_is_reported_and_ignored(): void {
		$logger = new LoggerErrorLog();
		$logger->set_log_level( 'bogus' );

		$this->assertStringContainsString( 'Invalid log level', $this->logContents() );

		// Threshold stays at ERROR: info still suppressed.
		$logger->info( 'chatter' );
		$this->assertStringNotContainsString( 'chatter', $this->logContents() );
	}

	public function test_context_is_json_encoded(): void {
		$logger = new LoggerErrorLog();
		$logger->error( 'With context', array( 'table' => 'wp_foo' ) );

		$this->assertStringContainsString( '{"table":"wp_foo"}', $this->logContents() );
	}

	public function test_unencodable_context_is_marked_not_dropped(): void {
		$logger = new LoggerErrorLog();
		// Invalid UTF-8 makes the (non-WP) json_encode fallback return false.
		$logger->error( 'With bad context', array( 'data' => "\xB1\x31" ) );

		$this->assertStringContainsString( 'With bad context [unserializable context]', $this->logContents() );
	}
}
