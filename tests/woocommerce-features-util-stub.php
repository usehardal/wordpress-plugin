<?php
/**
 * Test double for WooCommerce HPOS feature declaration.
 *
 * @package Hardal_Analytics
 */

namespace Automattic\WooCommerce\Utilities;

if ( ! class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
	/**
	 * Records declare_compatibility calls.
	 */
	class FeaturesUtil {
		/**
		 * Recorded calls.
		 *
		 * @var array<int,array<int,mixed>>
		 */
		public static $calls = array();

		/**
		 * @param string $feature     Feature id.
		 * @param string $plugin_file Plugin file.
		 * @param bool   $compatible  Compatibility.
		 * @return void
		 */
		public static function declare_compatibility( $feature, $plugin_file, $compatible = true ) {
			self::$calls[] = array( $feature, $plugin_file, $compatible );
		}
	}
}
