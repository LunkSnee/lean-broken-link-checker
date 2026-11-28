<?php

class WaybackTest {

	public function test_is_archive_url() {
		assert_true( Lean_BLC_Wayback::is_archive_url( 'https://web.archive.org/web/2024/https://example.com' ) );
		assert_true( Lean_BLC_Wayback::is_archive_url( 'https://archive.org/details/item' ) );
		assert_false( Lean_BLC_Wayback::is_archive_url( 'https://notarchive.org/page' ) );
		assert_false( Lean_BLC_Wayback::is_archive_url( 'https://example.com/?url=web.archive.org' ) );
	}

	public function test_lookup_snapshot_skips_archive_urls_and_validates_response() {
		$called = false;
		Lean_BLC_Test_Harness::$http_handler = function () use ( &$called ) {
			$called = true;
			return array(
				'response' => array( 'code' => 200, 'message' => 'OK' ),
				'headers'  => array(),
				'body'     => json_encode(
					array(
						'archived_snapshots' => array(
							'closest' => array(
								'available' => true,
								'url'       => 'http://web.archive.org/web/20250101000000/https://dead.example/p',
								'timestamp' => '20250101000000',
								'status'    => '200',
							),
						),
					)
				),
			);
		};

		assert_same( null, Lean_BLC_Wayback::lookup_snapshot( 'https://web.archive.org/web/1/https://x.test' ) );
		assert_false( $called, 'archive.org URLs must not query Wayback API' );

		$snap = Lean_BLC_Wayback::lookup_snapshot( 'https://dead.example/p' );
		assert_true( $called );
		assert_same( 'https://web.archive.org/web/20250101000000/https://dead.example/p', $snap['url'] );
		assert_same( 200, $snap['status'] );

		Lean_BLC_Test_Harness::$http_handler = function () {
			return array(
				'response' => array( 'code' => 200, 'message' => 'OK' ),
				'headers'  => array(),
				'body'     => json_encode(
					array(
						'archived_snapshots' => array(
							'closest' => array(
								'available' => true,
								'url'       => 'https://evil.example/redirect',
								'timestamp' => '20250101000000',
								'status'    => '200',
							),
						),
					)
				),
			);
		};
		assert_same( null, Lean_BLC_Wayback::lookup_snapshot( 'https://dead.example/p' ), 'Non-archive.org snapshot URL must be rejected' );
	}

	public function test_replace_link_in_post_permissions_attributes_and_slashing() {
		Lean_BLC_Test_Harness::$posts[42] = (object) array(
			'ID'           => 42,
			'post_content' => '<!-- wp:paragraph {"note":"escaped \\u0022quote\\u0022"} -->'
				. '<p>Plain text https://dead.example/item?a=1&b=2 and '
				. '<a href="https://dead.example/item?a=1&amp;b=2">link</a> and '
				. '<a href="https://dead.example/item?a=1&amp;b=2&amp;extra=3">longer</a></p>',
		);

		Lean_BLC_Test_Harness::$can_edit = false;
		$unauth = Lean_BLC_Wayback::replace_link_in_post( 42, 'https://dead.example/item?a=1&b=2', 'https://web.archive.org/web/1/x' );
		assert_true( is_wp_error( $unauth ) );
		assert_same( 'unauthorized', $unauth->get_error_code() );

		Lean_BLC_Test_Harness::$can_edit = true;
		$bad_proto = Lean_BLC_Wayback::replace_link_in_post( 42, 'https://dead.example/item?a=1&b=2', 'javascript:alert(1)' );
		assert_true( is_wp_error( $bad_proto ) );
		assert_same( 'invalid_protocol', $bad_proto->get_error_code() );

		Lean_BLC_DB::save_broken_link( 42, 'https://dead.example/item?a=1&b=2', 404, 'Not Found' );
		$ok = Lean_BLC_Wayback::replace_link_in_post( 42, 'https://dead.example/item?a=1&b=2', 'https://web.archive.org/web/2025/https://dead.example/item?a=1&b=2' );
		assert_true( true === $ok );

		$updated = Lean_BLC_Test_Harness::$posts[42]->post_content;
		assert_true( false !== strpos( $updated, '\\u0022quote\\u0022' ), 'Block escapes must survive wp_update_post()' );
		assert_true( false !== strpos( $updated, 'Plain text https://dead.example/item?a=1&b=2' ), 'Plain text must not be mutated' );
		assert_true( false !== strpos( $updated, 'href="https://dead.example/item?a=1&amp;b=2&amp;extra=3"' ), 'Longer URL must not be mutated' );
		assert_true( false !== strpos( $updated, 'href="https://web.archive.org/web/2025/https://dead.example/item?a=1&amp;b=2"' ), 'Matching attribute must be replaced' );
		assert_same( null, Lean_BLC_DB::get_link( 42, 'https://dead.example/item?a=1&b=2' ), 'Replaced link row must be deleted' );
	}
}
