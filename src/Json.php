<?php
/**
 * JSON helper.
 *
 * @package DolLab\CustomTableManager
 */

declare(strict_types=1);

namespace DolLab\CustomTableManager;

/**
 * Small JSON wrapper.
 *
 * Prefers WordPress' wp_json_encode() (safer defaults, depth guard) when WordPress is loaded, but
 * falls back to native json_encode() so the library stays usable outside a WordPress runtime (e.g.
 * unit tests, CLI tools).
 */
final class Json {

	/**
	 * Encode a value as JSON, using wp_json_encode() when available.
	 *
	 * @param mixed $value Value to encode.
	 * @return string|false JSON string, or false on failure (matching the native functions).
	 */
	public static function encode( $value ) {
		return function_exists( 'wp_json_encode' ) ? \wp_json_encode( $value ) : json_encode( $value );
	}
}
