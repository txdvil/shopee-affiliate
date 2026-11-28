<?php
/**
 * Widget Dashboard "Tambah Link Cepat" + pintasan di admin bar.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SAL_Quick {

	public static function init() {
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'register_widget' ) );
		add_action( 'wp_ajax_sal_quick_add', array( __CLASS__, 'ajax_add' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 90 );
	}

	public static function register_widget() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_add_dashboard_widget( 'sal_quick_widget', 'Shopee Linker – Tambah Link Cepat', array( __CLASS__, 'render' ) );

		// Taruh widget di posisi paling atas kolom pertama.
		global $wp_meta_boxes;
		if ( isset( $wp_meta_boxes['dashboard']['normal']['core']['sal_quick_widget'] ) ) {
			$w = $wp_meta_boxes['dashboard']['normal']['core']['sal_quick_widget'];
			unset( $wp_meta_boxes['dashboard']['normal']['core']['sal_quick_widget'] );
			$wp_meta_boxes['dashboard']['normal']['core'] = array_merge( array( 'sal_quick_widget' => $w ), $wp_meta_boxes['dashboard']['normal']['core'] );
		}
	}

	public static function admin_bar( $bar ) {
		if ( ! current_user_can( 'manage_options' ) || ! is_admin_bar_showing() ) {
			return;
		}
		$bar->add_node( array(
			'id'    => 'sal-quick',
			'title' => '<span class="ab-icon dashicons dashicons-cart" style="top:2px"></span><span class="ab-label">+ Link Shopee</span>',
			'href'  => admin_url( 'index.php#sal_quick_widget' ),
			'meta'  => array( 'title' => 'Tambah link affiliate Shopee' ),
		) );
	}

	/**
	 * Ubah teks tempelan menjadi daftar produk.
	 * Format per baris (URL boleh di mana saja dalam baris):
	 *   Realme 16 https://s.shopee.co.id/4LFXBc0reT
	 *   Galaxy A55 | Samsung A55 ; https://s.shopee.co.id/xxx ; catatan
	 *   keywords,url,label   (format CSV juga diterima)
	 */
	public static function parse_lines( $text ) {
		$items = array();
		foreach ( preg_split( '/\R/u', (string) $text ) as $line ) {
			$line = trim( $line, " \t\\" );
			if ( '' === $line ) {
				continue;
			}
			// Lewati baris judul CSV.
			if ( preg_match( '/^(keywords?|kata kunci|nama produk|produk|nama)\s*[,;]/i', $line ) ) {
				continue;
			}
			if ( ! preg_match( '~https?://[^\s,;"\']+~i', $line, $m, PREG_OFFSET_CAPTURE ) ) {
				$items[] = array( 'keywords' => $line, 'url' => '', 'label' => '' );
				continue;
			}
			$url    = rtrim( $m[0][0], '.)' );
			$before = trim( substr( $line, 0, $m[0][1] ), " \t-–:;,\"'" );
			$after  = trim( substr( $line, $m[0][1] + strlen( $m[0][0] ) ), " \t-–:;,\"'" );
			// Kalau nama ada di belakang URL (misal "https://... Realme 16").
			if ( '' === $before && '' !== $after ) {
				$before = $after;
				$after  = '';
			}
			$items[] = array( 'keywords' => $before, 'url' => $url, 'label' => $after );
		}
		return $items;
	}

	public static function is_shopee_url( $url ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return (bool) preg_match( '/(^|\.)(shopee\.co\.id|shope\.ee|shp\.ee)$/', $host );
	}

	public static function ajax_add() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'sal_quick', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => 'Sesi tidak valid. Muat ulang halaman.' ), 403 );
		}

		$mode = isset( $_POST['mode'] ) && 'bulk' === $_POST['mode'] ? 'bulk' : 'single';
		if ( 'bulk' === $mode ) {
			$items = self::parse_lines( isset( $_POST['bulk'] ) ? wp_unslash( $_POST['bulk'] ) : '' ); // phpcs:ignore
		} else {
			$items = array( array(
				'keywords' => isset( $_POST['keywords'] ) ? wp_unslash( $_POST['keywords'] ) : '', // phpcs:ignore
				'url'      => isset( $_POST['url'] ) ? wp_unslash( $_POST['url'] ) : '', // phpcs:ignore
				'label'    => isset( $_POST['label'] ) ? wp_unslash( $_POST['label'] ) : '', // phpcs:ignore
			) );
		}

		if ( ! $items ) {
			wp_send_json_error( array( 'message' => 'Tidak ada data yang bisa dibaca.' ) );
		}

		$res = SAL_Plugin::upsert_rules( $items );

		$warn = array();
		foreach ( $res['results'] as $r ) {
			if ( 'skipped' !== $r['status'] && ! self::is_shopee_url( $r['url'] ) ) {
				$warn[] = $r['name'];
			}
		}

		wp_send_json_success( array(
			'added'   => $res['added'],
			'updated' => $res['updated'],
			'skipped' => $res['skipped'],
			'results' => $res['results'],
			'warn'    => $warn,
			'total'   => count( SAL_Plugin::rules() ),
			'recent'  => self::recent_html(),
		) );
	}

	private static function recent_html() {
		$rules = array_slice( array_reverse( SAL_Plugin::rules() ), 0, 5 );
		if ( ! $rules ) {
			return '<p class="sal-q-muted">Belum ada produk.</p>';
		}
		$h = '<ul class="sal-q-recent">';
		foreach ( $rules as $r ) {
			$kws = SAL_Plugin::split_keywords( $r['keywords'] );
			$h  .= '<li><strong>' . esc_html( $kws ? $kws[0] : $r['keywords'] ) . '</strong> <a href="' . esc_url( $r['url'] ) . '" target="_blank" rel="noopener">' . esc_html( preg_replace( '~^https?://~', '', $r['url'] ) ) . '</a></li>';
		}
		return $h . '</ul>';
	}

	public static function render() {
		$list_url = admin_url( 'admin.php?page=' . SAL_Plugin::SLUG );
		$gen_url  = admin_url( 'admin.php?page=shopee-auto-linker-ai' );
		?>
		<style>
			#sal_quick_widget .sal-q-tabs{display:flex;gap:4px;margin:-4px 0 12px;border-bottom:1px solid #dcdcde}
			#sal_quick_widget .sal-q-tabs button{background:none;border:0;border-bottom:2px solid transparent;padding:6px 10px;cursor:pointer;color:#50575e;font-weight:600}
			#sal_quick_widget .sal-q-tabs button.on{border-color:#2271b1;color:#2271b1}
			#sal_quick_widget label{display:block;font-weight:600;margin:8px 0 3px}
			#sal_quick_widget input[type=text],#sal_quick_widget input[type=url],#sal_quick_widget textarea{width:100%}
			#sal_quick_widget .sal-q-muted{color:#757575;font-size:12px;margin:3px 0 0}
			#sal_quick_widget .sal-q-row{display:flex;gap:8px;align-items:center;margin-top:12px;flex-wrap:wrap}
			#sal_quick_widget .sal-q-msg{font-size:13px}
			#sal_quick_widget .sal-q-msg .ok{color:#008a20}#sal_quick_widget .sal-q-msg .err{color:#b32d2e}#sal_quick_widget .sal-q-msg .warn{color:#996800}
			#sal_quick_widget .sal-q-recent{margin:6px 0 0;padding:0}
			#sal_quick_widget .sal-q-recent li{display:flex;justify-content:space-between;gap:8px;border-bottom:1px solid #f0f0f1;padding:4px 0;margin:0}
			#sal_quick_widget .sal-q-recent a{color:#757575;font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:45%}
			#sal_quick_widget hr{margin:14px 0 8px}
		</style>

		<div class="sal-q-tabs">
			<button type="button" class="on" data-tab="single">Satu produk</button>
			<button type="button" data-tab="bulk">Tempel banyak</button>
		</div>

		<form id="sal-q-single" data-mode="single">
			<label for="sal-q-url">Link affiliate Shopee</label>
			<input type="url" id="sal-q-url" name="url" placeholder="https://s.shopee.co.id/xxxxxxx" required>
			<label for="sal-q-kw">Nama produk</label>
			<input type="text" id="sal-q-kw" name="keywords" placeholder="Xiaomi 17T | Xiaomi 17 T" required>
			<p class="sal-q-muted">Pisahkan variasi nama dengan <code>|</code>. Kalau nama pertama sudah ada di daftar, link-nya akan diperbarui.</p>
			<label for="sal-q-label">Catatan <span style="font-weight:400">(opsional)</span></label>
			<input type="text" id="sal-q-label" name="label" placeholder="Official store, 12/512GB">
			<div class="sal-q-row">
				<button class="button button-primary">Simpan link</button>
				<span class="sal-q-msg"></span>
			</div>
		</form>

		<form id="sal-q-bulk" data-mode="bulk" style="display:none">
			<label for="sal-q-text">Satu produk per baris</label>
			<textarea id="sal-q-text" name="bulk" rows="7" placeholder="Realme 16 https://s.shopee.co.id/4LFXBc0reT&#10;POCO X8 Pro Max | POCO X8 Pro https://s.shopee.co.id/6fdTNV3V7Z&#10;Xiaomi 17T https://s.shopee.co.id/5VSntion3k Official store"></textarea>
			<p class="sal-q-muted">Format: <code>nama produk</code> lalu <code>link</code>. Teks setelah link disimpan sebagai catatan. Bisa langsung tempel dari catatan HP atau Excel.</p>
			<div class="sal-q-row">
				<button class="button button-primary">Simpan semua</button>
				<span class="sal-q-msg"></span>
			</div>
		</form>

		<hr>
		<p style="margin:0"><strong>Terakhir ditambahkan</strong> · <span id="sal-q-total"><?php echo (int) count( SAL_Plugin::rules() ); ?></span> produk ·
			<?php if ( class_exists( 'SAL_Tracking' ) ) : ?><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . SAL_Tracking::SLUG ) ); ?>"><?php echo number_format_i18n( SAL_Tracking::total( 7 ) ); ?> klik 7 hari</a> ·<?php endif; ?>
			<a href="<?php echo esc_url( $list_url ); ?>">Kelola</a> ·
			<a href="<?php echo esc_url( $gen_url ); ?>">Generate artikel</a></p>
		<div id="sal-q-recent"><?php echo self::recent_html(); // phpcs:ignore ?></div>

		<script>
		(function(){
			const W = document.getElementById('sal_quick_widget');
			const AJAX = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
			const NONCE = <?php echo wp_json_encode( wp_create_nonce( 'sal_quick' ) ); ?>;
			const esc = t => String(t||'').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

			W.querySelectorAll('.sal-q-tabs button').forEach(b => b.addEventListener('click', () => {
				W.querySelectorAll('.sal-q-tabs button').forEach(x => x.classList.toggle('on', x === b));
				W.querySelector('#sal-q-single').style.display = b.dataset.tab === 'single' ? '' : 'none';
				W.querySelector('#sal-q-bulk').style.display = b.dataset.tab === 'bulk' ? '' : 'none';
			}));

			// Tempel teks "Nama https://..." ke kolom link -> otomatis dipisah.
			const url = W.querySelector('#sal-q-url'), kw = W.querySelector('#sal-q-kw');
			url.addEventListener('paste', e => {
				const t = (e.clipboardData || window.clipboardData).getData('text');
				const m = t.match(/https?:\/\/\S+/i);
				if (m && t.trim() !== m[0]) {
					e.preventDefault();
					url.value = m[0];
					const rest = t.replace(m[0], '').trim();
					if (rest && !kw.value) kw.value = rest;
				}
			});

			W.querySelectorAll('form').forEach(f => f.addEventListener('submit', async e => {
				e.preventDefault();
				const msg = f.querySelector('.sal-q-msg'), btn = f.querySelector('button');
				const fd = new FormData(f);
				fd.append('action', 'sal_quick_add'); fd.append('nonce', NONCE); fd.append('mode', f.dataset.mode);
				btn.disabled = true; msg.innerHTML = 'Menyimpan…';
				try {
					const r = await fetch(AJAX, {method:'POST', body:fd, credentials:'same-origin'});
					const j = await r.json();
					if (!j.success) throw new Error((j.data && j.data.message) || 'Gagal menyimpan.');
					const d = j.data, parts = [];
					if (d.added) parts.push(d.added + ' ditambah');
					if (d.updated) parts.push(d.updated + ' diperbarui');
					let h = parts.length ? '<span class="ok">✔ ' + parts.join(', ') + '</span>' : '';
					if (d.skipped) {
						const bad = d.results.filter(x => x.status === 'skipped').map(x => esc(x.name || '(baris kosong)')).slice(0,5).join(', ');
						h += ' <span class="err">· ' + d.skipped + ' dilewati (nama/link kosong): ' + bad + '</span>';
					}
					if (d.warn.length) h += ' <span class="warn">· Bukan link Shopee: ' + d.warn.map(esc).join(', ') + '</span>';
					msg.innerHTML = h || '<span class="err">Tidak ada yang disimpan.</span>';
					W.querySelector('#sal-q-recent').innerHTML = d.recent;
					W.querySelector('#sal-q-total').textContent = d.total;
					if (d.added || d.updated) { f.reset(); (f.querySelector('input,textarea')).focus(); }
				} catch(err) { msg.innerHTML = '<span class="err">' + esc(err.message) + '</span>'; }
				btn.disabled = false;
			}));

			if (location.hash === '#sal_quick_widget') { W.scrollIntoView({block:'start'}); setTimeout(() => url.focus(), 300); }
		})();
		</script>
		<?php
	}
}

SAL_Quick::init();
