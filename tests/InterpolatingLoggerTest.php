<?php
declare(strict_types=1);

namespace DolLab\CustomTableManager\Tests;

use PHPUnit\Framework\TestCase;
use DolLab\CustomTableManager\InterpolatingLogger;

class InterpolatingLoggerTest extends TestCase {

	/** @var TestLogger */
	private $inner;

	/** @var InterpolatingLogger */
	private $logger;

	public function setUp(): void {
		parent::setUp();
		$this->inner  = new TestLogger();
		$this->logger = new InterpolatingLogger( $this->inner );
	}

	private function lastMessage(): string {
		$records = $this->inner->records;
		return end( $records )['message'];
	}

	private function lastContext(): array {
		$records = $this->inner->records;
		return end( $records )['context'];
	}

	public function test_wrap_is_idempotent(): void {
		$once  = InterpolatingLogger::wrap( $this->inner );
		$twice = InterpolatingLogger::wrap( $once );

		$this->assertSame( $once, $twice );
	}

	public function test_wrap_leaves_null_logger_unwrapped(): void {
		$null = new \Psr\Log\NullLogger();

		// Rendering records a NullLogger discards would be wasted work.
		$this->assertSame( $null, InterpolatingLogger::wrap( $null ) );
	}

	public function test_unknown_methods_are_forwarded_to_inner_logger(): void {
		$inner = new class() extends \Psr\Log\AbstractLogger {
			public $level = 'error';
			public function log( $level, $message, array $context = array() ): void {}
			public function set_log_level( string $level ): void {
				$this->level = $level;
			}
		};

		$wrapped = InterpolatingLogger::wrap( $inner );
		$wrapped->set_log_level( 'debug' );

		$this->assertSame( 'debug', $inner->level );
	}

	public function test_interpolates_referenced_placeholder(): void {
		$this->logger->info( 'Created table {table}.', array( 'table' => 'wp_foo' ) );

		$this->assertSame( 'Created table wp_foo.', $this->lastMessage() );
	}

	public function test_appends_unreferenced_context(): void {
		$this->logger->info( 'Done.', array( 'count' => 3 ) );

		$this->assertSame( 'Done. | count=3', $this->lastMessage() );
	}

	public function test_strips_context_from_delegated_record(): void {
		$this->logger->info( 'Created {table}.', array( 'table' => 'wp_foo', 'count' => 3 ) );

		// Non-reserved context is folded into the message, not passed through.
		$this->assertSame( array(), $this->lastContext() );
	}

	public function test_reserved_keys_pass_through_untouched(): void {
		$this->logger->info( 'Hello.', array( '_source' => 'unit', 'table' => 'wp_foo' ) );

		$this->assertSame( array( '_source' => 'unit' ), $this->lastContext() );
		// Reserved key is neither interpolated nor appended.
		$this->assertStringNotContainsString( '_source', $this->lastMessage() );
	}

	public function test_referenced_reserved_key_is_interpolated_and_passed_through(): void {
		$this->logger->info( 'source={_source}', array( '_source' => 'cron' ) );

		// No literal '{_source}' token may leak into the message.
		$this->assertSame( 'source=cron', $this->lastMessage() );
		$this->assertSame( array( '_source' => 'cron' ), $this->lastContext() );
	}

	public function test_booleans_and_null_stay_visible(): void {
		$this->logger->info( 'Rollback ok: {ok}', array( 'ok' => false ) );
		$this->assertSame( 'Rollback ok: false', $this->lastMessage() );

		$this->logger->info( 'Done.', array( 'deleted' => true, 'row' => null ) );
		$this->assertSame( 'Done. | deleted=true row=null', $this->lastMessage() );
	}

	public function test_exception_context_passes_through_instead_of_dumping_a_stack_trace(): void {
		$e = new \RuntimeException( 'kaboom' );
		$this->logger->error( 'Update failed.', array( 'exception' => $e, 'table' => 'wp_foo' ) );

		// PSR-3 reserved 'exception' key stays structured; no multi-line trace in the message.
		$this->assertSame( 'Update failed. | table=wp_foo', $this->lastMessage() );
		$this->assertSame( array( 'exception' => $e ), $this->lastContext() );
	}

	public function test_throwable_under_other_key_renders_short_form(): void {
		$this->logger->error( 'Oops.', array( 'error' => new \RuntimeException( 'kaboom' ) ) );

		$this->assertSame( 'Oops. | error=RuntimeException: kaboom', $this->lastMessage() );
	}

	public function test_stringifies_array_context_as_json(): void {
		$this->logger->info( 'Config.', array( 'cfg' => array( 'a' => 1 ) ) );

		$this->assertStringContainsString( '{"a":1}', $this->lastMessage() );
	}

	public function test_stringifies_object_with_to_string(): void {
		$obj = new class() {
			public function __toString(): string {
				return 'STR';
			}
		};
		$this->logger->info( 'Value {v}.', array( 'v' => $obj ) );

		$this->assertSame( 'Value STR.', $this->lastMessage() );
	}
}
