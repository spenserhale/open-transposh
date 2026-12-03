<?php

namespace Tests\Plugin;

use OpenTransposh\Plugin;
use PHPUnit\Framework\Attributes\DataProvider;
use WP_Query;
use WP_UnitTestCase;

/**
 * Tests for Plugin helper methods: google token generation, url splitting, and the translated search.
 */
class Plugin_Tests extends WP_UnitTestCase {

	/**
	 * Content of the posts the search tests look for, keyed by fixture name.
	 */
	private const SEARCH_FIXTURE_CONTENTS = array(
		'original'   => 'Hello world',
		'literal'    => 'salut',
		'unrelated'  => 'weather report',
		'apostrophe' => "it's raining",
		'accent'     => 'café au lait',
		'both'       => 'alpha beta gamma',
		'alpha'      => 'alpha only',
		'beta'       => 'beta only',
		'underscore' => 'foo_bar',
		'space'      => 'foo bar',
		'percent'    => '100%',
		'hundred'    => '100 things',
		'backslash'  => 'C:\path',
		'colonpath'  => 'C:path',
		'words'      => 'new road sun run',
	);

	/**
	 * The stored translation the search tests rely on: a visitor who types its translated text
	 * should find the post holding the original.
	 */
	private const SEARCH_FIXTURE_TRANSLATION = array(
		'original'   => 'Hello world',
		'translated' => 'salut',
	);

	/**
	 * Posts created for the current search test, keyed by fixture name.
	 *
	 * @var array<string, int>|null Null until a test asks for the fixtures.
	 */
	private ?array $search_fixture_ids = null;

	/**
	 * The global query vars before the test ran; the search reads and writes them.
	 *
	 * @var array
	 */
	private array $previous_global_query_vars;

	/**
	 * The plugin's target language before the test ran.
	 *
	 * @var mixed
	 */
	private $previous_target_language;

	/**
	 * Like the other tests in this suite, no parent::setUp() - the wp-phpunit
	 * fixture machinery is PHPUnit 12 incompatible; the post factory still works on its own.
	 */
	protected function setUp(): void {
		global $wp_query;
		$plugin = $this->get_plugin();

		$this->previous_global_query_vars = $wp_query->query_vars;
		$this->previous_target_language   = $plugin->target_language;
		// A CLI request carries no language in its URL, so pin the language the translation lookup filters on.
		$plugin->target_language = 'en';
	}

	/**
	 * Puts back what the search tests touch: the plugin's language, the global query vars, the hooks,
	 * the fixture posts and the stored translation.
	 */
	protected function tearDown(): void {
		global $wp_query, $wpdb;
		$plugin = $this->get_plugin();

		$plugin->target_language = $this->previous_target_language;
		$wp_query->query_vars    = $this->previous_global_query_vars;
		remove_action( 'pre_get_posts', array( $plugin, 'pre_post_search' ) );
		remove_action( 'posts_where_request', array( $plugin, 'posts_where_request' ) );

		foreach ( $this->search_fixture_ids ?? array() as $id ) {
			wp_delete_post( $id, true );
		}
		if ( null !== $this->search_fixture_ids ) {
			$wpdb->delete( $wpdb->prefix . \TRANSLATIONS_TABLE, self::SEARCH_FIXTURE_TRANSLATION + array( 'lang' => 'en' ) );
		}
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
	 * Searches whose clause must come out identical from every step of the SQL hardening
	 * (docs/plans/2026-12-03-search-sql-hardening.md).
	 *
	 * @return iterable<string, array> Typed term, the terms the plugin extracts, and the expected clause body, in that order.
	 */
	public static function search_clause_provider(): iterable {
		yield 'a plain word'                     => array(
			'hello',
			array( 'hello' ),
			'(' . self::like( '%hello%' ) . ')',
		);

		yield 'an apostrophe is escaped for SQL' => array(
			"it's",
			array( "it's" ),
			'(' . self::like( '%it\\\'s%' ) . ')',
		);

		yield 'a quoted phrase is one term, quotes removed' => array(
			'say "hi"',
			array( 'say', 'hi' ),
			'(' . self::like( '%say%' ) . ') AND (' . self::like( '%hi%' ) . ') OR ' . self::like( '%say \"hi\"%' ),
		);

		yield 'an accented word'                 => array(
			'café',
			array( 'café' ),
			'(' . self::like( '%café%' ) . ')',
		);

		yield 'a stored translation adds the original phrase' => array(
			'salut',
			array( 'salut' ),
			'(' . self::like( '%salut%' ) . ' OR ' . self::like( '%Hello world%' ) . ')',
		);

		// esc_like() adds a backslash before each metacharacter. prepare() then escapes that backslash,
		// so the SQL text shows two of them.
		yield 'an underscore is matched literally' => array(
			'x_y',
			array( 'x_y' ),
			'(' . self::like( '%x\\\\_y%' ) . ')',
		);

		yield 'a percent sign is matched literally' => array(
			'100%',
			array( '100%' ),
			'(' . self::like( '%100\\\\%%' ) . ')',
		);

		yield 'a backslash is matched literally' => array(
			'C:\path',
			array( 'C:\path' ),
			'(' . self::like( '%C:\\\\\\\\path%' ) . ')',
		);

		yield 'percent, underscore and backslash together' => array(
			'a%b_c\d',
			array( 'a%b_c\d' ),
			'(' . self::like( '%a\\\\%b\\\\_c\\\\\\\\d%' ) . ')',
		);
	}

	/**
	 * Search behavior that the SQL hardening deliberately changes; each case names the defect it pins.
	 *
	 * @return iterable<string, array> Typed term, the terms the plugin extracts, and the expected clause body, in that order.
	 */
	public static function search_clause_quirk_provider(): iterable {
		yield 'QUIRK: trim() strips a trailing r' => array(
			'foo_bar',
			array( 'foo_ba' ),
			'(' . self::like( '%foo\\\\_ba%' ) . ')',
		);

		yield 'QUIRK: trim() strips a leading n' => array(
			'new york',
			array( 'ew', 'york' ),
			'(' . self::like( '%ew%' ) . ') AND (' . self::like( '%york%' ) . ') OR ' . self::like( '%new york%' ),
		);

		yield 'QUIRK: trim() strips a leading n and a trailing r' => array(
			'run',
			array( 'u' ),
			'(' . self::like( '%u%' ) . ')',
		);

		yield 'QUIRK: trim() strips a leading backslash' => array(
			'\path',
			array( 'path' ),
			'(' . self::like( '%path%' ) . ')',
		);
	}

	/**
	 * Pins the clause for the searches that must survive every hardening step.
	 *
	 * @param string $typed          What the visitor typed in the search box.
	 * @param array  $expected_terms The terms the plugin extracts.
	 * @param string $expected_body  The search conditions between the outer parentheses, with {posts} for the posts table.
	 */
	#[DataProvider( 'search_clause_provider' )]
	public function testSearchClauseForTypedTerm( string $typed, array $expected_terms, string $expected_body ): void {
		$this->assert_search_clause( $typed, $expected_terms, $expected_body );
	}

	/**
	 * Pins the clause for the behaviors the hardening changes; each fix commits its new expectation.
	 *
	 * @param string $typed          What the visitor typed in the search box.
	 * @param array  $expected_terms The terms the plugin extracts.
	 * @param string $expected_body  The search conditions between the outer parentheses, with {posts} for the posts table.
	 */
	#[DataProvider( 'search_clause_quirk_provider' )]
	public function testSearchClauseQuirks( string $typed, array $expected_terms, string $expected_body ): void {
		$this->assert_search_clause( $typed, $expected_terms, $expected_body );
	}

	/**
	 * A sentence search treats the whole string as a single term.
	 */
	public function testSentenceSearchUsesTheWholeStringAsOneTerm(): void {
		$GLOBALS['wp_query']->query_vars['sentence'] = true;

		$this->assert_search_clause( 'hello world', array( 'hello world' ), '(' . self::like( '%hello world%' ) . ')' );
	}

	/**
	 * An exact search compares without the % wildcards.
	 */
	public function testExactSearchDropsTheWildcards(): void {
		$GLOBALS['wp_query']->query_vars['exact'] = true;

		$this->assert_search_clause(
			'hello world',
			array( 'hello', 'world' ),
			'(' . self::like( 'hello' ) . ') AND (' . self::like( 'world' ) . ') OR ' . self::like( 'hello world' )
		);
	}

	/**
	 * The reason the search code exists: a visitor searches in their own language and also
	 * finds the post whose original text translates to the term.
	 */
	public function testSearchFindsTheOriginalOfAStoredTranslation(): void {
		$this->search_fixtures();

		$this->assertSame( array( 'literal', 'original' ), $this->search_fixture_names_for( 'salut' ) );
	}

	/**
	 * Every term has to match a post; the posts matching only one term are left out.
	 */
	public function testSearchRequiresEveryTermToMatch(): void {
		$this->search_fixtures();

		$this->assertSame( array( 'both' ), $this->search_fixture_names_for( 'alpha beta' ) );
	}

	/**
	 * Apostrophes and accented characters survive the trip into SQL and back.
	 */
	public function testSearchMatchesQuotesAndAccents(): void {
		$this->search_fixtures();

		$this->assertSame( array( 'apostrophe' ), $this->search_fixture_names_for( "it's" ) );
		$this->assertSame( array( 'accent' ), $this->search_fixture_names_for( 'café' ) );
	}

	/**
	 * A term keeps its `%`, `_` and `\` all the way into the database: the search finds only the
	 * posts that contain those characters.
	 *
	 * @return iterable<string, array> Typed term and the names of the fixtures the search finds, in that order.
	 */
	public static function search_metacharacter_provider(): iterable {
		yield 'an underscore is matched literally' => array(
			'foo_bar',
			array( 'underscore' ),
		);

		yield 'a percent sign is matched literally' => array(
			'100%',
			array( 'percent' ),
		);

		yield 'a backslash is matched literally' => array(
			'C:\path',
			array( 'backslash' ),
		);
	}

	/**
	 * Pins the posts found for searches containing `%`, `_` or `\`.
	 *
	 * @param string $typed                  What the visitor typed in the search box.
	 * @param array  $expected_fixture_names Sorted names of the fixtures the search finds.
	 */
	#[DataProvider( 'search_metacharacter_provider' )]
	public function testSearchMatchesMetacharactersLiterally( string $typed, array $expected_fixture_names ): void {
		$this->search_fixtures();

		$this->assertSame( $expected_fixture_names, $this->search_fixture_names_for( $typed ) );
	}

	/**
	 * The posts a search finds today, for the behaviors the hardening changes; each fix commits its new expectation.
	 *
	 * @return iterable<string, array> Typed term and the names of the fixtures the search finds, in that order.
	 */
	public static function search_result_quirk_provider(): iterable {
		yield 'QUIRK: run is searched as u' => array(
			'run',
			array( 'accent', 'literal', 'words' ),
		);
	}

	/**
	 * Pins the posts found for the behaviors the hardening changes.
	 *
	 * @param string $typed                   What the visitor typed in the search box.
	 * @param array  $expected_fixture_names  Sorted names of the fixtures the search finds.
	 */
	#[DataProvider( 'search_result_quirk_provider' )]
	public function testSearchResultQuirks( string $typed, array $expected_fixture_names ): void {
		$this->search_fixtures();

		$this->assertSame( $expected_fixture_names, $this->search_fixture_names_for( $typed ) );
	}

	/**
	 * Asserts that the search for a typed term extracts the given terms and generates the given clause.
	 *
	 * @param string $typed          What the visitor typed in the search box.
	 * @param array  $expected_terms The terms the plugin extracts.
	 * @param string $expected_body  The search conditions between the outer parentheses, with {posts} for the posts table.
	 */
	private function assert_search_clause( string $typed, array $expected_terms, string $expected_body ): void {
		$this->search_fixtures();
		$clause = $this->search_clause_for( $typed );

		$this->assertSame( $expected_terms, $GLOBALS['wp_query']->query_vars['search_terms'] );
		$this->assertSame(
			str_replace( '{posts}', $GLOBALS['wpdb']->posts, " AND ({$expected_body})  AND ({posts}.post_password = '') " ),
			$clause
		);
	}

	/**
	 * Generates the search clause the way a site search does: the term arrives slashed
	 * (wp_magic_quotes() slashes $_GET['s']), pre_post_search() takes it off the query, and
	 * posts_where_request() builds the SQL from the global query vars.
	 *
	 * @param string $typed What the visitor typed in the search box.
	 *
	 * @return string The clause, with prepare()'s placeholder mask removed so it reads as plain SQL.
	 */
	private function search_clause_for( string $typed ): string {
		global $wp_query, $wpdb;

		$plugin = $this->get_plugin();

		$wp_query->query_vars['s'] = wp_slash( $typed );
		$this->get_plugin()->pre_post_search( $wp_query );

		[ $clause, $errors ] = $this->call_capturing_errors( static fn(): string => $plugin->posts_where_request( '' ) );
		$this->assertEmpty( $errors, 'Expected no deprecations or warnings, got: ' . implode( ', ', $errors ) );

		return $wpdb->remove_placeholder_escape( $clause );
	}

	/**
	 * Renders the comparison the plugin makes for one LIKE pattern, as it appears in the generated SQL.
	 *
	 * @param string $pattern The pattern as SQL text, already escaped for the string literal.
	 *
	 * @return string The title and content comparisons joined with OR.
	 */
	private static function like( string $pattern ): string {
		return "({posts}.post_title LIKE '{$pattern}') OR ({posts}.post_content LIKE '{$pattern}')";
	}

	/**
	 * Runs a real WordPress search with the plugin's override hooked the way the plugin hooks it
	 * when enable_search_translate is on, and returns the names of the fixtures it finds.
	 *
	 * @param string $typed What the visitor typed in the search box.
	 *
	 * @return string[] Sorted fixture names.
	 */
	private function search_fixture_names_for( string $typed ): array {
		$plugin = $this->get_plugin();
		add_action( 'pre_get_posts', array( $plugin, 'pre_post_search' ) );
		add_action( 'posts_where_request', array( $plugin, 'posts_where_request' ) );

		$query = new WP_Query(
			array(
				's'              => wp_slash( $typed ),
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
			)
		);

		$found_ids = array_map( 'intval', wp_list_pluck( $query->posts, 'ID' ) );
		$names     = array_keys( array_intersect( $this->search_fixture_ids, $found_ids ) );
		sort( $names );

		return $names;
	}

	/**
	 * Creates the search fixtures once per test: the posts and the stored translation.
	 */
	private function search_fixtures(): void {
		global $wpdb;

		if ( null !== $this->search_fixture_ids ) {
			return;
		}

		$this->search_fixture_ids = array();
		foreach ( self::SEARCH_FIXTURE_CONTENTS as $name => $content ) {
			$created = self::factory()->post->create(
				array(
					// A neutral title, so that only the content decides what a search finds.
					'post_title'   => 'Search sample ' . count( $this->search_fixture_ids ),
					// The factory hands the fields to wp_insert_post(), which expects them slashed.
					'post_content' => wp_slash( $content ),
					'post_status'  => 'publish',
				)
			);
			$this->assertIsInt( $created, "fixture '{$name}' must be created" );
			$this->search_fixture_ids[ $name ] = $created;
		}

		$wpdb->insert(
			$wpdb->prefix . \TRANSLATIONS_TABLE,
			self::SEARCH_FIXTURE_TRANSLATION + array(
				'lang'          => 'en',
				'translated_by' => 'auto',
				'source'        => 1,
			)
		);
	}
}
