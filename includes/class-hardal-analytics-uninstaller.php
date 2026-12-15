<?php
/**
 * Removes data created by Hardal Analytics.
 *
 * @package Hardal_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deletes saved plugin options on uninstall.
 *
 * Deactivation does not call this class. Settings survive deactivation and
 * are removed only when the plugin is deleted.
 *
 * @since 1.0.0
 */
class Hardal_Analytics_Uninstaller {

	/**
	 * Delete Hardal options for this site, and for every site on a network.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function uninstall() {
		$option = Hardal_Analytics_Settings::OPTION;

		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) && function_exists( 'delete_blog_option' ) ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);

			if ( is_array( $site_ids ) ) {
				foreach ( $site_ids as $site ) {
					$site_id = 0;
					if ( is_object( $site ) && isset( $site->blog_id ) ) {
						$site_id = (int) $site->blog_id;
					} else {
						$site_id = (int) $site;
					}
					if ( $site_id > 0 ) {
						delete_blog_option( $site_id, $option );
					}
				}
			}
		}

		delete_option( $option );
	}
}
