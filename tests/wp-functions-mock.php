<?php
/**
 * Stubs for the WordPress functions UpdateLock calls, backed by $GLOBALS['ctm_wp']:
 * 'site_options' (the option cache), 'multisite' and 'events' (what happened, in order).
 * wp_die() throws a RuntimeException with the HTTP status as its code.
 *
 * @package DolLab\CustomTableManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, Squiz.Commenting.FunctionComment.Missing, Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- stand-ins for WordPress core.

$GLOBALS['ctm_wp'] = array(
	'site_options' => array(),
	'multisite'    => true,
	'events'       => array(),
);

if ( ! function_exists( 'get_site_option' ) ) {
	function get_site_option( $option, $default = false ) {
		return $GLOBALS['ctm_wp']['site_options'][ $option ] ?? $default;
	}

	function update_site_option( $option, $value ) {
		$GLOBALS['ctm_wp']['events'][]                = 'store';
		$GLOBALS['ctm_wp']['site_options'][ $option ] = $value;
		return true;
	}

	function is_multisite() {
		return $GLOBALS['ctm_wp']['multisite'];
	}

	function get_current_network_id() {
		return 1;
	}

	function esc_html__( $text ) {
		return $text;
	}

	function wp_die( $message = '', $title = '', $args = array() ) {
		throw new RuntimeException( esc_html( $title . ': ' . $message ), (int) ( $args['response'] ?? 500 ) );
	}

	function esc_html( $text ) {
		return $text;
	}
}
