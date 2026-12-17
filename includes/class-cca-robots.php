<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fetches and respects a client site's robots.txt: honors any Disallow
 * rules that would cover /wp-json/ (or the specific REST endpoint we're
 * about to hit) and any Crawl-delay directive. Results are cached via
 * transient so we're not re-fetching robots.txt on every single batch.
 */
class CCA_Robots {

	const CACHE_TTL = 6 * HOUR_IN_SECONDS;
	const DEFAULT_MIN_DELAY = 3; // seconds, applied even if robots.txt has no crawl-delay.

	/**
	 * Returns array( 'allowed' => bool, 'crawl_delay' => int, 'reason' => string )
	 */
	public static function check( $base_url, $path_to_check ) {
		$cache_key = 'cca_robots_' . md5( $base_url );
		$parsed    = get_transient( $cache_key );

		if ( false === $parsed ) {
			$parsed = self::fetch_and_parse( $base_url );
			set_transient( $cache_key, $parsed, self::CACHE_TTL );
		}

		$allowed = self::path_allowed( $parsed['disallow'], $path_to_check );
		$delay   = max( (int) $parsed['crawl_delay'], self::DEFAULT_MIN_DELAY );

		return array(
			'allowed'     => $allowed,
			'crawl_delay' => $delay,
			'reason'      => $allowed ? '' : "Path '{$path_to_check}' is disallowed by {$base_url}/robots.txt",
		);
	}

	private static function fetch_and_parse( $base_url ) {
		$default = array( 'disallow' => array(), 'crawl_delay' => 0 );

		$robots_url = trailingslashit( $base_url ) . 'robots.txt';
		$response   = wp_remote_get( $robots_url, array( 'timeout' => 10 ) );

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			// No robots.txt or unreachable - treat as no restrictions, but
			// still apply our own default politeness delay.
			return $default;
		}

		$body  = wp_remote_retrieve_body( $response );
		$lines = preg_split( '/\r\n|\r|\n/', $body );

		$disallow    = array();
		$crawl_delay = 0;
		$applies     = false; // only collect rules under User-agent: * (or our own UA)

		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line || strpos( $line, '#' ) === 0 ) {
				continue;
			}

			if ( preg_match( '/^User-agent:\s*(.+)$/i', $line, $m ) ) {
				$ua = trim( $m[1] );
				$applies = ( '*' === $ua || stripos( $ua, 'ClientContentAuditor' ) !== false );
				continue;
			}

			if ( ! $applies ) {
				continue;
			}

			if ( preg_match( '/^Disallow:\s*(.*)$/i', $line, $m ) ) {
				$rule = trim( $m[1] );
				if ( '' !== $rule ) {
					$disallow[] = $rule;
				}
				continue;
			}

			if ( preg_match( '/^Crawl-delay:\s*(\d+)/i', $line, $m ) ) {
				$crawl_delay = max( $crawl_delay, (int) $m[1] );
			}
		}

		return array( 'disallow' => $disallow, 'crawl_delay' => $crawl_delay );
	}

	private static function path_allowed( $disallow_rules, $path_to_check ) {
		foreach ( $disallow_rules as $rule ) {
			// Basic prefix matching, which covers the vast majority of
			// real-world robots.txt rules (full wildcard/regex support in
			// robots.txt is inconsistent across sites anyway).
			$rule_pattern = str_replace( '*', '', $rule );
			if ( '' !== $rule_pattern && strpos( $path_to_check, $rule_pattern ) === 0 ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Enforces the minimum delay between requests to a given site by
	 * storing the last request timestamp. Returns true if we're clear to
	 * proceed, or the number of seconds still to wait if not.
	 */
	public static function seconds_until_next_allowed( $site_id, $crawl_delay ) {
		$last = get_option( 'cca_site_' . $site_id . '_last_request_at', 0 );
		$elapsed = time() - (int) $last;
		$remaining = $crawl_delay - $elapsed;
		return max( 0, $remaining );
	}

	public static function mark_request_made( $site_id ) {
		update_option( 'cca_site_' . $site_id . '_last_request_at', time() );
	}
}
