<?php
/**
 * Class loader using the WordPress class file naming convention.
 *
 * @package BrainAltText
 */

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		if ( ! str_starts_with( $class_name, 'BrainAltText\\' ) ) {
			return;
		}

		$slug = strtolower( str_replace( '_', '-', substr( $class_name, strlen( 'BrainAltText\\' ) ) ) );

		// Interfaces are named interface-ai-gateway.php for AI_Gateway.
		foreach ( array( 'class', 'interface' ) as $type ) {
			foreach ( array( 'includes', 'admin' ) as $directory ) {
				$file = dirname( __DIR__ ) . '/' . $directory . '/' . $type . '-' . $slug . '.php';
				if ( is_file( $file ) ) {
					require_once $file;
					return;
				}
			}
		}
	}
);
