<?php

namespace Tests\Plugin;

use OpenTransposh\Ajax_Controller;
use WP_UnitTestCase;

/**
 * Tests for the headers the Ajax handlers send.
 */
class Ajax_Controller_Tests extends WP_UnitTestCase {

	/**
	 * The pinned wp-phpunit setUp() calls a PHPUnit API that no longer exists; see docs/guides/testing.md.
	 */
	protected function setUp(): void {
	}

	/**
	 * A header name with a space ("Open Transposh") makes nginx reject the PHP response with a 502,
	 * which broke saving translations. RFC 9110 field names are tokens: tchar characters only.
	 */
	public function test_version_header_name_is_a_valid_http_token(): void {
		$this->assertMatchesRegularExpression(
			"/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/",
			Ajax_Controller::VERSION_HEADER_NAME
		);
	}
}
