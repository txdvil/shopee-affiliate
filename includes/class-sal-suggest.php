<?php
/**
 * Saran Produk: pindai artikel yang sudah terbit, temukan nama produk yang sering
 * disebut tapi belum ada di daftar link, lalu tambahkan dengan cepat.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SAL_Suggest {

	const SLUG       = 'shopee-auto-linker-suggest';
	const OPT_CACHE  = 'sal_suggest_cache';
	const OPT_IGNORE = 'sal_suggest_ignore';

	const CRON = 'sal_suggest_daily';

	public static function init() {
		add_action( self::CRON, array( __CLASS__, 'cron_scan' ) );
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'register_widget' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 13 );
		add_action( 'wp_ajax_sal_suggest_scan', array( __CLASS__, 'ajax_scan' ) );
		add_action( 'wp_ajax_sal_suggest_ignore', array( __CLASS__, 'ajax_ignore' ) );
		add_action( 'wp_ajax_sal_suggest_ai', array( __CLASS__, 'ajax_ai' ) );
	}

	public static function uninstall() {
		delete_option( self::OPT_CACHE );
		delete_option( self::OPT_IGNORE );
		wp_clear_scheduled_hook( self::CRON );
	}

	/** Pindai ulang otomatis setiap hari supaya widget Dashboard selalu terbaru. */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 10 * MINUTE_IN_SECONDS, 'daily', self::CRON );
		}
	}

	public static function cron_scan() {
		$old   = get_option( self::OPT_CACHE, array() );
		$limit = ! empty( $old['limit'] ) ? (int) $old['limit'] : 300;
		$res   = self::scan( $limit );
		$res['limit'] = $limit;
		$res['auto']  = 1;
		update_option( self::OPT_CACHE, $res, false );
	}

	/* ------------------------------------------------------------------ */
	/* Widget Dashboard                                                   */
	/* ------------------------------------------------------------------ */

	public static function register_widget() {
		if ( current_user_can( 'manage_options' ) ) {
			wp_add_dashboard_widget( 'sal_suggest_widget', 'Shopee Linker – Saran Produk', array( __CLASS__, 'render_widget' ) );
		}
	}

	public static function render_widget() {
		$cache = get_option( self::OPT_CACHE, array() );
		$page  = admin_url( 'admin.php?page=' . self::SLUG );
		$data  = ! empty( $cache['items'] ) ? self::payload( $cache ) : null;
		$items = $data ? array_values( array_filter( $data['items'], static function ( $it ) {
			return empty( $it['ignored'] );
		} ) ) : array();
		?>
		<style>
			#sal_suggest_widget .sal-w-row{border-bottom:1px solid #f0f0f1;padding:7px 0}
			#sal_suggest_widget .sal-w-top{display:flex;justify-content:space-between;gap:8px;align-items:baseline}
			#sal_suggest_widget .sal-w-name{font-weight:600}
			#sal_suggest_widget .sal-w-meta{color:#757575;font-size:12px;white-space:nowrap}
			#sal_suggest_widget .sal-w-act{font-size:12px;margin-top:3px}
			#sal_suggest_widget .sal-w-act a,#sal_suggest_widget .sal-w-act button{font-size:12px}
			#sal_suggest_widget .sal-w-add{display:none;gap:6px;margin-top:6px}
			#sal_suggest_widget .sal-w-add input{flex:1;min-width:0}
			#sal_suggest_widget .sal-w-pot{color:#ee4d2d;font-size:10px;letter-spacing:1px}
			#sal_suggest_widget .sal-w-foot{display:flex;justify-content:space-between;align-items:center;margin-top:10px;gap:8px;flex-wrap:wrap}
		</style>
		<div id="sal-w-list">
		<?php if ( ! $data ) : ?>
			<p>Belum pernah memindai artikel. Klik <strong>Pindai sekarang</strong> untuk mencari produk yang sering disebut di artikel tapi belum punya link affiliate.</p>
		<?php elseif ( ! $items ) : ?>
			<p>🎉 Tidak ada saran baru. Semua produk yang terdeteksi di artikel sudah punya link.</p>
		<?php else : ?>
			<p style="margin-top:0;color:#646970"><?php echo (int) count( $items ); ?> produk sering disebut di artikel tapi belum punya link. Ini 8 teratas:</p>
			<?php foreach ( array_slice( $items, 0, 8 ) as $it ) :
				$vars = array_values( array_unique( array_merge( array( $it['name'] ), isset( $it['variants'] ) ? (array) $it['variants'] : array() ) ) );
				?>
				<div class="sal-w-row" data-key="<?php echo esc_attr( $it['key'] ); ?>">
					<div class="sal-w-top">
						<span>
							<?php if ( ! empty( $it['potential'] ) ) : ?><span class="sal-w-pot" title="Potensi"><?php echo esc_html( str_repeat( '●', (int) $it['potential'] ) ); ?></span><?php endif; ?>
							<span class="sal-w-name"><?php echo esc_html( $it['name'] ); ?></span>
						</span>
						<span class="sal-w-meta"><?php echo $it['count'] ? (int) $it['count'] . '× · ' . (int) $it['n_posts'] . ' artikel' : 'saran AI'; ?></span>
					</div>
					<div class="sal-w-act">
						<a href="<?php echo esc_url( 'https://shopee.co.id/search?keyword=' . rawurlencode( $it['name'] ) ); ?>" target="_blank" rel="noopener">Cari di Shopee ↗</a> ·
						<button type="button" class="button-link sal-w-addbtn">+ Tambah link</button> ·
						<button type="button" class="button-link sal-w-ign" style="color:#757575">Abaikan</button>
					</div>
					<div class="sal-w-add">
						<input type="hidden" class="kw" value="<?php echo esc_attr( implode( ' | ', $vars ) ); ?>">
						<input type="url" class="url" placeholder="https://s.shopee.co.id/xxxx">
						<button type="button" class="button button-primary button-small sal-w-save">Simpan</button>
					</div>
					<div class="sal-w-msg" style="font-size:12px"></div>
				</div>
			<?php endforeach; ?>
		<?php endif; ?>
		</div>
		<div class="sal-w-foot">
			<span style="color:#757575;font-size:12px"><?php echo $data ? 'Dipindai ' . esc_html( human_time_diff( strtotime( $data['time'] ), current_time( 'timestamp' ) ) ) . ' lalu · otomatis tiap hari' : ''; ?></span>
			<span>
				<button type="button" class="button button-small" id="sal-w-scan">Pindai sekarang</button>
				<a href="<?php echo esc_url( $page ); ?>" class="button button-small">Lihat semua</a>
			</span>
		</div>
		<script>
		(function(){
			const W = document.getElementById('sal_suggest_widget');
			const AJAX = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
			const NS = <?php echo wp_json_encode( wp_create_nonce( 'sal_suggest' ) ); ?>;
			const NQ = <?php echo wp_json_encode( wp_create_nonce( 'sal_quick' ) ); ?>;
			const esc = t => String(t ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
			async function post(p) {
				const fd = new FormData(); Object.entries(p).forEach(([k,v]) => fd.append(k, v));
				const r = await fetch(AJAX, {method:'POST', body:fd, credentials:'same-origin'});
				const j = await r.json(); if (!j.success) throw new Error((j.data && j.data.message) || 'Gagal.'); return j.data;
			}
			W.addEventListener('click', async e => {
				const row = e.target.closest('.sal-w-row');
				if (e.target.id === 'sal-w-scan') {
					e.target.disabled = true; e.target.textContent = 'Memindai…';
					try { await post({action:'sal_suggest_scan', nonce:NS, limit:300}); location.reload(); }
					catch(err) { e.target.textContent = 'Gagal: ' + err.message; }
					return;
				}
				if (!row) return;
				const msg = row.querySelector('.sal-w-msg');
				if (e.target.classList.contains('sal-w-addbtn')) {
					const box = row.querySelector('.sal-w-add'); box.style.display = box.style.display === 'flex' ? 'none' : 'flex';
					if (box.style.display === 'flex') box.querySelector('.url').focus();
				}
				if (e.target.classList.contains('sal-w-ign')) {
					try { await post({action:'sal_suggest_ignore', nonce:NS, key:row.dataset.key}); row.style.opacity = .4; row.style.pointerEvents = 'none'; msg.textContent = 'Diabaikan.'; }
					catch(err) { msg.textContent = err.message; }
				}
				if (e.target.classList.contains('sal-w-save')) {
					const url = row.querySelector('.url').value.trim();
					if (!url) { msg.innerHTML = '<span style="color:#b32d2e">Tempel link affiliate dulu.</span>'; return; }
					e.target.disabled = true;
					try {
						const d = await post({action:'sal_quick_add', nonce:NQ, mode:'single', keywords:row.querySelector('.kw').value, url:url, label:''});
						row.querySelector('.sal-w-add').style.display = 'none';
						row.querySelector('.sal-w-act').style.display = 'none';
						msg.innerHTML = '<span style="color:#008a20">✔ Tersimpan dan langsung tertaut di artikel.</span>' + (d.warn && d.warn.length ? ' <span style="color:#996800">Bukan link Shopee.</span>' : '');
					} catch(err) { msg.innerHTML = '<span style="color:#b32d2e">' + esc(err.message) + '</span>'; e.target.disabled = false; }
				}
			});
		})();
		</script>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Deteksi nama produk                                                */
	/* ------------------------------------------------------------------ */

	/** Merek & seri yang umum di konten gadget Indonesia. Bisa ditambah lewat filter. */
	public static function brands() {
		$b = array(
			// HP & tablet
			'Samsung Galaxy', 'Galaxy', 'Samsung', 'Xiaomi', 'Redmi', 'POCO', 'Realme', 'OPPO', 'Reno', 'vivo', 'iQOO',
			'Infinix', 'Tecno', 'itel', 'Nubia', 'RedMagic', 'Red Magic', 'ASUS', 'ROG Phone', 'Zenfone', 'iPhone', 'iPad',
			'Huawei', 'Honor', 'Motorola', 'Moto', 'Nothing Phone', 'OnePlus', 'Pixel', 'Google Pixel', 'Xperia', 'Nokia',
			'Lenovo', 'Legion', 'Advan', 'Axioo', 'Hisense', 'MatePad', 'Galaxy Tab', 'Xiaomi Pad', 'Redmi Pad',
			// laptop
			'MacBook', 'Acer', 'Aspire', 'Nitro', 'Predator', 'Swift', 'Vivobook', 'Zenbook', 'TUF', 'ThinkPad', 'IdeaPad',
			'Yoga', 'Victus', 'Pavilion', 'Dell', 'Inspiron', 'MSI', 'Surface',
			// audio
			'AirPods', 'Galaxy Buds', 'Redmi Buds', 'Soundcore', 'Anker', 'JBL', 'Sony', 'Edifier', 'QCY', 'Haylou', 'Tozo',
			'Baseus', 'Sennheiser', 'FiiO', 'Snowsky', 'Moondrop', 'KZ', 'CCA', 'Tangzu', 'Truthear', 'Simgot', 'Kiip',
			// wearable
			'Apple Watch', 'Galaxy Watch', 'Xiaomi Band', 'Mi Band', 'Redmi Watch', 'Huawei Band', 'Huawei Watch', 'Garmin',
			'Forerunner', 'Amazfit', 'Huami',
			// aksesori & charging
			'Ugreen', 'Vivan', 'Robot', 'Aukey', 'Remax', 'USAMS', 'Orico', 'Vinko', 'Xundd', 'Spigen', 'Belkin', 'Satechi',
			'Sandisk', 'Kingston', 'Lexar', 'WD', 'Seagate', 'TP-Link', 'Mercusys', 'Uneed',
			// gaming & kamera
			'GameSir', '8BitDo', 'Nintendo Switch', 'PlayStation', 'PS5', 'Steam Deck', 'Logitech', 'Rexus', 'Fantech', 'Razer',
			'SteelSeries', 'DJI', 'Osmo', 'Insta360', 'GoPro', 'Canon', 'Nikon', 'Fujifilm', 'Lumix',
		);
		return apply_filters( 'sal_suggest_brands', $b );
	}

	/** Token yang wajar muncul di nama model setelah merek. */
	private static function model_token_re() {
		return '(?:(?!Rp)[A-Za-z]{0,6}\d[A-Za-z0-9+]{0,8}|Pro\+?|Max|Ultra|Plus|Lite|Mini|SE|FE|Neo|Note|Edge|GT|Turbo|Prime|Power|Play|Active|Air|Fold\d?|Flip\d?|Pad|Buds|Band|Watch|Tab|NFC|5G|4G|Gen\s?\d)';
	}

	/**
	 * Cari kandidat nama produk dalam teks.
	 *
	 * @return string[] Nama-nama mentah (belum digabung).
	 */
	public static function extract( $text, $brand_re ) {
		$tok = self::model_token_re();
		// Merek + 1–4 token model; minimal satu token mengandung angka (dicek setelahnya).
		// Satu kata seri opsional setelah merek (Pova, Nexode, Forerunner, Hot, Narzo...), huruf awal kapital.
		$stop   = 'Terbaru|Murah|Harga|Baru|Resmi|Rilis|Indonesia|Termurah|Terbaik|Spesifikasi|Review|Vs|Dan|Atau|Untuk|Dengan|Seri|Series|Official|Store|Original|Ori|Garansi';
		$series = '(?:\s+(?!(?:' . $stop . ')\b)[A-Z][A-Za-z]{1,11})?';
		$re     = '/(?<![\p{L}\p{N}])((?i:' . $brand_re . ')' . $series . ')((?:[\s\-]+(?i:' . $tok . ')){1,4})(?![\p{L}\p{N}])/u';
		if ( ! preg_match_all( $re, $text, $m, PREG_SET_ORDER ) ) {
			return array();
		}
		$out = array();
		foreach ( $m as $hit ) {
			$name = trim( preg_replace( '/\s+/u', ' ', $hit[0] ) );
			// Wajib ada nomor model selain 5G/4G ("Galaxy Pro" atau "Redmi 5G" terlalu umum).
			$model = preg_replace( '/\b[45]G\b/i', '', $hit[2] );
			if ( ! preg_match( '/\d/', $model ) ) {
				continue;
			}
			// Hanya tahun ("Galaxy 2026", "Xiaomi 2025") bukan nama produk.
			if ( preg_match( '/^[\s\-]*(19|20)\d\d[\s\-]*$/', $model ) ) {
				continue;
			}
			if ( mb_strlen( $name, 'UTF-8' ) < 4 || mb_strlen( $name, 'UTF-8' ) > 60 ) {
				continue;
			}
			$out[] = $name;
		}
		return $out;
	}

	/** Kunci pembanding: huruf kecil, spasi rapi, tanpa akhiran 5G/4G/NFC. */
	public static function norm( $s ) {
		$s = mb_strtolower( trim( preg_replace( '/[\s\-]+/u', ' ', (string) $s ) ), 'UTF-8' );
		$s = preg_replace( '/(\s(5g|4g|nfc))+$/u', '', $s );
		// Samakan nama dengan/tanpa merek induk: "Samsung Galaxy A55" = "Galaxy A55".
		$s = preg_replace( '/^(samsung (?=galaxy)|xiaomi (?=redmi|poco)|vivo (?=iqoo)|google (?=pixel)|motorola (?=razr|moto)|huawei (?=matepad))/u', '', $s );
		return trim( $s );
	}

	private static function existing_keys() {
		$keys = array();
		foreach ( SAL_Plugin::rules() as $r ) {
			foreach ( SAL_Plugin::split_keywords( $r['keywords'] ) as $k ) {
				$keys[ self::norm( $k ) ] = true;
			}
		}
		return $keys;
	}

	/**
	 * Pindai artikel.
	 *
	 * @return array{items:array,posts:int,time:string}
	 */
	public static function scan( $limit ) {
		$brands = self::brands();
		usort( $brands, static function ( $a, $b ) {
			return strlen( $b ) - strlen( $a );
		} );
		$brand_re = implode( '|', array_map( static function ( $b ) {
			return str_replace( '\ ', '\s+', preg_quote( $b, '/' ) );
		}, $brands ) );

		$post_types = (array) SAL_Plugin::settings()['post_types'];
		$ids        = get_posts( array(
			'post_type'      => $post_types ? $post_types : array( 'post' ),
			'post_status'    => 'publish',
			'posts_per_page' => $limit,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'fields'         => 'ids',
			'no_found_rows'  => true,
		) );

		$existing = self::existing_keys();
		$groups   = array(); // norm => [names=>[name=>count], count, posts=>[id=>1]]

		foreach ( $ids as $pid ) {
			$p    = get_post( $pid );
			$text = $p->post_title . "\n" . wp_strip_all_tags( strip_shortcodes( $p->post_content ) );
			$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
			foreach ( self::extract( $text, $brand_re ) as $name ) {
				$k = self::norm( $name );
				if ( isset( $existing[ $k ] ) ) {
					continue;
				}
				if ( ! isset( $groups[ $k ] ) ) {
					$groups[ $k ] = array( 'names' => array(), 'count' => 0, 'posts' => array() );
				}
				$groups[ $k ]['names'][ $name ] = ( isset( $groups[ $k ]['names'][ $name ] ) ? $groups[ $k ]['names'][ $name ] : 0 ) + 1;
				$groups[ $k ]['count']++;
				$groups[ $k ]['posts'][ $pid ] = true;
			}
		}

		// Regex mengambil nama terpanjang di tiap kemunculan, jadi "Redmi Note 15 Pro+"
		// tidak ikut terhitung sebagai "Redmi Note 15".
		$items = array();
		foreach ( $groups as $k => $g ) {
			arsort( $g['names'] );
			$items[ $k ] = array(
				'key'      => $k,
				'name'     => (string) key( $g['names'] ),
				'variants' => array_slice( array_map( 'strval', array_keys( $g['names'] ) ), 0, 5 ),
				'count'    => $g['count'],
				'posts'    => array_keys( $g['posts'] ),
			);
		}
		uasort( $items, static function ( $a, $b ) {
			return $b['count'] - $a['count'];
		} );

		$out = array();
		foreach ( array_slice( $items, 0, 300, true ) as $it ) {
			$it['n_posts'] = count( $it['posts'] );
			$it['posts']   = array_slice( $it['posts'], 0, 5 );
			$out[]         = $it;
		}

		return array( 'items' => $out, 'posts' => count( $ids ), 'time' => current_time( 'mysql' ) );
	}

	/* ------------------------------------------------------------------ */
	/* AJAX                                                               */
	/* ------------------------------------------------------------------ */

	private static function guard() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'sal_suggest', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => 'Sesi tidak valid. Muat ulang halaman.' ), 403 );
		}
	}

	public static function ajax_scan() {
		self::guard();
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore
		}
		$limit = isset( $_POST['limit'] ) ? max( 10, min( 3000, (int) $_POST['limit'] ) ) : 300;
		$res   = self::scan( $limit );
		$res['limit'] = $limit;
		update_option( self::OPT_CACHE, $res, false );
		wp_send_json_success( self::payload( $res ) );
	}

	public static function ajax_ignore() {
		self::guard();
		$key = isset( $_POST['key'] ) ? self::norm( sanitize_text_field( wp_unslash( $_POST['key'] ) ) ) : '';
		$ign = (array) get_option( self::OPT_IGNORE, array() );
		if ( ! empty( $_POST['undo'] ) ) {
			unset( $ign[ $key ] );
		} elseif ( $key ) {
			$ign[ $key ] = 1;
		}
		update_option( self::OPT_IGNORE, $ign, false );
		wp_send_json_success();
	}

	/** AI merapikan kandidat: gabung duplikat, buang yang bukan produk, beri kategori. */
	public static function ajax_ai() {
		self::guard();
		if ( ! class_exists( 'SAL_AI' ) ) {
			wp_send_json_error( array( 'message' => 'Modul AI tidak aktif.' ) );
		}
		$cache = get_option( self::OPT_CACHE, array() );
		if ( empty( $cache['items'] ) ) {
			wp_send_json_error( array( 'message' => 'Pindai artikel dulu.' ) );
		}
		$ign   = (array) get_option( self::OPT_IGNORE, array() );
		$lines = array();
		foreach ( array_slice( $cache['items'], 0, 150 ) as $it ) {
			if ( isset( $ign[ $it['key'] ] ) ) {
				continue;
			}
			$lines[] = $it['key'] . ' | ' . $it['name'] . ' | disebut ' . $it['count'] . 'x';
		}
		$titles = array();
		foreach ( get_posts( array( 'post_status' => 'publish', 'posts_per_page' => 60, 'fields' => 'ids', 'no_found_rows' => true ) ) as $pid ) {
			$titles[] = get_the_title( $pid );
		}

		$prompt = "Kamu membantu website review gadget Indonesia memilih produk yang layak diberi link affiliate Shopee.\n\n"
			. "Berikut kandidat nama produk hasil pemindaian otomatis artikel (format: kunci | nama | jumlah sebutan):\n" . implode( "\n", $lines ) . "\n\n"
			. "Judul artikel terbaru:\n- " . implode( "\n- ", $titles ) . "\n\n"
			. "Tugas:\n"
			. "1. Buang kandidat yang bukan produk yang bisa dibeli (misal nama chipset seperti Snapdragon 8 Gen 3, versi software, atau potongan nama yang tidak jelas).\n"
			. "2. Rapikan penulisan nama produk sesuai nama resminya.\n"
			. "3. Beri kategori singkat (HP, TWS, Smartwatch, Charger, Powerbank, Laptop, Aksesori, dll).\n"
			. "4. Nilai potensi 1-3 (3 = sangat mungkin dicari dan dibeli di Shopee Indonesia).\n"
			. "5. Dari judul artikel, tambahkan maksimal 15 produk yang jelas disebut tapi tidak ada di daftar kandidat (key isi dengan \"new\").\n\n"
			. "Balas HANYA JSON: {\"items\":[{\"key\":\"kunci asli atau new\",\"name\":\"nama rapi\",\"category\":\"...\",\"potential\":1}]}";

		$res = SAL_AI::call_ai( $prompt, 6000, SAL_AI::settings() );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$data = SAL_AI::parse_json( $res );
		if ( empty( $data['items'] ) || ! is_array( $data['items'] ) ) {
			wp_send_json_error( array( 'message' => 'Jawaban AI tidak bisa dibaca. Coba lagi.' ) );
		}

		$by_key   = array();
		$existing = self::existing_keys();
		foreach ( $cache['items'] as $it ) {
			$by_key[ $it['key'] ] = $it;
		}
		$items = array();
		foreach ( $data['items'] as $a ) {
			$name = sanitize_text_field( isset( $a['name'] ) ? $a['name'] : '' );
			if ( ! $name || isset( $existing[ self::norm( $name ) ] ) ) {
				continue;
			}
			$key  = isset( $a['key'] ) ? self::norm( $a['key'] ) : 'new';
			$base = isset( $by_key[ $key ] ) ? $by_key[ $key ] : array( 'key' => self::norm( $name ), 'count' => 0, 'posts' => array(), 'n_posts' => 0, 'ai_new' => 1 );
			$vars              = isset( $base['variants'] ) ? (array) $base['variants'] : array();
			$base['variants']  = array_values( array_unique( array_merge( array( $name ), $vars ) ) );
			$base['name']      = $name;
			$base['category']  = sanitize_text_field( isset( $a['category'] ) ? $a['category'] : '' );
			$base['potential'] = max( 1, min( 3, (int) ( isset( $a['potential'] ) ? $a['potential'] : 1 ) ) );
			$items[]           = $base;
		}
		usort( $items, static function ( $x, $y ) {
			return ( $y['potential'] * 1000 + $y['count'] ) - ( $x['potential'] * 1000 + $x['count'] );
		} );

		$cache['items'] = $items;
		$cache['ai']    = 1;
		update_option( self::OPT_CACHE, $cache, false );
		wp_send_json_success( self::payload( $cache ) );
	}

	/** Data siap tampil: tambahkan judul & link artikel, tandai yang diabaikan. */
	private static function payload( array $res ) {
		$ign      = (array) get_option( self::OPT_IGNORE, array() );
		$existing = self::existing_keys();
		$items    = array();
		foreach ( (array) $res['items'] as $it ) {
			if ( isset( $existing[ $it['key'] ] ) ) {
				continue; // sudah ditambahkan sejak pemindaian terakhir
			}
			$posts = array();
			foreach ( (array) $it['posts'] as $pid ) {
				$posts[] = array( 't' => get_the_title( $pid ), 'u' => get_permalink( $pid ) );
			}
			$it['posts']   = $posts;
			$it['ignored'] = isset( $ign[ $it['key'] ] ) ? 1 : 0;
			$items[]       = $it;
		}
		return array( 'items' => $items, 'posts' => (int) $res['posts'], 'time' => $res['time'], 'ai' => ! empty( $res['ai'] ) );
	}

	/* ------------------------------------------------------------------ */
	/* Halaman admin                                                      */
	/* ------------------------------------------------------------------ */

	public static function menu() {
		add_submenu_page( SAL_Plugin::SLUG, 'Saran Produk', 'Saran Produk', 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function render() {
		$cache   = get_option( self::OPT_CACHE, array() );
		$initial = ! empty( $cache['items'] ) ? self::payload( $cache ) : null;
		$has_ai  = class_exists( 'SAL_AI' ) && SAL_AI::settings()['api_key'];
		?>
		<div class="wrap">
			<h1>Saran Produk dari Artikel</h1>
			<p>Plugin memindai artikel yang sudah terbit dan mencari nama produk yang <strong>sering disebut tapi belum punya link affiliate</strong>. Semakin sering disebut, semakin banyak peluang klik yang terlewat.</p>

			<style>
				.sal-s-bar{display:flex;gap:10px;align-items:center;flex-wrap:wrap;background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:12px 14px;margin:12px 0}
				.sal-s-table td{vertical-align:top}
				.sal-s-name{font-weight:600;font-size:14px}
				.sal-s-posts{color:#646970;font-size:12px;margin-top:3px}
				.sal-s-posts a{color:#646970}
				.sal-s-add{display:none;margin-top:8px;gap:6px;flex-wrap:wrap}
				.sal-s-add input{min-width:220px}
				.sal-s-tag{display:inline-block;background:#f0f6fc;color:#2271b1;border-radius:10px;padding:0 8px;font-size:11px;margin-left:6px}
				.sal-s-pot{color:#ee4d2d;letter-spacing:1px}
				tr.sal-s-ign{opacity:.45}
				tr.sal-s-done td{background:#edfaef}
			</style>

			<div class="sal-s-bar">
				<label>Pindai <select id="sal-s-limit">
					<option value="100">100 artikel terbaru</option>
					<option value="300" selected>300 artikel terbaru</option>
					<option value="1000">1.000 artikel terbaru</option>
					<option value="3000">3.000 artikel terbaru</option>
				</select></label>
				<button class="button button-primary" id="sal-s-scan">Pindai artikel</button>
				<button class="button" id="sal-s-ai" <?php disabled( ! $has_ai ); ?> title="<?php echo $has_ai ? 'Gabungkan duplikat, buang yang bukan produk, beri kategori dan potensi' : 'Isi API key di Pengaturan AI dulu'; ?>">✨ Rapikan dengan AI</button>
				<label style="margin-left:auto"><input type="checkbox" id="sal-s-showign"> Tampilkan yang diabaikan</label>
				<span id="sal-s-status" style="width:100%;color:#646970"></span>
			</div>

			<table class="widefat striped sal-s-table" id="sal-s-table" style="display:none">
				<thead><tr><th>Produk</th><th style="width:90px">Disebut</th><th style="width:90px">Artikel</th><th style="width:330px">Aksi</th></tr></thead>
				<tbody></tbody>
			</table>
			<p class="description" style="margin-top:10px">Alur yang disarankan: klik <strong>Cari di Shopee</strong>, buka listing yang tepat, lalu klik bookmarklet <em>Shopee → GwiGwi</em> (lihat menu Detail Produk). Kalau sudah punya link affiliate-nya, pakai <strong>+ Tambah</strong>.</p>
		</div>

		<script>
		(function(){
			const AJAX = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
			const NS = <?php echo wp_json_encode( wp_create_nonce( 'sal_suggest' ) ); ?>;
			const NQ = <?php echo wp_json_encode( wp_create_nonce( 'sal_quick' ) ); ?>;
			let data = <?php echo wp_json_encode( $initial ); ?>;
			const $ = s => document.querySelector(s);
			const esc = t => String(t ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

			async function post(params) {
				const fd = new FormData(); Object.entries(params).forEach(([k,v]) => fd.append(k, v));
				const r = await fetch(AJAX, {method:'POST', body:fd, credentials:'same-origin'});
				let j; try { j = await r.json(); } catch(e) { throw new Error('Server tidak merespons dengan benar (HTTP ' + r.status + ').'); }
				if (!j.success) throw new Error((j.data && j.data.message) || 'Gagal.');
				return j.data;
			}

			// Semua variasi penulisan, tanpa duplikat (tidak peka huruf besar/kecil).
			function variants(it) {
				const seen = new Set(), out = [];
				[it.name].concat(it.variants || []).forEach(v => { const k = String(v).toLowerCase().trim(); if (k && !seen.has(k)) { seen.add(k); out.push(v); } });
				return out.join(' | ');
			}
			function render() {
				if (!data) return;
				const show = $('#sal-s-showign').checked;
				const rows = data.items.filter(it => show || !it.ignored);
				$('#sal-s-status').textContent = data.posts + ' artikel dipindai (' + data.time + ') · ' + data.items.filter(i=>!i.ignored).length + ' saran' + (data.ai ? ' · sudah dirapikan AI' : '');
				$('#sal-s-table').style.display = rows.length ? '' : 'none';
				if (!rows.length) { $('#sal-s-status').textContent += ' · Tidak ada saran baru. Semua produk yang terdeteksi sudah punya link.'; }
				$('#sal-s-table tbody').innerHTML = rows.map((it, i) => {
					const posts = (it.posts||[]).map(p => '<a href="'+esc(p.u)+'" target="_blank">'+esc(p.t)+'</a>').join(' · ');
					const pot = it.potential ? '<span class="sal-s-pot" title="Potensi">' + '●'.repeat(it.potential) + '<span style="color:#dcdcde">' + '●'.repeat(3-it.potential) + '</span></span> ' : '';
					return '<tr data-key="'+esc(it.key)+'" class="'+(it.ignored?'sal-s-ign':'')+'">'
						+ '<td>'+pot+'<span class="sal-s-name">'+esc(it.name)+'</span>'
						+ (it.category ? '<span class="sal-s-tag">'+esc(it.category)+'</span>' : '')
						+ (it.ai_new ? '<span class="sal-s-tag">saran AI</span>' : '')
						+ (posts ? '<div class="sal-s-posts">'+posts+(it.n_posts>5?' · +'+(it.n_posts-5)+' lainnya':'')+'</div>' : '')
						+ '<div class="sal-s-add"><input type="text" class="kw" value="'+esc(variants(it))+'" title="Nama/kata kunci, variasi pisahkan dengan |"><input type="url" class="url" placeholder="https://s.shopee.co.id/xxxx"><button class="button button-primary save">Simpan</button></div>'
						+ '<div class="msg" style="font-size:12px;margin-top:4px"></div></td>'
						+ '<td>'+(it.count ? it.count+'×' : '–')+'</td><td>'+(it.n_posts||'–')+'</td>'
						+ '<td><a class="button" target="_blank" href="https://shopee.co.id/search?keyword='+encodeURIComponent(it.name)+'">Cari di Shopee ↗</a> '
						+ '<button class="button add">+ Tambah</button> '
						+ '<button class="button-link ign">'+(it.ignored?'Batal abaikan':'Abaikan')+'</button></td></tr>';
				}).join('');
			}

			$('#sal-s-table').addEventListener('click', async e => {
				const tr = e.target.closest('tr'); if (!tr) return;
				const key = tr.dataset.key, it = data.items.find(x => x.key === key);
				if (e.target.classList.contains('add')) {
					const box = tr.querySelector('.sal-s-add'); box.style.display = box.style.display === 'flex' ? 'none' : 'flex';
					if (box.style.display === 'flex') box.querySelector('.url').focus();
				}
				if (e.target.classList.contains('ign')) {
					try { await post({action:'sal_suggest_ignore', nonce:NS, key:key, undo: it.ignored ? '1' : ''}); it.ignored = it.ignored ? 0 : 1; render(); }
					catch(err) { tr.querySelector('.msg').textContent = err.message; }
				}
				if (e.target.classList.contains('save')) {
					const msg = tr.querySelector('.msg');
					const kw = tr.querySelector('.kw').value.trim(), url = tr.querySelector('.url').value.trim();
					if (!kw || !url) { msg.innerHTML = '<span style="color:#b32d2e">Isi nama dan link affiliate.</span>'; return; }
					e.target.disabled = true;
					try {
						const d = await post({action:'sal_quick_add', nonce:NQ, mode:'single', keywords:kw, url:url, label:''});
						tr.classList.add('sal-s-done');
						msg.innerHTML = '<span style="color:#008a20">✔ Tersimpan. Nama ini akan otomatis tertaut di artikel.</span>' + (d.warn && d.warn.length ? ' <span style="color:#996800">Bukan link Shopee.</span>' : '');
						tr.querySelector('.sal-s-add').style.display = 'none';
						data.items = data.items.filter(x => x.key !== key);
						setTimeout(render, 2500);
					} catch(err) { msg.innerHTML = '<span style="color:#b32d2e">'+esc(err.message)+'</span>'; }
					e.target.disabled = false;
				}
			});

			async function run(btn, params, label) {
				btn.disabled = true; const old = btn.textContent; btn.textContent = label;
				try { data = await post(params); render(); }
				catch(err) { $('#sal-s-status').innerHTML = '<span style="color:#b32d2e">'+esc(err.message)+'</span>'; }
				btn.disabled = false; btn.textContent = old;
			}
			$('#sal-s-scan').onclick = () => run($('#sal-s-scan'), {action:'sal_suggest_scan', nonce:NS, limit:$('#sal-s-limit').value}, 'Memindai…');
			$('#sal-s-ai').onclick = () => run($('#sal-s-ai'), {action:'sal_suggest_ai', nonce:NS}, 'AI sedang merapikan…');
			$('#sal-s-showign').onchange = render;
			render();
		})();
		</script>
		<?php
	}
}

SAL_Suggest::init();
