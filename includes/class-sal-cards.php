<?php
/**
 * Kartu produk di dalam artikel.
 *
 * - Kartu tengah (gaya A "kartu tunggal" atau C "strip ringkas"), disisipkan setelah paragraf ke-N.
 * - Rekomendasi (gaya B, grid beberapa produk), sebelum judul Kesimpulan/Penutup atau di akhir artikel.
 *
 * Produk dipilih dari yang disebut di artikel (paling sering disebut lebih dulu). Kalau kurang,
 * ditambah produk yang sering muncul di artikel lain dengan kategori yang sama, lalu produk acak.
 * Shortcode: [shopee_card gaya="a|b|c" produk="Nama produk" jumlah="3" judul="..."]
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SAL_Cards {

	const SLUG     = 'shopee-auto-linker-cards';
	const OPT      = 'sal_cards';
	const META_OFF = '_sal_no_cards';

	public static function init() {
		add_filter( 'the_content', array( __CLASS__, 'filter_content' ), 25 ); // setelah auto-link (20)
		add_shortcode( 'shopee_card', array( __CLASS__, 'shortcode' ) );
		add_action( 'wp_head', array( __CLASS__, 'print_css' ), 30 );
		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'menu' ), 13 );
			add_action( 'admin_post_sal_cards_save', array( __CLASS__, 'handle_save' ) );
			add_action( 'admin_head', array( __CLASS__, 'admin_css' ) );
		}
	}

	public static function uninstall() {
		delete_option( self::OPT );
		delete_post_meta_by_key( self::META_OFF );
	}

	public static function defaults() {
		return array(
			'enabled'   => 1,
			'mid_style' => 'a',       // a | c | off
			'mid_after' => 3,         // setelah paragraf ke-N
			'min_paras' => 5,         // artikel minimal N paragraf agar kartu tengah muncul
			'end_on'    => 1,
			'end_count' => 3,
			'end_title' => 'Produk pilihan untuk kamu',
			'fill'      => 'category', // category | random | none
			'label'     => 'Link afiliasi',
			'button'    => 'Cek harga di Shopee',
			'note'      => 'Harga dan stok bisa berubah sewaktu-waktu.',
		);
	}

	public static function settings() {
		$o = get_option( self::OPT, array() );
		return wp_parse_args( is_array( $o ) ? $o : array(), self::defaults() );
	}

	/* ------------------------------------------------------------------ */
	/* Data produk                                                        */
	/* ------------------------------------------------------------------ */

	private static function active_rules() {
		$out = array();
		foreach ( SAL_Plugin::rules() as $r ) {
			if ( ! empty( $r['active'] ) && ! empty( $r['url'] ) && ! empty( $r['keywords'] ) ) {
				$out[ $r['id'] ] = $r;
			}
		}
		return $out;
	}

	/** Data yang ditampilkan kartu. */
	public static function card_data( array $r ) {
		$d    = SAL_Details::get( $r['id'] );
		$kws  = SAL_Plugin::split_keywords( $r['keywords'] );
		$name = $kws ? $kws[0] : $r['keywords'];
		$img  = (string) $d['image'];
		return array(
			'id'    => $r['id'],
			'url'   => $r['url'],
			'name'  => $name,
			'title' => '' !== trim( (string) $d['title'] ) ? $d['title'] : ( ! empty( $r['label'] ) ? $r['label'] : $name ),
			'price' => self::price( (string) $d['price'] ),
			'image' => preg_match( '#^https?://#i', $img ) ? $img : '',
		);
	}

	/** Rapikan harga: "5999000" -> "Rp5.999.000"; teks lain dibiarkan. */
	private static function price( $p ) {
		$p = trim( $p );
		if ( preg_match( '/^\d+(\.\d+)?$/', $p ) ) {
			return 'Rp' . number_format( (float) $p, 0, ',', '.' );
		}
		return $p;
	}

	/** Berapa kali tiap produk disebut dalam teks. @return array rule_id => jumlah */
	public static function mentions( $text, array $rules ) {
		$text = ' ' . mb_strtolower( wp_strip_all_tags( (string) $text ), 'UTF-8' ) . ' ';
		$out  = array();
		foreach ( $rules as $id => $r ) {
			$n = 0;
			foreach ( SAL_Plugin::split_keywords( $r['keywords'] ) as $k ) {
				$k = mb_strtolower( trim( $k ), 'UTF-8' );
				if ( '' === $k ) {
					continue;
				}
				$n += preg_match_all( '/(?<![\p{L}\p{N}])' . preg_quote( $k, '/' ) . '(?![\p{L}\p{N}])/u', $text );
			}
			if ( $n ) {
				$out[ $id ] = $n;
			}
		}
		arsort( $out );
		return $out;
	}

	/** Produk yang sering disebut di artikel lain dengan kategori yang sama. */
	private static function category_pool( $post, array $rules ) {
		$cats = wp_get_post_categories( $post->ID );
		if ( ! $cats ) {
			return array();
		}
		$key  = 'sal_cpool_' . md5( implode( ',', $cats ) . '|' . get_option( SAL_Plugin::OPT_VERSION, '0' ) );
		$pool = get_transient( $key );
		if ( false === $pool ) {
			$ids  = get_posts( array(
				'post_type'      => $post->post_type,
				'post_status'    => 'publish',
				'category__in'   => $cats,
				'posts_per_page' => 40,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			) );
			$pool = array();
			foreach ( $ids as $pid ) {
				$p = get_post( $pid );
				if ( ! $p ) {
					continue;
				}
				foreach ( self::mentions( $p->post_content, $rules ) as $rid => $n ) {
					$pool[ $rid ] = ( isset( $pool[ $rid ] ) ? $pool[ $rid ] : 0 ) + 1; // jumlah artikel
				}
			}
			arsort( $pool );
			set_transient( $key, $pool, 12 * HOUR_IN_SECONDS );
		}
		return array_keys( $pool );
	}

	/**
	 * Urutan produk untuk satu artikel: yang disebut di artikel, lalu pengisi.
	 * Pengisi acak tetap sama sepanjang hari untuk artikel yang sama (aman untuk cache halaman).
	 */
	public static function pick( $post, $content, $need, array $exclude = array() ) {
		$s     = self::settings();
		$rules = self::active_rules();
		$ids   = array_keys( self::mentions( $content, $rules ) );

		if ( count( $ids ) < $need && 'none' !== $s['fill'] ) {
			if ( 'category' === $s['fill'] ) {
				$ids = array_merge( $ids, self::category_pool( $post, $rules ) );
			}
			$rest = array_keys( $rules );
			mt_srand( crc32( $post->ID . '|' . gmdate( 'Ymd' ) ) );
			shuffle( $rest );
			mt_srand();
			// Yang punya gambar didahulukan agar kartu terlihat rapi.
			usort( $rest, static function ( $a, $b ) {
				$ia = '' !== SAL_Details::get( $a )['image'];
				$ib = '' !== SAL_Details::get( $b )['image'];
				return (int) $ib - (int) $ia;
			} );
			$ids = array_merge( $ids, $rest );
		}

		$out = array();
		foreach ( array_unique( $ids ) as $id ) {
			if ( in_array( $id, $exclude, true ) || ! isset( $rules[ $id ] ) ) {
				continue;
			}
			$out[] = self::card_data( $rules[ $id ] );
			if ( count( $out ) >= $need ) {
				break;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* HTML                                                               */
	/* ------------------------------------------------------------------ */

	private static function link_attrs( array $p, $src ) {
		$s   = SAL_Plugin::settings();
		$rel = ! empty( $s['rel'] ) ? $s['rel'] : 'nofollow sponsored noopener';
		return 'href="' . esc_url( $p['url'] ) . '" rel="' . esc_attr( $rel ) . '"' . ( ! empty( $s['new_tab'] ) ? ' target="_blank"' : '' )
			. ' data-sal="' . esc_attr( $p['id'] ) . '" data-sal-src="' . esc_attr( $src ) . '"';
	}

	private static function img( array $p, $size ) {
		if ( $p['image'] ) {
			return '<img src="' . esc_url( $p['image'] ) . '" alt="' . esc_attr( $p['name'] ) . '" width="' . (int) $size . '" height="' . (int) $size . '" loading="lazy" decoding="async" referrerpolicy="no-referrer">';
		}
		return '<svg class="salc-ph" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 8h14l-1.2 12H6.2z"/><path d="M9 8V6a3 3 0 0 1 6 0v2"/></svg>';
	}

	private static function bag() {
		return '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 8h14l-1.2 12H6.2z"/><path d="M9 8V6a3 3 0 0 1 6 0v2"/></svg>';
	}

	/** Gaya A: kartu tunggal. */
	public static function html_a( array $p ) {
		$s = self::settings();
		$h = '<aside class="salc salc-a no-shopee-link" aria-label="Produk pilihan">'
			. '<div class="salc-head"><span class="salc-kicker">Produk pilihan</span>' . ( $s['label'] ? '<span class="salc-label">' . esc_html( $s['label'] ) . '</span>' : '' ) . '</div>'
			. '<div class="salc-body"><a class="salc-media" ' . self::link_attrs( $p, 'card-a' ) . ' tabindex="-1" aria-hidden="true">' . self::img( $p, 170 ) . '</a>'
			. '<div class="salc-info"><a class="salc-title" ' . self::link_attrs( $p, 'card-a' ) . '>' . esc_html( $p['title'] ) . '</a>'
			. ( $p['price'] ? '<div class="salc-price">' . esc_html( $p['price'] ) . '</div>' : '' )
			. '<a class="salc-btn" ' . self::link_attrs( $p, 'card-a' ) . '>' . self::bag() . esc_html( $s['button'] ) . '</a></div></div>'
			. ( $s['note'] ? '<div class="salc-note">' . esc_html( $s['note'] ) . '</div>' : '' )
			. '</aside>';
		return $h;
	}

	/** Gaya C: strip ringkas. */
	public static function html_c( array $p, $kicker = 'Disebut di artikel ini' ) {
		return '<a class="salc salc-c no-shopee-link" ' . self::link_attrs( $p, 'card-c' ) . '>'
			. '<span class="salc-media">' . self::img( $p, 52 ) . '</span>'
			. '<span class="salc-info"><span class="salc-kicker2">' . esc_html( $kicker ) . '</span><span class="salc-title">' . esc_html( $p['title'] ) . '</span></span>'
			. ( $p['price'] ? '<span class="salc-price">' . esc_html( $p['price'] ) . '</span>' : '' )
			. '<svg class="salc-chev" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg></a>';
	}

	/** Gaya B: rekomendasi beberapa produk. */
	public static function html_b( array $items, $title = '' ) {
		if ( ! $items ) {
			return '';
		}
		$s = self::settings();
		$h = '<section class="salc salc-b no-shopee-link" aria-label="' . esc_attr( $title ? $title : 'Rekomendasi produk' ) . '">'
			. '<div class="salc-head"><span class="salc-btitle">' . esc_html( $title ) . '</span><span class="salc-label">' . esc_html( trim( $s['label'] . ( $s['label'] && $s['note'] ? ' · ' : '' ) . ( $s['note'] ? 'harga bisa berubah' : '' ) ) ) . '</span></div>'
			. '<div class="salc-grid">';
		foreach ( $items as $p ) {
			$h .= '<a class="salc-item" ' . self::link_attrs( $p, 'card-b' ) . '>'
				. '<span class="salc-media">' . self::img( $p, 240 ) . '</span>'
				. '<span class="salc-title">' . esc_html( $p['title'] ) . '</span>'
				. ( $p['price'] ? '<span class="salc-price">' . esc_html( $p['price'] ) . '</span>' : '' )
				. '<span class="salc-btn2">Lihat di Shopee</span></a>';
		}
		return $h . '</div></section>';
	}

	/* ------------------------------------------------------------------ */
	/* Penyisipan ke artikel                                              */
	/* ------------------------------------------------------------------ */

	private static function eligible() {
		if ( is_admin() || is_feed() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return null;
		}
		if ( ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
			return null;
		}
		$post = get_post();
		if ( ! $post || ! in_array( $post->post_type, (array) SAL_Plugin::settings()['post_types'], true ) ) {
			return null;
		}
		if ( get_post_meta( $post->ID, self::META_OFF, true ) ) {
			return null;
		}
		return $post;
	}

	/** Posisi akhir </p> yang berada di tingkat teratas (bukan di dalam kutipan, daftar, tabel, dll.). */
	public static function top_paragraph_ends( $html ) {
		$ends  = array();
		$depth = 0;
		if ( ! preg_match_all( '#<(/?)(blockquote|ul|ol|table|div|figure|details|section|aside|p)\b[^>]*>#i', $html, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $ends;
		}
		foreach ( $m as $t ) {
			$close = '/' === $t[1][0];
			$tag   = strtolower( $t[2][0] );
			if ( 'p' === $tag ) {
				if ( $close && 0 === $depth ) {
					$ends[] = $t[0][1] + strlen( $t[0][0] );
				}
				continue;
			}
			$depth += $close ? -1 : 1;
			$depth  = max( 0, $depth );
		}
		return $ends;
	}

	/** Posisi judul "Kesimpulan" / "Penutup" terakhir (h2-h4) di tingkat teratas, atau -1. */
	public static function conclusion_pos( $html ) {
		$pos = -1;
		if ( preg_match_all( '#<h[2-4]\b[^>]*>(.*?)</h[2-4]>#is', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m[1] as $i => $txt ) {
				if ( preg_match( '/kesimpulan|penutup|akhir kata|rangkuman|verdict|jadi,? (mana|apa)|final thoughts|conclusion/i', wp_strip_all_tags( $txt[0] ) ) ) {
					$pos = $m[0][ $i ][1];
				}
			}
		}
		return $pos;
	}

	public static function filter_content( $content ) {
		$s = self::settings();
		if ( empty( $s['enabled'] ) || '' === trim( (string) $content ) ) {
			return $content;
		}
		$post = self::eligible();
		if ( ! $post ) {
			return $content;
		}
		$has_sc_mid = false !== strpos( $content, 'salc-a' ) || false !== strpos( $content, 'salc-c' );
		$has_sc_end = false !== strpos( $content, 'salc-b' );

		$key    = 'sal_cards_' . md5( $content . '|' . $post->ID . '|' . get_option( SAL_Plugin::OPT_VERSION, '0' ) . '|' . md5( wp_json_encode( $s ) ) . '|' . gmdate( 'Ymd' ) );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return $cached;
		}

		$mid_on = 'off' !== $s['mid_style'] && ! $has_sc_mid;
		$end_on = ! empty( $s['end_on'] ) && ! $has_sc_end;
		$need   = ( $mid_on ? 1 : 0 ) + ( $end_on ? max( 1, (int) $s['end_count'] ) : 0 );
		$items  = $need ? self::pick( $post, $content, $need ) : array();
		$out    = $content;

		if ( $items ) {
			// Akhir dulu (posisi di belakang), supaya posisi paragraf di depan tidak bergeser.
			$mid_item = $mid_on ? array_shift( $items ) : null;
			if ( $end_on && $items ) {
				$block = self::html_b( $items, $s['end_title'] );
				$cp    = self::conclusion_pos( $out );
				$out   = $cp >= 0 ? substr( $out, 0, $cp ) . $block . substr( $out, $cp ) : $out . $block;
			}
			if ( $mid_item ) {
				$ends = self::top_paragraph_ends( $out );
				$n    = max( 1, (int) $s['mid_after'] );
				if ( count( $ends ) >= max( $n + 1, (int) $s['min_paras'] ) ) {
					$at    = $ends[ $n - 1 ];
					$block = 'c' === $s['mid_style'] ? self::html_c( $mid_item ) : self::html_a( $mid_item );
					$out   = substr( $out, 0, $at ) . $block . substr( $out, $at );
				}
			}
		}
		set_transient( $key, $out, 6 * HOUR_IN_SECONDS );
		return $out;
	}

	public static function shortcode( $atts ) {
		$a = shortcode_atts( array( 'gaya' => 'a', 'style' => '', 'produk' => '', 'jumlah' => 3, 'judul' => '' ), $atts, 'shopee_card' );
		$g = strtolower( $a['style'] ? $a['style'] : $a['gaya'] );
		$post = get_post();
		$rules = self::active_rules();
		$items = array();
		if ( '' !== trim( $a['produk'] ) ) {
			foreach ( array_map( 'trim', explode( ',', $a['produk'] ) ) as $want ) {
				$want = mb_strtolower( $want, 'UTF-8' );
				foreach ( $rules as $r ) {
					$k = array_map( static function ( $x ) {
						return mb_strtolower( $x, 'UTF-8' );
					}, SAL_Plugin::split_keywords( $r['keywords'] ) );
					if ( in_array( $want, $k, true ) ) {
						$items[] = self::card_data( $r );
						break;
					}
				}
			}
		} elseif ( $post ) {
			$items = self::pick( $post, $post->post_content, 'b' === $g ? max( 1, min( 12, (int) $a['jumlah'] ) ) : 1 );
		}
		if ( ! $items ) {
			return '';
		}
		if ( 'b' === $g ) {
			return self::html_b( $items, $a['judul'] ? $a['judul'] : self::settings()['end_title'] );
		}
		return 'c' === $g ? self::html_c( $items[0] ) : self::html_a( $items[0] );
	}

	/* ------------------------------------------------------------------ */
	/* CSS                                                                */
	/* ------------------------------------------------------------------ */

	public static function css() {
		return '.salc{--salc-acc:#d73211;--salc-acc2:#ee4d2d;--salc-ink:#1f1f1f;--salc-mute:#6b6b6b;box-sizing:border-box;font-family:inherit;color:var(--salc-ink);line-height:1.4;margin:1.6em 0;text-decoration:none!important}'
			. '.salc *{box-sizing:border-box}.salc a{text-decoration:none!important;box-shadow:none!important;border-bottom:0}'
			. '.salc img{display:block;width:100%;height:100%;object-fit:contain;margin:0;border-radius:0;max-width:none}'
			. '.salc svg{fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}'
			. '.salc-ph{width:30%;height:30%;color:#c9b8ad}'
			. '.salc-head{display:flex;justify-content:space-between;align-items:baseline;gap:10px;margin-bottom:12px}'
			. '.salc-kicker{font-size:12px;font-weight:700;letter-spacing:.5px;text-transform:uppercase;color:var(--salc-acc)}'
			. '.salc-label{font-size:12px;color:var(--salc-mute)}'
			. '.salc-a{border:1px solid #efd9cf;border-radius:16px;background:#fffaf7;padding:16px}'
			. '.salc-a .salc-body{display:flex;gap:16px;align-items:flex-start}'
			. '.salc-a .salc-media{flex:0 0 150px;height:150px;border-radius:12px;background:#fff;border:1px solid #f0e4dc;display:flex;align-items:center;justify-content:center;overflow:hidden;padding:6px}'
			. '.salc-a .salc-info{flex:1;min-width:0;display:flex;flex-direction:column;gap:8px}'
			. '.salc-a .salc-title{font-size:18px;font-weight:600;line-height:1.35;color:var(--salc-ink)!important;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}'
			. '.salc-price{font-size:22px;font-weight:700;color:var(--salc-acc)}'
			. '.salc-btn{align-self:flex-start;display:inline-flex;align-items:center;gap:8px;min-height:46px;padding:0 20px;border-radius:10px;background:var(--salc-acc);color:#fff!important;font-weight:600;font-size:15px}'
			. '.salc-btn:hover{background:#b92a0e}.salc-btn svg{width:18px;height:18px}'
			. '.salc-note{margin-top:10px;font-size:12px;color:var(--salc-mute)}'
			. '@media(max-width:600px){.salc-a .salc-media{flex-basis:100px;height:100px}.salc-a .salc-title{font-size:15px}.salc-price{font-size:19px}.salc-a .salc-btn{align-self:stretch;justify-content:center}.salc-a .salc-body{flex-wrap:wrap}.salc-a .salc-info{flex-basis:calc(100% - 116px)}}'
			. '.salc-c{display:flex!important;align-items:center;gap:12px;padding:10px 12px;border-radius:12px;background:#f7f7f7;color:var(--salc-ink)!important}'
			. '.salc-c:hover{background:#f0eeec}'
			. '.salc-c .salc-media{flex:0 0 52px;height:52px;border-radius:8px;background:#fff;display:flex;align-items:center;justify-content:center;overflow:hidden;padding:3px}'
			. '.salc-c .salc-info{flex:1;min-width:0;display:flex;flex-direction:column}'
			. '.salc-kicker2{font-size:12px;color:var(--salc-mute)}'
			. '.salc-c .salc-title{font-size:15px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}'
			. '.salc-c .salc-price{font-size:15px;white-space:nowrap}.salc-chev{width:18px;height:18px;color:#8a8a8a;flex:0 0 18px}'
			. '.salc-b{border:1px solid #e6e2dd;border-radius:16px;background:#fff;padding:18px 20px;overflow:hidden}'
			. '.salc-btitle{font-size:19px;font-weight:700;line-height:1.3}'
			. '.salc-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px}'
			. '.salc-item{display:flex;flex-direction:column;gap:6px;color:var(--salc-ink)!important}'
			. '.salc-item .salc-media{aspect-ratio:1/1;border-radius:12px;background:#faf7f4;display:flex;align-items:center;justify-content:center;overflow:hidden;padding:8px}'
			. '.salc-item .salc-title{font-size:14px;font-weight:600;line-height:1.35;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;min-height:2.7em}'
			. '.salc-item .salc-price{font-size:16px}'
			. '.salc-btn2{margin-top:auto;display:flex;align-items:center;justify-content:center;min-height:40px;border-radius:9px;border:1.5px solid var(--salc-acc2);color:var(--salc-acc);font-weight:600;font-size:14px}'
			. '.salc-item:hover .salc-btn2{background:var(--salc-acc);border-color:var(--salc-acc);color:#fff}'
			. '@media(max-width:600px){.salc-b{padding:16px 14px}.salc-b .salc-head{flex-direction:column;gap:2px}.salc-grid{display:flex;overflow-x:auto;scroll-snap-type:x mandatory;scroll-padding-inline:14px;gap:12px;margin:0 -14px;padding:0 14px 6px}.salc-item{flex:0 0 62%;scroll-snap-align:start}}';
	}

	public static function print_css() {
		$s = self::settings();
		if ( empty( $s['enabled'] ) || ! is_singular() ) {
			return;
		}
		echo '<style id="sal-cards-css">' . self::css() . '</style>' . "\n"; // phpcs:ignore
	}

	/* ------------------------------------------------------------------ */
	/* Admin                                                              */
	/* ------------------------------------------------------------------ */

	public static function menu() {
		add_submenu_page( SAL_Plugin::SLUG, 'Kartu Produk', 'Kartu Produk', 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function admin_css() {
		if ( isset( $_GET['page'] ) && self::SLUG === $_GET['page'] ) { // phpcs:ignore
			echo '<style>' . self::css() . '.sal-cprev{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:4px 20px;max-width:720px}</style>'; // phpcs:ignore
		}
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Tidak diizinkan.' );
		}
		check_admin_referer( 'sal_cards_save' );
		$in = wp_unslash( $_POST );
		$d  = self::defaults();
		update_option( self::OPT, array(
			'enabled'   => empty( $in['enabled'] ) ? 0 : 1,
			'mid_style' => isset( $in['mid_style'] ) && in_array( $in['mid_style'], array( 'a', 'c', 'off' ), true ) ? $in['mid_style'] : 'a',
			'mid_after' => max( 1, min( 20, (int) ( isset( $in['mid_after'] ) ? $in['mid_after'] : $d['mid_after'] ) ) ),
			'min_paras' => max( 1, min( 40, (int) ( isset( $in['min_paras'] ) ? $in['min_paras'] : $d['min_paras'] ) ) ),
			'end_on'    => empty( $in['end_on'] ) ? 0 : 1,
			'end_count' => max( 1, min( 6, (int) ( isset( $in['end_count'] ) ? $in['end_count'] : $d['end_count'] ) ) ),
			'end_title' => sanitize_text_field( isset( $in['end_title'] ) ? $in['end_title'] : $d['end_title'] ),
			'fill'      => isset( $in['fill'] ) && in_array( $in['fill'], array( 'category', 'random', 'none' ), true ) ? $in['fill'] : 'category',
			'label'     => sanitize_text_field( isset( $in['label'] ) ? $in['label'] : '' ),
			'button'    => sanitize_text_field( isset( $in['button'] ) && '' !== trim( $in['button'] ) ? $in['button'] : $d['button'] ),
			'note'      => sanitize_text_field( isset( $in['note'] ) ? $in['note'] : '' ),
		), false );
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'saved' => 1 ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function render() {
		$s     = self::settings();
		$rules = self::active_rules();
		// Pratinjau: utamakan produk yang punya gambar.
		uasort( $rules, static function ( $a, $b ) {
			return (int) ( '' !== SAL_Details::get( $b['id'] )['image'] ) - (int) ( '' !== SAL_Details::get( $a['id'] )['image'] );
		} );
		$prev = array_map( array( __CLASS__, 'card_data' ), array_slice( array_values( $rules ), 0, max( 2, (int) $s['end_count'] + 1 ) ) );
		?>
		<div class="wrap">
			<h1>Kartu Produk di Artikel</h1>
			<?php if ( ! empty( $_GET['saved'] ) ) : ?><div class="notice notice-success is-dismissible"><p>Pengaturan disimpan.</p></div><?php endif; // phpcs:ignore ?>
			<p>Menampilkan produk dari daftar Anda di dalam artikel: <strong>satu kartu di tengah</strong> dan <strong>rekomendasi beberapa produk</strong> sebelum kesimpulan. Produk yang disebut di artikel diutamakan. Gambar, judul, dan harga diambil dari <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . SAL_Details::SLUG ) ); ?>">Detail Produk</a>.</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'sal_cards_save' ); ?>
				<input type="hidden" name="action" value="sal_cards_save">
				<table class="form-table" role="presentation">
					<tr><th>Aktifkan</th><td><label><input type="checkbox" name="enabled" value="1" <?php checked( $s['enabled'] ); ?>> Tampilkan kartu produk di artikel</label>
						<p class="description">Bisa dimatikan per artikel lewat kotak <em>Shopee Auto Linker</em> di editor.</p></td></tr>
					<tr><th>Kartu di tengah artikel</th><td>
						<label><input type="radio" name="mid_style" value="a" <?php checked( 'a', $s['mid_style'] ); ?>> Kartu tunggal (A)</label>
						<label style="margin-left:14px"><input type="radio" name="mid_style" value="c" <?php checked( 'c', $s['mid_style'] ); ?>> Strip ringkas (C)</label>
						<label style="margin-left:14px"><input type="radio" name="mid_style" value="off" <?php checked( 'off', $s['mid_style'] ); ?>> Tidak ada</label>
						<p>Setelah paragraf ke- <input type="number" min="1" max="20" name="mid_after" value="<?php echo esc_attr( $s['mid_after'] ); ?>" class="small-text">,
						hanya jika artikel minimal <input type="number" min="1" max="40" name="min_paras" value="<?php echo esc_attr( $s['min_paras'] ); ?>" class="small-text"> paragraf.</p></td></tr>
					<tr><th>Rekomendasi (B)</th><td>
						<label><input type="checkbox" name="end_on" value="1" <?php checked( $s['end_on'] ); ?>> Tampilkan</label>
						<input type="number" min="1" max="6" name="end_count" value="<?php echo esc_attr( $s['end_count'] ); ?>" class="small-text"> produk, judul
						<input type="text" name="end_title" value="<?php echo esc_attr( $s['end_title'] ); ?>" class="regular-text">
						<p class="description">Diletakkan sebelum judul <em>Kesimpulan / Penutup / Akhir kata</em> bila ada, jika tidak di akhir artikel. Di HP tampil sebagai baris geser.</p></td></tr>
					<tr><th>Kalau produk terkait kurang</th><td>
						<label><input type="radio" name="fill" value="category" <?php checked( 'category', $s['fill'] ); ?>> Ambil dari artikel lain di kategori yang sama, lalu acak</label><br>
						<label><input type="radio" name="fill" value="random" <?php checked( 'random', $s['fill'] ); ?>> Langsung acak dari semua produk</label><br>
						<label><input type="radio" name="fill" value="none" <?php checked( 'none', $s['fill'] ); ?>> Jangan ditambah (hanya produk yang disebut di artikel)</label>
						<p class="description">Produk acak berganti setiap hari, dan yang punya gambar didahulukan.</p></td></tr>
					<tr><th>Teks</th><td>
						<p><label>Label afiliasi <input type="text" name="label" value="<?php echo esc_attr( $s['label'] ); ?>" class="regular-text"></label></p>
						<p><label>Tombol <input type="text" name="button" value="<?php echo esc_attr( $s['button'] ); ?>" class="regular-text"></label></p>
						<p><label>Catatan kecil <input type="text" name="note" value="<?php echo esc_attr( $s['note'] ); ?>" class="large-text"></label></p></td></tr>
				</table>
				<?php submit_button( 'Simpan' ); ?>
			</form>

			<h2>Pratinjau</h2>
			<?php if ( ! $prev ) : ?>
				<p>Belum ada produk aktif.</p>
			<?php else : ?>
				<div class="sal-cprev">
					<?php
					echo self::html_a( $prev[0] ); // phpcs:ignore
					echo self::html_c( $prev[ min( 1, count( $prev ) - 1 ) ] ); // phpcs:ignore
					echo self::html_b( array_slice( $prev, 0, (int) $s['end_count'] ), $s['end_title'] ); // phpcs:ignore
					?>
				</div>
			<?php endif; ?>

			<h2>Shortcode</h2>
			<p>Untuk menaruh kartu sendiri di posisi tertentu. Jika artikel sudah punya shortcode, kartu otomatis yang sejenis tidak ditambahkan.</p>
			<ul style="list-style:disc;margin-left:20px">
				<li><code>[shopee_card]</code>: kartu tunggal, produk paling relevan dengan artikel</li>
				<li><code>[shopee_card produk="Gelas Kaca"]</code>: produk tertentu (nama sesuai daftar produk)</li>
				<li><code>[shopee_card gaya="c" produk="Ketel Leher Angsa"]</code>: strip ringkas</li>
				<li><code>[shopee_card gaya="b" jumlah="4" judul="Perlengkapan seduh kopi"]</code>: rekomendasi</li>
			</ul>
		</div>
		<?php
	}
}

SAL_Cards::init();
