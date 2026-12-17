<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCA_Duplicates {

	/**
	 * Exact duplicates: group pages sharing the same hash for the given field.
	 * $field is one of: title_hash, meta_hash, content_hash
	 */
	public static function exact_groups( $field = 'content_hash', $site_ids = array() ) {
		global $wpdb;
		$pages_table = CCA_DB::pages_table();

		if ( ! in_array( $field, array( 'title_hash', 'meta_hash', 'content_hash' ), true ) ) {
			$field = 'content_hash';
		}

		$where = "WHERE {$field} IS NOT NULL AND {$field} != ''";
		if ( ! empty( $site_ids ) ) {
			$ids   = implode( ',', array_map( 'absint', $site_ids ) );
			$where .= " AND site_id IN ({$ids})";
		}

		$hash_list = $wpdb->get_col(
			"SELECT {$field} FROM {$pages_table} {$where}
			 GROUP BY {$field} HAVING COUNT(*) > 1"
		);

		if ( empty( $hash_list ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $hash_list ), '%s' ) );
		$sql = "SELECT id, site_id, url, title, meta_description, word_count, {$field} AS hash_val
				FROM {$pages_table}
				WHERE {$field} IN ({$placeholders})
				ORDER BY {$field}";

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $hash_list ) );

		$groups = array();
		foreach ( $rows as $row ) {
			$groups[ $row->hash_val ][] = $row;
		}

		return $groups;
	}

	/**
	 * Near-duplicates via SimHash banding (LSH).
	 *
	 * Instead of comparing every page to every other page, we only compare
	 * pages that share at least one of the 4 SimHash bands - this is what
	 * keeps the check fast at 2,000-5,000+ pages per site. Within each
	 * shared-band candidate group we compute the real Hamming distance and
	 * keep pairs at or below the similarity threshold.
	 *
	 * @param int $threshold_distance Max Hamming distance out of 64 bits to
	 *                                still count as "near-duplicate".
	 *                                6-8 is a reasonable starting point
	 *                                (roughly 88-91%+ similar).
	 */
	public static function near_duplicate_pairs( $threshold_distance = 8, $site_ids = array() ) {
		global $wpdb;
		$pages_table = CCA_DB::pages_table();

		$where = "WHERE content_simhash IS NOT NULL";
		if ( ! empty( $site_ids ) ) {
			$ids   = implode( ',', array_map( 'absint', $site_ids ) );
			$where .= " AND site_id IN ({$ids})";
		}

		$candidate_pairs = array();

		foreach ( array( 'simhash_band1', 'simhash_band2', 'simhash_band3', 'simhash_band4' ) as $band_col ) {
			$where_p1 = str_replace( 'content_simhash', 'p1.content_simhash', $where );
			$where_p1 = str_replace( 'site_id', 'p1.site_id', $where_p1 );
			$where_p2 = str_replace( 'content_simhash', 'p2.content_simhash', $where );
			$where_p2 = str_replace( 'site_id', 'p2.site_id', $where_p2 );
			$where_p2 = str_replace( 'WHERE', 'AND', $where_p2 );

			$sql = "SELECT p1.id AS id1, p2.id AS id2
					FROM {$pages_table} p1
					JOIN {$pages_table} p2
						ON p1.{$band_col} = p2.{$band_col}
						AND p1.id < p2.id
					{$where_p1}
					{$where_p2}";

			$results = $wpdb->get_results( $sql );
			foreach ( $results as $r ) {
				$candidate_pairs[ $r->id1 . '-' . $r->id2 ] = array( $r->id1, $r->id2 );
			}
		}

		if ( empty( $candidate_pairs ) ) {
			return array();
		}

		// Pull the simhash + display fields for every page involved in any
		// candidate pair, then compute real Hamming distance in PHP.
		$ids = array();
		foreach ( $candidate_pairs as $pair ) {
			$ids[ $pair[0] ] = true;
			$ids[ $pair[1] ] = true;
		}
		$ids = array_keys( $ids );

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, site_id, url, title, content_simhash, word_count FROM {$pages_table} WHERE id IN ({$placeholders})",
			$ids
		) );

		$by_id = array();
		foreach ( $rows as $row ) {
			$by_id[ $row->id ] = $row;
		}

		$final_pairs = array();
		foreach ( $candidate_pairs as $pair ) {
			list( $id1, $id2 ) = $pair;
			if ( ! isset( $by_id[ $id1 ] ) || ! isset( $by_id[ $id2 ] ) ) {
				continue;
			}
			$distance = CCA_SimHash::hamming_distance(
				(int) $by_id[ $id1 ]->content_simhash,
				(int) $by_id[ $id2 ]->content_simhash
			);

			if ( $distance <= $threshold_distance ) {
				$final_pairs[] = array(
					'page1'      => $by_id[ $id1 ],
					'page2'      => $by_id[ $id2 ],
					'distance'   => $distance,
					'similarity' => CCA_SimHash::similarity_percent( $distance ),
				);
			}
		}

		// Sort most-similar first.
		usort( $final_pairs, function( $a, $b ) {
			return $a['distance'] <=> $b['distance'];
		} );

		return $final_pairs;
	}
}
