<?php
/**
 * Plugin Name:       Becda for WooCommerce
 * Description:       Suggests the product category from your own catalog decisions. Confident suggestions come pre-selected; uncertain ones are shown with a reason. Categories a catalog editor confirms or corrects are taught back to Becda.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Becda
 * Author URI:        https://becda.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       becda-for-woocommerce
 * Domain Path:       /languages
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 *
 * @package BecdaForWooCommerce
 */

/*
Copyright (C) 2026 Becda

This program is free software; you can redistribute it and/or modify it under the terms of the
GNU General Public License as published by the Free Software Foundation; either version 2 of the
License, or (at your option) any later version.

This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without
even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU
General Public License for more details.
*/

defined( 'ABSPATH' ) || exit;

define( 'BECDA_WC_VERSION', '0.1.0' );
define( 'BECDA_WC_FILE', __FILE__ );
define( 'BECDA_WC_DIR', plugin_dir_path( __FILE__ ) );
define( 'BECDA_WC_URL', plugin_dir_url( __FILE__ ) );

require_once BECDA_WC_DIR . 'includes/class-becda-wc-settings.php';
require_once BECDA_WC_DIR . 'includes/class-becda-wc-api.php';
require_once BECDA_WC_DIR . 'includes/class-becda-wc-fields.php';
require_once BECDA_WC_DIR . 'includes/class-becda-wc-sync.php';
require_once BECDA_WC_DIR . 'includes/class-becda-wc-admin.php';

// Declare HPOS compatibility: the plugin never reads or writes orders.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', BECDA_WC_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		Becda_WC_Settings::init();
		Becda_WC_Sync::init();
		if ( is_admin() ) {
			Becda_WC_Admin::init();
		}
	}
);
