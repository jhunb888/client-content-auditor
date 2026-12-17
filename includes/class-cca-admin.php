<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCA_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_cca_add_site', array( __CLASS__, 'handle_add_site' ) );
		add_action( 'admin_post_cca_delete_site', array( __CLASS__, 'handle_delete_site' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function menu() {
		add_menu_page(
			'Content Auditor',
			'Content Auditor',
			'manage_options',
			'cca-sites',
			array( __CLASS__, 'render_sites_page' ),
			'dashicons-search',
			26
		);
		add_submenu_page( 'cca-sites', 'Client Sites', 'Client Sites', 'manage_options', 'cca-sites', array( __CLASS__, 'render_sites_page' ) );
		add_submenu_page( 'cca-sites', 'Exact Duplicates', 'Exact Duplicates', 'manage_options', 'cca-exact', array( __CLASS__, 'render_exact_page' ) );
		add_submenu_page( 'cca-sites', 'Near-Duplicates', 'Near-Duplicates', 'manage_options', 'cca-near', array( __CLASS__, 'render_near_page' ) );
	}

	public static function assets( $hook ) {
		if ( strpos( $hook, 'cca-' ) === false ) {
			return;
		}
		wp_enqueue_script( 'cca-admin', CCA_PLUGIN_URL . 'admin/admin.js', array( 'jquery' ), CCA_VERSION, true );
		wp_localize_script( 'cca-admin', 'CCA', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'cca_admin' ),
		) );
		wp_enqueue_style( 'cca-admin', CCA_PLUGIN_URL . 'admin/admin.css', array(), CCA_VERSION );
	}

	public static function handle_add_site() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Insufficient permissions.' );
		}
		check_admin_referer( 'cca_add_site' );

		global $wpdb;
		$label      = sanitize_text_field( $_POST['label'] );
		$base_url   = untrailingslashit( esc_url_raw( $_POST['base_url'] ) );
		$post_types = sanitize_text_field( $_POST['post_types'] );
		$post_types = $post_types ? $post_types : 'posts';

		$wpdb->insert( CCA_DB::sites_table(), array(
			'label'      => $label,
			'base_url'   => $base_url,
			'post_types' => $post_types,
			'status'     => 'idle',
			'created_at' => current_time( 'mysql' ),
		) );

		wp_safe_redirect( admin_url( 'admin.php?page=cca-sites&added=1' ) );
		exit;
	}

	public static function handle_delete_site() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Insufficient permissions.' );
		}
		check_admin_referer( 'cca_delete_site' );

		global $wpdb;
		$site_id = absint( $_POST['site_id'] );

		$wpdb->delete( CCA_DB::sites_table(), array( 'id' => $site_id ) );
		$wpdb->delete( CCA_DB::pages_table(), array( 'site_id' => $site_id ) );
		delete_option( 'cca_site_' . $site_id . '_type_index' );

		wp_safe_redirect( admin_url( 'admin.php?page=cca-sites&deleted=1' ) );
		exit;
	}

	public static function render_sites_page() {
		global $wpdb;
		$sites = $wpdb->get_results( "SELECT * FROM " . CCA_DB::sites_table() . " ORDER BY id DESC" );
		$pages_table = CCA_DB::pages_table();
		?>
		<div class="wrap cca-wrap">
			<h1>Client Content Auditor — Sites</h1>

			<h2>Add a client site</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'cca_add_site' ); ?>
				<input type="hidden" name="action" value="cca_add_site" />
				<table class="form-table">
					<tr>
						<th><label for="label">Label</label></th>
						<td><input type="text" name="label" id="label" class="regular-text" placeholder="e.g. Native Pest Management" required /></td>
					</tr>
					<tr>
						<th><label for="base_url">Site URL</label></th>
						<td><input type="url" name="base_url" id="base_url" class="regular-text" placeholder="https://client-site.com" required />
						<p class="description">Must have the WordPress REST API enabled/public (default on most sites).</p></td>
					</tr>
					<tr>
						<th><label for="post_types">Post types</label></th>
						<td><input type="text" name="post_types" id="post_types" class="regular-text" placeholder="posts,pages" value="posts" />
						<p class="description">Comma-separated REST base names (e.g. posts, pages, or a custom post type's REST base).</p></td>
					</tr>
				</table>
				<?php submit_button( 'Add Site' ); ?>
			</form>

			<hr />

			<h2>Sites</h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th>Label</th><th>URL</th><th>Post Types</th><th>Pages Crawled</th><th>Status</th><th>Last Synced</th><th>Actions</th>
					</tr>
				</thead>
				<tbody>
				<?php if ( empty( $sites ) ) : ?>
					<tr><td colspan="7">No sites added yet.</td></tr>
				<?php else : foreach ( $sites as $site ) :
					$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$pages_table} WHERE site_id = %d", $site->id ) );
					?>
					<tr>
						<td><?php echo esc_html( $site->label ); ?></td>
						<td><a href="<?php echo esc_url( $site->base_url ); ?>" target="_blank"><?php echo esc_html( $site->base_url ); ?></a></td>
						<td><?php echo esc_html( $site->post_types ); ?></td>
						<td><?php echo intval( $count ); ?></td>
						<td><span class="cca-status cca-status-<?php echo esc_attr( $site->status ); ?>"><?php echo esc_html( $site->status ); ?></span></td>
						<td><?php echo $site->last_synced_at ? esc_html( $site->last_synced_at ) : '—'; ?></td>
						<td>
							<button class="button button-primary cca-toggle-crawl" data-site-id="<?php echo intval( $site->id ); ?>">Start Crawl</button>
							<span class="cca-batch-result" id="cca-batch-result-<?php echo intval( $site->id ); ?>"></span>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline" onsubmit="return confirm('Delete this site and all its crawled data?');">
								<?php wp_nonce_field( 'cca_delete_site' ); ?>
								<input type="hidden" name="action" value="cca_delete_site" />
								<input type="hidden" name="site_id" value="<?php echo intval( $site->id ); ?>" />
								<button type="submit" class="button button-link-delete">Delete</button>
							</form>
							<div class="cca-error-banner" id="cca-error-banner-<?php echo intval( $site->id ); ?>" style="display:none;"></div>
						</td>
					</tr>
				<?php endforeach; endif; ?>
				</tbody>
			</table>
			<p class="description">Click <strong>Start Crawl</strong> and it runs on its own — 20 posts per request, with a politeness delay between each (at least 3s, longer if the client's robots.txt specifies one). Click <strong>Stop Crawl</strong> anytime to halt it immediately; nothing keeps running server-side once you stop. Any error — a bad response, a timeout, a robots.txt block — stops the crawl automatically, pops up an alert, and stays logged in a red banner under that site's row until you start again.</p>
		</div>
		<?php
	}

	public static function render_exact_page() {
		$field = isset( $_GET['field'] ) ? sanitize_text_field( $_GET['field'] ) : 'content_hash';
		$groups = CCA_Duplicates::exact_groups( $field );
		?>
		<div class="wrap cca-wrap">
			<h1>Exact Duplicates</h1>
			<p>
				<a href="?page=cca-exact&field=title_hash" class="button <?php echo $field === 'title_hash' ? 'button-primary' : ''; ?>">Titles</a>
				<a href="?page=cca-exact&field=meta_hash" class="button <?php echo $field === 'meta_hash' ? 'button-primary' : ''; ?>">Meta Descriptions</a>
				<a href="?page=cca-exact&field=content_hash" class="button <?php echo $field === 'content_hash' ? 'button-primary' : ''; ?>">Full Content</a>
			</p>

			<?php if ( empty( $groups ) ) : ?>
				<p>No exact duplicates found for this field yet. Run some crawl batches first.</p>
			<?php else : ?>
				<p><?php echo count( $groups ); ?> duplicate group(s) found.</p>
				<?php foreach ( $groups as $hash => $rows ) : ?>
					<table class="widefat striped" style="margin-bottom:20px;">
						<thead><tr><th colspan="4">Group (<?php echo count( $rows ); ?> pages) — hash <code><?php echo esc_html( substr( $hash, 0, 10 ) ); ?>…</code></th></tr>
						<tr><th>Site ID</th><th>URL</th><th>Title</th><th>Word Count</th></tr></thead>
						<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<tr>
								<td><?php echo esc_html( $row->site_id ); ?></td>
								<td><a href="<?php echo esc_url( $row->url ); ?>" target="_blank"><?php echo esc_html( $row->url ); ?></a></td>
								<td><?php echo esc_html( $row->title ); ?></td>
								<td><?php echo esc_html( $row->word_count ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function render_near_page() {
		$threshold = isset( $_GET['threshold'] ) ? absint( $_GET['threshold'] ) : 8;
		$pairs = CCA_Duplicates::near_duplicate_pairs( $threshold );
		?>
		<div class="wrap cca-wrap">
			<h1>Near-Duplicates</h1>
			<form method="get">
				<input type="hidden" name="page" value="cca-near" />
				<label>Similarity threshold (max Hamming distance out of 64 bits, lower = stricter): </label>
				<input type="number" name="threshold" value="<?php echo intval( $threshold ); ?>" min="1" max="32" style="width:70px;" />
				<?php submit_button( 'Apply', 'secondary', 'submit', false ); ?>
			</form>
			<p class="description">Distance ≤ 4 ≈ 94%+ similar (near-identical). Distance ≤ 8 ≈ 88%+ similar (loosely related boilerplate). Start strict and loosen if you get too few results.</p>

			<?php if ( empty( $pairs ) ) : ?>
				<p>No near-duplicate pairs found at this threshold.</p>
			<?php else : ?>
				<p><?php echo count( $pairs ); ?> pair(s) found.</p>
				<table class="widefat striped">
					<thead><tr><th>Similarity</th><th>Page A</th><th>Page B</th></tr></thead>
					<tbody>
					<?php foreach ( $pairs as $pair ) : ?>
						<tr>
							<td><?php echo esc_html( $pair['similarity'] ); ?>%</td>
							<td>
								<a href="<?php echo esc_url( $pair['page1']->url ); ?>" target="_blank"><?php echo esc_html( $pair['page1']->title ); ?></a>
								<br><small>(site <?php echo esc_html( $pair['page1']->site_id ); ?>, <?php echo esc_html( $pair['page1']->word_count ); ?> words)</small>
							</td>
							<td>
								<a href="<?php echo esc_url( $pair['page2']->url ); ?>" target="_blank"><?php echo esc_html( $pair['page2']->title ); ?></a>
								<br><small>(site <?php echo esc_html( $pair['page2']->site_id ); ?>, <?php echo esc_html( $pair['page2']->word_count ); ?> words)</small>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}
}
