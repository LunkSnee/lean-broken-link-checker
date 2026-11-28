<?php

class AdminTest {

	public function test_sanitize_settings_clamps_limits_post_types_and_reschedules() {
		$admin = new Lean_BLC_Admin();
		Lean_BLC_Test_Harness::$public_post_types = array( 'post', 'page', 'docs' );
		update_option( 'lean_blc_settings', array( 'cron_interval_hours' => 24 ) );

		$sanitized = $admin->sanitize_settings(
			array(
				'requests_per_minute' => 100,
				'timeout'             => 1,
				'cron_interval_hours' => 12,
				'cron_batch_size'     => 1,
				'max_log_rows'        => 5000,
				'post_types'          => array( 'page', 'revision', 'docs' ),
				'excluded_domains'    => "example.com\n<b>bold</b>",
			)
		);

		assert_same( 60, $sanitized['requests_per_minute'] );
		assert_same( 2, $sanitized['timeout'] );
		assert_same( 12, $sanitized['cron_interval_hours'] );
		assert_same( 5, $sanitized['cron_batch_size'] );
		assert_same( 1000, $sanitized['max_log_rows'] );
		assert_same( array( 'page', 'docs' ), $sanitized['post_types'] );
		assert_same( "example.com\nbold", $sanitized['excluded_domains'] );
		assert_true( isset( Lean_BLC_Test_Harness::$scheduled['lean_blc_scheduled_scan'] ) );

		// Invalid/empty post_types falls back to post + page.
		$fallback = $admin->sanitize_settings(
			array(
				'cron_interval_hours' => 12,
				'post_types'          => array( 'nav_menu_item' ),
			)
		);
		assert_same( array( 'post', 'page' ), $fallback['post_types'] );
	}
}
