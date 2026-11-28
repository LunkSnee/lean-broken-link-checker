<?php

class ScannerTest {

	public function test_get_settings_defaults_and_clamping() {
		$scanner  = new Lean_BLC_Scanner();
		$defaults = $scanner->get_settings();
		assert_same( 10, $defaults['requests_per_minute'] );
		assert_same( 15, $defaults['timeout'] );
		assert_same( 24, $defaults['cron_interval_hours'] );
		assert_same( 30, $defaults['cron_batch_size'] );
		assert_same( 100, $defaults['max_log_rows'] );
		assert_same( array( 'post', 'page' ), $defaults['post_types'] );

		update_option(
			'lean_blc_settings',
			array(
				'requests_per_minute' => 999,
				'timeout'             => 1,
				'cron_interval_hours' => 500,
				'cron_batch_size'     => 2000,
				'max_log_rows'        => 5,
				'check_images'        => false,
			)
		);
		$clamped = $scanner->get_settings();
		assert_same( 60, $clamped['requests_per_minute'] );
		assert_same( 2, $clamped['timeout'] );
		assert_same( 168, $clamped['cron_interval_hours'] );
		assert_same( 500, $clamped['cron_batch_size'] );
		assert_same( 20, $clamped['max_log_rows'] );
		assert_false( $clamped['check_images'] );
	}

	public function test_get_excluded_domains_list() {
		$scanner = new Lean_BLC_Scanner();
		assert_same( array(), $scanner->get_excluded_domains_list( '' ) );
		$list = $scanner->get_excluded_domains_list( " Example.COM , x.com\n\nlinkedin.com \r\n" );
		assert_same( array( 'example.com', 'x.com', 'linkedin.com' ), $list );
	}

	public function test_is_url_excluded_exact_subdomain_and_prefix_rules() {
		$scanner  = new Lean_BLC_Scanner();
		$excluded = array( 'x.com', '.example.org', 'https://docs.site.test/members/' );

		assert_true( $scanner->is_url_excluded( 'https://x.com/post', $excluded ) );
		assert_true( $scanner->is_url_excluded( 'https://www.x.com/post', $excluded ) );
		assert_false( $scanner->is_url_excluded( 'https://dropbox.com/file', $excluded ), 'x.com must not exclude dropbox.com' );
		assert_false( $scanner->is_url_excluded( 'https://other.test/?ref=x.com', $excluded ), 'query param must not exclude URL' );
		assert_true( $scanner->is_url_excluded( 'https://sub.example.org/page', $excluded ) );
		assert_true( $scanner->is_url_excluded( 'https://docs.site.test/members/profile', $excluded ) );
		assert_false( $scanner->is_url_excluded( 'https://docs.site.test/public', $excluded ) );
	}

	public function test_normalize_attribute_url_decodes_html_entities() {
		$scanner = new Lean_BLC_Scanner();
		$raw     = ' https://example.com/search?a=1&amp;b=2&#038;c=3 ';
		assert_same( 'https://example.com/search?a=1&b=2&c=3', $scanner->normalize_attribute_url( $raw ) );
	}

	public function test_interleave_urls_by_host_preserves_order_round_robin() {
		$scanner = new Lean_BLC_Scanner();
		$urls    = array(
			'https://a.example/1',
			'https://a.example/2',
			'https://a.example/3',
			'https://b.example/1',
			'https://c.example/1',
			'https://c.example/2',
		);
		$expected = array(
			'https://a.example/1',
			'https://b.example/1',
			'https://c.example/1',
			'https://a.example/2',
			'https://c.example/2',
			'https://a.example/3',
		);
		assert_same( $expected, $scanner->interleave_urls_by_host( $urls ) );
		assert_same( array(), $scanner->interleave_urls_by_host( array() ) );
	}

	public function test_parse_retry_after_handles_seconds_dates_and_arrays() {
		$scanner = new Lean_BLC_Scanner();
		assert_same( 120, $scanner->parse_retry_after( '120' ) );
		assert_same( 45, $scanner->parse_retry_after( array( '45', '90' ) ) );
		assert_same( null, $scanner->parse_retry_after( '' ) );
		assert_same( null, $scanner->parse_retry_after( 'not-a-date' ) );

		$future = gmdate( 'D, d M Y H:i:s \G\M\T', time() + 600 );
		$parsed = $scanner->parse_retry_after( $future );
		assert_true( null !== $parsed && $parsed >= 595 && $parsed <= 605, 'HTTP-date Retry-After should be ~600s' );
	}

	public function test_is_safe_url_and_ssrf_filter() {
		$scanner = new Lean_BLC_Scanner();
		assert_true( $scanner->is_safe_url( 'https://example.com/path' ) );
		assert_false( $scanner->is_safe_url( 'javascript:alert(1)' ) );
		assert_false( $scanner->is_safe_url( 'ftp://example.com/file' ) );
		assert_false( $scanner->is_safe_url( 'http://127.0.0.1/admin' ) );
		assert_false( $scanner->is_safe_url( 'http://169.254.169.254/latest/meta-data/' ) );

		add_filter(
			'lean_blc_allow_local_ips',
			function () {
				return true;
			}
		);
		assert_true( $scanner->is_safe_url( 'http://127.0.0.1/admin' ) );
	}

	public function test_probe_url_handles_ssrf_fallback_rate_limit_and_statuses() {
		$scanner = new Lean_BLC_Scanner();

		$blocked = $scanner->probe_url( 'http://10.0.0.1/internal', 5 );
		assert_true( $blocked['is_broken'] );
		assert_same( 0, $blocked['code'] );

		$methods = array();
		Lean_BLC_Test_Harness::$http_handler = function ( $url, $args, $safe ) use ( &$methods ) {
			$methods[] = $args['method'];
			if ( 'HEAD' === $args['method'] && false !== strpos( $url, 'need-get' ) ) {
				return array(
					'response' => array( 'code' => 405, 'message' => 'Method Not Allowed' ),
					'headers'  => array(),
					'body'     => '',
				);
			}
			if ( false !== strpos( $url, 'rate-limit' ) ) {
				return array(
					'response' => array( 'code' => 429, 'message' => 'Too Many Requests' ),
					'headers'  => array( 'Retry-After' => '300' ),
					'body'     => '',
				);
			}
			if ( false !== strpos( $url, 'redirect-ssrf' ) ) {
				return new WP_Error( 'http_request_failed', 'A valid URL was not provided.' );
			}
			if ( false !== strpos( $url, 'redir' ) ) {
				return array(
					'response' => array( 'code' => 301, 'message' => 'Moved Permanently' ),
					'headers'  => array(),
					'body'     => '',
				);
			}
			return array(
				'response' => array( 'code' => 200, 'message' => 'OK' ),
				'headers'  => array(),
				'body'     => '',
			);
		};

		$get_fallback = $scanner->probe_url( 'https://example.com/need-get', 5 );
		assert_same( array( 'HEAD', 'GET' ), $methods );
		assert_false( $get_fallback['is_broken'] );
		assert_same( 200, $get_fallback['code'] );

		$rate_limited = $scanner->probe_url( 'https://example.com/rate-limit', 5 );
		assert_true( $rate_limited['is_rate_limited'] );
		assert_false( $rate_limited['is_broken'] );
		assert_same( 300, $rate_limited['retry_after'] );

		$redirect_ssrf = $scanner->probe_url( 'https://example.com/redirect-ssrf', 5 );
		assert_true( $redirect_ssrf['is_broken'] );
		assert_true( false !== strpos( $redirect_ssrf['message'], 'SSRF Protection' ) );

		$redirect = $scanner->probe_url( 'https://example.com/redir', 5 );
		assert_true( $redirect['is_redirect'] );
		assert_false( $redirect['is_broken'] );
	}

	public function test_run_cron_batch_lock_backoff_and_stale_pruning() {
		$scanner = new Lean_BLC_Scanner();

		// Active lock prevents concurrent run.
		update_option( 'lean_blc_scan_lock', time(), false );
		$locked = $scanner->run_cron_batch();
		assert_true( is_wp_error( $locked ) );
		assert_same( 'lean_blc_locked', $locked->get_error_code() );

		// Stale lock is taken over.
		update_option( 'lean_blc_scan_lock', time() - 7200, false );
		update_option(
			'lean_blc_settings',
			array(
				'requests_per_minute' => 60,
				'timeout'             => 5,
				'cron_batch_size'     => 5,
				'auto_lookup_archive' => true,
				'send_email_report'   => false,
			)
		);
		update_option( 'lean_blc_host_backoff', array( 'backedoff.example' => time() + 600 ), false );

		Lean_BLC_Test_Harness::$posts[10] = (object) array(
			'ID'           => 10,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_content' => '<a href="https://backedoff.example/1">a</a> <a href="https://ratelimit.example/1">b</a> <a href="https://ratelimit.example/2">c</a> <a href="https://web.archive.org/web/2020/https://gone.example">d</a>',
		);

		// Pre-existing broken rows: one stale (not in post), one on rate-limited URL (must be kept).
		Lean_BLC_DB::save_broken_link( 99, 'https://removed.example/old', 404, 'Not Found' );
		Lean_BLC_DB::save_broken_link( 10, 'https://ratelimit.example/1', 500, 'Previously broken' );

		$probed = array();
		Lean_BLC_Test_Harness::$http_handler = function ( $url, $args, $safe ) use ( &$probed ) {
			$probed[] = $url;
			if ( false !== strpos( $url, 'ratelimit.example' ) ) {
				return array(
					'response' => array( 'code' => 429, 'message' => 'Too Many Requests' ),
					'headers'  => array( 'Retry-After' => '180' ),
					'body'     => '',
				);
			}
			return array(
				'response' => array( 'code' => 404, 'message' => 'Not Found' ),
				'headers'  => array(),
				'body'     => '',
			);
		};

		$stats = $scanner->run_cron_batch();
		assert_false( is_wp_error( $stats ) );
		// backedoff.example was deferred; ratelimit.example/1 returned 429 so ratelimit.example/2 was also deferred; archive.org skipped Wayback lookup.
		assert_same( 2, $stats['batch_checked'] );
		assert_same( 1, $stats['rate_limited'] );
		assert_same( 2, $stats['deferred'] );
		assert_same( array( 'https://ratelimit.example/1', 'https://web.archive.org/web/2020/https://gone.example' ), $probed );
		assert_same( null, Lean_BLC_DB::get_link( 99, 'https://removed.example/old' ), 'Stale link should be pruned' );
		assert_true( null !== Lean_BLC_DB::get_link( 10, 'https://ratelimit.example/1' ), '429 URL must keep prior broken row' );
		assert_false( get_option( 'lean_blc_scan_lock' ), 'Lock must be released' );
	}
}
