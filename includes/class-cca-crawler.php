<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pulls content from client WordPress sites via their public REST API
 * (wp-json/wp/v2/{post_type}) instead of scraping HTML. This is lighter
 * on shared hosting (structured JSON, no DOM parsing needed) and more
 * reliable across themes.
 *
 * Runs in small batches (default 20 posts per call) triggered manually
 * from the admin UI via AJAX - NOT via WP-Cron, since WP-Cron only fires
 * on site visits and shared hosts frequently kill long-running requests.
 * Manual batching keeps each request short and lets you control pacing.
 */
class CCA_Crawler {

	const BATCH_SIZE = 20;

	public static function init() {
		add_action( 'wp_ajax_cca_run_batch', array( __CLASS__, 'ajax_run_batch' ) );
	}

	public static function ajax_run_batch() {
		check_ajax_referer( 'cca_admin', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
		}

		$site_id = isset( $_POST['site_id'] ) ? absint( $_POST['site_id'] ) : 0;
		if ( ! $site_id ) {
			wp_send_json_error( array( 'message' => 'Missing site_id.' ) );
		}

		$result = self::run_batch( $site_id );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Fetch and store one batch of posts for a site. Returns progress info.
	 */
	public static function run_batch( $site_id ) {
		global $wpdb;

		$sites_table = CCA_DB::sites_table();
		$site = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$sites_table} WHERE id = %d", $site_id ) );

		if ( ! $site ) {
			return new WP_Error( 'cca_no_site', 'Site not found.' );
		}

		$page_num   = intval( $site->last_synced_page ) + 1;
		$post_types = array_filter( array_map( 'trim', explode( ',', $site->post_types ) ) );
		if ( empty( $post_types ) ) {
			$post_types = array( 'posts' );
		}

		// For simplicity, cycle through post types sequentially, tracking
		// page number per call. State is stored per-site in the DB row so
		// each AJAX click just continues where the last one left off.
		$type_index = 0;
		$state = get_option( 'cca_site_' . $site_id . '_type_index', 0 );
		if ( isset( $post_types[ $state ] ) ) {
			$type_index = $state;
		}
		$post_type = $post_types[ $type_index ];

		$rest_path = '/wp-json/wp/v2/' . $post_type;

		$robots = CCA_Robots::check( $site->base_url, $rest_path );
		if ( ! $robots['allowed'] ) {
			return new WP_Error( 'cca_robots_disallowed', $robots['reason'] );
		}

		$wait = CCA_Robots::seconds_until_next_allowed( $site_id, $robots['crawl_delay'] );
		if ( $wait > 0 ) {
			return array(
				'done'         => false,
				'waiting'      => true,
				'wait_seconds' => $wait,
				'message'      => "Politeness delay: waiting {$wait}s before next request (respecting crawl-delay of {$robots['crawl_delay']}s).",
				'fetched'      => 0,
			);
		}

		$endpoint = trailingslashit( $site->base_url ) . 'wp-json/wp/v2/' . $post_type;
		$endpoint = add_query_arg( array(
			'per_page' => self::BATCH_SIZE,
			'page'     => $page_num,
			'_fields'  => 'id,link,title,excerpt,content',
		), $endpoint );

		CCA_Robots::mark_request_made( $site_id );

		$response = wp_remote_get( $endpoint, array(
			'timeout'   => 25,
			'sslverify' => true,
			'headers'   => array( 'User-Agent' => 'ClientContentAuditor/1.0 (+' . home_url() . ')' ),
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );

		// REST API returns 400 with a rest_post_invalid_page_number style
		// error once you page past the last page - treat that as "done".
		if ( 400 === $code || 404 === $code ) {
			$type_index++;
			if ( isset( $post_types[ $type_index ] ) ) {
				update_option( 'cca_site_' . $site_id . '_type_index', $type_index );
				$wpdb->update( $sites_table, array( 'last_synced_page' => 0 ), array( 'id' => $site_id ) );
				return array(
					'done'       => false,
					'message'    => "Finished post type '{$post_type}', moving to next type.",
					'post_type'  => $post_type,
					'page'       => $page_num,
					'fetched'    => 0,
				);
			}

			delete_option( 'cca_site_' . $site_id . '_type_index' );
			$wpdb->update( $sites_table, array(
				'status'        => 'complete',
				'last_synced_at' => current_time( 'mysql' ),
			), array( 'id' => $site_id ) );

			return array(
				'done'    => true,
				'message' => 'Crawl complete for this site.',
				'fetched' => 0,
			);
		}

		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error( 'cca_bad_response', "Site returned HTTP {$code} at {$endpoint}" );
		}

		$body  = wp_remote_retrieve_body( $response );
		$posts = json_decode( $body, true );

		if ( ! is_array( $posts ) ) {
			return new WP_Error( 'cca_bad_json', 'Could not decode REST response.' );
		}

		$pages_table = CCA_DB::pages_table();
		$stored = 0;

		foreach ( $posts as $post ) {
			$title      = isset( $post['title']['rendered'] ) ? $post['title']['rendered'] : '';
			$excerpt    = isset( $post['excerpt']['rendered'] ) ? $post['excerpt']['rendered'] : '';
			$content    = isset( $post['content']['rendered'] ) ? $post['content']['rendered'] : '';
			$link       = isset( $post['link'] ) ? $post['link'] : '';
			$remote_id  = isset( $post['id'] ) ? absint( $post['id'] ) : 0;

			$title_clean   = wp_strip_all_tags( $title );
			$meta_clean    = trim( wp_strip_all_tags( $excerpt ) );
			$content_clean = CCA_SimHash::normalize( $content );

			$title_hash   = md5( strtolower( trim( $title_clean ) ) );
			$meta_hash    = $meta_clean !== '' ? md5( strtolower( $meta_clean ) ) : null;
			$content_hash = md5( $content_clean );
			$simhash      = CCA_SimHash::compute( $content );
			$bands        = CCA_SimHash::bands( $simhash );
			$word_count   = str_word_count( $content_clean );

			$wpdb->replace( $pages_table, array(
				'site_id'          => $site_id,
				'remote_id'        => $remote_id,
				'url'              => $link,
				'title'            => $title_clean,
				'meta_description' => $meta_clean,
				'content_text'     => $content_clean,
				'title_hash'       => $title_hash,
				'meta_hash'        => $meta_hash,
				'content_hash'     => $content_hash,
				'content_simhash'  => $simhash,
				'simhash_band1'    => $bands[0],
				'simhash_band2'    => $bands[1],
				'simhash_band3'    => $bands[2],
				'simhash_band4'    => $bands[3],
				'word_count'       => $word_count,
				'updated_at'       => current_time( 'mysql' ),
			) );

			$stored++;
		}

		$wpdb->update( $sites_table, array(
			'last_synced_page' => $page_num,
			'status'           => 'running',
		), array( 'id' => $site_id ) );

		return array(
			'done'      => false,
			'message'   => "Fetched page {$page_num} of '{$post_type}' ({$stored} posts).",
			'post_type' => $post_type,
			'page'      => $page_num,
			'fetched'   => $stored,
		);
	}
}
