<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 64-bit SimHash over word shingles.
 *
 * Why SimHash instead of raw pairwise diffing:
 * Comparing every page's content against every other page is O(n^2) -
 * at 3,000 pages per client site that is already ~4.5 million comparisons
 * per site, before even comparing across sites. SimHash instead compresses
 * each page into a single 64-bit fingerprint where similar content produces
 * fingerprints that differ in only a few bits (measured by Hamming distance).
 *
 * To find near-duplicates without comparing every pair, the 64-bit hash is
 * split into 4 x 16-bit "bands". Two pages can only be near-duplicates if
 * they share at least one band exactly (pigeonhole principle: if two 64-bit
 * hashes differ by only a handful of bits, they can't differ in all 4 bands
 * at once). So we index pages by band value and only run the more precise
 * Hamming distance check within same-band groups - turning an O(n^2) problem
 * into an indexed lookup.
 */
class CCA_SimHash {

	const BITS = 64;

	/**
	 * Normalize text: lowercase, strip punctuation, collapse whitespace.
	 */
	public static function normalize( $text ) {
		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES );
		$text = strtolower( $text );
		$text = preg_replace( '/[^a-z0-9\s]/', ' ', $text );
		$text = preg_replace( '/\s+/', ' ', $text );
		return trim( $text );
	}

	/**
	 * Build word shingles (n-grams) from normalized text.
	 */
	public static function shingles( $normalized_text, $n = 4 ) {
		$words = explode( ' ', $normalized_text );
		$words = array_filter( $words );
		$words = array_values( $words );

		if ( count( $words ) < $n ) {
			return array( implode( ' ', $words ) );
		}

		$shingles = array();
		$count    = count( $words );
		for ( $i = 0; $i <= $count - $n; $i++ ) {
			$shingles[] = implode( ' ', array_slice( $words, $i, $n ) );
		}
		return $shingles;
	}

	/**
	 * Compute 64-bit SimHash fingerprint for a block of text.
	 * Returns an unsigned integer (as string, since PHP ints on 32-bit
	 * builds can't hold 64 bits reliably - but on typical 64-bit shared
	 * hosting PHP builds this is a native int).
	 */
	public static function compute( $text ) {
		$normalized = self::normalize( $text );
		$shingles   = self::shingles( $normalized );

		if ( empty( $shingles ) ) {
			return 0;
		}

		$vector = array_fill( 0, self::BITS, 0 );

		foreach ( $shingles as $shingle ) {
			// md5 gives us 128 bits; fold to 64 bits by taking first 16 hex chars.
			$hash_hex = substr( md5( $shingle ), 0, 16 );
			$bits     = self::hex_to_bit_array( $hash_hex );

			for ( $i = 0; $i < self::BITS; $i++ ) {
				if ( $bits[ $i ] === 1 ) {
					$vector[ $i ] += 1;
				} else {
					$vector[ $i ] -= 1;
				}
			}
		}

		$fingerprint = 0;
		for ( $i = 0; $i < self::BITS; $i++ ) {
			if ( $vector[ $i ] > 0 ) {
				$fingerprint |= ( 1 << $i );
			}
		}

		return $fingerprint;
	}

	private static function hex_to_bit_array( $hex_16 ) {
		$bits = array();
		for ( $i = 0; $i < strlen( $hex_16 ); $i++ ) {
			$nibble = hexdec( $hex_16[ $i ] );
			for ( $b = 3; $b >= 0; $b-- ) {
				$bits[] = ( $nibble >> $b ) & 1;
			}
		}
		return $bits; // 64 bits total (16 hex chars * 4 bits)
	}

	/**
	 * Split a 64-bit fingerprint into 4 x 16-bit bands for LSH bucketing.
	 * Returns array of 4 unsigned 16-bit ints.
	 */
	public static function bands( $fingerprint ) {
		return array(
			( $fingerprint >> 48 ) & 0xFFFF,
			( $fingerprint >> 32 ) & 0xFFFF,
			( $fingerprint >> 16 ) & 0xFFFF,
			$fingerprint & 0xFFFF,
		);
	}

	/**
	 * Hamming distance between two 64-bit fingerprints.
	 * Uses decbin() rather than a shift-and-mask loop because PHP's >>
	 * is an arithmetic (sign-extending) shift - for negative fingerprints
	 * (bit 63 set) a naive "shift until zero" loop never terminates.
	 * decbin() on a 64-bit PHP build correctly returns the 64-bit two's
	 * complement bit string for negative integers.
	 */
	public static function hamming_distance( $a, $b ) {
		$xor = $a ^ $b;
		$bits = decbin( $xor );
		// Pad/trim to exactly 64 bits then count 1s.
		if ( strlen( $bits ) > 64 ) {
			$bits = substr( $bits, -64 );
		}
		return substr_count( $bits, '1' );
	}

	/**
	 * Convert Hamming distance to an approximate similarity percentage.
	 */
	public static function similarity_percent( $distance ) {
		return round( ( ( self::BITS - $distance ) / self::BITS ) * 100, 1 );
	}
}
