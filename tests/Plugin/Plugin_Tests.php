<?php

namespace Tests\Plugin;

use OpenTransposh\Plugin;
use PHPUnit\Framework\Attributes\DataProvider;
use WP_UnitTestCase;

/**
 * Tests for Plugin helper methods: google token generation and url splitting.
 */
class Plugin_Tests extends WP_UnitTestCase {

	/**
	 * Like the other tests in this suite, no parent::setUp() - the wp-phpunit
	 * fixture machinery is PHPUnit 12 incompatible and these tests need no fixtures.
	 */
	protected function setUp(): void {
	}

	/**
	 * @return Plugin the shared plugin instance created on plugin load
	 */
	private function get_plugin(): Plugin {
		return Plugin::get_instance();
	}

	/**
	 * Runs a callback with all errors captured instead of reported
	 *
	 * @param callable $callback
	 *
	 * @return array [ mixed result, string[] error messages ]
	 */
	private function call_capturing_errors( callable $callback ): array {
		$errors = [];
		set_error_handler( static function ( int $errno, string $errstr ) use ( &$errors ): bool {
			$errors[] = $errstr;

			return true;
		}, E_ALL );
		try {
			$result = $callback();
		} finally {
			restore_error_handler();
		}

		return [ $result, $errors ];
	}

	public static function google_token_seeds_provider(): iterable {
		// Goldens generated from the pre-fix implicit-truncation expression, cross-checked on PHP 8.4.
		yield 'transposh seed' => [ 'somestring', '406448.272554134', '705125.848341' ];
		yield 'synthetic seed' => [ 'somestring', '123456.78901234', '542033.632593' ];
	}

	#[DataProvider( 'google_token_seeds_provider' )]
	public function testGoogleTokenMatchesIntegerMathWithoutDeprecation( string $input, string $seed, string $expected_token ) {
		$plugin = $this->get_plugin();

		[ $token, $errors ] = $this->call_capturing_errors( static fn(): string => $plugin->iq( $input, $seed ) );

		$this->assertEmpty( $errors, 'Expected no deprecations, got: ' . implode( ', ', $errors ) );
		$this->assertSame( $expected_token, $token );
	}

	public function testSplitUrlHandlesPathlessUrlWithoutWarning() {
		$plugin = $this->get_plugin();
		$home   = get_option( 'home' );

		[ $parts, $errors ] = $this->call_capturing_errors( static fn(): array => $plugin->split_url( $home ) );

		$this->assertEmpty( $errors, 'Expected no deprecations or warnings, got: ' . implode( ', ', $errors ) );
		$this->assertSame( [], $parts );
	}

	public function testSplitUrlStillSplitsUrlWithPath() {
		$plugin = $this->get_plugin();
		$home   = get_option( 'home' );

		[ $parts, $errors ] = $this->call_capturing_errors( static fn(): array => $plugin->split_url( $home . '/about/team-work' ) );

		$this->assertEmpty( $errors, 'Expected no deprecations or warnings, got: ' . implode( ', ', $errors ) );
		$this->assertContains( 'about', $parts );
		$this->assertContains( 'team-work', $parts );
		$this->assertContains( 'team work', $parts );
	}

	/**
	 * WordPress 7.0 deprecates addslashes_gpc() (Trac r61590). posts_where_request() used it
	 * to slash every term it interpolates into its LIKE clauses - once per search term and
	 * once per matching stored original - so both call sites must use wp_slash() and keep
	 * escaping quotes the same way.
	 */
	public function testPostsWhereRequestSlashesTermsWithoutDeprecatedAddslashesGpc(): void {
		global $wpdb, $wp_query;
		$plugin            = $this->get_plugin();
		$translation_table = $wpdb->prefix . \TRANSLATIONS_TABLE;

		// a CLI request carries no language in its URL, so pin the language the stored row must have
		$previous_target_language = $plugin->target_language;
		$plugin->target_language   = 'en';

		// the second call site only runs for a stored translation that contains the search term
		$inserted = $wpdb->insert(
			$translation_table,
			array(
				'original'      => 'It\'s "quoted" world',
				'lang'          => 'en',
				'translated'    => "it's",
				'translated_by' => 'auto',
				'source'        => 1,
			)
		);
		$this->assertNotFalse( $inserted, 'the fixture row must be inserted: ' . $wpdb->last_error );

		$previous_query_vars      = $wp_query->query_vars;
		$wp_query->query_vars['s'] = "it's";
		$plugin->pre_post_search( $wp_query );

		try {
			[ $where, $errors ] = $this->call_capturing_errors( static fn(): string => $plugin->posts_where_request( '' ) );
		} finally {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$translation_table} WHERE original = %s", 'It\'s "quoted" world' ) );
			$wp_query->query_vars    = $previous_query_vars;
			$plugin->target_language = $previous_target_language;
		}

		$this->assertEmpty( $errors, 'Expected no deprecations, got: ' . implode( ', ', $errors ) );
		$this->assertStringContainsString( "LIKE '%it\\'s%'", $where, 'the search term must still be slashed' );
		$this->assertStringContainsString( 'LIKE \'%It\\\'s \"quoted\" world%\'', $where, 'the matching stored original must still be slashed' );
	}
}
