<?php
/**
 * Interpolating Logger Decorator
 *
 * @package DolLab\CustomTableManager
 */

namespace DolLab\CustomTableManager;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Opt-in decorator: wraps a PSR-3 logger and renders every record into a self-contained message
 * before delegating.
 *
 * The library logs human-readable messages alongside a structured context array (e.g.
 * ['table' => 'wp_foo']). Per PSR-3, interpolating that context is the logger implementation's
 * job, so the library hands records to injected loggers untouched. Consumers whose logger does
 * NOT interpolate context (or treats an unreferenced context key as a caller mistake) can wrap
 * it in this decorator before injecting:
 *
 *     $manager->add_logger( new InterpolatingLogger( $my_logger ) );
 *
 * The decorator interpolates any {placeholder} token from the context and appends the remaining,
 * non-reserved context as " | key=value", then hands the wrapped logger a complete message string.
 *
 * Two kinds of context keys are passed through to the wrapped logger instead of being folded into
 * the message: keys starting with '_' (reserved meta, e.g. '_source'), and the PSR-3 'exception'
 * key when it holds a Throwable. Reserved keys referenced as {tokens} are still interpolated.
 */
final class InterpolatingLogger extends AbstractLogger {

	/**
	 * The wrapped logger that receives the rendered message.
	 *
	 * @var LoggerInterface
	 */
	private LoggerInterface $inner;

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $inner The logger to delegate rendered messages to.
	 */
	public function __construct( LoggerInterface $inner ) {
		$this->inner = $inner;
	}

	/**
	 * Wrap a logger, unless wrapping would be pointless or redundant.
	 *
	 * Idempotent (an InterpolatingLogger is returned as-is, so nesting is safe), and a
	 * \Psr\Log\NullLogger is not wrapped at all: its records are discarded anyway, so rendering
	 * them would be wasted work.
	 *
	 * @param LoggerInterface $logger The logger to wrap.
	 * @return LoggerInterface
	 */
	public static function wrap( LoggerInterface $logger ): LoggerInterface {
		if ( $logger instanceof self || $logger instanceof \Psr\Log\NullLogger ) {
			return $logger;
		}
		return new self( $logger );
	}

	/**
	 * Forward unknown method calls to the wrapped logger, so concrete-logger APIs (e.g.
	 * LoggerErrorLog::set_log_level()) stay reachable through the decorator.
	 *
	 * @param string  $name Method name.
	 * @param mixed[] $args Arguments.
	 * @return mixed
	 */
	public function __call( string $name, array $args ) {
		return $this->inner->$name( ...$args );
	}

	/**
	 * Render the message from its context, then delegate with only pass-through context preserved.
	 *
	 * @param mixed  $level   PSR-3 log level.
	 * @param string $message Message template, may contain {placeholder} tokens.
	 * @param array  $context Context values.
	 * @return void
	 */
	public function log( $level, $message, array $context = array() ): void {
		$message  = (string) $message;
		$replace  = array();
		$leftover = array();
		$passthru = array();

		foreach ( $context as $key => $value ) {
			$key = (string) $key;

			$token = '{' . $key . '}';
			if ( false !== strpos( $message, $token ) ) {
				$replace[ $token ] = self::stringify( $value );
			} elseif ( ! self::is_passthru( $key, $value ) ) {
				$leftover[ $key ] = $value;
			}

			if ( self::is_passthru( $key, $value ) ) {
				$passthru[ $key ] = $value;
			}
		}

		$message = strtr( $message, $replace );

		if ( ! empty( $leftover ) ) {
			$parts = array();
			foreach ( $leftover as $key => $value ) {
				$parts[] = $key . '=' . self::stringify( $value );
			}
			$message .= ' | ' . implode( ' ', $parts );
		}

		$this->inner->log( $level, $message, $passthru );
	}

	/**
	 * Whether a context entry is passed through to the wrapped logger instead of being folded
	 * into the message: '_'-prefixed reserved meta, or PSR-3's 'exception' key holding a Throwable.
	 *
	 * @param string $key   Context key.
	 * @param mixed  $value Context value.
	 * @return bool
	 */
	private static function is_passthru( string $key, $value ): bool {
		return str_starts_with( $key, '_' ) || ( 'exception' === $key && $value instanceof Throwable );
	}

	/**
	 * Render a single context value as a string. Booleans/null keep a visible representation,
	 * Throwables render as "Class: message" (no stack trace), and arrays/objects without
	 * __toString are JSON-encoded so they don't degrade to "Array".
	 *
	 * @param mixed $value Context value.
	 * @return string
	 */
	private static function stringify( $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( null === $value ) {
			return 'null';
		}
		if ( is_scalar( $value ) ) {
			return (string) $value;
		}
		if ( $value instanceof Throwable ) {
			return get_class( $value ) . ': ' . $value->getMessage();
		}
		if ( is_object( $value ) && method_exists( $value, '__toString' ) ) {
			return (string) $value;
		}
		$json = Json::encode( $value );
		return false === $json ? '[unserializable]' : $json;
	}
}
