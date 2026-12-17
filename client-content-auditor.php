<?php
/**
 * Plugin Name: Client Content Auditor
 * Description: Crawl client WordPress sites via REST API, detect exact and near-duplicate content (titles, meta descriptions, body copy) across pages/sites using SimHash-based LSH so it scales without O(n^2) comparisons on shared hosting.
 * Version: 1.0.1
 * Author: Jhun
 * Text Domain: cca
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CCA_VERSION', '1.0.1' );
define( 'CCA_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'CCA_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once CCA_PLUGIN_DIR . 'includes/class-cca-db.php';
require_once CCA_PLUGIN_DIR . 'includes/class-cca-simhash.php';
require_once CCA_PLUGIN_DIR . 'includes/class-cca-robots.php';
require_once CCA_PLUGIN_DIR . 'includes/class-cca-crawler.php';
require_once CCA_PLUGIN_DIR . 'includes/class-cca-duplicates.php';
require_once CCA_PLUGIN_DIR . 'includes/class-cca-admin.php';

register_activation_hook( __FILE__, array( 'CCA_DB', 'install' ) );

add_action( 'plugins_loaded', function() {
	CCA_Admin::init();
	CCA_Crawler::init();
} );

// Safety net: if the plugin is updated in place (files overwritten) without
// a manual deactivate/reactivate, this ensures the DB schema migration
// (see CCA_DB::install) still runs on the next admin page load.
add_action( 'admin_init', function() {
	if ( get_option( 'cca_db_version' ) !== CCA_VERSION ) {
		CCA_DB::install();
	}
} );
