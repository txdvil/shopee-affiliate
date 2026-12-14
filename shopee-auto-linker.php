<?php
/**
 * Plugin Name:       Shopee Auto Affiliate Linker
 * Description:       Otomatis menautkan nama produk di artikel ke link affiliate Shopee, plus generator artikel AI, pelacakan klik, dan saran produk. Bisa diatur per website (gadget, Jepang, K-Pop, dll.).
 * Version:           1.12.1
 * Requires PHP:      7.4
 * Author:            GwiGwi
 * License:           GPL-2.0-or-later
 * Update URI:        https://github.com/txdvil/shopee-affiliate
 * Text Domain:       shopee-auto-linker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SAL_Plugin {

	const OPT_RULES    = 'sal_rules';
	const OPT_SETTINGS = 'sal_settings';
	const OPT_VERSION  = 'sal_ver';
	const META_DISABLE = '_sal_disable';
	const SLUG         = 'shopee-auto-linker';
	const CHUNK        = 200; // jumlah kata kunci per regex.

	/* ------------------------------------------------------------------ */
	/* Bootstrap                                                          */
	/* ------------------------------------------------------------------ */

	public static function init() {
		add_filter( 'the_content', array( __CLASS__, 'filter_content' ), 20 );

		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
			add_action( 'admin_post_sal_save_rule', array( __CLASS__, 'handle_save_rule' ) );
			add_action( 'admin_post_sal_delete_rule', array( __CLASS__, 'handle_delete_rule' ) );
			add_action( 'admin_post_sal_toggle_rule', array( __CLASS__, 'handle_toggle_rule' ) );
			add_action( 'admin_post_sal_import', array( __CLASS__, 'handle_import' ) );
			add_action( 'admin_post_sal_export', array( __CLASS__, 'handle_export' ) );
			add_action( 'admin_post_sal_save_settings', array( __CLASS__, 'handle_save_settings' ) );
			add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
			add_action( 'save_post', array( __CLASS__, 'save_meta_box' ) );
			add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'action_links' ) );
		}
	}

	public static function uninstall() {
		delete_option( self::OPT_RULES );
		delete_option( self::OPT_SETTINGS );
		delete_option( self::OPT_VERSION );
		delete_option( 'sal_ai_settings' );
		delete_post_meta_by_key( self::META_DISABLE );
		if ( class_exists( 'SAL_Tracking' ) ) {
			SAL_Tracking::uninstall();
		}
		if ( class_exists( 'SAL_Details' ) ) {
			SAL_Details::uninstall();
		}
		if ( class_exists( 'SAL_Suggest' ) ) {
			SAL_Suggest::uninstall();
		}
		if ( class_exists( 'SAL_Updater' ) ) {
			SAL_Updater::uninstall();
		}
		if ( class_exists( 'SAL_Ext' ) ) {
			SAL_Ext::uninstall();
		}
		if ( class_exists( 'SAL_Cards' ) ) {
			SAL_Cards::uninstall();
		}
		if ( class_exists( 'SAL_MCP' ) ) {
			SAL_MCP::uninstall();
		}
	}

	/* ------------------------------------------------------------------ */
	/* Data                                                               */
	/* ------------------------------------------------------------------ */

	public static function defaults() {
		return array(
			'max_per_rule'   => 1,
			'max_total'      => 10,
			'case_sensitive' => 0,
			'new_tab'        => 1,
			'rel'            => 'nofollow sponsored noopener',
			'css_class'      => 'sal-link',
			'post_types'     => array( 'post' ),
			'skip_tags'      => 'a,h1,h2,h3,h4,h5,h6,script,style,code,pre,button,textarea,select,figcaption,iframe,svg',
			'disclosure'     => '',
			'disclosure_pos' => 'bottom',
		);
	}

	public static function settings() {
		$s = get_option( self::OPT_SETTINGS, array() );
		$s = wp_parse_args( is_array( $s ) ? $s : array(), self::defaults() );
		// v1.12.1: tipe konten kosong = tidak ada artikel yang diproses. Pakai "post".
		if ( empty( $s['post_types'] ) || ! is_array( $s['post_types'] ) ) {
			$s['post_types'] = array( 'post' );
		}
		return $s;
	}

	public static function rules() {
		$r = get_option( self::OPT_RULES, array() );
		$r = is_array( $r ) ? $r : array();

		// Perbaikan v1.3.1: ID lama berisi huruf besar, padahal sanitize_key()
		// mengubahnya jadi huruf kecil, sehingga produk tidak ditemukan.
		$fix = false;
		foreach ( $r as $i => $rule ) {
			if ( isset( $rule['id'] ) && strtolower( $rule['id'] ) !== $rule['id'] ) {
				$r[ $i ]['id'] = strtolower( $rule['id'] );
				$fix           = true;
			}
		}
		if ( $fix ) {
			update_option( self::OPT_RULES, array_values( $r ), false );
			self::bump();
		}
		return $r;
	}

	/** ID produk baru: selalu huruf kecil & angka (aman untuk sanitize_key). */
	public static function new_id() {
		return 'r' . strtolower( wp_generate_password( 8, false, false ) );
	}

	/** Aktifkan/nonaktifkan satu produk. */
	public static function set_active( $id, $active ) {
		$rules = self::rules();
		foreach ( $rules as $i => $r ) {
			if ( $r['id'] === $id ) {
				$rules[ $i ]['active'] = $active ? 1 : 0;
			}
		}
		self::save_rules( $rules );
	}

	private static function save_rules( array $rules ) {
		update_option( self::OPT_RULES, array_values( $rules ), false );
		self::bump();
	}

	/**
	 * Tambah atau perbarui beberapa produk sekaligus.
	 * Produk dianggap sama jika kata kunci pertamanya sama (tanpa beda huruf besar/kecil).
	 *
	 * @param array $items Tiap item: keywords, url, label (opsional).
	 * @return array{added:int,updated:int,skipped:int,results:array}
	 */
	public static function upsert_rules( array $items ) {
		$rules = self::rules();
		$index = array();
		foreach ( $rules as $i => $r ) {
			$kws = self::split_keywords( $r['keywords'] );
			if ( $kws ) {
				$index[ mb_strtolower( $kws[0], 'UTF-8' ) ] = $i;
			}
		}

		$out = array( 'added' => 0, 'updated' => 0, 'skipped' => 0, 'results' => array() );
		foreach ( $items as $it ) {
			$kws = self::split_keywords( isset( $it['keywords'] ) ? sanitize_text_field( $it['keywords'] ) : '' );
			$url = esc_url_raw( trim( isset( $it['url'] ) ? (string) $it['url'] : '' ), array( 'http', 'https' ) );
			if ( ! $kws || ! $url ) {
				$out['skipped']++;
				$out['results'][] = array( 'status' => 'skipped', 'name' => isset( $it['keywords'] ) ? (string) $it['keywords'] : '', 'url' => $url );
				continue;
			}
			$k    = mb_strtolower( $kws[0], 'UTF-8' );
			$rule = array(
				'keywords' => implode( ' | ', $kws ),
				'url'      => $url,
				'label'    => isset( $it['label'] ) ? sanitize_text_field( $it['label'] ) : '',
				'active'   => 1,
			);
			if ( isset( $index[ $k ] ) ) {
				$old           = $rules[ $index[ $k ] ];
				$rule['id']    = $old['id'];
				if ( '' === $rule['label'] ) {
					$rule['label'] = $old['label'];
				}
				$rules[ $index[ $k ] ] = $rule;
				$out['updated']++;
				$out['results'][]      = array( 'status' => 'updated', 'name' => $kws[0], 'url' => $url );
			} else {
				$rule['id']  = self::new_id();
				$rules[]     = $rule;
				$index[ $k ] = count( $rules ) - 1;
				$out['added']++;
				$out['results'][] = array( 'status' => 'added', 'name' => $kws[0], 'url' => $url );
			}
		}

		if ( $out['added'] || $out['updated'] ) {
			self::save_rules( $rules );
		}
		return $out;
	}

	private static function bump() {
		update_option( self::OPT_VERSION, (string) microtime( true ), false );
	}

	/** "Galaxy A55 | Samsung A55" -> ['Galaxy A55','Samsung A55'] */
	public static function split_keywords( $str ) {
		$parts = array_map( 'trim', explode( '|', (string) $str ) );
		$parts = array_map( array( __CLASS__, 'normalize_space' ), $parts );
		return array_values( array_filter( $parts, static function ( $p ) {
			return mb_strlen( $p, 'UTF-8' ) >= 2;
		} ) );
	}

	private static function normalize_space( $s ) {
		return trim( preg_replace( '/[\s\x{00A0}]+/u', ' ', (string) $s ) );
	}

	private static function key( $s, $case_sensitive ) {
		$s = self::normalize_space( $s );
		return $case_sensitive ? $s : mb_strtolower( $s, 'UTF-8' );
	}

	/* ------------------------------------------------------------------ */
	/* Frontend: penautan otomatis                                        */
	/* ------------------------------------------------------------------ */

	/** Catat alasan untuk mode diagnosa (tidak berbuat apa-apa di luar mode itu). */
	private static function why( $reason, $extra = array() ) {
		if ( class_exists( 'SAL_Debug' ) && SAL_Debug::active() ) {
			SAL_Debug::note( 'autolink', array_merge( array( 'hasil' => $reason, 'post' => get_the_ID() ), $extra ) );
		}
	}

	public static function filter_content( $content ) {
		if ( is_admin() || is_feed() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			self::why( 'dilewati: admin/feed/ajax/rest' );
			return $content;
		}
		if ( ! is_singular() || '' === trim( (string) $content ) ) {
			self::why( is_singular() ? 'dilewati: konten kosong' : 'dilewati: bukan halaman tunggal' );
			return $content;
		}

		$post = get_post();
		if ( ! $post ) {
			self::why( 'dilewati: get_post() kosong' );
			return $content;
		}

		$s = self::settings();
		if ( ! in_array( $post->post_type, (array) $s['post_types'], true ) ) {
			self::why( 'dilewati: tipe konten tidak dipilih', array( 'tipe' => $post->post_type, 'dipilih' => $s['post_types'] ) );
			return $content;
		}
		if ( get_post_meta( $post->ID, self::META_DISABLE, true ) ) {
			self::why( 'dilewati: auto link dimatikan di artikel ini' );
			return $content;
		}

		$rules = array_filter( self::rules(), static function ( $r ) {
			return ! empty( $r['active'] ) && ! empty( $r['url'] ) && ! empty( $r['keywords'] );
		} );
		if ( ! $rules ) {
			self::why( 'dilewati: tidak ada produk aktif' );
			return $content;
		}

		$cache_key = 'sal_' . md5( $content . '|' . get_option( self::OPT_VERSION, '0' ) );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached && ! ( class_exists( 'SAL_Debug' ) && SAL_Debug::active() ) ) {
			return $cached;
		}

		$result = self::link_html( $content, $rules, $s );
		self::why( 'diproses', array( 'link' => substr_count( $result, 'data-sal=' ), 'panjang_masuk' => strlen( $content ) ) );
		set_transient( $cache_key, $result, DAY_IN_SECONDS );
		return $result;
	}

	public static function link_html( $html, array $rules, array $s ) {
		if ( ! class_exists( 'DOMDocument' ) ) {
			return $html;
		}

		$cs        = ! empty( $s['case_sensitive'] );
		$max_rule  = max( 1, (int) $s['max_per_rule'] );
		$max_total = max( 1, (int) $s['max_total'] );
		$skip      = array_filter( array_map( 'trim', explode( ',', strtolower( $s['skip_tags'] ) ) ) );

		// Peta kata kunci -> rule.
		$map   = array();
		$terms = array();
		foreach ( $rules as $r ) {
			foreach ( self::split_keywords( $r['keywords'] ) as $kw ) {
				$k = self::key( $kw, $cs );
				if ( isset( $map[ $k ] ) ) {
					continue;
				}
				$map[ $k ] = $r;
				$terms[]   = $kw;
			}
		}
		if ( ! $terms ) {
			return $html;
		}
		// Terpanjang dulu, supaya "Galaxy A55 5G" menang dari "Galaxy A55".
		usort( $terms, static function ( $a, $b ) {
			return mb_strlen( $b, 'UTF-8' ) - mb_strlen( $a, 'UTF-8' );
		} );

		$prev = libxml_use_internal_errors( true );
		$doc  = new DOMDocument();
		$ok   = $doc->loadHTML(
			'<?xml encoding="utf-8"?><div id="sal-root">' . $html . '</div>',
			LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
		);
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		if ( ! $ok ) {
			return $html;
		}

		$xp   = new DOMXPath( $doc );
		$root = $xp->query( '//div[@id="sal-root"]' )->item( 0 );
		if ( ! $root ) {
			return $html;
		}

		$counts = array();
		$total  = 0;

		foreach ( array_chunk( $terms, self::CHUNK ) as $chunk ) {
			if ( $total >= $max_total ) {
				break;
			}
			$alts = array_map( static function ( $t ) {
				return str_replace( ' ', '[\s\x{00A0}]+', preg_quote( $t, '/' ) );
			}, $chunk );
			$pattern = '/(?<![\p{L}\p{N}_])(' . implode( '|', $alts ) . ')(?![\p{L}\p{N}_])/u' . ( $cs ? '' : 'i' );

			foreach ( self::text_nodes( $xp, $root, $skip ) as $node ) {
				if ( $total >= $max_total ) {
					break 2;
				}
				$text = $node->nodeValue;
				if ( ! preg_match_all( $pattern, $text, $m, PREG_OFFSET_CAPTURE ) ) {
					continue;
				}

				$frag    = $doc->createDocumentFragment();
				$pos     = 0;
				$changed = false;

				foreach ( $m[1] as $hit ) {
					list( $word, $off ) = $hit;
					$k = self::key( $word, $cs );
					if ( ! isset( $map[ $k ] ) ) {
						continue;
					}
					$r   = $map[ $k ];
					$rid = $r['id'];
					if ( ( isset( $counts[ $rid ] ) ? $counts[ $rid ] : 0 ) >= $max_rule || $total >= $max_total ) {
						continue;
					}

					if ( $off > $pos ) {
						$frag->appendChild( $doc->createTextNode( substr( $text, $pos, $off - $pos ) ) );
					}
					$frag->appendChild( self::make_link( $doc, $word, $r, $s ) );
					$pos            = $off + strlen( $word );
					$counts[ $rid ] = ( isset( $counts[ $rid ] ) ? $counts[ $rid ] : 0 ) + 1;
					$total++;
					$changed = true;
				}

				if ( ! $changed ) {
					continue;
				}
				if ( $pos < strlen( $text ) ) {
					$frag->appendChild( $doc->createTextNode( substr( $text, $pos ) ) );
				}
				$node->parentNode->replaceChild( $frag, $node );
			}
		}

		if ( 0 === $total ) {
			return $html;
		}

		$out = '';
		foreach ( $root->childNodes as $child ) {
			$out .= $doc->saveHTML( $child );
		}

		$disc = trim( (string) $s['disclosure'] );
		if ( '' !== $disc ) {
			$p   = '<p class="sal-disclosure"><small>' . wp_kses_post( $disc ) . '</small></p>';
			$out = ( 'top' === $s['disclosure_pos'] ) ? $p . $out : $out . $p;
		}

		return $out;
	}

	/** Ambil text node yang tidak berada di dalam tag yang dilewati. */
	private static function text_nodes( DOMXPath $xp, DOMNode $root, array $skip ) {
		$nodes = array();
		foreach ( $xp->query( './/text()[normalize-space()]', $root ) as $t ) {
			$p       = $t->parentNode;
			$blocked = false;
			while ( $p && ! $p->isSameNode( $root ) ) {
				if ( XML_ELEMENT_NODE === $p->nodeType ) {
					if ( in_array( strtolower( $p->nodeName ), $skip, true ) ) {
						$blocked = true;
						break;
					}
					// Opt-out manual: <span class="no-shopee-link">...</span>
					if ( $p->hasAttribute( 'class' ) && false !== strpos( ' ' . $p->getAttribute( 'class' ) . ' ', ' no-shopee-link ' ) ) {
						$blocked = true;
						break;
					}
				}
				$p = $p->parentNode;
			}
			if ( ! $blocked ) {
				$nodes[] = $t;
			}
		}
		return $nodes;
	}

	private static function make_link( DOMDocument $doc, $word, array $r, array $s ) {
		$a = $doc->createElement( 'a' );
		$a->appendChild( $doc->createTextNode( $word ) );
		$a->setAttribute( 'href', esc_url( $r['url'] ) );
		if ( ! empty( $s['css_class'] ) ) {
			$a->setAttribute( 'class', sanitize_html_class( $s['css_class'] ) );
		}
		if ( ! empty( $s['rel'] ) ) {
			$a->setAttribute( 'rel', $s['rel'] );
		}
		if ( ! empty( $s['new_tab'] ) ) {
			$a->setAttribute( 'target', '_blank' );
		}
		if ( ! empty( $r['label'] ) ) {
			$a->setAttribute( 'title', $r['label'] );
		}
		$a->setAttribute( 'data-sal', $r['id'] );
		return $a;
	}

	/* ------------------------------------------------------------------ */
	/* Admin                                                              */
	/* ------------------------------------------------------------------ */

	public static function admin_menu() {
		add_menu_page(
			'Shopee Auto Linker',
			'Shopee Linker',
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render_page' ),
			'dashicons-cart',
			58
		);
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">Pengaturan</a>' );
		return $links;
	}

	private static function page_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Tidak diizinkan.' );
		}
		check_admin_referer( $action );
	}

	private static function back( $msg, array $args = array() ) {
		wp_safe_redirect( self::page_url( array_merge( array( 'sal_msg' => rawurlencode( $msg ) ), $args ) ) );
		exit;
	}

	private static function clean_url( $url ) {
		$url = esc_url_raw( trim( (string) $url ), array( 'http', 'https' ) );
		return $url;
	}

	public static function handle_save_rule() {
		self::guard( 'sal_save_rule' );

		$id       = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		$keywords = isset( $_POST['keywords'] ) ? sanitize_text_field( wp_unslash( $_POST['keywords'] ) ) : '';
		$url      = isset( $_POST['url'] ) ? self::clean_url( wp_unslash( $_POST['url'] ) ) : '';
		$label    = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';
		$active   = ! empty( $_POST['active'] ) ? 1 : 0;

		if ( ! self::split_keywords( $keywords ) || ! $url ) {
			self::back( 'Kata kunci dan URL wajib diisi.', array( 'sal_err' => 1 ) );
		}

		$rules = self::rules();
		$rule  = array(
			'id'       => $id ? $id : self::new_id(),
			'keywords' => implode( ' | ', self::split_keywords( $keywords ) ),
			'url'      => $url,
			'label'    => $label,
			'active'   => $active,
		);

		$found = false;
		foreach ( $rules as $i => $r ) {
			if ( $r['id'] === $rule['id'] ) {
				$rules[ $i ] = $rule;
				$found       = true;
				break;
			}
		}
		if ( ! $found ) {
			$rules[] = $rule;
		}

		self::save_rules( $rules );
		self::back( $found ? 'Produk diperbarui.' : 'Produk ditambahkan.' );
	}

	public static function handle_delete_rule() {
		self::guard( 'sal_delete_rule' );
		$id    = isset( $_GET['id'] ) ? sanitize_key( wp_unslash( $_GET['id'] ) ) : '';
		$rules = array_filter( self::rules(), static function ( $r ) use ( $id ) {
			return $r['id'] !== $id;
		} );
		self::save_rules( $rules );
		self::back( 'Produk dihapus.' );
	}

	public static function handle_toggle_rule() {
		self::guard( 'sal_toggle_rule' );
		$id    = isset( $_GET['id'] ) ? sanitize_key( wp_unslash( $_GET['id'] ) ) : '';
		$rules = self::rules();
		foreach ( $rules as $i => $r ) {
			if ( $r['id'] === $id ) {
				$rules[ $i ]['active'] = empty( $r['active'] ) ? 1 : 0;
			}
		}
		self::save_rules( $rules );
		self::back( 'Status diubah.' );
	}

	public static function handle_import() {
		self::guard( 'sal_import' );

		if ( empty( $_FILES['csv']['tmp_name'] ) || ! is_uploaded_file( $_FILES['csv']['tmp_name'] ) ) {
			self::back( 'File CSV belum dipilih.', array( 'sal_err' => 1 ) );
		}

		$mode = ( isset( $_POST['mode'] ) && 'replace' === $_POST['mode'] ) ? 'replace' : 'merge';
		$fh   = fopen( $_FILES['csv']['tmp_name'], 'r' );
		if ( ! $fh ) {
			self::back( 'Gagal membaca file.', array( 'sal_err' => 1 ) );
		}

		// Deteksi pemisah: Excel versi Indonesia biasanya pakai titik koma.
		$first = fgets( $fh );
		$delim = ( substr_count( $first, ';' ) > substr_count( $first, ',' ) ) ? ';' : ',';
		rewind( $fh );

		$rules = ( 'replace' === $mode ) ? array() : self::rules();
		$index = array();
		foreach ( $rules as $i => $r ) {
			$kws = self::split_keywords( $r['keywords'] );
			if ( $kws ) {
				$index[ mb_strtolower( $kws[0], 'UTF-8' ) ] = $i;
			}
		}

		$added = 0;
		$updated = 0;
		$skipped = 0;
		$row_no  = 0;

		while ( false !== ( $row = fgetcsv( $fh, 0, $delim, '"', '\\' ) ) ) {
			$row_no++;
			if ( 1 === $row_no && isset( $row[0] ) ) {
				$row[0] = preg_replace( '/^\xEF\xBB\xBF/', '', $row[0] ); // BOM
				$h      = strtolower( trim( $row[0] ) );
				if ( in_array( $h, array( 'keyword', 'keywords', 'kata kunci', 'nama produk', 'produk', 'nama' ), true ) ) {
					continue;
				}
			}
			$kws = self::split_keywords( isset( $row[0] ) ? sanitize_text_field( $row[0] ) : '' );
			$url = isset( $row[1] ) ? self::clean_url( $row[1] ) : '';
			if ( ! $kws || ! $url ) {
				$skipped++;
				continue;
			}
			$rule = array(
				'keywords' => implode( ' | ', $kws ),
				'url'      => $url,
				'label'    => isset( $row[2] ) ? sanitize_text_field( $row[2] ) : '',
				'active'   => 1,
			);
			$k = mb_strtolower( $kws[0], 'UTF-8' );
			if ( isset( $index[ $k ] ) ) {
				$rule['id']               = $rules[ $index[ $k ] ]['id'];
				$rules[ $index[ $k ] ]    = $rule;
				$updated++;
			} else {
				$rule['id']  = self::new_id();
				$rules[]     = $rule;
				$index[ $k ] = count( $rules ) - 1;
				$added++;
			}
		}
		fclose( $fh );

		self::save_rules( $rules );
		self::back( sprintf( 'Import selesai: %d ditambah, %d diperbarui, %d baris dilewati.', $added, $updated, $skipped ) );
	}

	public static function handle_export() {
		self::guard( 'sal_export' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=shopee-links-' . gmdate( 'Ymd' ) . '.csv' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, array( 'keywords', 'url', 'label', 'active' ), ',', '"', '\\' );
		foreach ( self::rules() as $r ) {
			fputcsv( $out, array( $r['keywords'], $r['url'], $r['label'], (int) $r['active'] ), ',', '"', '\\' );
		}
		fclose( $out );
		exit;
	}

	public static function handle_save_settings() {
		self::guard( 'sal_save_settings' );
		$in = wp_unslash( $_POST );
		$d  = self::defaults();

		$pts = isset( $in['post_types'] ) ? array_map( 'sanitize_key', (array) $in['post_types'] ) : array();

		$s = array(
			'max_per_rule'   => max( 1, min( 20, (int) ( isset( $in['max_per_rule'] ) ? $in['max_per_rule'] : $d['max_per_rule'] ) ) ),
			'max_total'      => max( 1, min( 200, (int) ( isset( $in['max_total'] ) ? $in['max_total'] : $d['max_total'] ) ) ),
			'case_sensitive' => empty( $in['case_sensitive'] ) ? 0 : 1,
			'new_tab'        => empty( $in['new_tab'] ) ? 0 : 1,
			'rel'            => isset( $in['rel'] ) ? preg_replace( '/[^a-z\s]/', '', strtolower( $in['rel'] ) ) : $d['rel'],
			'css_class'      => isset( $in['css_class'] ) ? sanitize_html_class( $in['css_class'] ) : $d['css_class'],
			'post_types'     => $pts,
			'skip_tags'      => isset( $in['skip_tags'] ) ? preg_replace( '/[^a-z0-9,]/', '', strtolower( $in['skip_tags'] ) ) : $d['skip_tags'],
			'disclosure'     => isset( $in['disclosure'] ) ? wp_kses_post( $in['disclosure'] ) : '',
			'disclosure_pos' => ( isset( $in['disclosure_pos'] ) && 'top' === $in['disclosure_pos'] ) ? 'top' : 'bottom',
		);
		update_option( self::OPT_SETTINGS, $s );
		self::bump();
		self::back( 'Pengaturan disimpan.', array( 'tab' => 'settings' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Halaman admin                                                      */
	/* ------------------------------------------------------------------ */

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'products';
		?>
		<div class="wrap">
			<h1>Shopee Auto Affiliate Linker</h1>

			<?php if ( ! empty( $_GET['sal_msg'] ) ) : ?>
				<div class="notice notice-<?php echo empty( $_GET['sal_err'] ) ? 'success' : 'error'; ?> is-dismissible">
					<p><?php echo esc_html( rawurldecode( wp_unslash( $_GET['sal_msg'] ) ) ); ?></p>
				</div>
			<?php endif; ?>

			<nav class="nav-tab-wrapper">
				<a href="<?php echo esc_url( self::page_url() ); ?>" class="nav-tab <?php echo 'products' === $tab ? 'nav-tab-active' : ''; ?>">Produk &amp; Link</a>
				<a href="<?php echo esc_url( self::page_url( array( 'tab' => 'import' ) ) ); ?>" class="nav-tab <?php echo 'import' === $tab ? 'nav-tab-active' : ''; ?>">Import / Export</a>
				<a href="<?php echo esc_url( self::page_url( array( 'tab' => 'settings' ) ) ); ?>" class="nav-tab <?php echo 'settings' === $tab ? 'nav-tab-active' : ''; ?>">Pengaturan</a>
			</nav>

			<?php
			if ( 'settings' === $tab ) {
				self::render_settings();
			} elseif ( 'import' === $tab ) {
				self::render_import();
			} else {
				self::render_products();
			}
			?>
		</div>
		<?php
	}

	private static function render_products() {
		$rules   = self::rules();
		$edit_id = isset( $_GET['edit'] ) ? sanitize_key( $_GET['edit'] ) : '';
		$edit    = array( 'id' => '', 'keywords' => '', 'url' => '', 'label' => '', 'active' => 1 );
		foreach ( $rules as $r ) {
			if ( $r['id'] === $edit_id ) {
				$edit = $r;
			}
		}
		$q = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		if ( '' !== $q ) {
			$rules = array_filter( $rules, static function ( $r ) use ( $q ) {
				return false !== mb_stripos( $r['keywords'] . ' ' . $r['label'], $q, 0, 'UTF-8' );
			} );
		}
		?>
		<h2><?php echo $edit['id'] ? 'Edit produk' : 'Tambah produk'; ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'sal_save_rule' ); ?>
			<input type="hidden" name="action" value="sal_save_rule">
			<input type="hidden" name="id" value="<?php echo esc_attr( $edit['id'] ); ?>">
			<table class="form-table" role="presentation">
				<tr>
					<th><label for="sal-kw">Kata kunci / nama produk</label></th>
					<td>
						<input id="sal-kw" name="keywords" type="text" class="large-text" required value="<?php echo esc_attr( $edit['keywords'] ); ?>" placeholder="Samsung Galaxy A55 | Galaxy A55">
						<p class="description">Pisahkan variasi nama dengan <code>|</code>. Yang paling panjang dicocokkan lebih dulu.</p>
					</td>
				</tr>
				<tr>
					<th><label for="sal-url">Link affiliate Shopee</label></th>
					<td><input id="sal-url" name="url" type="url" class="large-text" required value="<?php echo esc_attr( $edit['url'] ); ?>" placeholder="https://s.shopee.co.id/xxxxxxx"></td>
				</tr>
				<tr>
					<th><label for="sal-label">Catatan (opsional)</label></th>
					<td>
						<input id="sal-label" name="label" type="text" class="regular-text" value="<?php echo esc_attr( $edit['label'] ); ?>" placeholder="Toko resmi, varian 8/256">
						<p class="description">Dipakai sebagai atribut <code>title</code> pada link.</p>
					</td>
				</tr>
				<tr>
					<th>Status</th>
					<td><label><input type="checkbox" name="active" value="1" <?php checked( ! empty( $edit['active'] ) ); ?>> Aktif</label></td>
				</tr>
			</table>
			<?php submit_button( $edit['id'] ? 'Simpan perubahan' : 'Tambah produk', 'primary', 'submit', false ); ?>
			<?php if ( $edit['id'] ) : ?>
				<a class="button" href="<?php echo esc_url( self::page_url() ); ?>">Batal</a>
			<?php endif; ?>
		</form>

		<hr>
		<h2>Daftar produk (<?php echo count( self::rules() ); ?>)</h2>
		<form method="get">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
			<p class="search-box">
				<input type="search" name="s" value="<?php echo esc_attr( $q ); ?>" placeholder="Cari produk…">
				<button class="button">Cari</button>
			</p>
		</form>
		<table class="widefat striped">
			<thead><tr><th>Kata kunci</th><th>Link</th><th>Catatan</th><th style="width:80px">Klik 30 hr</th><th>Status</th><th style="width:170px">Aksi</th></tr></thead>
			<tbody>
			<?php if ( ! $rules ) : ?>
				<tr><td colspan="6">Belum ada produk.</td></tr>
			<?php endif; ?>
			<?php $clicks = class_exists( 'SAL_Tracking' ) ? SAL_Tracking::rule_clicks( 30 ) : array(); ?>
			<?php foreach ( $rules as $r ) :
				$del = wp_nonce_url( admin_url( 'admin-post.php?action=sal_delete_rule&id=' . $r['id'] ), 'sal_delete_rule' );
				$tog = wp_nonce_url( admin_url( 'admin-post.php?action=sal_toggle_rule&id=' . $r['id'] ), 'sal_toggle_rule' );
				?>
				<tr>
					<td><strong><?php echo esc_html( $r['keywords'] ); ?></strong></td>
					<td><a href="<?php echo esc_url( $r['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $r['url'] ); ?></a></td>
					<td><?php echo esc_html( $r['label'] ); ?></td>
					<td><?php echo number_format_i18n( isset( $clicks[ $r['id'] ] ) ? $clicks[ $r['id'] ] : 0 ); ?></td>
					<td><?php echo ! empty( $r['active'] ) ? '<span style="color:#008a20">Aktif</span>' : '<span style="color:#999">Nonaktif</span>'; ?></td>
					<td>
						<a href="<?php echo esc_url( self::page_url( array( 'edit' => $r['id'] ) ) ); ?>">Edit</a> |
						<a href="<?php echo esc_url( $tog ); ?>"><?php echo ! empty( $r['active'] ) ? 'Nonaktifkan' : 'Aktifkan'; ?></a> |
						<a href="<?php echo esc_url( $del ); ?>" style="color:#b32d2e" onclick="return confirm('Hapus produk ini?')">Hapus</a>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_import() {
		$export = wp_nonce_url( admin_url( 'admin-post.php?action=sal_export' ), 'sal_export' );
		?>
		<h2>Import dari CSV</h2>
		<p>Format kolom: <code>keywords, url, label</code> (label opsional). Baris judul boleh ada. Pemisah koma atau titik koma.</p>
		<pre style="background:#fff;padding:10px;border:1px solid #ddd;max-width:720px">keywords,url,label
Samsung Galaxy A55 | Galaxy A55,https://s.shopee.co.id/AbCdE123,Official store
Xiaomi Redmi Note 14 Pro,https://s.shopee.co.id/FgHiJ456,
TWS Soundcore P40i | Soundcore P40i,https://s.shopee.co.id/KlMnO789,</pre>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'sal_import' ); ?>
			<input type="hidden" name="action" value="sal_import">
			<p><input type="file" name="csv" accept=".csv,text/csv" required></p>
			<p>
				<label><input type="radio" name="mode" value="merge" checked> Gabungkan (produk dengan kata kunci pertama yang sama akan diperbarui)</label><br>
				<label><input type="radio" name="mode" value="replace"> Ganti semua daftar yang ada</label>
			</p>
			<?php submit_button( 'Import CSV', 'primary', 'submit', false ); ?>
		</form>

		<hr>
		<h2>Export</h2>
		<p><a class="button" href="<?php echo esc_url( $export ); ?>">Download CSV</a></p>
		<?php
	}

	private static function render_settings() {
		$s   = self::settings();
		$pts = get_post_types( array( 'public' => true ), 'objects' );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'sal_save_settings' ); ?>
			<input type="hidden" name="action" value="sal_save_settings">
			<table class="form-table" role="presentation">
				<tr>
					<th>Maks. link per produk</th>
					<td><input type="number" min="1" max="20" name="max_per_rule" value="<?php echo esc_attr( $s['max_per_rule'] ); ?>" class="small-text">
						<p class="description">Berapa kali produk yang sama ditautkan dalam satu artikel. Disarankan 1.</p></td>
				</tr>
				<tr>
					<th>Maks. link per artikel</th>
					<td><input type="number" min="1" max="200" name="max_total" value="<?php echo esc_attr( $s['max_total'] ); ?>" class="small-text"></td>
				</tr>
				<tr>
					<th>Tipe konten</th>
					<td>
						<?php foreach ( $pts as $pt ) : if ( 'attachment' === $pt->name ) { continue; } ?>
							<label style="margin-right:12px"><input type="checkbox" name="post_types[]" value="<?php echo esc_attr( $pt->name ); ?>" <?php checked( in_array( $pt->name, (array) $s['post_types'], true ) ); ?>> <?php echo esc_html( $pt->labels->singular_name ); ?></label>
						<?php endforeach; ?>
					</td>
				</tr>
				<tr>
					<th>Pencocokan</th>
					<td><label><input type="checkbox" name="case_sensitive" value="1" <?php checked( $s['case_sensitive'] ); ?>> Bedakan huruf besar/kecil</label></td>
				</tr>
				<tr>
					<th>Buka di tab baru</th>
					<td><label><input type="checkbox" name="new_tab" value="1" <?php checked( $s['new_tab'] ); ?>> Ya</label></td>
				</tr>
				<tr>
					<th>Atribut rel</th>
					<td><input type="text" name="rel" value="<?php echo esc_attr( $s['rel'] ); ?>" class="regular-text">
						<p class="description">Google menganjurkan <code>sponsored</code> atau <code>nofollow</code> untuk link affiliate.</p></td>
				</tr>
				<tr>
					<th>Class CSS</th>
					<td><input type="text" name="css_class" value="<?php echo esc_attr( $s['css_class'] ); ?>" class="regular-text"></td>
				</tr>
				<tr>
					<th>Jangan tautkan di dalam tag</th>
					<td><input type="text" name="skip_tags" value="<?php echo esc_attr( $s['skip_tags'] ); ?>" class="large-text">
						<p class="description">Pisahkan dengan koma. Bisa juga bungkus teks dengan <code>&lt;span class="no-shopee-link"&gt;…&lt;/span&gt;</code> agar tidak ditautkan.</p></td>
				</tr>
				<tr>
					<th>Teks disclosure</th>
					<td><textarea name="disclosure" rows="2" class="large-text" placeholder="Artikel ini mengandung link affiliate. Kami bisa mendapat komisi tanpa biaya tambahan untuk kamu."><?php echo esc_textarea( $s['disclosure'] ); ?></textarea>
						<p class="description">Hanya ditampilkan jika artikel benar-benar berisi link Shopee. Kosongkan untuk mematikan.</p>
						<label><input type="radio" name="disclosure_pos" value="top" <?php checked( 'top', $s['disclosure_pos'] ); ?>> Atas</label>
						<label style="margin-left:12px"><input type="radio" name="disclosure_pos" value="bottom" <?php checked( 'bottom', $s['disclosure_pos'] ); ?>> Bawah</label>
					</td>
				</tr>
			</table>
			<?php submit_button( 'Simpan pengaturan' ); ?>
		</form>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Meta box per artikel                                               */
	/* ------------------------------------------------------------------ */

	public static function add_meta_box() {
		foreach ( (array) self::settings()['post_types'] as $pt ) {
			add_meta_box( 'sal_box', 'Shopee Auto Linker', array( __CLASS__, 'render_meta_box' ), $pt, 'side', 'low' );
		}
	}

	public static function render_meta_box( $post ) {
		wp_nonce_field( 'sal_meta', 'sal_meta_nonce' );
		?>
		<label><input type="checkbox" name="sal_disable" value="1" <?php checked( (bool) get_post_meta( $post->ID, self::META_DISABLE, true ) ); ?>> Matikan auto link di artikel ini</label><br>
		<label><input type="checkbox" name="sal_no_cards" value="1" <?php checked( (bool) get_post_meta( $post->ID, '_sal_no_cards', true ) ); ?>> Sembunyikan kartu produk</label>
		<?php
	}

	public static function save_meta_box( $post_id ) {
		if ( ! isset( $_POST['sal_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sal_meta_nonce'] ) ), 'sal_meta' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! empty( $_POST['sal_disable'] ) ) {
			update_post_meta( $post_id, self::META_DISABLE, 1 );
		} else {
			delete_post_meta( $post_id, self::META_DISABLE );
		}
		if ( ! empty( $_POST['sal_no_cards'] ) ) {
			update_post_meta( $post_id, '_sal_no_cards', 1 );
		} else {
			delete_post_meta( $post_id, '_sal_no_cards' );
		}
	}
}

SAL_Plugin::init();
require_once __DIR__ . '/includes/class-sal-niche.php';
require_once __DIR__ . '/includes/class-sal-ai.php';
require_once __DIR__ . '/includes/class-sal-quick.php';
require_once __DIR__ . '/includes/class-sal-tracking.php';
require_once __DIR__ . '/includes/class-sal-details.php';
require_once __DIR__ . '/includes/class-sal-suggest.php';
require_once __DIR__ . '/includes/class-sal-updater.php';
require_once __DIR__ . '/includes/class-sal-ext.php';
require_once __DIR__ . '/includes/class-sal-cards.php';
require_once __DIR__ . '/includes/class-sal-mcp.php';
require_once __DIR__ . '/includes/class-sal-debug.php';
SAL_Updater::init( __FILE__ );
register_uninstall_hook( __FILE__, array( 'SAL_Plugin', 'uninstall' ) );
