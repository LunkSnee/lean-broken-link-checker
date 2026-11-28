<?php

class DbTest {

	public function test_save_and_update_broken_link() {
		Lean_BLC_DB::save_broken_link( 5, 'https://bad.example/1', 404, 'Not Found', 'https://web.archive.org/web/1/x' );
		assert_same( 1, Lean_BLC_DB::get_count() );

		// Saving same (post_id, url) updates existing row rather than inserting a duplicate.
		Lean_BLC_DB::save_broken_link( 5, 'https://bad.example/1', 500, str_repeat( 'X', 300 ) );
		assert_same( 1, Lean_BLC_DB::get_count() );

		$row = Lean_BLC_DB::get_link( 5, 'https://bad.example/1' );
		assert_same( 500, $row['status_code'] );
		assert_same( 255, strlen( $row['error_message'] ) );
	}

	public function test_prune_stale_links_removes_only_absent_pairs() {
		Lean_BLC_DB::save_broken_link( 1, 'https://a.example', 404, 'Not Found' );
		Lean_BLC_DB::save_broken_link( 2, 'https://a.example', 404, 'Not Found' );
		Lean_BLC_DB::save_broken_link( 3, 'https://b.example', 404, 'Not Found' );

		$deleted = Lean_BLC_DB::prune_stale_links(
			array(
				'https://a.example' => array( 1 ),
			)
		);
		assert_same( 2, $deleted );
		assert_same( 1, Lean_BLC_DB::get_count() );
		assert_true( null !== Lean_BLC_DB::get_link( 1, 'https://a.example' ) );
	}

	public function test_log_entry_pruning_and_result_filter() {
		for ( $i = 1; $i <= 30; ++$i ) {
			$res = ( 0 === $i % 2 ) ? 'broken' : 'healthy';
			Lean_BLC_DB::log_entry( "https://example.com/{$i}", 200, $res, 10, 'msg', 20 );
		}

		$all = Lean_BLC_DB::get_logs( 100 );
		assert_true( count( $all ) <= 25, 'Log pruning should keep log rows bounded near max_rows' );

		$broken_only = Lean_BLC_DB::get_logs( 100, 'broken' );
		assert_true( count( $broken_only ) > 0 );
		foreach ( $broken_only as $entry ) {
			assert_same( 'broken', $entry['result'] );
		}

		// Disallowed filter strings are ignored rather than interpolated into SQL.
		$ignored = Lean_BLC_DB::get_logs( 100, 'unknown_filter' );
		assert_same( count( $all ), count( $ignored ) );
	}
}
