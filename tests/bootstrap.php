<?php
/**
 * Minimal WordPress test harness for unit testing Lean Broken Link Checker without a database server.
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

class WP_Error {
	private $code;
	private $message;
	private $data;

	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	public function get_error_code() {
		return $this->code;
	}

	public function get_error_message() {
		return $this->message;
	}

	public function get_error_data() {
		return $this->data;
	}
}

class Lean_BLC_Fake_WPDB {
	public $prefix = 'wp_';
	private $tables = array(
		'wp_lean_broken_links' => array(),
		'wp_lean_link_log'     => array(),
	);
	private $next_ids = array(
		'wp_lean_broken_links' => 1,
		'wp_lean_link_log'     => 1,
	);

	public function reset() {
		$this->tables   = array(
			'wp_lean_broken_links' => array(),
			'wp_lean_link_log'     => array(),
		);
		$this->next_ids = array(
			'wp_lean_broken_links' => 1,
			'wp_lean_link_log'     => 1,
		);
	}

	public function get_charset_collate() {
		return 'DEFAULT CHARACTER SET utf8mb4';
	}

	public function prepare( $query ) {
		$args = func_get_args();
		array_shift( $args );
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$idx = 0;
		return preg_replace_callback(
			'/%(?:d|s|f)/',
			function ( $m ) use ( $args, &$idx ) {
				$val = isset( $args[ $idx ] ) ? $args[ $idx ] : '';
				++$idx;
				if ( '%d' === $m[0] ) {
					return (string) intval( $val );
				}
				if ( '%f' === $m[0] ) {
					return (string) floatval( $val );
				}
				return "'" . addslashes( (string) $val ) . "'";
			},
			$query
		);
	}

	public function insert( $table, $data, $format = null ) {
		if ( ! isset( $this->tables[ $table ] ) ) {
			$this->tables[ $table ]   = array();
			$this->next_ids[ $table ] = 1;
		}
		$id             = $this->next_ids[ $table ]++;
		$row            = $data;
		$row['id']      = $id;
		$this->tables[ $table ][ $id ] = $row;
		return 1;
	}

	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		if ( ! isset( $this->tables[ $table ] ) ) {
			return 0;
		}
		$updated = 0;
		foreach ( $this->tables[ $table ] as $id => $row ) {
			if ( $this->matches_where( $row, $where ) ) {
				foreach ( $data as $k => $v ) {
					$row[ $k ] = $v;
				}
				$this->tables[ $table ][ $id ] = $row;
				++$updated;
			}
		}
		return $updated;
	}

	public function delete( $table, $where, $where_format = null ) {
		if ( ! isset( $this->tables[ $table ] ) ) {
			return 0;
		}
		$deleted = 0;
		foreach ( $this->tables[ $table ] as $id => $row ) {
			if ( $this->matches_where( $row, $where ) ) {
				unset( $this->tables[ $table ][ $id ] );
				++$deleted;
			}
		}
		return $deleted;
	}

	public function get_var( $sql ) {
		if ( preg_match( '/SELECT COUNT\(\*\) FROM (\S+)/i', $sql, $m ) ) {
			$table = $m[1];
			return isset( $this->tables[ $table ] ) ? count( $this->tables[ $table ] ) : 0;
		}
		if ( preg_match( '/SELECT id FROM (\S+) WHERE post_id = (\d+) AND url = \'(.*)\'$/is', $sql, $m ) ) {
			$table   = $m[1];
			$post_id = intval( $m[2] );
			$url     = stripslashes( $m[3] );
			foreach ( $this->tables[ $table ] as $row ) {
				if ( intval( $row['post_id'] ) === $post_id && $row['url'] === $url ) {
					return $row['id'];
				}
			}
			return null;
		}
		if ( preg_match( '/SELECT id FROM (\S+) ORDER BY id DESC LIMIT 1 OFFSET (\d+)/i', $sql, $m ) ) {
			$table  = $m[1];
			$offset = intval( $m[2] );
			$rows   = array_values( $this->tables[ $table ] );
			usort(
				$rows,
				function ( $a, $b ) {
					return intval( $b['id'] ) - intval( $a['id'] );
				}
			);
			return isset( $rows[ $offset ] ) ? $rows[ $offset ]['id'] : null;
		}
		return null;
	}

	public function get_row( $sql, $output = ARRAY_A ) {
		if ( preg_match( '/SELECT \* FROM (\S+) WHERE post_id = (\d+) AND url = \'(.*)\'$/is', $sql, $m ) ) {
			$table   = $m[1];
			$post_id = intval( $m[2] );
			$url     = stripslashes( $m[3] );
			foreach ( $this->tables[ $table ] as $row ) {
				if ( intval( $row['post_id'] ) === $post_id && $row['url'] === $url ) {
					return $row;
				}
			}
		}
		return null;
	}

	public function get_results( $sql, $output = ARRAY_A ) {
		if ( preg_match( '/SELECT id, post_id, url FROM (\S+)/i', $sql, $m ) ) {
			$table = $m[1];
			return isset( $this->tables[ $table ] ) ? array_values( $this->tables[ $table ] ) : array();
		}
		if ( preg_match( '/SELECT \* FROM (\S+)(?: WHERE result = \'(.*?)\')? ORDER BY id DESC LIMIT (\d+)(?: OFFSET (\d+))?/is', $sql, $m ) ) {
			$table  = $m[1];
			$filter = isset( $m[2] ) ? stripslashes( $m[2] ) : '';
			$limit  = intval( $m[3] );
			$offset = isset( $m[4] ) ? intval( $m[4] ) : 0;
			$rows   = isset( $this->tables[ $table ] ) ? array_values( $this->tables[ $table ] ) : array();
			if ( '' !== $filter ) {
				$rows = array_values(
					array_filter(
						$rows,
						function ( $r ) use ( $filter ) {
							return isset( $r['result'] ) && $r['result'] === $filter;
						}
					)
				);
			}
			usort(
				$rows,
				function ( $a, $b ) {
					return intval( $b['id'] ) - intval( $a['id'] );
				}
			);
			return array_slice( $rows, $offset, $limit );
		}
		return array();
	}

	public function query( $sql ) {
		if ( preg_match( '/DELETE FROM (\S+) WHERE id < (\d+)/i', $sql, $m ) ) {
			$table  = $m[1];
			$cutoff = intval( $m[2] );
			foreach ( $this->tables[ $table ] as $id => $row ) {
				if ( intval( $row['id'] ) < $cutoff ) {
					unset( $this->tables[ $table ][ $id ] );
				}
			}
			return true;
		}
		if ( preg_match( '/TRUNCATE TABLE (\S+)/i', $sql, $m ) ) {
			$this->tables[ $m[1] ] = array();
			return true;
		}
		if ( preg_match( '/DROP TABLE IF EXISTS (\S+)/i', $sql, $m ) ) {
			unset( $this->tables[ $m[1] ] );
			return true;
		}
		return true;
	}

	private function matches_where( $row, $where ) {
		foreach ( $where as $k => $v ) {
			if ( ! array_key_exists( $k, $row ) || (string) $row[ $k ] !== (string) $v ) {
				return false;
			}
		}
		return true;
	}
}

class Lean_BLC_Test_Harness {
	public static $options = array();
	public static $posts = array();
	public static $scheduled = array();
	public static $filters = array();
	public static $can_edit = true;
	public static $can_manage = true;
	public static $http_handler = null;
	public static $mails = array();
	public static $updated_posts = array();
	public static $public_post_types = array( 'post', 'page' );

	public static function reset() {
		global $wpdb;
		if ( isset( $wpdb ) && $wpdb instanceof Lean_BLC_Fake_WPDB ) {
			$wpdb->reset();
		}
		self::$options           = array(
			'admin_email' => 'admin@example.com',
			'blogname'    => 'Test Blog',
		);
		self::$posts             = array();
		self::$scheduled         = array();
		self::$filters           = array();
		self::$can_edit          = true;
		self::$can_manage        = true;
		self::$http_handler      = null;
		self::$mails             = array();
		self::$updated_posts     = array();
		self::$public_post_types = array( 'post', 'page' );
	}
}

global $wpdb;
$wpdb = new Lean_BLC_Fake_WPDB();
Lean_BLC_Test_Harness::reset();

function plugin_dir_path( $file ) {
	return rtrim( dirname( $file ), '/\\' ) . '/';
}
function plugin_dir_url( $file ) {
	return 'https://example.com/wp-content/plugins/' . basename( dirname( $file ) ) . '/';
}
function plugin_basename( $file ) {
	return basename( dirname( $file ) ) . '/' . basename( $file );
}
function add_filter( $tag, $callback ) {
	Lean_BLC_Test_Harness::$filters[ $tag ][] = $callback;
}
function add_action( $tag, $callback ) {}
function apply_filters( $tag, $value ) {
	if ( empty( Lean_BLC_Test_Harness::$filters[ $tag ] ) ) {
		return $value;
	}
	foreach ( Lean_BLC_Test_Harness::$filters[ $tag ] as $cb ) {
		$value = call_user_func( $cb, $value );
	}
	return $value;
}
function register_activation_hook( $file, $callback ) {}
function register_deactivation_hook( $file, $callback ) {}
function __( $text, $domain = 'default' ) {
	return $text;
}
function admin_url( $path = '' ) {
	return 'https://example.com/wp-admin/' . ltrim( $path, '/' );
}
function home_url( $path = '' ) {
	return 'https://example.com/' . ltrim( $path, '/' );
}
function get_bloginfo( $show = '' ) {
	return isset( Lean_BLC_Test_Harness::$options['blogname'] ) ? Lean_BLC_Test_Harness::$options['blogname'] : 'Test Blog';
}
function get_option( $name, $default = false ) {
	return array_key_exists( $name, Lean_BLC_Test_Harness::$options ) ? Lean_BLC_Test_Harness::$options[ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) {
	Lean_BLC_Test_Harness::$options[ $name ] = $value;
	return true;
}
function add_option( $name, $value = '', $deprecated = '', $autoload = 'yes' ) {
	if ( array_key_exists( $name, Lean_BLC_Test_Harness::$options ) ) {
		return false;
	}
	Lean_BLC_Test_Harness::$options[ $name ] = $value;
	return true;
}
function delete_option( $name ) {
	$existed = array_key_exists( $name, Lean_BLC_Test_Harness::$options );
	unset( Lean_BLC_Test_Harness::$options[ $name ] );
	return $existed;
}
function wp_next_scheduled( $hook ) {
	return isset( Lean_BLC_Test_Harness::$scheduled[ $hook ] ) ? Lean_BLC_Test_Harness::$scheduled[ $hook ]['timestamp'] : false;
}
function wp_unschedule_event( $timestamp, $hook ) {
	unset( Lean_BLC_Test_Harness::$scheduled[ $hook ] );
	return true;
}
function wp_schedule_event( $timestamp, $recurrence, $hook ) {
	Lean_BLC_Test_Harness::$scheduled[ $hook ] = array(
		'timestamp'  => $timestamp,
		'recurrence' => $recurrence,
	);
	return true;
}
function wp_clear_scheduled_hook( $hook ) {
	unset( Lean_BLC_Test_Harness::$scheduled[ $hook ] );
	return 0;
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}
function esc_url_raw( $url ) {
	$url = trim( (string) $url );
	if ( '' === $url ) {
		return '';
	}
	$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );
	if ( '' !== $scheme && ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
		return '';
	}
	return $url;
}
function esc_url( $url ) {
	return htmlspecialchars( esc_url_raw( $url ), ENT_QUOTES, 'UTF-8' );
}
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_textarea( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function sanitize_text_field( $str ) {
	return trim( strip_tags( (string) $str ) );
}
function sanitize_textarea_field( $str ) {
	return trim( strip_tags( (string) $str ) );
}
function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function wp_unslash( $value ) {
	return is_string( $value ) ? stripslashes( $value ) : $value;
}
function wp_slash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_slash', $value );
	}
	return is_string( $value ) ? addslashes( $value ) : $value;
}
function wp_http_validate_url( $url ) {
	$parts = parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
		return false;
	}
	if ( ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
		return false;
	}
	$host = strtolower( trim( $parts['host'], '[]' ) );
	if ( 'localhost' === $host || '::1' === $host || substr( $host, -6 ) === '.local' ) {
		return false;
	}
	if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
		$ok = filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		if ( false === $ok ) {
			return false;
		}
	}
	return $url;
}
function wp_remote_get( $url, $args = array() ) {
	return wp_remote_request( $url, array_merge( $args, array( 'method' => 'GET' ) ) );
}
function wp_remote_request( $url, $args = array() ) {
	if ( is_callable( Lean_BLC_Test_Harness::$http_handler ) ) {
		return call_user_func( Lean_BLC_Test_Harness::$http_handler, $url, $args, false );
	}
	return new WP_Error( 'no_mock', 'No HTTP handler configured' );
}
function wp_safe_remote_request( $url, $args = array() ) {
	if ( is_callable( Lean_BLC_Test_Harness::$http_handler ) ) {
		return call_user_func( Lean_BLC_Test_Harness::$http_handler, $url, $args, true );
	}
	return new WP_Error( 'no_mock', 'No HTTP handler configured' );
}
function is_wp_error( $thing ) {
	return ( $thing instanceof WP_Error );
}
function wp_remote_retrieve_response_code( $response ) {
	return is_array( $response ) && isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
}
function wp_remote_retrieve_response_message( $response ) {
	return is_array( $response ) && isset( $response['response']['message'] ) ? (string) $response['response']['message'] : '';
}
function wp_remote_retrieve_header( $response, $header ) {
	if ( ! is_array( $response ) || empty( $response['headers'] ) ) {
		return '';
	}
	$header = strtolower( $header );
	foreach ( $response['headers'] as $k => $v ) {
		if ( strtolower( $k ) === $header ) {
			return $v;
		}
	}
	return '';
}
function wp_remote_retrieve_body( $response ) {
	return is_array( $response ) && isset( $response['body'] ) ? (string) $response['body'] : '';
}
function current_time( $type ) {
	return 'mysql' === $type ? gmdate( 'Y-m-d H:i:s' ) : time();
}
function current_user_can( $cap, $arg = null ) {
	if ( 'edit_post' === $cap ) {
		return Lean_BLC_Test_Harness::$can_edit;
	}
	return Lean_BLC_Test_Harness::$can_manage;
}
function get_posts( $args ) {
	$types = isset( $args['post_type'] ) ? (array) $args['post_type'] : array( 'post', 'page' );
	$ids   = array();
	foreach ( Lean_BLC_Test_Harness::$posts as $id => $post ) {
		$status = isset( $post->post_status ) ? $post->post_status : 'publish';
		$type   = isset( $post->post_type ) ? $post->post_type : 'post';
		if ( 'publish' === $status && in_array( $type, $types, true ) ) {
			$ids[] = $id;
		}
	}
	return $ids;
}
function get_post( $post_id ) {
	return isset( Lean_BLC_Test_Harness::$posts[ $post_id ] ) ? Lean_BLC_Test_Harness::$posts[ $post_id ] : null;
}
function get_post_field( $field, $post_id ) {
	if ( isset( Lean_BLC_Test_Harness::$posts[ $post_id ] ) && isset( Lean_BLC_Test_Harness::$posts[ $post_id ]->$field ) ) {
		return Lean_BLC_Test_Harness::$posts[ $post_id ]->$field;
	}
	return '';
}
function wp_update_post( $postarr, $wp_error = false ) {
	$id = intval( $postarr['ID'] );
	if ( ! isset( Lean_BLC_Test_Harness::$posts[ $id ] ) ) {
		return $wp_error ? new WP_Error( 'not_found', 'Not found' ) : 0;
	}
	// Mimic WordPress core's wp_unslash() on incoming slashed post data.
	$unslashed = stripslashes( (string) $postarr['post_content'] );
	Lean_BLC_Test_Harness::$posts[ $id ]->post_content = $unslashed;
	Lean_BLC_Test_Harness::$updated_posts[ $id ]       = $unslashed;
	return $id;
}
function get_post_types( $args = array(), $output = 'names' ) {
	$out = array();
	foreach ( Lean_BLC_Test_Harness::$public_post_types as $pt ) {
		if ( 'objects' === $output ) {
			$out[ $pt ] = (object) array( 'labels' => (object) array( 'name' => ucfirst( $pt ) ) );
		} else {
			$out[ $pt ] = $pt;
		}
	}
	return $out;
}
function wp_mail( $to, $subject, $message ) {
	Lean_BLC_Test_Harness::$mails[] = compact( 'to', 'subject', 'message' );
	return true;
}

require_once dirname( __DIR__ ) . '/lean-broken-link-checker.php';
