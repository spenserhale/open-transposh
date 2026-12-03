<?php

namespace Tests\Database;

use OpenTransposh\Database;
use OpenTransposh\Plugin;
use PHPUnit\Framework\Attributes\DataProvider;
use WP_UnitTestCase;

/**
 * Test the translation database access layer.
 */
class Database_Tests extends WP_UnitTestCase {

	/**
	 * @var Plugin the plugin instance activated in tests/bootstrap.php
	 */
	protected Plugin $plugin;

	/**
	 * Sets up the fixture, for example, opens a network connection.
	 * This method is called before a test is executed.
	 * Note: parent::setUp() is intentionally not called, see tests/Core/Utilities_Tests.php.
	 *
	 * @access protected
	 */
	protected function setUp(): void {
		$this->plugin = Plugin::get_instance();
		// never let a human translation trigger a live backup from within the tests
		$this->plugin->options->transposh_backup_schedule = 1;
	}

	/**
	 * Tears down the fixture.
	 * Note: parent::tearDown() is intentionally not called, see setUp() above.
	 *
	 * @access protected
	 */
	protected function tearDown(): void {
		global $wpdb;
		unset( $_POST['items'], $_POST['ln0'], $_POST['sr0'], $_POST['tk0'], $_POST['tr0'] );
		$wpdb->query( 'DELETE FROM ' . $this->translation_table() );
		$wpdb->query( 'DELETE FROM ' . $this->translation_log_table() );
		wp_set_current_user( 0 );
	}

	private function translation_table(): string {
		global $wpdb;

		return $wpdb->prefix . \TRANSLATIONS_TABLE;
	}

	private function translation_log_table(): string {
		global $wpdb;

		return $wpdb->prefix . \TRANSLATIONS_LOG;
	}

	/**
	 * Issue #27 - on a fresh install the SHOW INDEX introspection used to run before
	 * dbDelta() created the tables, filling the logs with "table doesn't exist" errors.
	 */
	public function testSetupDbCreatesMissingTablesWithoutQueryErrors() {
		global $wpdb, $EZSQL_ERROR;
		$translation_table     = $this->translation_table();
		$translation_log_table = $this->translation_log_table();
		$wpdb->query( "DROP TABLE IF EXISTS {$translation_table}" );
		$wpdb->query( "DROP TABLE IF EXISTS {$translation_log_table}" );

		// snapshot the recorded query errors: the SHOW TABLES assertions below would
		// otherwise overwrite last_error and hide a missing-table error from setup (#27)
		$errors_before = is_array( $EZSQL_ERROR ) ? count( $EZSQL_ERROR ) : 0;

		$this->plugin->database->setup_db( true );

		$this->assertSame( $translation_table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $translation_table ) ) );
		$this->assertSame( $translation_log_table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $translation_log_table ) ) );
		$this->assertSame( '', $wpdb->last_error );
		// dbDelta() itself records a benign DESCRIBE error per table it creates (core probes the
		// missing table first). The #27 regression this test pins is OUR code querying missing
		// tables, so assert none of the newly recorded errors come from the setup queries.
		$after_errors = is_array( $EZSQL_ERROR ) ? array_slice( $EZSQL_ERROR, $errors_before ) : array();
		foreach ( $after_errors as $recorded_error ) {
			$this->assertStringNotContainsString( 'SHOW INDEX', (string) $recorded_error['query'], 'setup_db() must not introspect indexes of missing tables (#27)' );
			$this->assertStringNotContainsString( 'DROP PRIMARY KEY', (string) $recorded_error['query'], 'setup_db() must not alter missing tables (#27)' );
		}
	}

	/**
	 * Issue #13b - posted parameters are guarded before they are read.
	 */
	public function testUpdateTranslationRejectsMissingPostedParams() {
		unset( $_POST['items'], $_POST['ln0'], $_POST['sr0'] );
		$_POST['tk0'] = 'Orphan token';
		$_POST['tr0'] = 'Orphan translation';

		$this->assertNull( $this->plugin->database->update_translation( 'test-translator' ) );
		$this->assertSame( '', $GLOBALS['wpdb']->last_error );
	}

	/**
	 * Issue #13b - $items is a count of posted items, garbage must not drive the loop.
	 */
	public function testUpdateTranslationRejectsNonNumericItemCount() {
		global $wpdb;
		$_POST['items'] = 'garbage not a count';
		$_POST['ln0']   = 'en';
		$_POST['sr0']   = '0';
		$_POST['tk0']   = 'Never stored';
		$_POST['tr0']   = 'Never stored either';

		$this->assertNull( $this->plugin->database->update_translation( 'test-translator' ) );
		$this->assertSame(
			0,
			(int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->translation_table()} WHERE original = %s", 'Never stored' ) )
		);
	}

	/**
	 * The upgrade path from pre-2.0 schemas: a table still carrying the legacy
	 * VARCHAR(255) primary key must get the widened TEXT column and lose the primary
	 * key, MySQL would reject dbDelta's conversion while the full-column primary key
	 * exists (error 1170).
	 */
	/**
	 * The posted item language is interpolated into the raw WHERE/VALUES SQL: an
	 * unescaped quote must not turn `(original=... AND lang=...)` into a match-all
	 * that deletes every translation (Opus review of PR #35; reachable unauthenticated
	 * through the nopriv OHT callback, which skips the editable-language check).
	 */
	public function testUpdateTranslationEscapesQuotesInPostedLanguage() {
		global $wpdb;
		$wpdb->insert(
			$this->translation_table(),
			array(
				'original'      => 'Unrelated seed phrase',
				'lang'          => 'de',
				'translated'    => 'Unbezogene Saatphrase',
				'translated_by' => 'auto',
				'source'        => 1,
			)
		);
		$_POST['items'] = '1';
		$_POST['ln0']   = "fr' OR '1'='1";
		$_POST['sr0']   = '1';
		$_POST['tk0']   = 'Injected phrase';
		$_POST['tr0']   = 'Phrase injectee';

		// 'OHT' mirrors the unauthenticated callback path, where $by skips the permission gate.
		$this->assertNull( $this->plugin->database->update_translation( 'OHT' ) );

		$this->assertSame( '', $wpdb->last_error, 'the injected quote must not break or rewrite the query' );
		// the seeded unrelated row must survive the DELETE whose WHERE clause was targeted
		$this->assertSame(
			'Unbezogene Saatphrase',
			$wpdb->get_var( $wpdb->prepare( "SELECT translated FROM {$this->translation_table()} WHERE original = %s AND lang = %s", 'Unrelated seed phrase', 'de' ) )
		);
		// exactly the seed row and the one new item row exist - no mass effect
		$this->assertSame(
			2,
			(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->translation_table()}" )
		);

		unset( $_POST['items'], $_POST['ln0'], $_POST['sr0'], $_POST['tk0'], $_POST['tr0'] );
	}

	public function testSetupDbUpgradesLegacyTableWithPrimaryKey() {
		global $wpdb;
		$translation_table = $this->translation_table();
		$wpdb->query( "DROP TABLE IF EXISTS {$translation_table}" );
		// the current create statement from setup_db(), with original as VARCHAR(255)
		// and the 2010-era full-column primary key.
		$wpdb->query( "CREATE TABLE {$translation_table} (
                    original VARCHAR(255) NOT NULL,
                    lang CHAR(5) NOT NULL,
                    translated TEXT,
                    translated_by VARCHAR(45),
                    source TINYINT NOT NULL,
                    timestamp TIMESTAMP,
                    PRIMARY KEY (original,lang),
                    KEY original (original(6),lang)
                    ) DEFAULT CHARSET=utf8 COLLATE=utf8_bin" );
		// setup_db( $force = true ) reruns the schema setup even when the db version matches.
		$this->plugin->database->setup_db( true );

		$original_column = $wpdb->get_row( "SHOW COLUMNS FROM {$translation_table} LIKE 'original'" );
		// charset conversion servers (MariaDB) report the widened column as mediumtext,
		// what matters is the TEXT family - the legacy VARCHAR(255) must be gone.
		$this->assertStringContainsString( 'text', (string) $original_column->Type );
		$this->assertStringNotContainsString( 'varchar', (string) $original_column->Type );
		$this->assertCount( 0, $wpdb->get_results( "SHOW INDEX FROM {$translation_table} WHERE Key_name='PRIMARY'" ) );
		$this->assertSame( '', $wpdb->last_error );

		// leave the normal schema behind for the rest of the suite
		$wpdb->query( "DROP TABLE IF EXISTS {$translation_table}" );
		$this->plugin->database->setup_db( true );
	}

	/**
	 * The update sequence behind the Ajax path must still insert, archive and overwrite.
	 */
	public function testUpdateTranslationAppliesNewHumanTranslationAndArchivesOldValue() {
		global $wpdb;
		// a pre-existing automatic translation that the update will overwrite and archive
		$wpdb->insert(
			$this->translation_table(),
			array(
				'original'     => 'Hello world',
				'lang'         => 'en',
				'translated'   => 'Hola',
				'translated_by' => 'auto',
				'source'       => 1,
			)
		);
		$_POST['items'] = '1';
		$_POST['ln0']   = 'en';
		$_POST['sr0']   = '0';
		$_POST['tk0']   = 'Hello world';
		$_POST['tr0']   = 'Hello';

		$this->assertNull( $this->plugin->database->update_translation( 'test-translator' ) );

		// the main table now holds the human translation
		$this->assertSame(
			'Hello',
			$wpdb->get_var( $wpdb->prepare( "SELECT translated FROM {$this->translation_table()} WHERE original = %s AND lang = %s", 'Hello world', 'en' ) )
		);
		$this->assertSame(
			'0',
			(string) $wpdb->get_var( $wpdb->prepare( "SELECT source FROM {$this->translation_table()} WHERE original = %s AND lang = %s", 'Hello world', 'en' ) )
		);
		// the overwritten automatic translation was copied to the log first
		$this->assertSame(
			'Hola',
			$wpdb->get_var( $wpdb->prepare( "SELECT translated FROM {$this->translation_log_table()} WHERE original = %s AND lang = %s", 'Hello world', 'en' ) )
		);
		$this->assertSame( '', $wpdb->last_error );
	}

	/**
	 * Issue #29 - an empty or malformed timestamp must never reach a DELETE query.
	 *
	 * @param string $bad_timestamp timestamp as posted by a client
	 */
	#[DataProvider( 'invalidTimestampProvider' )]
	public function testDeleteHistoryRejectsBadTimestamps( string $bad_timestamp ) {
		global $wpdb;
		// 1 is the admin user created by the test installer, with a current user only the
		// timestamp guard can reject, the permission check alone would fail the call first.
		wp_set_current_user( 1 );
		$this->seed_log_row( 'Delete guard original', 'Guarded', '2024-01-02 03:04:05' );
		$this->seed_log_row( 'Delete guard second', 'Also guarded', '2024-03-04 05:06:07' );

		$this->assertFalse( $this->plugin->database->del_translation_history( 'Delete guard original', 'en', $bad_timestamp ) );

		// no wildcard delete happened, both history rows are still there
		$this->assertSame(
			2,
			(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->translation_log_table()} WHERE original LIKE 'Delete guard%'" )
		);
		$this->assertSame( '', $wpdb->last_error );
	}

	public static function invalidTimestampProvider(): array {
		return array(
			'empty string'      => array( '' ),
			'whitespace only'   => array( '   ' ),
			'not a date'        => array( 'not-a-timestamp' ),
			'date without time' => array( '2024-01-02' ),
			'numeric string'    => array( '1234567890' ),
			'sql injection'     => array( "' OR '1'='1" ),
		);
	}

	/**
	 * Issue #29 - a well-formed timestamp still deletes exactly its own history row.
	 */
	public function testDeleteHistoryRemovesLogRowForValidTimestamp() {
		global $wpdb;
		$admin = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin->ID );
		$this->seed_log_row( 'Delete me please', 'Borrame', '2023-05-06 07:08:09' );

		$this->assertTrue( $this->plugin->database->del_translation_history( 'Delete me please', 'en', '2023-05-06 07:08:09' ) );

		$this->assertSame(
			0,
			(int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->translation_log_table()} WHERE original = %s", 'Delete me please' ) )
		);
		$this->assertSame( '', $wpdb->last_error );
	}

	/**
	 * Issue #28 - the history query joins the shared users table, so it works unchanged.
	 */
	public function testGetTranslationHistoryJoinsUsersTableWithoutError() {
		global $wpdb;
		$admin = self::factory()->user->create_and_get( array( 'role' => 'administrator', 'user_login' => 'historyadmin' ) );
		wp_set_current_user( $admin->ID );
		$wpdb->insert(
			$this->translation_log_table(),
			array(
				'original'     => 'Join me',
				'lang'         => 'en',
				'translated'   => 'Junte',
				'translated_by' => (string) $admin->ID,
				'source'       => 0,
				'timestamp'    => '2023-01-02 03:04:05',
			)
		);

		$rows = $this->plugin->database->get_translation_history( 'Join me', 'en' );

		$this->assertCount( 1, $rows );
		$this->assertSame( 'historyadmin', $rows[0]->user_login );
		$this->assertTrue( isset( $rows[0]->can_delete ) );
		$this->assertSame( '', $wpdb->last_error );
	}

	/**
	 * Issue #32 - the memcached connection is deferred to first cache use: plain
	 * construction never attempts it, and without the extension the cache methods
	 * stay safe no-ops instead of erroring on a failed connection attempt.
	 */
	public function testCacheOperationsStaySafeWhenMemcacheUnavailable() {
		// Without the Memcache extension installed a skipped connect is unobservable here, only the lazy flag and the safe no-op fallback can be checked.
		$database = new Database( $this->plugin );

		$attempted = new \ReflectionProperty( Database::class, 'memcache_connect_attempted' );
		$attempted->setAccessible( true );
		$this->assertFalse( $attempted->getValue( $database ), 'construction must not attempt the memcached connection' );

		$this->assertNull( $database->cache_fetch( 'never-stored-key', 'en' ) );
		$database->cache_store( 'never-stored-key', 'en', array( 'one', 'two' ), 60 );
		$database->cache_delete( 'never-stored-key', 'en' );
		$database->cache_clean();
		$this->addToAssertionCount( 1 );
	}

	/**
	 * The retry guard must match the message text of both MySQL lock errors (deadlock
	 * 1213 and lock-wait timeout 1205), $wpdb exposes no numeric code.
	 */
	public function testLastErrorIsDeadlockMatchesBothMysqlLockErrorMessages() {
		global $wpdb;
		$database = new Database( $this->plugin );
		$method   = new \ReflectionMethod( Database::class, 'last_error_is_deadlock' );
		$method->setAccessible( true );

		$real_last_error = $wpdb->last_error;
		try {
			$wpdb->last_error = 'Deadlock found when trying to get lock; try restarting transaction';
			$this->assertTrue( $method->invoke( $database ) );
			$wpdb->last_error = 'Lock wait timeout exceeded; try restarting transaction';
			$this->assertTrue( $method->invoke( $database ) );
			$wpdb->last_error = "Table 'test_translations' doesn't exist";
			$this->assertFalse( $method->invoke( $database ) );
			$wpdb->last_error = '';
			$this->assertFalse( $method->invoke( $database ) );
		} finally {
			$wpdb->last_error = $real_last_error;
		}
	}

	/**
	 * %, _ and \ match literally in the lookup (decision 0003), so a term finds only the
	 * translations that contain the term itself.
	 */
	public function testGetOriginalPhrasesForSearchTermMatchesTheTermLiterally(): void {
		$this->seed_translation_row( 'Alpha one', 'foo_bar', 'en' );
		$this->seed_translation_row( 'Alpha two', 'fooXbar', 'en' );
		$this->seed_translation_row( 'Alpha three', '100 things', 'en' );
		$this->seed_translation_row( 'Alpha four', '100%', 'en' );
		$this->seed_translation_row( 'Other language', 'foo_bar', 'de' );
		$database = $this->plugin->database;

		$this->assertSame( array( 'Alpha one' ), array_values( $database->get_orignal_phrases_for_search_term( 'foo_bar', 'en' ) ), '_ is not a wildcard.' );
		$this->assertSame( array( 'Alpha four' ), array_values( $database->get_orignal_phrases_for_search_term( '100%', 'en' ) ), '% is not a wildcard.' );
		$this->assertSame( array(), $database->get_orignal_phrases_for_search_term( 'foo_bar', 'fr' ), 'A language with no matching translation finds nothing.' );
	}

	/**
	 * A term under three characters is too short to look up: nothing is queried and nothing is found.
	 */
	public function testGetOriginalPhrasesForSearchTermSkipsTermsUnderThreeCharacters(): void {
		$this->seed_translation_row( 'Short', 'ab', 'en' );

		$this->assertSame( array(), $this->plugin->database->get_orignal_phrases_for_search_term( 'ab', 'en' ) );
	}

	/**
	 * The typed term is HTML-decoded before it is matched, and when one original contains another
	 * only the shorter is kept, because matching it covers the longer.
	 */
	public function testGetOriginalPhrasesForSearchTermDecodesEntitiesAndKeepsTheShortestOriginal(): void {
		$this->seed_translation_row( 'Welcome & hello', 'bonjour & salut', 'en' );
		$this->seed_translation_row( 'Welcome', 'bonjour', 'en' );
		$database = $this->plugin->database;

		// Stored translations are plain text, and the typed term is HTML-decoded before it is matched.
		$this->assertSame( array( 'Welcome & hello' ), array_values( $database->get_orignal_phrases_for_search_term( 'bonjour &amp; salut', 'en' ) ) );
		// When one original contains another, only the shorter is kept: matching it covers the longer.
		$this->assertSame( array( 'Welcome' ), array_values( $database->get_orignal_phrases_for_search_term( 'bonjour', 'en' ) ) );
	}

	private function seed_log_row( string $original, string $translated, string $timestamp ): void {
		global $wpdb;
		$wpdb->insert(
			$this->translation_log_table(),
			array(
				'original'     => $original,
				'lang'         => 'en',
				'translated'   => $translated,
				'translated_by' => '127.0.0.1',
				'source'       => 0,
				'timestamp'    => $timestamp,
			)
		);
	}

	/**
	 * Stores one automated translation for the lookup tests.
	 *
	 * @param string $original   The source phrase.
	 * @param string $translated Its translation.
	 * @param string $lang       The language the translation is in.
	 */
	private function seed_translation_row( string $original, string $translated, string $lang ): void {
		global $wpdb;
		$wpdb->insert(
			$this->translation_table(),
			array(
				'original'      => $original,
				'lang'          => $lang,
				'translated'    => $translated,
				'translated_by' => 'auto',
				'source'        => 1,
			)
		);
	}

}
