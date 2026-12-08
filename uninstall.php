<?php
/**
 * Removes the plugin's settings and product meta. What Becda already learned stays in your Becda account;
 * remove it there if you wish.
 *
 * @package BecdaForWooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'becda_wc_settings' );
delete_transient( 'becda_wc_circuit' );
foreach ( array( '_becda_wc_suggestion', '_becda_wc_taught', '_becda_wc_sync', '_becda_wc_lock', '_becda_wc_unconfirmed' ) as $becda_wc_key ) {
	delete_post_meta_by_key( $becda_wc_key );
}
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'becda' );
}
