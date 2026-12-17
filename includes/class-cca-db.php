<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCA_DB {

	public static function sites_table() {
		global $wpdb;
		return $wpdb->prefix . 'cca_sites';
	}

	public static function pages_table() {
		global $wpdb;
		return $wpdb->prefix . 'cca_pages';
	}

	public static function install() {
		global $wpdb;
		$charset_collate = $wpdb->get_charset_collate();

		$installed_version = get_option( 'cca_db_version' );
		if ( $installed_version !== CCA_VERSION ) {
			// Schema changed (e.g. content_simhash needed to become signed
			// BIGINT instead of UNSIGNED). Safe to drop and recreate since
			// crawled page data can simply be re-crawled; site configs in
			// the sites table are left untouched.
			$wpdb->query( "DROP TABLE IF EXISTS " . self::pages_table() );
		}

		$sites_table = self::sites_table();
		$pages_table = self::pages_table();

		$sql1 = "CREATE TABLE {$sites_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			label VARCHAR(190) NOT NULL,
			base_url VARCHAR(255) NOT NULL,
			post_types VARCHAR(255) NOT NULL DEFAULT 'posts',
			last_synced_page INT NOT NULL DEFAULT 0,
			last_synced_at DATETIME NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'idle',
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id)
		) {$charset_collate};";

		$sql2 = "CREATE TABLE {$pages_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			site_id BIGINT UNSIGNED NOT NULL,
			remote_id BIGINT UNSIGNED NOT NULL,
			url VARCHAR(500) NOT NULL,
			title TEXT NULL,
			meta_description TEXT NULL,
			content_text LONGTEXT NULL,
			title_hash CHAR(32) NULL,
			meta_hash CHAR(32) NULL,
			content_hash CHAR(32) NULL,
			content_simhash BIGINT NULL,
			simhash_band1 SMALLINT UNSIGNED NULL,
			simhash_band2 SMALLINT UNSIGNED NULL,
			simhash_band3 SMALLINT UNSIGNED NULL,
			simhash_band4 SMALLINT UNSIGNED NULL,
			word_count INT NOT NULL DEFAULT 0,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY site_remote (site_id, remote_id),
			KEY title_hash (title_hash),
			KEY meta_hash (meta_hash),
			KEY content_hash (content_hash),
			KEY band1 (simhash_band1),
			KEY band2 (simhash_band2),
			KEY band3 (simhash_band3),
			KEY band4 (simhash_band4)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql1 );
		dbDelta( $sql2 );

		update_option( 'cca_db_version', CCA_VERSION );
	}
}
