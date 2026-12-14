<?php
/**
 * Konektor Claude (MCP, Streamable HTTP, mode JSON tanpa SSE).
 *
 * Alamat: /wp-json/sal/v1/mcp/<kunci>. Kunci rahasia di URL adalah pengamannya (konektor
 * kustom Claude mendukung server tanpa login). Nonaktif sampai diaktifkan di
 * Shopee Linker -> Konektor Claude.
 *
 * Alat yang mengubah data (simpan_produk, ubah_status_produk, simpan_dari_antrean) selalu
 * menampilkan pratinjau nilai lama dan baru dulu; perubahan baru dijalankan dengan konfirmasi=true.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SAL_MCP {

	const SLUG     = 'shopee-auto-linker-mcp';
	const OPT      = 'sal_mcp';
	const PROTOCOL = '2025-06-18';
	const ROUTE    = '/mcp/(?P<key>[A-Za-z0-9]{20,64})';

	/** Hasil untuk dikirim mentah (tanpa pembungkus WordPress). */
	private static $raw = null;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'rest' ) );
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'serve' ), 10, 4 );
		// Anti Scraper Guard memeriksa user-agent di 'init' (sebelum REST jalan) dan bisa memblokir
		// klien MCP Claude. Lepaskan pemeriksaan itu hanya untuk alamat konektor (yang dijaga kunci).
		add_action( 'plugins_loaded', array( __CLASS__, 'unhook_guards' ), 99 );
		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'menu' ), 16 );
			add_action( 'admin_post_sal_mcp_save', array( __CLASS__, 'handle_save' ) );
		}
	}

	public static function uninstall() {
		delete_option( self::OPT );
	}

	public static function settings() {
		$o = get_option( self::OPT, array() );
		return wp_parse_args( is_array( $o ) ? $o : array(), array( 'enabled' => 0, 'key' => '', 'write' => 1 ) );
	}

	public static function key() {
		$s = self::settings();
		if ( strlen( $s['key'] ) < 32 ) {
			$s['key'] = wp_generate_password( 40, false, false );
			update_option( self::OPT, $s, false );
		}
		return $s['key'];
	}

	public static function url() {
		return rest_url( 'sal/v1/mcp/' . self::key() );
	}

	public static function is_mcp_request() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? rawurldecode( (string) wp_unslash( $_SERVER['REQUEST_URI'] ) ) : ''; // phpcs:ignore
		return false !== strpos( $uri, '/sal/v1/mcp/' );
	}

	public static function unhook_guards() {
		if ( self::is_mcp_request() && class_exists( 'ASG_Bots' ) ) {
			remove_action( 'init', array( 'ASG_Bots', 'check' ), 1 );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Transport                                                          */
	/* ------------------------------------------------------------------ */

	public static function rest() {
		register_rest_route( 'sal/v1', self::ROUTE, array(
			'methods'             => array( 'GET', 'POST', 'DELETE' ),
			'callback'            => array( __CLASS__, 'handle' ),
			'permission_callback' => '__return_true', // diperiksa di handle(): kunci di URL
		) );
	}

	public static function handle( WP_REST_Request $req ) {
		$s = self::settings();
		if ( empty( $s['enabled'] ) || strlen( $s['key'] ) < 32 || ! hash_equals( $s['key'], (string) ( isset( $req->get_url_params()['key'] ) ? $req->get_url_params()['key'] : '' ) ) ) {
			return new WP_REST_Response( array( 'error' => 'not found' ), 404 );
		}
		if ( 'POST' !== $req->get_method() ) {
			// Mode JSON: tidak ada aliran SSE dan tidak ada sesi yang perlu ditutup.
			return new WP_REST_Response( null, 'DELETE' === $req->get_method() ? 200 : 405 );
		}
		$body = json_decode( $req->get_body(), true );
		if ( null === $body ) {
			self::$raw = self::error( null, -32700, 'Parse error' );
			return new WP_REST_Response( null, 400 );
		}
		$batch = is_array( $body ) && array_keys( $body ) === range( 0, count( $body ) - 1 );
		$out   = array();
		foreach ( $batch ? $body : array( $body ) as $msg ) {
			$r = self::dispatch( is_array( $msg ) ? $msg : array() );
			if ( null !== $r ) {
				$out[] = $r;
			}
		}
		if ( ! $out ) {
			return new WP_REST_Response( null, 202 ); // hanya notifikasi
		}
		self::$raw = $batch ? $out : $out[0];
		return new WP_REST_Response( null, 200 );
	}

	/** Kirim JSON-RPC apa adanya (WordPress tidak menambah apa pun). */
	public static function serve( $served, $result, $request, $server ) {
		if ( 0 !== strpos( (string) $request->get_route(), '/sal/v1/mcp/' ) ) {
			return $served;
		}
		if ( null !== self::$raw ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			echo wp_json_encode( self::$raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore
		} elseif ( $result instanceof WP_HTTP_Response && 404 === $result->get_status() ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			echo '{"error":"not found"}';
		}
		return true;
	}

	private static function error( $id, $code, $message ) {
		return array( 'jsonrpc' => '2.0', 'id' => $id, 'error' => array( 'code' => $code, 'message' => $message ) );
	}

	private static function ok( $id, $result ) {
		return array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => $result );
	}

	public static function dispatch( array $m ) {
		$id     = array_key_exists( 'id', $m ) ? $m['id'] : null;
		$method = isset( $m['method'] ) ? (string) $m['method'] : '';
		$params = isset( $m['params'] ) && is_array( $m['params'] ) ? $m['params'] : array();
		$notify = ! array_key_exists( 'id', $m );

		if ( '' === $method ) {
			return $notify ? null : self::error( $id, -32600, 'Invalid Request' );
		}
		if ( $notify ) {
			return null; // notifications/initialized, notifications/cancelled, dll.
		}
		switch ( $method ) {
			case 'initialize':
				$want = isset( $params['protocolVersion'] ) ? (string) $params['protocolVersion'] : self::PROTOCOL;
				$ok   = in_array( $want, array( '2024-11-05', '2025-03-26', '2025-06-18', '2025-11-25' ), true );
				return self::ok( $id, array(
					'protocolVersion' => $ok ? $want : self::PROTOCOL,
					'capabilities'    => array( 'tools' => array( 'listChanged' => false ) ),
					'serverInfo'      => array( 'name' => 'shopee-linker-' . SAL_Ext::site_name(), 'title' => 'Shopee Linker · ' . SAL_Ext::site_name(), 'version' => self::version() ),
					'instructions'    => 'Konektor plugin Shopee Auto Affiliate Linker di ' . SAL_Ext::site_name() . '. Gunakan untuk melihat produk affiliate Shopee, statistik klik, saran produk, dan artikel. Alat yang mengubah data selalu dipanggil dulu tanpa konfirmasi untuk menampilkan pratinjau; tunjukkan nilai lama dan baru ke pengguna, dan panggil lagi dengan konfirmasi=true hanya setelah pengguna setuju. Jawab dalam bahasa Indonesia.',
				) );
			case 'ping':
				return self::ok( $id, new stdClass() );
			case 'tools/list':
				return self::ok( $id, array( 'tools' => self::tools() ) );
			case 'tools/call':
				$name = isset( $params['name'] ) ? (string) $params['name'] : '';
				$args = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : array();
				return self::ok( $id, self::call( $name, $args ) );
			case 'resources/list':
				return self::ok( $id, array( 'resources' => array() ) );
			case 'prompts/list':
				return self::ok( $id, array( 'prompts' => array() ) );
		}
		return self::error( $id, -32601, 'Method not found: ' . $method );
	}

	/* ------------------------------------------------------------------ */
	/* Daftar alat                                                        */
	/* ------------------------------------------------------------------ */

	private static function schema( array $props = array(), array $required = array() ) {
		$s = array( 'type' => 'object', 'properties' => $props ? $props : new stdClass() );
		if ( $required ) {
			$s['required'] = $required;
		}
		return $s;
	}

	public static function tools() {
		$ro   = array( 'readOnlyHint' => true, 'openWorldHint' => false );
		$rw   = array( 'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false );
		$prod = array( 'type' => 'string', 'description' => 'ID produk (mis. r1a2b3c4d) atau nama/kata kunci produk.' );
		$conf = array( 'type' => 'boolean', 'description' => 'false/kosong = hanya pratinjau. true = jalankan perubahan (hanya setelah pengguna setuju).' );
		$t    = array(
			array(
				'name'        => 'ringkasan_situs',
				'title'       => 'Ringkasan situs',
				'description' => 'Ringkasan plugin di situs ini: jumlah produk (aktif, punya gambar), antrean, saran produk, klik 7 hari, dan pengaturan kartu produk.',
				'inputSchema' => self::schema(),
				'annotations' => $ro,
			),
			array(
				'name'        => 'daftar_produk',
				'title'       => 'Daftar produk',
				'description' => 'Daftar produk affiliate (nama, variasi nama, link, status, harga, klik 30 hari). Bisa dicari dan diurutkan.',
				'inputSchema' => self::schema( array(
					'cari'   => array( 'type' => 'string', 'description' => 'Kata yang dicari di nama, judul, atau link.' ),
					'urut'   => array( 'type' => 'string', 'enum' => array( 'klik', 'nama', 'terbaru' ), 'description' => 'Urutan. Bawaan: klik.' ),
					'status' => array( 'type' => 'string', 'enum' => array( 'semua', 'aktif', 'nonaktif', 'tanpa_gambar' ), 'description' => 'Saring. Bawaan: semua.' ),
					'batas'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'Maksimal baris. Bawaan 50.' ),
				) ),
				'annotations' => $ro,
			),
			array(
				'name'        => 'detail_produk',
				'title'       => 'Detail produk',
				'description' => 'Detail satu produk: kata kunci, link, judul listing, harga, gambar, spesifikasi, deskripsi, komisi, sumber listing, dan klik.',
				'inputSchema' => self::schema( array( 'produk' => $prod ), array( 'produk' ) ),
				'annotations' => $ro,
			),
			array(
				'name'        => 'statistik_klik',
				'title'       => 'Statistik klik',
				'description' => 'Statistik klik link Shopee: total, unik, persentase HP, persentase dari kartu produk, produk dan artikel teratas, klik per hari.',
				'inputSchema' => self::schema( array( 'hari' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 365, 'description' => 'Rentang hari ke belakang. Bawaan 7.' ) ) ),
				'annotations' => $ro,
			),
			array(
				'name'        => 'saran_produk',
				'title'       => 'Saran produk',
				'description' => 'Nama produk yang sering disebut di artikel tapi belum punya link affiliate, dengan jumlah sebutan dan contoh artikel.',
				'inputSchema' => self::schema( array(
					'batas'        => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Bawaan 20.' ),
					'pindai_ulang' => array( 'type' => 'boolean', 'description' => 'Pindai ulang artikel dulu (lebih lambat).' ),
				) ),
				'annotations' => $ro,
			),
			array(
				'name'        => 'artikel_menyebut_produk',
				'title'       => 'Artikel yang menyebut produk',
				'description' => 'Artikel terbit yang menyebut nama produk tertentu (produk yang sudah ada atau sembarang nama), dengan jumlah sebutan.',
				'inputSchema' => self::schema( array(
					'produk' => array( 'type' => 'string', 'description' => 'ID produk, nama produk yang sudah ada, atau nama apa saja.' ),
					'batas'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Bawaan 20.' ),
				), array( 'produk' ) ),
				'annotations' => $ro,
			),
			array(
				'name'        => 'artikel_tanpa_produk',
				'title'       => 'Artikel tanpa produk',
				'description' => 'Artikel terbit terbaru yang tidak menyebut satu pun produk di daftar (peluang menambah link atau kartu produk).',
				'inputSchema' => self::schema( array( 'batas' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Bawaan 20.' ) ) ),
				'annotations' => $ro,
			),
			array(
				'name'        => 'antrean_produk',
				'title'       => 'Antrean produk',
				'description' => 'Produk di antrean (dikirim dari ekstensi Cari Komisi, belum diberi nama).',
				'inputSchema' => self::schema(),
				'annotations' => $ro,
			),
		);
		if ( ! empty( self::settings()['write'] ) ) {
			$t[] = array(
				'name'        => 'simpan_produk',
				'title'       => 'Simpan produk',
				'description' => 'Tambah produk baru atau ganti link/data produk yang ada. Panggil dulu tanpa konfirmasi untuk pratinjau nilai lama dan baru, lalu dengan konfirmasi=true setelah pengguna setuju. Link harus link Shopee (s.shopee.co.id / shopee.co.id).',
				'inputSchema' => self::schema( array(
					'nama'       => array( 'type' => 'string', 'description' => 'Kata kunci di artikel. Variasi dipisah |, mis. "Gelas Kaca | gelas kaca double wall".' ),
					'link'       => array( 'type' => 'string', 'description' => 'Link affiliate Shopee.' ),
					'produk'     => array( 'type' => 'string', 'description' => 'Opsional: ID atau nama produk yang mau diganti. Kosong = cari dari nama.' ),
					'judul'      => array( 'type' => 'string', 'description' => 'Opsional: judul listing untuk kartu produk.' ),
					'harga'      => array( 'type' => 'string', 'description' => 'Opsional: harga, mis. Rp59.000.' ),
					'gambar'     => array( 'type' => 'string', 'description' => 'Opsional: URL gambar https.' ),
					'konfirmasi' => $conf,
				), array( 'link' ) ),
				'annotations' => $rw,
			);
			$t[] = array(
				'name'        => 'ubah_status_produk',
				'title'       => 'Aktifkan/nonaktifkan produk',
				'description' => 'Aktifkan atau nonaktifkan produk (produk nonaktif tidak ditautkan dan tidak muncul di kartu). Pratinjau dulu, lalu konfirmasi=true.',
				'inputSchema' => self::schema( array(
					'produk'     => $prod,
					'aktif'      => array( 'type' => 'boolean' ),
					'konfirmasi' => $conf,
				), array( 'produk', 'aktif' ) ),
				'annotations' => $rw,
			);
			$t[] = array(
				'name'        => 'simpan_dari_antrean',
				'title'       => 'Simpan produk dari antrean',
				'description' => 'Beri nama produk di antrean lalu simpan jadi produk (link dan detail listing dari antrean). Pratinjau dulu, lalu konfirmasi=true.',
				'inputSchema' => self::schema( array(
					'item_id'    => array( 'type' => 'string', 'description' => 'ID listing dari antrean_produk.' ),
					'nama'       => array( 'type' => 'string', 'description' => 'Kata kunci di artikel, variasi dipisah |.' ),
					'konfirmasi' => $conf,
				), array( 'item_id', 'nama' ) ),
				'annotations' => $rw,
			);
			$t[] = array(
				'name'        => 'abaikan_saran',
				'title'       => 'Abaikan saran produk',
				'description' => 'Jangan sarankan nama ini lagi di Saran Produk.',
				'inputSchema' => self::schema( array( 'nama' => array( 'type' => 'string', 'description' => 'Nama dari saran_produk.' ) ), array( 'nama' ) ),
				'annotations' => array( 'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ),
			);
		}
		$t[] = array(
			'name'        => 'diagnosa_artikel',
			'title'       => 'Diagnosa artikel',
			'description' => 'Cek kenapa link/kartu Shopee tidak muncul di satu artikel: pengaturan tipe konten, produk yang cocok, uji penyisipan link pada isi artikel, daftar callback the_content, dan URL diagnosa (berlaku 30 menit) yang menampilkan komentar <!-- SAL-DEBUG --> di halaman.',
			'inputSchema' => self::schema( array( 'artikel' => array( 'type' => 'string', 'description' => 'URL atau ID artikel.' ) ), array( 'artikel' ) ),
			'annotations' => $ro,
		);
		return $t;
	}

	/* ------------------------------------------------------------------ */
	/* Pelaksanaan alat                                                   */
	/* ------------------------------------------------------------------ */

	private static function call( $name, array $a ) {
		$map = array(
			'ringkasan_situs'         => 't_overview',
			'daftar_produk'           => 't_list',
			'detail_produk'           => 't_detail',
			'statistik_klik'          => 't_clicks',
			'saran_produk'            => 't_suggest',
			'artikel_menyebut_produk' => 't_mentions',
			'artikel_tanpa_produk'    => 't_no_products',
			'antrean_produk'          => 't_queue',
			'simpan_produk'           => 't_save',
			'ubah_status_produk'      => 't_status',
			'simpan_dari_antrean'     => 't_from_queue',
			'abaikan_saran'           => 't_ignore',
			'diagnosa_artikel'        => 't_diagnose',
		);
		$write = array( 't_save', 't_status', 't_from_queue', 't_ignore' );
		if ( ! isset( $map[ $name ] ) || ( in_array( $map[ $name ], $write, true ) && empty( self::settings()['write'] ) ) ) {
			return self::text( array( 'error' => 'Alat tidak dikenal: ' . $name ), true );
		}
		try {
			$res = call_user_func( array( __CLASS__, $map[ $name ] ), $a );
			return self::text( $res, ! empty( $res['error'] ) );
		} catch ( Throwable $e ) {
			return self::text( array( 'error' => $e->getMessage() ), true );
		}
	}

	private static function text( $data, $is_error = false ) {
		return array(
			'content'           => array( array( 'type' => 'text', 'text' => wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) ) ),
			'structuredContent' => is_array( $data ) && $data ? $data : new stdClass(),
			'isError'           => (bool) $is_error,
		);
	}

	public static function t_diagnose( array $a ) {
		$in  = isset( $a['artikel'] ) ? trim( (string) $a['artikel'] ) : '';
		$pid = ctype_digit( $in ) ? (int) $in : url_to_postid( $in );
		$p   = $pid ? get_post( $pid ) : null;
		if ( ! $p ) {
			return array( 'error' => 'Artikel tidak ditemukan: ' . $in );
		}
		$s     = SAL_Plugin::settings();
		$raw   = get_option( SAL_Plugin::OPT_SETTINGS, array() );
		$rules = array_column( array_filter( SAL_Plugin::rules(), static function ( $r ) {
			return ! empty( $r['active'] ) && ! empty( $r['url'] ) && ! empty( $r['keywords'] );
		} ), null, 'id' );
		$cards = class_exists( 'SAL_Cards' ) ? SAL_Cards::settings() : array();
		$found = $rules ? SAL_Cards::mentions( $p->post_content, $rules ) : array();
		$names = array();
		foreach ( array_slice( $found, 0, 10, true ) as $rid => $n ) {
			if ( isset( $rules[ $rid ] ) ) {
				$names[] = SAL_Plugin::split_keywords( $rules[ $rid ]['keywords'] )[0] . ' (' . (int) $n . 'x)';
			}
		}
		$test = $rules ? SAL_Plugin::link_html( wpautop( $p->post_content ), $rules, $s ) : '';
		$tok  = SAL_Debug::new_token();
		return array(
			'artikel'           => array( 'id' => $p->ID, 'judul' => get_the_title( $p ), 'tipe' => $p->post_type, 'status' => $p->post_status ),
			'tipe_konten'       => array( 'tersimpan' => isset( $raw['post_types'] ) ? $raw['post_types'] : '(belum disimpan)', 'dipakai' => $s['post_types'] ),
			'auto_link_mati'    => (bool) get_post_meta( $p->ID, SAL_Plugin::META_DISABLE, true ),
			'kartu_disembunyikan' => (bool) get_post_meta( $p->ID, '_sal_no_cards', true ),
			'kartu_aktif'       => ! empty( $cards['enabled'] ),
			'produk_aktif'      => count( $rules ),
			'produk_disebut'    => $names,
			'uji_link_di_isi'   => substr_count( $test, 'data-sal=' ),
			'callback_the_content' => SAL_Debug::callbacks(),
			'url_diagnosa'      => add_query_arg( 'sal_debug', $tok, get_permalink( $p ) ),
			'catatan'           => 'Buka url_diagnosa (tanpa login) lalu cari komentar <!-- SAL-DEBUG di akhir HTML. Jika the_content_dipanggil = 0, tema tidak memakai the_content. Jika tahap berhenti sebelum prioritas 20, ada filter lain yang memotong rantai.',
		);
	}

	private static function int( array $a, $k, $def, $min, $max ) {
		return isset( $a[ $k ] ) ? max( $min, min( $max, (int) $a[ $k ] ) ) : $def;
	}

	private static function clicks_by_rule( $days ) {
		return class_exists( 'SAL_Tracking' ) ? SAL_Tracking::rule_clicks( $days ) : array();
	}

	/** Cari produk lewat ID atau nama (kata kunci mana pun, tanpa beda huruf). */
	public static function find_rule( $q ) {
		$q = trim( (string) $q );
		if ( '' === $q ) {
			return null;
		}
		$lq    = mb_strtolower( $q, 'UTF-8' );
		$rules = SAL_Plugin::rules();
		foreach ( $rules as $r ) {
			if ( $r['id'] === $q ) {
				return $r;
			}
		}
		foreach ( $rules as $r ) {
			foreach ( SAL_Plugin::split_keywords( $r['keywords'] ) as $k ) {
				if ( mb_strtolower( $k, 'UTF-8' ) === $lq ) {
					return $r;
				}
			}
		}
		return null;
	}

	private static function row( array $r, array $clicks ) {
		$d   = SAL_Details::get( $r['id'] );
		$kws = SAL_Plugin::split_keywords( $r['keywords'] );
		return array(
			'id'        => $r['id'],
			'nama'      => $kws ? $kws[0] : $r['keywords'],
			'variasi'   => array_slice( $kws, 1 ),
			'link'      => $r['url'],
			'aktif'     => ! empty( $r['active'] ),
			'judul'     => $d['title'],
			'harga'     => $d['price'],
			'gambar'    => '' !== $d['image'],
			'komisi'    => $d['commission'],
			'klik_30h'  => isset( $clicks[ $r['id'] ] ) ? $clicks[ $r['id'] ] : 0,
		);
	}

	public static function t_overview() {
		$rules  = SAL_Plugin::rules();
		$active = 0;
		$img    = 0;
		foreach ( $rules as $r ) {
			$active += ! empty( $r['active'] ) ? 1 : 0;
			$img    += '' !== SAL_Details::get( $r['id'] )['image'] ? 1 : 0;
		}
		$out = array(
			'situs'          => SAL_Ext::site_name(),
			'versi_plugin'   => self::version(),
			'produk'         => array( 'total' => count( $rules ), 'aktif' => $active, 'punya_gambar' => $img ),
			'antrean'        => count( SAL_Ext::queue() ),
			'jenis_website'  => class_exists( 'SAL_Niche' ) ? SAL_Niche::current_key() : '',
			'tag_link'       => SAL_Details::bm_settings()['tag'],
		);
		if ( class_exists( 'SAL_Suggest' ) ) {
			$c                   = get_option( SAL_Suggest::OPT_CACHE, array() );
			$out['saran_produk'] = isset( $c['items'] ) ? count( SAL_Suggest::payload( $c )['items'] ) : 0;
		}
		if ( class_exists( 'SAL_Tracking' ) ) {
			$st                  = SAL_Tracking::stats( 7 );
			$out['klik_7_hari']  = (int) $st['totals']['clicks'];
			$out['klik_unik_7h'] = (int) $st['totals']['uniq'];
		}
		if ( class_exists( 'SAL_Cards' ) ) {
			$cs                  = SAL_Cards::settings();
			$out['kartu_produk'] = array( 'aktif' => (bool) $cs['enabled'], 'tengah' => $cs['mid_style'], 'setelah_paragraf' => (int) $cs['mid_after'], 'rekomendasi' => $cs['end_on'] ? (int) $cs['end_count'] : 0 );
		}
		return $out;
	}

	public static function t_list( array $a ) {
		$clicks = self::clicks_by_rule( 30 );
		$q      = isset( $a['cari'] ) ? mb_strtolower( trim( (string) $a['cari'] ), 'UTF-8' ) : '';
		$st     = isset( $a['status'] ) ? (string) $a['status'] : 'semua';
		$rows   = array();
		foreach ( SAL_Plugin::rules() as $i => $r ) {
			$row          = self::row( $r, $clicks );
			$row['_i']    = $i;
			if ( '' !== $q && false === mb_strpos( mb_strtolower( $r['keywords'] . ' ' . $row['judul'] . ' ' . $r['url'], 'UTF-8' ), $q ) ) {
				continue;
			}
			if ( ( 'aktif' === $st && ! $row['aktif'] ) || ( 'nonaktif' === $st && $row['aktif'] ) || ( 'tanpa_gambar' === $st && $row['gambar'] ) ) {
				continue;
			}
			$rows[] = $row;
		}
		$urut = isset( $a['urut'] ) ? (string) $a['urut'] : 'klik';
		usort( $rows, static function ( $x, $y ) use ( $urut ) {
			if ( 'nama' === $urut ) {
				return strcasecmp( $x['nama'], $y['nama'] );
			}
			if ( 'terbaru' === $urut ) {
				return $y['_i'] - $x['_i'];
			}
			return $y['klik_30h'] - $x['klik_30h'];
		} );
		$total = count( $rows );
		$rows  = array_slice( $rows, 0, self::int( $a, 'batas', 50, 1, 200 ) );
		foreach ( $rows as &$r ) {
			unset( $r['_i'] );
		}
		return array( 'total' => $total, 'ditampilkan' => count( $rows ), 'produk' => $rows );
	}

	public static function t_detail( array $a ) {
		$r = self::find_rule( isset( $a['produk'] ) ? $a['produk'] : '' );
		if ( ! $r ) {
			return array( 'error' => 'Produk tidak ditemukan. Pakai daftar_produk untuk melihat nama dan ID.' );
		}
		$d   = SAL_Details::get( $r['id'] );
		$out = self::row( $r, self::clicks_by_rule( 30 ) );
		return array_merge( $out, array(
			'label'        => isset( $r['label'] ) ? $r['label'] : '',
			'gambar_url'   => $d['image'],
			'spesifikasi'  => $d['specs'],
			'deskripsi'    => mb_substr( (string) $d['description'], 0, 1500 ),
			'sumber'       => $d['source'],
			'diperbarui'   => $d['updated'],
			'klik_7h'      => (int) ( isset( self::clicks_by_rule( 7 )[ $r['id'] ] ) ? self::clicks_by_rule( 7 )[ $r['id'] ] : 0 ),
			'edit_url'     => admin_url( 'admin.php?page=' . SAL_Details::SLUG . '&rule=' . $r['id'] ),
		) );
	}

	public static function t_clicks( array $a ) {
		if ( ! class_exists( 'SAL_Tracking' ) ) {
			return array( 'error' => 'Pelacakan klik tidak aktif.' );
		}
		$days  = self::int( $a, 'hari', 7, 1, 365 );
		$st    = SAL_Tracking::stats( $days );
		$names = array();
		foreach ( SAL_Plugin::rules() as $r ) {
			$k                  = SAL_Plugin::split_keywords( $r['keywords'] );
			$names[ $r['id'] ] = $k ? $k[0] : $r['keywords'];
		}
		$tot  = $st['totals'];
		$clk  = (int) $tot['clicks'];
		$prod = array();
		foreach ( array_slice( (array) $st['prods'], 0, 15 ) as $p ) {
			$prod[] = array( 'produk' => $p['rule_id'] && isset( $names[ $p['rule_id'] ] ) ? $names[ $p['rule_id'] ] : '(link Shopee lain) ' . $p['url'], 'id' => $p['rule_id'], 'klik' => (int) $p['c'], 'unik' => (int) $p['u'] );
		}
		$posts = array();
		foreach ( array_slice( (array) $st['posts'], 0, 15 ) as $p ) {
			$pid     = (int) $p['post_id'];
			$posts[] = array( 'artikel' => $pid ? get_the_title( $pid ) : '(tanpa artikel)', 'url' => $pid ? get_permalink( $pid ) : '', 'klik' => (int) $p['c'], 'produk_berbeda' => (int) $p['p'] );
		}
		$daily = array();
		foreach ( (array) $st['daily'] as $d ) {
			$daily[ $d['d'] ] = (int) $d['c'];
		}
		return array(
			'rentang_hari'       => $days,
			'total_klik'         => $clk,
			'klik_unik'          => (int) $tot['uniq'],
			'persen_dari_hp'     => $clk ? round( (int) $tot['mobile'] / $clk * 100 ) : 0,
			'persen_dari_kartu'  => $clk && isset( $tot['cards'] ) ? round( (int) $tot['cards'] / $clk * 100 ) : 0,
			'produk_teratas'     => $prod,
			'artikel_teratas'    => $posts,
			'per_hari'           => $daily,
		);
	}

	public static function t_suggest( array $a ) {
		if ( ! class_exists( 'SAL_Suggest' ) ) {
			return array( 'error' => 'Modul Saran Produk tidak aktif.' );
		}
		$c = get_option( SAL_Suggest::OPT_CACHE, array() );
		if ( ! empty( $a['pindai_ulang'] ) || empty( $c['items'] ) ) {
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 120 ); // phpcs:ignore
			}
			$c          = SAL_Suggest::scan( 300 );
			$c['limit'] = 300;
			update_option( SAL_Suggest::OPT_CACHE, $c, false );
		}
		$p   = SAL_Suggest::payload( $c );
		$out = array();
		foreach ( $p['items'] as $it ) {
			if ( ! empty( $it['ignored'] ) ) {
				continue;
			}
			$out[] = array(
				'nama'     => $it['name'],
				'variasi'  => isset( $it['variants'] ) ? array_values( (array) $it['variants'] ) : array(),
				'disebut'  => (int) $it['count'],
				'artikel'  => isset( $it['n_posts'] ) ? (int) $it['n_posts'] : 0,
				'contoh'   => array_slice( array_map( static function ( $x ) {
					return array( 'judul' => $x['t'], 'url' => $x['u'] );
				}, (array) $it['posts'] ), 0, 3 ),
			);
			if ( count( $out ) >= self::int( $a, 'batas', 20, 1, 100 ) ) {
				break;
			}
		}
		return array( 'dipindai' => $p['time'], 'jumlah_artikel' => $p['posts'], 'saran' => $out, 'catatan' => 'Cari listing di Shopee lewat ekstensi Cari Komisi (tab Saran Produk), lalu simpan dengan simpan_produk.' );
	}

	private static function recent_posts( $n ) {
		$pts = (array) SAL_Plugin::settings()['post_types'];
		return get_posts( array( 'post_type' => $pts ? $pts : array( 'post' ), 'post_status' => 'publish', 'posts_per_page' => $n, 'orderby' => 'date', 'order' => 'DESC', 'no_found_rows' => true ) );
	}

	public static function t_mentions( array $a ) {
		$q = isset( $a['produk'] ) ? trim( (string) $a['produk'] ) : '';
		$r = self::find_rule( $q );
		if ( $r ) {
			$rules = array( $r['id'] => $r );
			$label = SAL_Plugin::split_keywords( $r['keywords'] )[0];
		} else {
			if ( '' === $q ) {
				return array( 'error' => 'Isi nama produk.' );
			}
			$rules = array( 'x' => array( 'id' => 'x', 'keywords' => $q ) );
			$label = $q;
		}
		$limit = self::int( $a, 'batas', 20, 1, 100 );
		$out   = array();
		$ids   = get_posts( array(
			'post_type'      => (array) SAL_Plugin::settings()['post_types'],
			'post_status'    => 'publish',
			's'              => SAL_Plugin::split_keywords( $rules[ key( $rules ) ]['keywords'] )[0],
			'posts_per_page' => 200,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		) );
		foreach ( $ids as $pid ) {
			$p = get_post( $pid );
			$m = $p ? SAL_Cards::mentions( $p->post_content, $rules ) : array();
			if ( $m ) {
				$out[] = array( 'judul' => get_the_title( $pid ), 'url' => get_permalink( $pid ), 'tanggal' => get_the_date( 'Y-m-d', $pid ), 'disebut' => (int) reset( $m ) );
			}
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return array( 'produk' => $label, 'sudah_ada_di_daftar' => (bool) $r, 'artikel' => $out );
	}

	public static function t_no_products( array $a ) {
		$rules = array();
		foreach ( SAL_Plugin::rules() as $r ) {
			if ( ! empty( $r['active'] ) ) {
				$rules[ $r['id'] ] = $r;
			}
		}
		$limit = self::int( $a, 'batas', 20, 1, 100 );
		$out   = array();
		foreach ( self::recent_posts( 150 ) as $p ) {
			if ( ! SAL_Cards::mentions( $p->post_content, $rules ) ) {
				$out[] = array( 'judul' => get_the_title( $p ), 'url' => get_permalink( $p ), 'tanggal' => get_the_date( 'Y-m-d', $p ) );
				if ( count( $out ) >= $limit ) {
					break;
				}
			}
		}
		return array( 'artikel' => $out, 'catatan' => 'Dari 150 artikel terbaru. Kartu produk di artikel ini akan terisi produk pengisi (kategori sama/acak) sesuai pengaturan.' );
	}

	public static function t_queue() {
		$out = array();
		foreach ( array_reverse( SAL_Ext::queue(), true ) as $id => $it ) {
			$out[] = array( 'item_id' => (string) $id, 'judul' => $it['title'], 'harga' => $it['price'], 'komisi' => $it['commission'], 'link' => $it['url'], 'listing' => $it['source'], 'saran_nama' => SAL_Ext::short_name( $it['title'] ), 'masuk' => $it['added'] );
		}
		return array( 'jumlah' => count( $out ), 'antrean' => $out );
	}

	/* --- alat yang mengubah data --- */

	public static function t_save( array $a ) {
		$link = isset( $a['link'] ) ? trim( (string) $a['link'] ) : '';
		$nama = isset( $a['nama'] ) ? sanitize_text_field( (string) $a['nama'] ) : '';
		if ( ! preg_match( '#^https://([a-z0-9-]+\.)*(shopee\.co\.id|shope\.ee)/#i', $link ) ) {
			return array( 'error' => 'Link harus link Shopee (https://s.shopee.co.id/… atau https://shopee.co.id/…).' );
		}
		$r = ! empty( $a['produk'] ) ? self::find_rule( $a['produk'] ) : null;
		if ( ! empty( $a['produk'] ) && ! $r ) {
			return array( 'error' => 'Produk yang mau diganti tidak ditemukan: ' . $a['produk'] );
		}
		if ( ! $r && '' !== $nama ) {
			$k = SAL_Plugin::split_keywords( $nama );
			$r = $k ? self::find_rule( $k[0] ) : null;
		}
		if ( ! $r && '' === $nama ) {
			return array( 'error' => 'Isi nama (kata kunci) untuk produk baru.' );
		}
		$old = $r ? SAL_Details::get( $r['id'] ) : null;
		$new = array(
			'nama'   => $r ? ( '' !== $nama ? self::merged_keywords( $r['keywords'], $nama ) : $r['keywords'] ) : $nama,
			'link'   => $link,
			'judul'  => isset( $a['judul'] ) && '' !== $a['judul'] ? sanitize_text_field( $a['judul'] ) : ( $old ? $old['title'] : '' ),
			'harga'  => isset( $a['harga'] ) && '' !== $a['harga'] ? sanitize_text_field( $a['harga'] ) : ( $old ? $old['price'] : '' ),
			'gambar' => isset( $a['gambar'] ) && '' !== $a['gambar'] ? esc_url_raw( $a['gambar'], array( 'https' ) ) : ( $old ? $old['image'] : '' ),
		);
		$lama = $r ? array( 'nama' => $r['keywords'], 'link' => $r['url'], 'judul' => $old['title'], 'harga' => $old['price'], 'gambar' => $old['image'] ) : null;

		if ( empty( $a['konfirmasi'] ) ) {
			return array(
				'pratinjau' => true,
				'aksi'      => $r ? 'perbarui produk ' . $r['id'] : 'produk baru',
				'lama'      => $lama,
				'baru'      => $new,
				'catatan'   => 'Belum disimpan. Tunjukkan perbedaannya ke pengguna; panggil lagi dengan konfirmasi=true jika setuju.',
			);
		}
		$res = SAL_Ext::save_product( array(
			'item_id' => '', 'shop_id' => '', 'keywords' => $new['nama'], 'url' => $link,
			'title' => $new['judul'], 'price' => $new['harga'], 'image' => $new['gambar'],
			'description' => '', 'specs' => '', 'source' => '', 'commission' => '', 'rate' => 0, 'komisi' => 0, 'sold' => 0,
			'rule_id' => $r ? $r['id'] : '',
		) );
		if ( is_wp_error( $res ) ) {
			return array( 'error' => $res->get_error_message() );
		}
		return array( 'tersimpan' => true, 'status' => $res['status'], 'id' => $res['id'], 'nama' => $res['name'], 'lama' => $lama, 'baru' => $new, 'edit_url' => $res['edit'] );
	}

	private static function merged_keywords( $old, $add ) {
		$kws   = SAL_Plugin::split_keywords( $old );
		$lower = array_map( static function ( $x ) {
			return mb_strtolower( $x, 'UTF-8' );
		}, $kws );
		foreach ( SAL_Plugin::split_keywords( $add ) as $k ) {
			if ( ! in_array( mb_strtolower( $k, 'UTF-8' ), $lower, true ) ) {
				$kws[]   = $k;
				$lower[] = mb_strtolower( $k, 'UTF-8' );
			}
		}
		return implode( ' | ', $kws );
	}

	public static function t_status( array $a ) {
		$r = self::find_rule( isset( $a['produk'] ) ? $a['produk'] : '' );
		if ( ! $r ) {
			return array( 'error' => 'Produk tidak ditemukan.' );
		}
		$want = ! empty( $a['aktif'] );
		$name = SAL_Plugin::split_keywords( $r['keywords'] )[0];
		if ( (bool) ! empty( $r['active'] ) === $want ) {
			return array( 'tidak_berubah' => true, 'produk' => $name, 'aktif' => $want );
		}
		if ( empty( $a['konfirmasi'] ) ) {
			return array( 'pratinjau' => true, 'produk' => $name, 'id' => $r['id'], 'lama' => array( 'aktif' => ! $want ), 'baru' => array( 'aktif' => $want ), 'catatan' => 'Belum diubah. Panggil lagi dengan konfirmasi=true jika pengguna setuju.' );
		}
		SAL_Plugin::set_active( $r['id'], $want );
		return array( 'diubah' => true, 'produk' => $name, 'id' => $r['id'], 'aktif' => $want );
	}

	public static function t_from_queue( array $a ) {
		$id = preg_replace( '/\D/', '', isset( $a['item_id'] ) ? (string) $a['item_id'] : '' );
		$q  = SAL_Ext::queue();
		if ( ! isset( $q[ $id ] ) ) {
			return array( 'error' => 'Item tidak ada di antrean. Lihat antrean_produk.' );
		}
		$it   = $q[ $id ];
		$nama = isset( $a['nama'] ) ? sanitize_text_field( (string) $a['nama'] ) : '';
		if ( '' === trim( $nama ) ) {
			return array( 'error' => 'Isi nama produk.' );
		}
		$exist = SAL_Details::find_by_item( $id );
		$prev  = array( 'item_id' => $id, 'judul' => $it['title'], 'link' => $it['url'], 'harga' => $it['price'], 'nama_baru' => $nama, 'aksi' => $exist ? 'ganti link produk ' . $exist : 'produk baru' );
		if ( empty( $a['konfirmasi'] ) ) {
			return array( 'pratinjau' => true, 'akan_disimpan' => $prev, 'catatan' => 'Belum disimpan. Panggil lagi dengan konfirmasi=true jika pengguna setuju.' );
		}
		$it['keywords'] = $nama;
		$it['rule_id']  = $exist;
		$res            = SAL_Ext::save_product( $it );
		if ( is_wp_error( $res ) ) {
			return array( 'error' => $res->get_error_message() );
		}
		return array( 'tersimpan' => true, 'status' => $res['status'], 'id' => $res['id'], 'nama' => $res['name'], 'edit_url' => $res['edit'] );
	}

	public static function t_ignore( array $a ) {
		if ( ! class_exists( 'SAL_Suggest' ) ) {
			return array( 'error' => 'Modul Saran Produk tidak aktif.' );
		}
		$key = SAL_Suggest::norm( sanitize_text_field( isset( $a['nama'] ) ? (string) $a['nama'] : '' ) );
		if ( '' === $key ) {
			return array( 'error' => 'Isi nama saran.' );
		}
		$ign         = (array) get_option( SAL_Suggest::OPT_IGNORE, array() );
		$ign[ $key ] = 1;
		update_option( SAL_Suggest::OPT_IGNORE, $ign, false );
		return array( 'diabaikan' => $a['nama'] );
	}

	/* ------------------------------------------------------------------ */
	/* Admin                                                              */
	/* ------------------------------------------------------------------ */

	private static function version() {
		$d = function_exists( 'get_file_data' ) ? get_file_data( dirname( __DIR__ ) . '/shopee-auto-linker.php', array( 'v' => 'Version' ) ) : array( 'v' => '' );
		return $d['v'];
	}

	public static function menu() {
		add_submenu_page( SAL_Plugin::SLUG, 'Konektor Claude', 'Konektor Claude', 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Tidak diizinkan.' );
		}
		check_admin_referer( 'sal_mcp_save' );
		$s = self::settings();
		if ( isset( $_POST['regen'] ) ) {
			$s['key'] = wp_generate_password( 40, false, false );
		} else {
			$s['enabled'] = empty( $_POST['enabled'] ) ? 0 : 1;
			$s['write']   = empty( $_POST['write'] ) ? 0 : 1;
		}
		update_option( self::OPT, $s, false );
		self::key();
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'saved' => isset( $_POST['regen'] ) ? 'key' : 1 ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function render() {
		$s   = self::settings();
		$url = self::url();
		$msg = isset( $_GET['saved'] ) ? sanitize_key( $_GET['saved'] ) : ''; // phpcs:ignore
		?>
		<div class="wrap">
			<h1>Konektor Claude</h1>
			<?php if ( 'key' === $msg ) : ?>
				<div class="notice notice-warning is-dismissible"><p>Alamat baru dibuat. Alamat lama tidak berlaku lagi: ganti alamat konektor di Claude.</p></div>
			<?php elseif ( $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p>Disimpan.</p></div>
			<?php endif; ?>
			<p>Hubungkan plugin ini ke Claude supaya Anda bisa bertanya dan memberi perintah lewat chat, misalnya <em>"produk apa yang paling banyak diklik minggu ini?"</em>, <em>"artikel mana yang belum ada produknya?"</em>, atau <em>"ganti link Gelas Kaca dengan link ini"</em>. Setiap perubahan ditampilkan dulu (nilai lama dan baru) dan baru dijalankan setelah Anda setuju.</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'sal_mcp_save' ); ?>
				<input type="hidden" name="action" value="sal_mcp_save">
				<table class="form-table" role="presentation">
					<tr><th>Aktifkan</th><td><label><input type="checkbox" name="enabled" value="1" <?php checked( $s['enabled'] ); ?>> Izinkan Claude mengakses plugin ini</label></td></tr>
					<tr><th>Boleh mengubah data</th><td><label><input type="checkbox" name="write" value="1" <?php checked( $s['write'] ); ?>> Simpan produk, ganti link, aktifkan/nonaktifkan, abaikan saran</label>
						<p class="description">Matikan kalau Claude cukup membaca data saja.</p></td></tr>
				</table>
				<?php submit_button( 'Simpan' ); ?>
			</form>

			<h2>Alamat konektor</h2>
			<?php if ( empty( $s['enabled'] ) ) : ?>
				<p><strong>Konektor belum aktif.</strong> Centang <em>Aktifkan</em> lalu Simpan.</p>
			<?php endif; ?>
			<p><input type="text" id="sal-mcp-url" class="large-text code" readonly value="<?php echo esc_attr( $url ); ?>" onclick="this.select()">
				<button type="button" class="button" onclick="navigator.clipboard.writeText(document.getElementById('sal-mcp-url').value).then(()=>{this.textContent='Tersalin ✔'})">Salin alamat</button></p>
			<p class="description">Alamat ini berisi kunci rahasia: siapa pun yang memegangnya bisa memakai konektor ini. Jangan dibagikan.</p>

			<h2>Cara memasang di Claude</h2>
			<ol>
				<li>Di claude.ai buka <strong>Settings → Connectors</strong> (atau <em>Customize → Connectors</em>), klik <strong>Add custom connector</strong>.</li>
				<li>Nama: <code>Shopee Linker <?php echo esc_html( SAL_Ext::site_name() ); ?></code>. URL: tempel alamat di atas. Tidak perlu OAuth; klik <strong>Add</strong>.</li>
				<li>Ulangi untuk website Anda yang lain, dengan alamat dari plugin di website itu.</li>
				<li>Di chat, aktifkan konektornya lewat menu alat, lalu tanya misalnya: <em>"Ringkas performa link Shopee di <?php echo esc_html( SAL_Ext::site_name() ); ?> 30 hari terakhir."</em></li>
			</ol>
			<p class="description">Claude menghubungi website Anda dari server Anthropic, jadi website harus bisa diakses publik lewat HTTPS. Kalau memakai firewall atau Cloudflare yang memblokir bot, izinkan alamat <code>/wp-json/sal/v1/mcp/</code>. Pemeriksaan bot Anti Scraper Guard otomatis dilewati untuk alamat ini.</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Buat alamat baru? Konektor yang sudah dipasang di Claude harus diganti alamatnya.')">
				<?php wp_nonce_field( 'sal_mcp_save' ); ?>
				<input type="hidden" name="action" value="sal_mcp_save">
				<input type="hidden" name="regen" value="1">
				<button class="button">Buat alamat baru</button> <span class="description">Pakai ini kalau alamat pernah tersebar.</span>
			</form>
		</div>
		<?php
	}
}

SAL_MCP::init();
