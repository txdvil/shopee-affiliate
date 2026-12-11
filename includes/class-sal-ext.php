<?php
/**
 * Integrasi dengan ekstensi Chrome "Cari Komisi".
 *
 * Ekstensi berjalan di browser pengguna yang sudah login Shopee Affiliate. Ekstensi membuat link
 * affiliate (short link resmi) dan mengirim data listing ke endpoint REST di bawah:
 *
 *   GET  /wp-json/sal/v1/ext/ping                 info situs (tes koneksi)
 *   GET  /wp-json/sal/v1/ext/products             daftar produk + ID listing (untuk tanda "sudah ada")
 *   POST /wp-json/sal/v1/ext/product              simpan / perbarui satu produk + detail listing
 *   POST /wp-json/sal/v1/ext/queue                masukkan produk ke Antrean (diberi nama nanti di WordPress)
 *   GET  /wp-json/sal/v1/ext/suggestions          daftar Saran Produk (nama yang belum punya link)
 *   POST /wp-json/sal/v1/ext/suggestions/ignore   abaikan satu saran
 *
 * Semua permintaan wajib membawa header X-SAL-Key berisi kunci dari halaman Shopee Linker -> Cari Komisi.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SAL_Ext {

	const SLUG      = 'shopee-auto-linker-ext';
	const OPT_KEY   = 'sal_ext_key';
	const OPT_QUEUE = 'sal_ext_queue';
	const MAX_QUEUE = 300;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'rest' ) );
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 14 );
		add_action( 'admin_post_sal_ext_key', array( __CLASS__, 'handle_key' ) );
		add_action( 'admin_post_sal_ext_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_sal_ext_delete', array( __CLASS__, 'handle_delete' ) );
		add_action( 'admin_post_sal_ext_clear', array( __CLASS__, 'handle_clear' ) );
	}

	public static function uninstall() {
		delete_option( self::OPT_KEY );
		delete_option( self::OPT_QUEUE );
	}

	/* ------------------------------------------------------------------ */
	/* Kunci & kode pairing                                               */
	/* ------------------------------------------------------------------ */

	public static function key() {
		$k = (string) get_option( self::OPT_KEY, '' );
		if ( strlen( $k ) < 32 ) {
			$k = wp_generate_password( 40, false, false );
			update_option( self::OPT_KEY, $k, false );
		}
		return $k;
	}

	public static function site_name() {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		return preg_replace( '/^www\./', '', $host );
	}

	/** Kode yang ditempel di ekstensi: SAL1:<base64 JSON>. */
	public static function pair_code() {
		$data = array(
			'v' => 1,
			'u' => rest_url( 'sal/v1/ext/' ),
			'k' => self::key(),
			'n' => self::site_name(),
			't' => SAL_Details::bm_settings()['tag'],
		);
		return 'SAL1:' . base64_encode( wp_json_encode( $data ) );
	}

	/* ------------------------------------------------------------------ */
	/* REST                                                               */
	/* ------------------------------------------------------------------ */

	public static function rest() {
		$routes = array(
			'/ext/ping'               => array( 'GET', 'r_ping' ),
			'/ext/products'           => array( 'GET', 'r_products' ),
			'/ext/product'            => array( 'POST', 'r_product' ),
			'/ext/queue'              => array( 'POST', 'r_queue' ),
			'/ext/suggestions'        => array( 'GET', 'r_suggestions' ),
			'/ext/suggestions/ignore' => array( 'POST', 'r_ignore' ),
		);
		foreach ( $routes as $path => $r ) {
			register_rest_route( 'sal/v1', $path, array(
				'methods'             => $r[0],
				'callback'            => array( __CLASS__, $r[1] ),
				'permission_callback' => array( __CLASS__, 'auth' ),
			) );
		}
	}

	public static function auth( WP_REST_Request $req ) {
		$sent = (string) $req->get_header( 'x_sal_key' );
		$key  = (string) get_option( self::OPT_KEY, '' );
		if ( strlen( $key ) < 32 || '' === $sent || ! hash_equals( $key, $sent ) ) {
			return new WP_Error( 'sal_ext_key', 'Kunci ekstensi salah atau sudah diganti. Salin ulang kode dari Shopee Linker -> Cari Komisi.', array( 'status' => 401 ) );
		}
		return true;
	}

	public static function r_ping() {
		return array(
			'ok'       => true,
			'site'     => self::site_name(),
			'title'    => get_bloginfo( 'name' ),
			'tag'      => SAL_Details::bm_settings()['tag'],
			'niche'    => class_exists( 'SAL_Niche' ) ? SAL_Niche::current_key() : '',
			'products' => count( SAL_Plugin::rules() ),
			'queue'    => count( self::queue() ),
			'version'  => self::version(),
			'admin'    => admin_url( 'admin.php?page=' . self::SLUG ),
		);
	}

	public static function r_products() {
		$out = array();
		foreach ( SAL_Plugin::rules() as $r ) {
			$k     = SAL_Plugin::split_keywords( $r['keywords'] );
			$item  = SAL_Details::item_key( SAL_Details::get( $r['id'] )['source'] );
			$out[] = array(
				'id'     => $r['id'],
				'name'   => $k ? $k[0] : $r['keywords'],
				'url'    => $r['url'],
				'item'   => $item ? substr( $item, strpos( $item, '.' ) + 1 ) : '',
				'active' => ! empty( $r['active'] ) ? 1 : 0,
			);
		}
		return array( 'items' => $out, 'queue' => array_keys( self::queue() ) );
	}

	/** Bersihkan data produk yang dikirim ekstensi. */
	private static function clean_item( array $in ) {
		$item = preg_replace( '/\D/', '', isset( $in['item_id'] ) ? (string) $in['item_id'] : '' );
		$shop = preg_replace( '/\D/', '', isset( $in['shop_id'] ) ? (string) $in['shop_id'] : '' );
		$src  = isset( $in['source'] ) ? esc_url_raw( trim( (string) $in['source'] ), array( 'https' ) ) : '';
		if ( ! preg_match( '#^https://([a-z0-9-]+\.)*shopee\.co\.id/#i', $src ) ) {
			$src = '';
		}
		if ( ! $src && $item && $shop ) {
			$src = 'https://shopee.co.id/product/' . $shop . '/' . $item;
		}
		$url = isset( $in['url'] ) ? esc_url_raw( trim( (string) $in['url'] ), array( 'https' ) ) : '';
		if ( ! preg_match( '#^https://([a-z0-9-]+\.)*(shopee\.co\.id|shope\.ee)/#i', $url ) ) {
			$url = '';
		}
		$img = isset( $in['image'] ) ? esc_url_raw( trim( (string) $in['image'] ), array( 'https' ) ) : '';
		return array(
			'item_id'     => $item,
			'shop_id'     => $shop,
			'keywords'    => sanitize_text_field( isset( $in['keywords'] ) ? (string) $in['keywords'] : '' ),
			'url'         => $url,
			'title'       => sanitize_text_field( isset( $in['title'] ) ? (string) $in['title'] : '' ),
			'price'       => sanitize_text_field( isset( $in['price'] ) ? (string) $in['price'] : '' ),
			'image'       => $img,
			'description' => mb_substr( sanitize_textarea_field( isset( $in['description'] ) ? (string) $in['description'] : '' ), 0, 8000 ),
			'specs'       => mb_substr( sanitize_textarea_field( isset( $in['specs'] ) ? (string) $in['specs'] : '' ), 0, 4000 ),
			'source'      => $src,
			'commission'  => sanitize_text_field( isset( $in['commission'] ) ? (string) $in['commission'] : '' ),
			'rate'        => isset( $in['rate'] ) ? (float) $in['rate'] : 0,
			'komisi'      => isset( $in['komisi'] ) ? (int) $in['komisi'] : 0,
			'sold'        => isset( $in['sold'] ) ? (int) $in['sold'] : 0,
			'rule_id'     => isset( $in['rule_id'] ) ? sanitize_key( (string) $in['rule_id'] ) : '',
		);
	}

	private static function rule_by_id( $id ) {
		foreach ( SAL_Plugin::rules() as $r ) {
			if ( $r['id'] === $id ) {
				return $r;
			}
		}
		return null;
	}

	private static function rule_by_name( $name ) {
		$name = mb_strtolower( trim( (string) $name ), 'UTF-8' );
		foreach ( SAL_Plugin::rules() as $r ) {
			$k = SAL_Plugin::split_keywords( $r['keywords'] );
			if ( $k && mb_strtolower( $k[0], 'UTF-8' ) === $name ) {
				return $r;
			}
		}
		return null;
	}

	/** Gabungkan detail listing tanpa menghapus isian lama yang tidak dikirim (misalnya deskripsi). */
	private static function merge_details( $rule_id, array $it ) {
		$old = SAL_Details::get( $rule_id );
		$new = $old;
		foreach ( array( 'title', 'price', 'image', 'description', 'specs', 'source', 'commission' ) as $f ) {
			if ( '' !== $it[ $f ] ) {
				$new[ $f ] = $it[ $f ];
			}
		}
		SAL_Details::put( $rule_id, $new );
	}

	/**
	 * Simpan satu produk. Urutan pencocokan: rule_id -> ID listing -> nama (kata kunci pertama).
	 *
	 * @return array|WP_Error
	 */
	public static function save_product( array $it ) {
		if ( ! $it['url'] ) {
			return new WP_Error( 'sal_ext_url', 'Link affiliate kosong atau bukan link Shopee.', array( 'status' => 400 ) );
		}
		$rule = $it['rule_id'] ? self::rule_by_id( $it['rule_id'] ) : null;
		if ( ! $rule && $it['item_id'] ) {
			$rid  = SAL_Details::find_by_item( $it['item_id'] );
			$rule = $rid ? self::rule_by_id( $rid ) : null;
		}

		if ( $rule ) {
			// Produk sudah ada: ganti link. Kata kunci baru ditambahkan sebagai variasi nama.
			$kws = SAL_Plugin::split_keywords( $rule['keywords'] );
			foreach ( SAL_Plugin::split_keywords( $it['keywords'] ) as $k ) {
				$lower = array_map( static function ( $x ) {
					return mb_strtolower( $x, 'UTF-8' );
				}, $kws );
				if ( ! in_array( mb_strtolower( $k, 'UTF-8' ), $lower, true ) ) {
					$kws[] = $k;
				}
			}
			SAL_Plugin::upsert_rules( array( array( 'keywords' => implode( ' | ', $kws ), 'url' => $it['url'], 'label' => $rule['label'] ) ) );
			$status = 'updated';
		} else {
			if ( ! SAL_Plugin::split_keywords( $it['keywords'] ) ) {
				return new WP_Error( 'sal_ext_name', 'Isi nama produk (kata kunci) dulu.', array( 'status' => 400 ) );
			}
			$res = SAL_Plugin::upsert_rules( array( array(
				'keywords' => $it['keywords'],
				'url'      => $it['url'],
				'label'    => $it['title'] ? wp_trim_words( $it['title'], 14, '' ) : '',
			) ) );
			$r0 = isset( $res['results'][0] ) ? $res['results'][0] : array( 'status' => 'skipped' );
			if ( 'skipped' === $r0['status'] ) {
				return new WP_Error( 'sal_ext_skip', 'Produk tidak bisa disimpan. Periksa nama dan link.', array( 'status' => 400 ) );
			}
			$rule   = self::rule_by_name( $r0['name'] );
			$status = $r0['status'];
		}
		if ( ! $rule ) {
			return new WP_Error( 'sal_ext_lost', 'Produk tersimpan tapi tidak ditemukan lagi. Coba muat ulang daftar.', array( 'status' => 500 ) );
		}
		self::merge_details( $rule['id'], $it );

		// Kalau produk ini ada di antrean, keluarkan.
		if ( $it['item_id'] ) {
			$q = self::queue();
			if ( isset( $q[ $it['item_id'] ] ) ) {
				unset( $q[ $it['item_id'] ] );
				self::save_queue( $q );
			}
		}

		$k = SAL_Plugin::split_keywords( self::rule_by_id( $rule['id'] )['keywords'] );
		return array(
			'status' => $status,
			'id'     => $rule['id'],
			'name'   => $k ? $k[0] : '',
			'edit'   => admin_url( 'admin.php?page=' . SAL_Details::SLUG . '&rule=' . $rule['id'] ),
		);
	}

	public static function r_product( WP_REST_Request $req ) {
		$res = self::save_product( self::clean_item( (array) $req->get_json_params() ) );
		return $res; // Saran Produk otomatis menyaring nama yang sudah jadi produk.
	}

	/* ------------------------------------------------------------------ */
	/* Antrean                                                            */
	/* ------------------------------------------------------------------ */

	public static function queue() {
		$q = get_option( self::OPT_QUEUE, array() );
		return is_array( $q ) ? $q : array();
	}

	private static function save_queue( array $q ) {
		update_option( self::OPT_QUEUE, $q, false );
	}

	public static function r_queue( WP_REST_Request $req ) {
		$body  = (array) $req->get_json_params();
		$items = isset( $body['items'] ) && is_array( $body['items'] ) ? $body['items'] : array();
		$q     = self::queue();
		$out   = array( 'added' => 0, 'updated' => 0, 'exists' => 0, 'skipped' => 0 );
		foreach ( array_slice( $items, 0, 100 ) as $raw ) {
			$it = self::clean_item( (array) $raw );
			if ( ! $it['item_id'] || ! $it['url'] ) {
				$out['skipped']++;
				continue;
			}
			if ( SAL_Details::find_by_item( $it['item_id'] ) ) {
				$out['exists']++; // sudah jadi produk
				continue;
			}
			$it['added'] = isset( $q[ $it['item_id'] ] ) ? $q[ $it['item_id'] ]['added'] : current_time( 'mysql' );
			$out[ isset( $q[ $it['item_id'] ] ) ? 'updated' : 'added' ]++;
			unset( $q[ $it['item_id'] ] );
			$q[ $it['item_id'] ] = $it; // yang terbaru di akhir
		}
		if ( count( $q ) > self::MAX_QUEUE ) {
			$q = array_slice( $q, -self::MAX_QUEUE, null, true );
		}
		self::save_queue( $q );
		$out['total'] = count( $q );
		$out['admin'] = admin_url( 'admin.php?page=' . self::SLUG );
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Saran Produk                                                       */
	/* ------------------------------------------------------------------ */

	public static function r_suggestions( WP_REST_Request $req ) {
		if ( ! class_exists( 'SAL_Suggest' ) ) {
			return new WP_Error( 'sal_ext_nosug', 'Modul Saran Produk tidak aktif.', array( 'status' => 404 ) );
		}
		$cache = get_option( SAL_Suggest::OPT_CACHE, array() );
		if ( empty( $cache['items'] ) || $req->get_param( 'rescan' ) ) {
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 120 ); // phpcs:ignore
			}
			$cache          = SAL_Suggest::scan( 300 );
			$cache['limit'] = 300;
			update_option( SAL_Suggest::OPT_CACHE, $cache, false );
		}
		$p     = SAL_Suggest::payload( $cache );
		$items = array();
		foreach ( $p['items'] as $it ) {
			if ( ! empty( $it['ignored'] ) ) {
				continue;
			}
			$items[] = array(
				'key'       => $it['key'],
				'name'      => $it['name'],
				'variants'  => isset( $it['variants'] ) ? array_values( (array) $it['variants'] ) : array( $it['name'] ),
				'count'     => (int) $it['count'],
				'n_posts'   => isset( $it['n_posts'] ) ? (int) $it['n_posts'] : 0,
				'category'  => isset( $it['category'] ) ? $it['category'] : '',
				'potential' => isset( $it['potential'] ) ? (int) $it['potential'] : 0,
				'posts'     => $it['posts'],
			);
			if ( count( $items ) >= 150 ) {
				break;
			}
		}
		return array( 'items' => $items, 'time' => $p['time'], 'posts' => $p['posts'], 'ai' => $p['ai'] );
	}

	public static function r_ignore( WP_REST_Request $req ) {
		$key = SAL_Suggest::norm( sanitize_text_field( (string) $req->get_param( 'key' ) ) );
		if ( '' === $key ) {
			return new WP_Error( 'sal_ext_key_empty', 'Saran tidak dikenal.', array( 'status' => 400 ) );
		}
		$ign         = (array) get_option( SAL_Suggest::OPT_IGNORE, array() );
		$ign[ $key ] = 1;
		update_option( SAL_Suggest::OPT_IGNORE, $ign, false );
		return array( 'ok' => true );
	}

	/* ------------------------------------------------------------------ */
	/* Admin                                                              */
	/* ------------------------------------------------------------------ */

	private static function version() {
		if ( ! function_exists( 'get_file_data' ) ) {
			return '';
		}
		$d = get_file_data( dirname( __DIR__ ) . '/shopee-auto-linker.php', array( 'v' => 'Version' ) );
		return $d['v'];
	}

	public static function menu() {
		$n     = count( self::queue() );
		$label = 'Cari Komisi' . ( $n ? ' <span class="awaiting-mod">' . (int) $n . '</span>' : '' );
		add_submenu_page( SAL_Plugin::SLUG, 'Cari Komisi', $label, 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Tidak diizinkan.' );
		}
		check_admin_referer( $action );
	}

	private static function back( array $args ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_key() {
		self::guard( 'sal_ext_key' );
		delete_option( self::OPT_KEY );
		self::key();
		self::back( array( 'msg' => 'key' ) );
	}

	public static function handle_save() {
		self::guard( 'sal_ext_save' );
		$in   = wp_unslash( $_POST );
		$item = isset( $in['item'] ) ? preg_replace( '/\D/', '', (string) $in['item'] ) : '';
		$q    = self::queue();
		if ( ! isset( $q[ $item ] ) ) {
			self::back( array( 'msg' => 'gone' ) );
		}
		$it             = $q[ $item ];
		$it['keywords'] = sanitize_text_field( isset( $in['keywords'] ) ? (string) $in['keywords'] : '' );
		$it['rule_id']  = isset( $in['rule'] ) ? sanitize_key( (string) $in['rule'] ) : '';
		$res            = self::save_product( $it );
		if ( is_wp_error( $res ) ) {
			self::back( array( 'msg' => 'err', 'e' => rawurlencode( $res->get_error_message() ) ) );
		}
		self::back( array( 'msg' => 'saved', 'rule' => $res['id'], 'n' => rawurlencode( $res['name'] ) ) );
	}

	public static function handle_delete() {
		self::guard( 'sal_ext_delete' );
		$item = isset( $_POST['item'] ) ? preg_replace( '/\D/', '', (string) wp_unslash( $_POST['item'] ) ) : '';
		$q    = self::queue();
		unset( $q[ $item ] );
		self::save_queue( $q );
		self::back( array( 'msg' => 'deleted' ) );
	}

	public static function handle_clear() {
		self::guard( 'sal_ext_clear' );
		self::save_queue( array() );
		self::back( array( 'msg' => 'cleared' ) );
	}

	/** Tebakan nama pendek dari judul listing: buang isi kurung, ambil bagian pertama, maksimal 6 kata. */
	public static function short_name( $title ) {
		$t = preg_replace( '/[\[\(【].*?[\]\)】]/u', ' ', (string) $title );
		$t = preg_split( '/\s[|\/\-–—,]\s|[|,]/u', $t );
		$t = trim( preg_replace( '/\s+/u', ' ', (string) $t[0] ) );
		$w = preg_split( '/\s+/u', $t );
		return implode( ' ', array_slice( $w, 0, 6 ) );
	}

	public static function render() {
		$q     = array_reverse( self::queue(), true );
		$rules = SAL_Plugin::rules();
		$msg   = isset( $_GET['msg'] ) ? sanitize_key( $_GET['msg'] ) : '';
		?>
		<div class="wrap">
			<h1>Cari Komisi: antrean &amp; koneksi ekstensi</h1>
			<?php
			if ( 'saved' === $msg ) {
				$rid = isset( $_GET['rule'] ) ? sanitize_key( $_GET['rule'] ) : '';
				$nm  = isset( $_GET['n'] ) ? sanitize_text_field( wp_unslash( $_GET['n'] ) ) : '';
				echo '<div class="notice notice-success is-dismissible"><p>Produk <strong>' . esc_html( $nm ) . '</strong> disimpan beserta detail listing-nya. <a href="' . esc_url( admin_url( 'admin.php?page=' . SAL_Details::SLUG . '&rule=' . $rid ) ) . '">Lihat detail</a></p></div>';
			} elseif ( 'err' === $msg ) {
				echo '<div class="notice notice-error"><p>' . esc_html( isset( $_GET['e'] ) ? sanitize_text_field( wp_unslash( $_GET['e'] ) ) : 'Gagal menyimpan.' ) . '</p></div>';
			} elseif ( 'key' === $msg ) {
				echo '<div class="notice notice-warning is-dismissible"><p>Kunci baru dibuat. Kode lama tidak berlaku lagi: tempel kode baru di ekstensi (tab WordPress).</p></div>';
			} elseif ( in_array( $msg, array( 'deleted', 'cleared', 'gone' ), true ) ) {
				echo '<div class="notice notice-info is-dismissible"><p>' . ( 'cleared' === $msg ? 'Antrean dikosongkan.' : ( 'gone' === $msg ? 'Produk itu sudah tidak ada di antrean.' : 'Dihapus dari antrean.' ) ) . '</p></div>';
			}
			?>
			<style>
				.sal-x-card{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:16px;margin-top:14px}
				.sal-x-q td{vertical-align:top}
				.sal-x-q img{width:56px;height:56px;object-fit:cover;border-radius:4px;border:1px solid #eee}
				.sal-x-q .kw{width:100%;min-width:220px}
				.sal-x-q .sub{color:#646970;font-size:12px}
				.sal-x-rate{display:inline-block;padding:1px 6px;border-radius:3px;background:#edfaef;color:#00691a;font-weight:600}
				#sal-x-code{width:100%;font-family:monospace;font-size:12px}
			</style>

			<div class="sal-x-card">
				<h2 style="margin-top:0">Antrean produk (<?php echo count( $q ); ?>)</h2>
				<?php if ( ! $q ) : ?>
					<p>Belum ada. Di ekstensi Cari Komisi, centang produk di tabel riset lalu klik <strong>Kirim ke antrean WP</strong>, atau klik <strong>+WP</strong> di kartu produk shopee.co.id. Link affiliate sudah dibuat oleh ekstensi; di sini Anda tinggal memberi nama (kata kunci) lalu Simpan.</p>
				<?php else : ?>
					<p class="description">Nama produk = kata kunci yang dicari di artikel. Pisahkan variasi dengan <code>|</code>, misalnya <code>Xiaomi 17T | Xiaomi 17 T</code>. Pilih produk yang sudah ada kalau listing ini pengganti link lamanya.</p>
					<table class="widefat striped sal-x-q">
						<thead><tr><th style="width:60px"></th><th>Listing</th><th style="width:130px">Komisi</th><th style="width:34%">Simpan sebagai</th><th style="width:150px"></th></tr></thead>
						<tbody>
						<?php foreach ( $q as $id => $it ) : ?>
							<tr>
								<td><?php echo $it['image'] ? '<img src="' . esc_url( $it['image'] ) . '" alt="" loading="lazy">' : ''; ?></td>
								<td>
									<a href="<?php echo esc_url( $it['source'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $it['title'] ); ?></a>
									<div class="sub"><?php echo esc_html( $it['price'] ); ?><?php echo $it['sold'] ? ' · terjual ' . esc_html( number_format_i18n( $it['sold'] ) ) : ''; ?> · <code><?php echo esc_html( $it['url'] ); ?></code></div>
									<div class="sub">Masuk <?php echo esc_html( $it['added'] ); ?></div>
								</td>
								<td><?php echo $it['commission'] ? '<span class="sal-x-rate">' . esc_html( $it['commission'] ) . '</span>' : '-'; ?></td>
								<td>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="f<?php echo esc_attr( $id ); ?>">
										<?php wp_nonce_field( 'sal_ext_save' ); ?>
										<input type="hidden" name="action" value="sal_ext_save">
										<input type="hidden" name="item" value="<?php echo esc_attr( $id ); ?>">
										<input type="text" class="kw" name="keywords" value="<?php echo esc_attr( $it['keywords'] ? $it['keywords'] : self::short_name( $it['title'] ) ); ?>" placeholder="Nama produk | variasi">
										<select name="rule" style="max-width:100%;margin-top:4px">
											<option value="">Produk baru</option>
											<?php foreach ( $rules as $r ) : $k = SAL_Plugin::split_keywords( $r['keywords'] ); ?>
												<option value="<?php echo esc_attr( $r['id'] ); ?>">Ganti link: <?php echo esc_html( $k ? $k[0] : $r['keywords'] ); ?></option>
											<?php endforeach; ?>
										</select>
									</form>
								</td>
								<td>
									<button class="button button-primary" form="f<?php echo esc_attr( $id ); ?>">Simpan</button>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
										<?php wp_nonce_field( 'sal_ext_delete' ); ?>
										<input type="hidden" name="action" value="sal_ext_delete">
										<input type="hidden" name="item" value="<?php echo esc_attr( $id ); ?>">
										<button class="button-link button-link-delete">Hapus</button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:10px" onsubmit="return confirm('Kosongkan semua antrean?')">
						<?php wp_nonce_field( 'sal_ext_clear' ); ?>
						<input type="hidden" name="action" value="sal_ext_clear">
						<button class="button">Kosongkan antrean</button>
					</form>
				<?php endif; ?>
			</div>

			<div class="sal-x-card">
				<h2 style="margin-top:0">Hubungkan ekstensi Cari Komisi</h2>
				<ol>
					<li>Salin kode di bawah.</li>
					<li>Di Chrome, klik ikon Cari Komisi, buka tab <strong>WordPress</strong>, tempel kode, lalu klik <strong>Tambah situs</strong>. Chrome akan meminta izin mengakses <code><?php echo esc_html( self::site_name() ); ?></code>; pilih Izinkan.</li>
					<li>Ulangi di situs Anda yang lain. Ekstensi bisa terhubung ke beberapa situs sekaligus.</li>
				</ol>
				<textarea id="sal-x-code" rows="3" readonly onclick="this.select()"><?php echo esc_textarea( self::pair_code() ); ?></textarea>
				<p>
					<button type="button" class="button button-primary" onclick="navigator.clipboard.writeText(document.getElementById('sal-x-code').value).then(()=>{this.textContent='Tersalin ✔'})">Salin kode</button>
				</p>
				<p class="description">Kode ini berisi kunci akses ke situs ini, jadi jangan dibagikan. Tag link dari ekstensi: <code><?php echo esc_html( SAL_Details::bm_settings()['tag'] ? SAL_Details::bm_settings()['tag'] : '(kosong)' ); ?></code> (diatur di Detail Produk → Pengaturan bookmarklet).</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Buat kunci baru? Ekstensi yang sudah terhubung harus ditempel kode baru.')">
					<?php wp_nonce_field( 'sal_ext_key' ); ?>
					<input type="hidden" name="action" value="sal_ext_key">
					<button class="button">Buat kunci baru</button> <span class="description">Pakai ini kalau kode pernah tersebar.</span>
				</form>
			</div>
		</div>
		<?php
	}
}

SAL_Ext::init();
