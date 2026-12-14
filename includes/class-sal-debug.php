<?php
/**
 * Mode diagnosa: menjelaskan kenapa link/kartu Shopee tidak muncul di artikel.
 *
 * Diaktifkan lewat alat MCP "diagnosa_artikel", yang membuat token sekali pakai
 * berlaku 30 menit. Halaman artikel yang dibuka dengan ?sal_debug=<token> tidak
 * di-cache dan mendapat komentar HTML <!-- SAL-DEBUG {...} --> di bagian bawah:
 * setiap tahap filter the_content (panjang isi, di dalam loop atau tidak),
 * alasan auto-link berhenti, dan daftar callback the_content yang terpasang.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SAL_Debug {

	const TOKEN = 'sal_debug_token';
	const TTL   = 1800;

	private static $on    = false;
	private static $log   = array();
	private static $calls = 0;

	public static function init() {
		add_action( 'wp', array( __CLASS__, 'maybe_start' ), 0 );
	}

	/** Buat token baru (berlaku 30 menit). */
	public static function new_token() {
		$t = strtolower( wp_generate_password( 24, false, false ) );
		set_transient( self::TOKEN, $t, self::TTL );
		return $t;
	}

	public static function active() {
		return self::$on;
	}

	public static function note( $key, $data ) {
		if ( self::$on ) {
			self::$log[] = array( $key => $data );
		}
	}

	public static function maybe_start() {
		if ( is_admin() || empty( $_GET['sal_debug'] ) ) {
			return;
		}
		$tok = get_transient( self::TOKEN );
		$in  = sanitize_key( wp_unslash( $_GET['sal_debug'] ) );
		if ( ! $tok || ! hash_equals( (string) $tok, $in ) ) {
			return;
		}
		self::$on = true;

		// Jangan simpan halaman diagnosa di cache mana pun.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'sal debug' );
		nocache_headers();

		foreach ( array( -9999, 0, 5, 9, 10, 11, 12, 15, 19, 21, 24, 26, 50, 100, 999, 9999 ) as $p ) {
			add_filter( 'the_content', static function ( $c ) use ( $p ) {
				return SAL_Debug::probe( $c, $p );
			}, $p );
		}
		add_action( 'loop_start', static function ( $q ) {
			SAL_Debug::note( 'loop_start', array( 'utama' => $q->is_main_query() ) );
		} );
		add_action( 'wp_footer', array( __CLASS__, 'output' ), PHP_INT_MAX );
	}

	public static function probe( $content, $prio ) {
		if ( -9999 === $prio ) {
			self::$calls++;
		}
		self::$log[] = array(
			'tahap' => array(
				'panggilan' => self::$calls,
				'prioritas' => $prio,
				'panjang'   => strlen( (string) $content ),
				'post'      => get_the_ID(),
				'in_loop'   => in_the_loop(),
				'main'      => is_main_query(),
				'sal_link'  => substr_count( (string) $content, 'data-sal=' ),
				'kartu'     => false !== strpos( (string) $content, 'class="salc' ),
			),
		);
		return $content;
	}

	/** Daftar callback the_content: prioritas, nama, dan file asalnya. */
	public static function callbacks() {
		global $wp_filter;
		$out = array();
		if ( empty( $wp_filter['the_content'] ) ) {
			return $out;
		}
		foreach ( $wp_filter['the_content']->callbacks as $prio => $list ) {
			foreach ( $list as $cb ) {
				$name = self::cb_name( $cb['function'] );
				if ( false !== strpos( $name, 'SAL_Debug' ) ) {
					continue;
				}
				$out[] = array( 'prioritas' => $prio, 'callback' => $name, 'file' => self::cb_file( $cb['function'] ) );
			}
		}
		return $out;
	}

	private static function cb_name( $f ) {
		if ( is_string( $f ) ) {
			return $f;
		}
		if ( is_array( $f ) && 2 === count( $f ) ) {
			return ( is_object( $f[0] ) ? get_class( $f[0] ) : (string) $f[0] ) . '::' . $f[1];
		}
		if ( $f instanceof Closure ) {
			return 'closure';
		}
		return is_object( $f ) ? get_class( $f ) : 'unknown';
	}

	private static function cb_file( $f ) {
		try {
			if ( is_array( $f ) && 2 === count( $f ) ) {
				$r = new ReflectionMethod( $f[0], $f[1] );
			} elseif ( is_string( $f ) && false !== strpos( $f, '::' ) ) {
				$r = new ReflectionMethod( $f );
			} elseif ( is_string( $f ) || $f instanceof Closure ) {
				$r = new ReflectionFunction( $f );
			} else {
				return '';
			}
			$file = (string) $r->getFileName();
			$file = str_replace( wp_normalize_path( ABSPATH ), '', wp_normalize_path( $file ) );
			return $file . ':' . $r->getStartLine();
		} catch ( Throwable $e ) {
			return '';
		}
	}

	public static function output() {
		$data = array(
			'the_content_dipanggil' => self::$calls,
			'catatan'               => self::$log,
			'callback'              => self::callbacks(),
		);
		$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		echo "\n<!-- SAL-DEBUG " . str_replace( '--', '- -', (string) $json ) . " -->\n"; // phpcs:ignore WordPress.Security.EscapeOutput
	}
}

SAL_Debug::init();
