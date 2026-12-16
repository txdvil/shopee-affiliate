<?php
/**
 * Generator artikel dengan AI untuk Shopee Auto Affiliate Linker.
 *
 * Alur: pilih produk + jenis artikel -> AI membuat ide judul -> pilih ide ->
 * AI menulis artikel -> disimpan sebagai DRAFT WordPress untuk diedit.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SAL_AI {

	const OPT     = 'sal_ai_settings';
	const SLUG    = 'shopee-auto-linker-ai';
	const VERSION_ANTHROPIC = '2026-10-21';

	/** Jenis artikel aktif (kode => nama), sesuai profil website. */
	public static function types() {
		$out = array();
		foreach ( SAL_Niche::types() as $code => $t ) {
			$out[ $code ] = $t[0];
		}
		return $out;
	}

	private static function first_type() {
		$t = array_keys( self::types() );
		return $t ? $t[0] : 'review';
	}

	public static function init() {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_sal_ai_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'wp_ajax_sal_ai_ideas', array( __CLASS__, 'ajax_ideas' ) );
		add_action( 'wp_ajax_sal_ai_article', array( __CLASS__, 'ajax_article' ) );
		add_action( 'wp_ajax_sal_ai_research', array( __CLASS__, 'ajax_research' ) );
		add_action( 'add_meta_boxes_post', array( __CLASS__, 'research_box' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Pengaturan                                                         */
	/* ------------------------------------------------------------------ */

	public static function defaults() {
		return array(
			'provider'      => 'anthropic',
			'api_key'       => '',
			'model'         => '',
			'base_url'      => 'https://api.openai.com/v1',
			'claude_base'   => '', // kosong = API resmi Anthropic; atau router kompatibel, mis. https://router.classai.id
			'site_name'     => get_bloginfo( 'name' ),
			'style'         => '',
			'niche'         => '',
			'about'         => '',
			'types_custom'  => '',
			'words'         => 1200,
			'product_box'   => 0,
			'default_cat'   => 0,
		);
	}

	public static function default_model( $provider ) {
		$m = array(
			'anthropic' => 'claude-sonnet-5-5',
			'openai'    => 'gpt-5-mini',
			'gemini'    => 'gemini-2.5-flash',
		);
		return isset( $m[ $provider ] ) ? $m[ $provider ] : '';
	}

	public static function nearest_words( $w ) {
		$opts = array( 600, 800, 1000, 1200, 1500, 2000, 2500, 3000 );
		$best = 1200;
		foreach ( $opts as $o ) {
			if ( abs( $o - $w ) < abs( $best - $w ) ) {
				$best = $o;
			}
		}
		return $best;
	}

	public static function settings() {
		$s = get_option( self::OPT, array() );
		$s = wp_parse_args( is_array( $s ) ? $s : array(), self::defaults() );
		if ( '' === $s['model'] ) {
			$s['model'] = self::default_model( $s['provider'] );
		}
		$s['niche'] = SAL_Niche::current_key();
		if ( '' === trim( (string) $s['style'] ) ) {
			$s['style'] = SAL_Niche::preset( $s['niche'] )['style'];
		}
		return $s;
	}

	public static function save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Tidak diizinkan.' );
		}
		check_admin_referer( 'sal_ai_save_settings' );
		$in  = wp_unslash( $_POST );
		$old = self::settings();

		$provider = isset( $in['provider'] ) && in_array( $in['provider'], array( 'anthropic', 'openai', 'gemini' ), true ) ? $in['provider'] : 'anthropic';
		$key      = isset( $in['api_key'] ) ? trim( sanitize_text_field( $in['api_key'] ) ) : '';
		// Kolom kunci dikosongkan di form = pertahankan kunci lama.
		if ( '' === $key || preg_match( '/^\*+$/', $key ) ) {
			$key = $old['api_key'];
		}
		if ( ! empty( $in['clear_key'] ) ) {
			$key = '';
		}

		$s = array(
			'provider'    => $provider,
			'api_key'     => $key,
			'model'       => isset( $in['model'] ) ? sanitize_text_field( $in['model'] ) : '',
			'base_url'    => isset( $in['base_url'] ) ? esc_url_raw( untrailingslashit( trim( $in['base_url'] ) ) ) : 'https://api.openai.com/v1',
			'claude_base' => isset( $in['claude_base'] ) ? self::clean_claude_base( $in['claude_base'] ) : $old['claude_base'],
			'site_name'   => isset( $in['site_name'] ) ? sanitize_text_field( $in['site_name'] ) : '',
			'style'       => isset( $in['style'] ) ? sanitize_textarea_field( $in['style'] ) : '',

			'words'       => isset( $in['words'] ) ? max( 400, min( 4000, (int) $in['words'] ) ) : 1200,
			'product_box' => empty( $in['product_box'] ) ? 0 : 1,
			'default_cat' => isset( $in['default_cat'] ) ? (int) $in['default_cat'] : 0,
			'niche'       => isset( $in['niche'] ) && isset( SAL_Niche::presets()[ $in['niche'] ] ) ? $in['niche'] : 'umum',
			'about'       => isset( $in['about'] ) ? sanitize_textarea_field( $in['about'] ) : '',
			'types_custom'=> isset( $in['types_custom'] ) ? sanitize_textarea_field( $in['types_custom'] ) : '',
		);
		update_option( self::OPT, $s, false );
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'settings', 'saved' => 1 ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Halaman admin                                                      */
	/* ------------------------------------------------------------------ */

	public static function menu() {
		add_submenu_page(
			SAL_Plugin::SLUG,
			'Generate Artikel AI',
			'Generate Artikel',
			'edit_posts',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	public static function render() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'generate';
		if ( 'settings' === $tab && ! current_user_can( 'manage_options' ) ) {
			$tab = 'generate';
		}
		$base = admin_url( 'admin.php?page=' . self::SLUG );
		?>
		<div class="wrap">
			<h1>Generate Artikel dengan AI</h1>
			<nav class="nav-tab-wrapper">
				<a href="<?php echo esc_url( $base ); ?>" class="nav-tab <?php echo 'generate' === $tab ? 'nav-tab-active' : ''; ?>">Generate</a>
				<?php if ( current_user_can( 'manage_options' ) ) : ?>
					<a href="<?php echo esc_url( $base . '&tab=settings' ); ?>" class="nav-tab <?php echo 'settings' === $tab ? 'nav-tab-active' : ''; ?>">Pengaturan AI</a>
				<?php endif; ?>
			</nav>
			<?php
			if ( 'settings' === $tab ) {
				self::render_settings();
			} else {
				self::render_generate();
			}
			?>
		</div>
		<?php
	}

	private static function render_settings() {
		$s = self::settings();
		if ( ! empty( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>Pengaturan AI disimpan.</p></div>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'sal_ai_save_settings' ); ?>
			<input type="hidden" name="action" value="sal_ai_save_settings">
			<h2>Tentang website ini</h2>
			<p class="description">Menentukan cara AI menulis, jenis artikel yang tersedia, sumber riset, dan cara Saran Produk mendeteksi produk. Atur terpisah di setiap website.</p>
			<table class="form-table" role="presentation">
				<tr>
					<th><label for="sal-niche">Jenis website</label></th>
					<td>
						<select name="niche" id="sal-niche">
							<?php foreach ( SAL_Niche::presets() as $k => $p ) : ?>
								<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $s['niche'], $k ); ?>><?php echo esc_html( $p['label'] ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th><label for="sal-about">Deskripsi website</label></th>
					<td>
						<textarea name="about" id="sal-about" rows="2" class="large-text" placeholder="<?php echo esc_attr( SAL_Niche::preset( $s['niche'] )['about'] ); ?>"><?php echo esc_textarea( isset( $s['about'] ) ? $s['about'] : '' ); ?></textarea>
						<p class="description">Kosongkan untuk memakai deskripsi bawaan jenis website (terlihat samar di kolom). Contoh: "website berbahasa Indonesia tentang Jepang, fokus wisata hemat dan oleh-oleh".</p>
					</td>
				</tr>
				<tr>
					<th><label for="sal-types">Jenis artikel</label></th>
					<td>
						<textarea name="types_custom" id="sal-types" rows="5" class="large-text code" placeholder="Kosong = memakai jenis artikel bawaan"><?php echo esc_textarea( isset( $s['types_custom'] ) ? $s['types_custom'] : '' ); ?></textarea>
						<p class="description">Satu jenis per baris: <code>kode | Nama jenis | struktur artikel</code>. Kosongkan untuk memakai bawaan. <a href="#" id="sal-types-fill">Isi dari bawaan untuk diedit</a></p>
					</td>
				</tr>
			</table>
			<h2>AI</h2>
			<table class="form-table" role="presentation">
				<tr>
					<th>Penyedia AI</th>
					<td>
						<select name="provider" id="sal-provider">
							<option value="anthropic" <?php selected( $s['provider'], 'anthropic' ); ?>>Anthropic (Claude)</option>
							<option value="openai" <?php selected( $s['provider'], 'openai' ); ?>>OpenAI / API kompatibel OpenAI</option>
							<option value="gemini" <?php selected( $s['provider'], 'gemini' ); ?>>Google Gemini</option>
						</select>
					</td>
				</tr>
				<tr>
					<th>API key</th>
					<td>
						<input type="password" name="api_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo $s['api_key'] ? 'Tersimpan — kosongkan untuk tetap memakai yang lama' : 'Tempel API key di sini'; ?>">
						<?php if ( $s['api_key'] ) : ?>
							<label style="margin-left:8px"><input type="checkbox" name="clear_key" value="1"> Hapus key</label>
						<?php endif; ?>
						<p class="description">Disimpan di database WordPress. Hanya admin yang bisa melihat halaman ini.</p>
					</td>
				</tr>
				<tr>
					<th>Model</th>
					<td>
						<input type="text" name="model" class="regular-text" value="<?php echo esc_attr( $s['model'] ); ?>">
						<p class="description">Contoh: <code>claude-sonnet-5-5</code> (Anthropic), <code>gpt-5-mini</code> (OpenAI), <code>gemini-2.5-flash</code> (Gemini). Kosongkan untuk default penyedia.</p>
					</td>
				</tr>
				<tr class="sal-openai-only">
					<th>Base URL (OpenAI)</th>
					<td>
						<input type="url" name="base_url" class="regular-text" value="<?php echo esc_attr( $s['base_url'] ); ?>">
						<p class="description">Biarkan default untuk OpenAI. Bisa diganti ke layanan kompatibel OpenAI seperti OpenRouter, DeepSeek, atau Classai Router (<code>https://router.classai.id/v1</code>).</p>
					</td>
				</tr>
				<tr class="sal-anthropic-only">
					<th>Base URL (Claude)</th>
					<td>
						<input type="url" name="claude_base" class="regular-text" value="<?php echo esc_attr( $s['claude_base'] ); ?>" placeholder="https://api.anthropic.com (kosong = resmi)">
						<p class="description">Kosongkan untuk API resmi Anthropic. Isi bila memakai router yang mendukung format Anthropic Messages (<code>/v1/messages</code>), mis. <code>https://router.classai.id</code>, sama seperti di GwiGwi Paraphraser. Pakai API key dan nama model dari router tersebut. Riset internet hanya tersedia lewat API resmi.</p>
					</td>
				</tr>
				<tr>
					<th>Nama website</th>
					<td><input type="text" name="site_name" class="regular-text" value="<?php echo esc_attr( $s['site_name'] ); ?>"></td>
				</tr>
				<tr>
					<th>Gaya penulisan</th>
					<td><textarea name="style" id="sal-style" rows="3" class="large-text" placeholder="<?php echo esc_attr( SAL_Niche::preset( $s['niche'] )['style'] ); ?>"><?php echo esc_textarea( $s['style'] === SAL_Niche::preset( $s['niche'] )['style'] ? '' : $s['style'] ); ?></textarea>
						<p class="description">Kosongkan untuk memakai gaya bawaan jenis website.</p></td>
				</tr>
				<tr>
					<th>Target panjang artikel</th>
					<td><input type="number" name="words" min="400" max="4000" step="100" value="<?php echo esc_attr( $s['words'] ); ?>" class="small-text"> kata</td>
				</tr>
				<tr>
					<th>Kategori default</th>
					<td><?php wp_dropdown_categories( array( 'name' => 'default_cat', 'selected' => $s['default_cat'], 'show_option_none' => '— Tidak ada —', 'option_none_value' => 0, 'hide_empty' => 0 ) ); ?></td>
				</tr>
				<tr>
					<th>Kotak rekomendasi produk</th>
					<td><label><input type="checkbox" name="product_box" value="1" <?php checked( $s['product_box'] ); ?>> Tambahkan daftar link produk di akhir artikel</label>
						<p class="description">Link di dalam teks tetap dibuat otomatis oleh auto-linker.</p></td>
				</tr>
			</table>
			<?php submit_button( 'Simpan pengaturan AI' ); ?>
		</form>
		<script>
		(function(){
			var P=<?php
				$js = array();
				foreach ( SAL_Niche::presets() as $k => $p ) {
					$js[ $k ] = array( 'about' => $p['about'], 'style' => $p['style'], 'types' => SAL_Niche::types_as_text( $k ) );
				}
				echo wp_json_encode( $js );
			?>;
			var n=document.getElementById('sal-niche'),a=document.getElementById('sal-about'),st=document.getElementById('sal-style'),t=document.getElementById('sal-types');
			n.addEventListener('change',function(){var x=P[n.value];a.placeholder=x.about;st.placeholder=x.style;});
			document.getElementById('sal-types-fill').addEventListener('click',function(e){e.preventDefault();t.value=P[n.value].types;});
		})();
		(function(){var p=document.getElementById('sal-provider');function t(){document.querySelectorAll('.sal-openai-only').forEach(function(r){r.style.display=p.value==='openai'?'':'none';});document.querySelectorAll('.sal-anthropic-only').forEach(function(r){r.style.display=p.value==='anthropic'?'':'none';});}p.addEventListener('change',t);t();})();
		</script>
		<?php
	}

	private static function render_generate() {
		$s     = self::settings();
		$rules = array_values( array_filter( SAL_Plugin::rules(), static function ( $r ) {
			return ! empty( $r['active'] );
		} ) );

		if ( ! $s['api_key'] ) {
			echo '<div class="notice notice-warning"><p>API key AI belum diisi. Buka tab <strong>Pengaturan AI</strong> dulu.</p></div>';
		}
		$raw = get_option( self::OPT, array() );
		if ( 'umum' === $s['niche'] && empty( $raw['about'] ) ) {
			echo '<div class="notice notice-info"><p>Jenis website belum diatur. Buka tab <strong>Pengaturan AI</strong> dan pilih jenis website (Gadget, Jepang, K-Pop, atau isi deskripsi sendiri) supaya tulisan AI sesuai niche situs ini.</p></div>';
		} else {
			echo '<p class="description" style="margin-top:8px">Profil website: <strong>' . esc_html( SAL_Niche::preset( $s['niche'] )['label'] ) . '</strong>. <a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=settings' ) ) . '">Ubah</a></p>';
		}
		if ( ! $rules ) {
			echo '<div class="notice notice-warning"><p>Belum ada produk aktif di Shopee Linker.</p></div>';
			return;
		}
		?>
		<style>
			.sal-grid{display:grid;grid-template-columns:minmax(280px,1fr) minmax(320px,1.4fr);gap:20px;margin-top:16px}
			.sal-card{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:16px}
			.sal-products{max-height:420px;overflow:auto;border:1px solid #eee;padding:6px;margin-top:6px}
			.sal-products label{display:block;padding:4px 2px;border-bottom:1px solid #f3f3f3}
			.sal-products small{color:#777;display:block;margin-left:22px}
			.sal-types label{display:inline-block;margin:0 14px 6px 0}
			.sal-idea{border:1px solid #e2e2e2;border-radius:6px;padding:10px 12px;margin-bottom:8px;display:flex;gap:10px}
			.sal-idea h4{margin:0 0 4px;font-size:14px}
			.sal-idea .meta{color:#666;font-size:12px}
			.sal-badge{display:inline-block;background:#f0f6fc;color:#2271b1;border-radius:10px;padding:1px 8px;font-size:11px;margin-right:6px}
			.sal-status{margin-top:10px}
			.sal-status .ok{color:#008a20}.sal-status .err{color:#b32d2e}
			@media(max-width:960px){.sal-grid{grid-template-columns:1fr}}
		</style>

		<div class="sal-grid">
			<div class="sal-card">
				<h2 style="margin-top:0">1. Pilih produk</h2>
				<input type="search" id="sal-filter" placeholder="Cari produk…" class="regular-text" style="width:100%">
				<p style="margin:6px 0"><a href="#" id="sal-all">Pilih semua yang tampil</a> · <a href="#" id="sal-none">Kosongkan</a> · <span id="sal-count">0</span> dipilih</p>
				<div class="sal-products" id="sal-products">
					<?php foreach ( $rules as $r ) :
						$kws = SAL_Plugin::split_keywords( $r['keywords'] );
						?>
						<label data-q="<?php echo esc_attr( mb_strtolower( $r['keywords'] . ' ' . $r['label'], 'UTF-8' ) ); ?>">
							<input type="checkbox" value="<?php echo esc_attr( $r['id'] ); ?>"> <strong><?php echo esc_html( $kws ? $kws[0] : $r['keywords'] ); ?></strong>
							<?php if ( class_exists( 'SAL_Details' ) && SAL_Details::has( $r['id'] ) ) : ?><span class="sal-badge" title="Ada deskripsi, spesifikasi, atau gambar dari listing">✔ data listing</span><?php endif; ?>
							<?php if ( $r['label'] ) : ?><small><?php echo esc_html( $r['label'] ); ?></small><?php endif; ?>
						</label>
					<?php endforeach; ?>
				</div>
			</div>

			<div class="sal-card">
				<h2 style="margin-top:0">2. Jenis artikel</h2>
				<div class="sal-types">
					<?php foreach ( self::types() as $k => $label ) : ?>
						<label><input type="checkbox" name="sal_type" value="<?php echo esc_attr( $k ); ?>" <?php checked( in_array( $k, (array) SAL_Niche::preset()['default_types'], true ) || ( count( self::types() ) <= 3 ) ); ?>> <?php echo esc_html( $label ); ?></label>
					<?php endforeach; ?>
				</div>
				<p>
					<label>Jumlah ide judul: <input type="number" id="sal-n" min="3" max="20" value="8" class="small-text"></label>
					<label style="margin-left:18px">Jumlah kata per artikel:
						<select id="sal-words">
							<?php foreach ( array( 600, 800, 1000, 1200, 1500, 2000, 2500, 3000 ) as $w ) : ?>
								<option value="<?php echo (int) $w; ?>" <?php selected( $w, self::nearest_words( (int) $s['words'] ) ); ?>>± <?php echo number_format_i18n( $w ); ?> kata</option>
							<?php endforeach; ?>
						</select>
					</label>
				</p>
				<p class="description" style="margin-top:-6px">Review atau perbandingan yang lengkap biasanya 1.200–2.000 kata. Berita dan tips cukup 600–1.000 kata. Artikel yang panjang butuh waktu lebih lama untuk dibuat.</p>
				<p>
					<label for="sal-notes"><strong>Catatan untuk AI</strong> (opsional)</label><br>
					<textarea id="sal-notes" rows="4" class="large-text" placeholder="Contoh: Saya sudah pakai Xiaomi 17T 2 minggu, baterai awet seharian, kamera malam bagus tapi HP agak hangat saat main game. Target pembaca: mahasiswa, budget 3–5 juta."></textarea>
					<span class="description">Pengalaman pemakaian asli, harga terbaru, atau sudut pandang yang ingin kamu tonjolkan. Hasilnya akan jauh lebih bagus dan jujur.</span>
				</p>
				<button class="button button-primary button-hero" id="sal-ideas-btn">Buat ide judul</button>
				<div class="sal-status" id="sal-ideas-status"></div>
			</div>
		</div>

		<div class="sal-card" id="sal-ideas-wrap" style="margin-top:20px;display:none">
			<h2 style="margin-top:0">3. Pilih ide yang mau ditulis</h2>
			<div id="sal-ideas"></div>
			<p>
				<label>Kategori: <?php wp_dropdown_categories( array( 'id' => 'sal-cat', 'name' => 'sal_cat', 'selected' => $s['default_cat'], 'show_option_none' => '— Tidak ada —', 'option_none_value' => 0, 'hide_empty' => 0 ) ); ?></label>
			</p>
			<p>
				<label><input type="checkbox" id="sal-research" <?php checked( self::search_supported( $s ) ); ?> <?php disabled( ! self::search_supported( $s ) ); ?>> <strong>Riset internet dulu</strong> sebelum menulis (cek spesifikasi, harga, review, dan pesaing)</label>
				<?php if ( ! self::search_supported( $s ) ) : ?><br><span class="description">Penyedia atau Base URL yang kamu pakai tidak mendukung riset internet (router seperti Classai tidak meneruskan pencarian web). Pakai API resmi Claude/OpenAI, atau Gemini.</span><?php endif; ?>
				<br><label><input type="checkbox" id="sal-thumb" checked> Pasang gambar utama listing sebagai <strong>featured image</strong></label>
			</p>
			<p class="description">Produk dengan tanda <span class="sal-badge">✔ data listing</span> sudah punya deskripsi, spesifikasi, dan gambar. Lengkapi produk lain lewat menu <a href="<?php echo esc_url( admin_url( 'admin.php?page=shopee-auto-linker-details' ) ); ?>">Detail Produk</a>.</p>
			<button class="button button-primary button-hero" id="sal-write-btn">Tulis artikel terpilih (draft)</button>
			<div class="sal-status" id="sal-write-status"></div>
		</div>

		<script>
		(function(){
			const AJAX = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
			const NONCE = <?php echo wp_json_encode( wp_create_nonce( 'sal_ai' ) ); ?>;
			const TYPES = <?php echo wp_json_encode( self::types() ); ?>;
			const $ = s => document.querySelector(s), $$ = s => Array.from(document.querySelectorAll(s));
			const esc = t => String(t||'').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
			let ideas = [];

			const boxes = () => $$('#sal-products input[type=checkbox]');
			const count = () => { $('#sal-count').textContent = boxes().filter(b=>b.checked).length; };
			boxes().forEach(b => b.addEventListener('change', count));
			$('#sal-filter').addEventListener('input', e => {
				const q = e.target.value.toLowerCase().trim();
				$$('#sal-products label').forEach(l => l.style.display = (!q || l.dataset.q.includes(q)) ? '' : 'none');
			});
			$('#sal-all').onclick = e => { e.preventDefault(); $$('#sal-products label').forEach(l => { if (l.style.display !== 'none') l.querySelector('input').checked = true; }); count(); };
			$('#sal-none').onclick = e => { e.preventDefault(); boxes().forEach(b => b.checked = false); count(); };

			async function post(action, data) {
				const fd = new FormData();
				fd.append('action', action); fd.append('nonce', NONCE);
				Object.entries(data).forEach(([k,v]) => fd.append(k, typeof v === 'string' ? v : JSON.stringify(v)));
				const r = await fetch(AJAX, {method:'POST', body:fd, credentials:'same-origin'});
				let j; try { j = await r.json(); } catch(e) { throw new Error('Server tidak merespons dengan benar (HTTP '+r.status+'). Mungkin waktu tunggu hosting habis.'); }
				if (!j.success) throw new Error((j.data && j.data.message) || 'Gagal.');
				return j.data;
			}

			$('#sal-ideas-btn').onclick = async () => {
				const products = boxes().filter(b=>b.checked).map(b=>b.value);
				const types = $$('input[name=sal_type]:checked').map(b=>b.value);
				const st = $('#sal-ideas-status');
				if (!products.length) { st.innerHTML = '<span class="err">Pilih minimal 1 produk.</span>'; return; }
				if (!types.length) { st.innerHTML = '<span class="err">Pilih minimal 1 jenis artikel.</span>'; return; }
				const btn = $('#sal-ideas-btn'); btn.disabled = true;
				st.innerHTML = '<span class="spinner is-active" style="float:none"></span> AI sedang menyiapkan ide judul…';
				try {
					const d = await post('sal_ai_ideas', {products, types, n: $('#sal-n').value, notes: $('#sal-notes').value});
					ideas = d.ideas;
					renderIdeas(d.products);
					st.innerHTML = '<span class="ok">'+ideas.length+' ide siap. Pilih di bawah.</span>';
				} catch(e) { st.innerHTML = '<span class="err">'+esc(e.message)+'</span>'; }
				btn.disabled = false;
			};

			function renderIdeas(pmap) {
				$('#sal-ideas-wrap').style.display = '';
				$('#sal-ideas').innerHTML = ideas.map((it,i) => {
					const prods = (it.product_ids||[]).map(id => pmap[id] ? esc(pmap[id]) : '').filter(Boolean).join(', ');
					return '<label class="sal-idea"><input type="checkbox" data-i="'+i+'"><div>'
						+ '<h4 contenteditable="true" data-i="'+i+'" title="Klik untuk mengedit judul">'+esc(it.title)+'</h4>'
						+ '<div class="meta"><span class="sal-badge">'+esc(TYPES[it.type]||it.type)+'</span>Keyword: <strong>'+esc(it.focus_keyword)+'</strong></div>'
						+ '<div class="meta">'+esc(it.angle)+'</div>'
						+ (prods ? '<div class="meta">Produk: '+prods+'</div>' : '')
						+ '</div></label>';
				}).join('');
				$$('#sal-ideas h4[contenteditable]').forEach(h => h.addEventListener('input', () => { ideas[h.dataset.i].title = h.textContent.trim(); }));
				$('#sal-ideas-wrap').scrollIntoView({behavior:'smooth'});
			}

			$('#sal-write-btn').onclick = async () => {
				const picked = $$('#sal-ideas input[type=checkbox]:checked').map(b => ideas[b.dataset.i]);
				const st = $('#sal-write-status');
				if (!picked.length) { st.innerHTML = '<span class="err">Pilih minimal 1 ide.</span>'; return; }
				const btn = $('#sal-write-btn'); btn.disabled = true;
				st.innerHTML = '';
				for (let i = 0; i < picked.length; i++) {
					const row = document.createElement('div');
					row.innerHTML = '<span class="spinner is-active" style="float:none"></span> ('+(i+1)+'/'+picked.length+') Menulis: '+esc(picked[i].title);
					st.appendChild(row);
					try {
						let research = '', sources = [];
						if ($('#sal-research') && $('#sal-research').checked) {
							row.innerHTML = '<span class="spinner is-active" style="float:none"></span> ('+(i+1)+'/'+picked.length+') Riset internet: '+esc(picked[i].title);
							const r = await post('sal_ai_research', {idea: picked[i], notes: $('#sal-notes').value});
							research = r.research; sources = r.sources || [];
							row.innerHTML = '<span class="spinner is-active" style="float:none"></span> ('+(i+1)+'/'+picked.length+') Menulis dari '+sources.length+' sumber: '+esc(picked[i].title);
						}
						const d = await post('sal_ai_article', {idea: picked[i], notes: $('#sal-notes').value, cat: $('#sal-cat').value, words: $('#sal-words').value, research: research, sources: sources, thumb: $('#sal-thumb').checked ? '1' : ''});
						let extra = '';
						if (d.thumb === 'ok') extra = ' · 🖼 featured image terpasang';
						else if (d.thumb) extra = ' · <span style="color:#996800">'+esc(d.thumb)+'</span>';
						if (research) extra += ' · 🔎 '+sources.length+' sumber';
						row.innerHTML = '<span class="ok">✔</span> '+esc(d.title)+' — <a href="'+esc(d.edit)+'" target="_blank">Edit draft</a> · <a href="'+esc(d.preview)+'" target="_blank">Preview</a>'+extra;
					} catch(e) {
						row.innerHTML = '<span class="err">✖ '+esc(picked[i].title)+': '+esc(e.message)+'</span>';
					}
				}
				btn.disabled = false;
			};
		})();
		</script>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* AJAX                                                               */
	/* ------------------------------------------------------------------ */

	private static function ajax_guard() {
		if ( ! current_user_can( 'edit_posts' ) || ! check_ajax_referer( 'sal_ai', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => 'Sesi tidak valid. Muat ulang halaman.' ), 403 );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}
	}

	private static function json_param( $key ) {
		if ( ! isset( $_POST[ $key ] ) ) {
			return null;
		}
		$v = json_decode( wp_unslash( $_POST[ $key ] ), true ); // phpcs:ignore
		return $v;
	}

	/** Data produk terpilih: id => [name, aliases, listing, url] */
	private static function products_by_ids( array $ids ) {
		$out = array();
		foreach ( SAL_Plugin::rules() as $r ) {
			if ( ! in_array( $r['id'], $ids, true ) || empty( $r['active'] ) ) {
				continue;
			}
			$kws              = SAL_Plugin::split_keywords( $r['keywords'] );
			$d               = class_exists( 'SAL_Details' ) ? SAL_Details::get( $r['id'] ) : array();
			$out[ $r['id'] ] = array(
				'name'    => $kws ? $kws[0] : $r['keywords'],
				'aliases' => array_slice( $kws, 1 ),
				'listing' => ! empty( $d['title'] ) ? $d['title'] : (string) $r['label'],
				'url'     => $r['url'],
				'price'   => isset( $d['price'] ) ? $d['price'] : '',
				'specs'   => isset( $d['specs'] ) ? $d['specs'] : '',
				'desc'    => isset( $d['description'] ) ? $d['description'] : '',
				'image'   => isset( $d['image'] ) ? $d['image'] : '',
			);
		}
		return $out;
	}

	private static function products_text( array $products, $full = false ) {
		$lines = array();
		foreach ( $products as $id => $p ) {
			$line = '- id: ' . $id . ' | nama: "' . $p['name'] . '"';
			if ( $p['aliases'] ) {
				$line .= ' | nama lain: ' . implode( ', ', $p['aliases'] );
			}
			if ( $p['listing'] ) {
				$line .= ' | judul listing Shopee: ' . $p['listing'];
			}
			if ( ! empty( $p['price'] ) ) {
				$line .= ' | harga di listing saat dicek: ' . $p['price'];
			}
			if ( $full ) {
				if ( ! empty( $p['specs'] ) ) {
					$line .= "\n  Spesifikasi dari listing:\n  " . str_replace( "\n", "\n  ", mb_substr( $p['specs'], 0, 2500 ) );
				}
				if ( ! empty( $p['desc'] ) ) {
					$line .= "\n  Deskripsi dari listing (ditulis penjual, bisa berlebihan):\n  " . str_replace( "\n", "\n  ", mb_substr( $p['desc'], 0, 3500 ) );
				}
			}
			$lines[] = $line;
		}
		return implode( "\n", $lines );
	}

	private static function base_rules( array $s ) {
		$extra = '';
		foreach ( (array) ( isset( SAL_Niche::preset()['extra_rules'] ) ? SAL_Niche::preset()['extra_rules'] : array() ) as $r ) {
			$extra .= '- ' . $r . "\n";
		}
		return "Kamu adalah editor konten senior untuk {$s['site_name']}, " . SAL_Niche::about() . ".\n"
			. "Gaya penulisan: {$s['style']}\n\n"
			. "Aturan kejujuran (wajib):\n"
			. "- Judul boleh menarik dan memancing rasa penasaran, tapi harus sesuai isi artikel. Jangan menjanjikan sesuatu yang tidak dibahas.\n"
			. "- Jangan mengarang harga, tanggal rilis, skor benchmark, atau hasil pengujian.\n"
			. "- Data spesifikasi hanya boleh diambil dari data listing Shopee, catatan riset (yang bersumber), atau catatan pengguna. Kalau butuh data lain, tulis penanda [CEK: data yang perlu dicek] supaya editor melengkapinya.\n"
			. "- Jangan menulis seolah sudah mencoba produk secara langsung, kecuali catatan pengguna menyebut pengalaman itu.\n"
			. $extra;
	}

	public static function ajax_ideas() {
		self::ajax_guard();
		$s = self::settings();

		$ids   = array_map( 'sanitize_key', (array) self::json_param( 'products' ) );
		$types = array_values( array_intersect( (array) self::json_param( 'types' ), array_keys( self::types() ) ) );
		$n     = isset( $_POST['n'] ) ? max( 3, min( 20, (int) $_POST['n'] ) ) : 8;
		$notes = isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '';

		$products = self::products_by_ids( $ids );
		if ( ! $products || ! $types ) {
			wp_send_json_error( array( 'message' => 'Pilih produk dan jenis artikel.' ) );
		}

		$type_labels = array();
		foreach ( $types as $t ) {
			$type_labels[] = $t . ' = ' . self::types()[ $t ];
		}

		$prompt = self::base_rules( $s )
			. "\nTUGAS: Buat {$n} ide artikel SEO yang berpotensi banyak dicari dan diklik pembaca Indonesia.\n\n"
			. "Produk yang tersedia (punya link affiliate):\n" . self::products_text( $products ) . "\n\n"
			. "Jenis artikel yang boleh dipakai (kode = nama):\n- " . implode( "\n- ", $type_labels ) . "\n\n"
			. ( $notes ? "Catatan pengguna:\n{$notes}\n\n" : '' )
			. "Ketentuan:\n"
			. "- Sebarkan ide ke jenis-jenis artikel di atas.\n"
			. "- Setiap ide harus membahas atau bisa dikaitkan secara wajar dengan minimal 1 produk di atas. Untuk tips, tutorial, dan evergreen, produk boleh hadir sebagai solusi atau rekomendasi di dalam pembahasan.\n"
			. "- Judul maksimal sekitar 70 karakter, mengandung focus keyword, dan memakai pola yang terbukti diklik (angka, pertanyaan, \"ternyata\", \"wajib tahu\", perbandingan, budget) tanpa menyesatkan.\n"
			. "- focus_keyword adalah frasa yang realistis diketik orang di Google.\n"
			. "- angle adalah 1 kalimat tentang sudut pandang atau janji artikel.\n\n"
			. "Balas HANYA dengan JSON valid, tanpa teks lain, dengan format:\n"
			. '{"ideas":[{"title":"...","type":"kode jenis","focus_keyword":"...","angle":"...","product_ids":["id produk"]}]}';

		$res = self::call_ai( $prompt, 3000, $s );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$data = self::parse_json( $res );
		if ( ! $data || empty( $data['ideas'] ) || ! is_array( $data['ideas'] ) ) {
			wp_send_json_error( array( 'message' => 'Jawaban AI tidak bisa dibaca. Coba lagi.' ) );
		}

		$ideas = array();
		foreach ( $data['ideas'] as $it ) {
			if ( empty( $it['title'] ) ) {
				continue;
			}
			$pids = array_values( array_intersect( array_map( 'strval', (array) ( isset( $it['product_ids'] ) ? $it['product_ids'] : array() ) ), array_keys( $products ) ) );
			$ideas[] = array(
				'title'         => sanitize_text_field( $it['title'] ),
				'type'          => isset( $it['type'] ) && isset( self::types()[ $it['type'] ] ) ? $it['type'] : $types[0],
				'focus_keyword' => sanitize_text_field( isset( $it['focus_keyword'] ) ? $it['focus_keyword'] : '' ),
				'angle'         => sanitize_text_field( isset( $it['angle'] ) ? $it['angle'] : '' ),
				'product_ids'   => $pids ? $pids : array_keys( $products ),
			);
		}

		$pmap = array();
		foreach ( $products as $id => $p ) {
			$pmap[ $id ] = $p['name'];
		}
		wp_send_json_success( array( 'ideas' => $ideas, 'products' => $pmap ) );
	}

	public static function ajax_research() {
		self::ajax_guard();
		$s = self::settings();

		$idea  = (array) self::json_param( 'idea' );
		$notes = isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '';
		$title = sanitize_text_field( isset( $idea['title'] ) ? $idea['title'] : '' );
		$type  = isset( $idea['type'] ) && isset( self::types()[ $idea['type'] ] ) ? $idea['type'] : self::first_type();
		$fk    = sanitize_text_field( isset( $idea['focus_keyword'] ) ? $idea['focus_keyword'] : '' );
		$ids   = array_map( 'sanitize_key', (array) ( isset( $idea['product_ids'] ) ? $idea['product_ids'] : array() ) );

		$products = self::products_by_ids( $ids );
		if ( ! $title || ! $products ) {
			wp_send_json_error( array( 'message' => 'Data ide tidak lengkap.' ) );
		}
		if ( ! self::search_supported( $s ) ) {
			wp_send_json_error( array( 'message' => 'Penyedia/Base URL ini tidak mendukung riset internet. Matikan opsi riset atau pakai Claude, OpenAI resmi, atau Gemini.' ) );
		}

		$niche  = SAL_Niche::preset();
		$checks = '';
		$i      = 1;
		foreach ( $niche['checks'] as $c ) {
			$checks .= $i++ . '. ' . $c . "\n";
		}
		$checks .= $i++ . ". Pertanyaan yang sering dicari orang tentang produk atau topik ini (untuk FAQ atau sub-judul).\n";
		$prompt = "Kamu adalah riset editor untuk {$s['site_name']}, " . SAL_Niche::about() . ". Lakukan riset di internet SEBELUM artikel ditulis.\n\n"
			. "Rencana artikel: {$title}\nJenis: " . self::types()[ $type ] . "\nFocus keyword: {$fk}\n\n"
			. "Produk dan data dari listing Shopee:\n" . self::products_text( $products, true ) . "\n\n"
			. ( $notes ? "Catatan pengguna:\n{$notes}\n\n" : '' )
			. "Yang perlu diriset (cari di sumber terpercaya: {$niche['research']}):\n"
			. $checks
			. $i . ". Fakta lain yang relevan dengan rencana artikel.\n\n"
			. "Tulis hasilnya sebagai CATATAN RISET dalam bahasa Indonesia, maksimal sekitar 700 kata, berupa poin-poin ringkas per bagian. "
			. "Setiap fakta penting sertakan nama sumbernya dalam kurung. Tandai info yang tidak pasti atau saling bertentangan dengan [TIDAK PASTI]. "
			. "Jangan menulis artikelnya, cukup catatan riset.";

		$res = self::call_ai( $prompt, 5000, $s, true );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( array(
			'research' => trim( wp_strip_all_tags( $res ) ),
			'sources'  => array_slice( self::$last_sources, 0, 20 ),
		) );
	}

	public static function research_box( $post ) {
		if ( ! get_post_meta( $post->ID, '_sal_research', true ) ) {
			return;
		}
		add_meta_box( 'sal_research', 'Catatan riset AI (untuk cek fakta)', array( __CLASS__, 'render_research_box' ), 'post', 'normal', 'low' );
	}

	public static function render_research_box( $post ) {
		$notes   = (string) get_post_meta( $post->ID, '_sal_research', true );
		$sources = (array) get_post_meta( $post->ID, '_sal_sources', true );
		echo '<p class="description">Catatan ini tidak tampil di artikel. Pakai untuk mengecek fakta dan tanda [CEK] atau [TIDAK PASTI] sebelum publish.</p>';
		echo '<div style="white-space:pre-wrap;max-height:360px;overflow:auto;background:#f6f7f7;padding:10px;border-radius:4px">' . esc_html( $notes ) . '</div>';
		if ( $sources ) {
			echo '<p><strong>Sumber:</strong></p><ol style="margin-top:0">';
			foreach ( $sources as $src ) {
				if ( empty( $src[0] ) ) {
					continue;
				}
				echo '<li><a href="' . esc_url( $src[0] ) . '" target="_blank" rel="noopener">' . esc_html( ! empty( $src[1] ) ? $src[1] : $src[0] ) . '</a></li>';
			}
			echo '</ol>';
		}
	}

	public static function ajax_article() {
		self::ajax_guard();
		$s = self::settings();

		$idea  = (array) self::json_param( 'idea' );
		$notes = isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '';
		$cat   = isset( $_POST['cat'] ) ? (int) $_POST['cat'] : 0;
		if ( isset( $_POST['words'] ) ) {
			$s['words'] = max( 400, min( 4000, (int) $_POST['words'] ) );
		}
		$research = isset( $_POST['research'] ) ? mb_substr( sanitize_textarea_field( wp_unslash( $_POST['research'] ) ), 0, 12000 ) : '';
		$sources  = array();
		foreach ( (array) self::json_param( 'sources' ) as $src ) {
			if ( is_array( $src ) && ! empty( $src[0] ) ) {
				$sources[] = array( esc_url_raw( $src[0] ), sanitize_text_field( isset( $src[1] ) ? $src[1] : '' ) );
			}
		}
		$want_thumb = ! empty( $_POST['thumb'] );

		$title = sanitize_text_field( isset( $idea['title'] ) ? $idea['title'] : '' );
		$type  = isset( $idea['type'] ) && isset( self::types()[ $idea['type'] ] ) ? $idea['type'] : self::first_type();
		$fk    = sanitize_text_field( isset( $idea['focus_keyword'] ) ? $idea['focus_keyword'] : '' );
		$angle = sanitize_text_field( isset( $idea['angle'] ) ? $idea['angle'] : '' );
		$ids   = array_map( 'sanitize_key', (array) ( isset( $idea['product_ids'] ) ? $idea['product_ids'] : array() ) );

		$products = self::products_by_ids( $ids );
		if ( ! $title || ! $products ) {
			wp_send_json_error( array( 'message' => 'Data ide tidak lengkap.' ) );
		}

		$names = array();
		foreach ( $products as $p ) {
			$names[] = '"' . $p['name'] . '"';
		}

		$all_types = SAL_Niche::types();
		$structure = isset( $all_types[ $type ][1] ) ? $all_types[ $type ][1] : 'Pembuka, isi dengan beberapa H2 yang jelas, kesimpulan.';

		$prompt = self::base_rules( $s )
			. "\nTUGAS: Tulis artikel lengkap yang siap diedit.\n\n"
			. "Judul: {$title}\nJenis: " . self::types()[ $type ] . "\nFocus keyword: {$fk}\nSudut pandang: {$angle}\n\n"
			. "Produk (punya link affiliate) beserta data listing Shopee:\n" . self::products_text( $products, true ) . "\n\n"
			. ( $research ? "CATATAN RISET INTERNET (fakta bersumber, pakai sebagai dasar; info bertanda [TIDAK PASTI] jangan ditulis sebagai fakta, beri penanda [CEK]):\n{$research}\n\n" : '' )
			. ( $notes ? "Catatan pengguna (boleh dipakai sebagai pengalaman asli):\n{$notes}\n\n" : '' )
			. "Struktur yang disarankan: {$structure}\n\n"
			. "Ketentuan SEO & format:\n"
			. "- Sekitar {$s['words']} kata.\n"
			. "- Focus keyword muncul di paragraf pertama, minimal di satu H2, dan di kesimpulan, tetap natural.\n"
			. '- PENTING: Tulis nama produk PERSIS seperti ini, minimal sekali di bagian awal pembahasan: ' . implode( ', ', $names ) . ". Nama ini dipakai sistem untuk memasang link otomatis.\n"
			. "- Jangan menulis URL atau link apa pun.\n"
			. "- Format konten: HTML sederhana, hanya tag <h2>, <h3>, <p>, <ul>, <ol>, <li>, <strong>, <em>, <table>, <thead>, <tbody>, <tr>, <th>, <td>. Jangan pakai <h1>, karena judul sudah terpisah.\n"
			. "- Tutup dengan ajakan yang wajar, misalnya mengecek harga terbaru, tanpa memaksa.\n\n"
			. "Balas HANYA dengan JSON valid, tanpa teks lain:\n"
			. '{"title":"judul final","slug":"slug-pendek-dengan-keyword","meta_description":"maks 155 karakter","focus_keyword":"...","tags":["..."],"content":"<p>...</p>"}';

		$res = self::call_ai( $prompt, (int) min( 32000, max( 6000, $s['words'] * 5 ) ), $s );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$a = self::parse_json( $res );
		if ( ! $a || empty( $a['content'] ) ) {
			wp_send_json_error( array( 'message' => 'Jawaban AI tidak lengkap atau terpotong. Coba lagi, atau kurangi target panjang artikel.' ) );
		}

		$content = wp_kses_post( $a['content'] );
		if ( $s['product_box'] ) {
			$content .= self::product_box( $products );
		}

		$final_title = sanitize_text_field( ! empty( $a['title'] ) ? $a['title'] : $title );
		$meta_desc   = sanitize_text_field( isset( $a['meta_description'] ) ? $a['meta_description'] : '' );
		$focus       = sanitize_text_field( ! empty( $a['focus_keyword'] ) ? $a['focus_keyword'] : $fk );

		$post_id = wp_insert_post( array(
			'post_title'   => $final_title,
			'post_name'    => sanitize_title( ! empty( $a['slug'] ) ? $a['slug'] : $final_title ),
			'post_content' => $content,
			'post_excerpt' => $meta_desc,
			'post_status'  => 'draft',
			'post_type'    => 'post',
			'post_author'  => get_current_user_id(),
			'post_category'=> $cat > 0 ? array( $cat ) : array(),
			'tags_input'   => array_map( 'sanitize_text_field', array_slice( (array) ( isset( $a['tags'] ) ? $a['tags'] : array() ), 0, 8 ) ),
		), true );

		if ( is_wp_error( $post_id ) ) {
			wp_send_json_error( array( 'message' => $post_id->get_error_message() ) );
		}

		// Meta SEO untuk Yoast / Rank Math jika terpasang.
		if ( defined( 'WPSEO_VERSION' ) ) {
			update_post_meta( $post_id, '_yoast_wpseo_metadesc', $meta_desc );
			update_post_meta( $post_id, '_yoast_wpseo_focuskw', $focus );
		}
		if ( class_exists( 'RankMath' ) ) {
			update_post_meta( $post_id, 'rank_math_description', $meta_desc );
			update_post_meta( $post_id, 'rank_math_focus_keyword', $focus );
		}
		update_post_meta( $post_id, '_sal_ai_generated', 1 );
		update_post_meta( $post_id, '_sal_ai_type', $type );
		if ( $research ) {
			update_post_meta( $post_id, '_sal_research', $research );
			update_post_meta( $post_id, '_sal_sources', $sources );
		}

		// Featured image dari gambar utama listing produk pertama yang punya gambar.
		$thumb_msg = '';
		if ( $want_thumb && class_exists( 'SAL_Details' ) ) {
			$img = '';
			$alt = '';
			foreach ( $ids as $pid ) {
				if ( ! empty( $products[ $pid ]['image'] ) ) {
					$img = $products[ $pid ]['image'];
					$alt = $products[ $pid ]['name'];
					break;
				}
			}
			if ( $img ) {
				$att = SAL_Details::sideload( $img, $post_id, $alt );
				if ( is_wp_error( $att ) ) {
					$thumb_msg = 'Gambar gagal diunduh: ' . $att->get_error_message();
				} else {
					set_post_thumbnail( $post_id, $att );
					$thumb_msg = 'ok';
				}
			} else {
				$thumb_msg = 'Tanpa featured image: produk belum punya data listing (menu Detail Produk).';
			}
		}

		wp_send_json_success( array(
			'id'      => $post_id,
			'title'   => $final_title,
			'edit'    => get_edit_post_link( $post_id, 'raw' ),
			'preview' => get_preview_post_link( $post_id ),
			'thumb'   => $thumb_msg,
		) );
	}

	private static function product_box( array $products ) {
		$ss   = SAL_Plugin::settings();
		$rel  = esc_attr( $ss['rel'] );
		$tgt  = ! empty( $ss['new_tab'] ) ? ' target="_blank"' : '';
		$html = '<h2>Cek Harga Produk</h2><ul class="sal-product-box">';
		foreach ( $products as $pid => $p ) {
			$html .= '<li><a href="' . esc_url( $p['url'] ) . '" rel="' . $rel . '"' . $tgt . ' data-sal="' . esc_attr( $pid ) . '">' . esc_html( $p['name'] ) . '</a>'
				. ( $p['listing'] ? ' – ' . esc_html( wp_trim_words( $p['listing'], 12, '…' ) ) : '' ) . '</li>';
		}
		return $html . '</ul>';
	}

	/* ------------------------------------------------------------------ */
	/* Pemanggilan AI                                                     */
	/* ------------------------------------------------------------------ */

	/** Sumber web dari pemanggilan terakhir dengan riset: [ [url, title], ... ] */
	public static $last_sources = array();

	/** Apakah penyedia/konfigurasi saat ini mendukung web search. */
	public static function search_supported( array $s ) {
		if ( 'openai' === $s['provider'] ) {
			return false !== strpos( (string) $s['base_url'], 'api.openai.com' ) || '' === (string) $s['base_url'];
		}
		if ( 'anthropic' === $s['provider'] ) {
			return '' === (string) ( $s['claude_base'] ?? '' ); // router (mis. Classai) belum tentu meneruskan web_search
		}
		return true;
	}

	/** Base URL router Claude: tanpa /v1 atau /v1/messages di ujung; alamat resmi Anthropic = kosong. */
	public static function clean_claude_base( $u ) {
		$u = trim( esc_url_raw( trim( (string) $u ), array( 'https' ) ) );
		$u = preg_replace( '#/(v1/messages|v1)?/*$#i', '', $u );
		return ( '' === $u || false !== stripos( $u, 'api.anthropic.com' ) ) ? '' : $u;
	}

	/** Alamat endpoint Messages: API resmi Anthropic atau router (mis. Classai). */
	public static function claude_endpoint( array $s ) {
		$b = (string) ( $s['claude_base'] ?? '' );
		return '' === $b ? 'https://api.anthropic.com/v1/messages' : $b . '/v1/messages';
	}

	private static function http( $url, array $headers, array $body ) {
		$resp = wp_remote_post( $url, array(
			'timeout' => 240,
			'headers' => array_merge( array( 'Content-Type' => 'application/json' ), $headers ),
			'body'    => wp_json_encode( $body ),
		) );
		if ( is_wp_error( $resp ) ) {
			return new WP_Error( 'sal_http', 'Gagal menghubungi AI: ' . $resp->get_error_message() );
		}
		$code = wp_remote_retrieve_response_code( $resp );
		$json = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( $code < 200 || $code >= 300 ) {
			$msg = '';
			if ( isset( $json['error']['message'] ) ) {
				$msg = $json['error']['message'];
			} elseif ( isset( $json['error'] ) && is_string( $json['error'] ) ) {
				$msg = $json['error'];
			}
			return new WP_Error( 'sal_api', 'AI menolak permintaan (HTTP ' . $code . ')' . ( $msg ? ': ' . $msg : '.' ) );
		}
		return is_array( $json ) ? $json : array();
	}

	private static function add_source( $url, $title = '' ) {
		$url = esc_url_raw( (string) $url );
		if ( ! $url ) {
			return;
		}
		foreach ( self::$last_sources as $src ) {
			if ( $src[0] === $url ) {
				return;
			}
		}
		self::$last_sources[] = array( $url, sanitize_text_field( (string) $title ) );
	}

	/**
	 * Panggil AI. Jika $search = true, AI boleh mencari di internet
	 * (Claude web_search, OpenAI Responses web_search, Gemini google_search).
	 *
	 * @return string|WP_Error
	 */
	public static function call_ai( $prompt, $max_tokens, array $s, $search = false ) {
		self::$last_sources = array();
		if ( empty( $s['api_key'] ) ) {
			return new WP_Error( 'sal_no_key', 'API key AI belum diisi di Pengaturan AI.' );
		}
		$model  = $s['model'] ? $s['model'] : self::default_model( $s['provider'] );
		$search = $search && self::search_supported( $s );
		$text   = '';

		if ( 'openai' === $s['provider'] ) {
			$base = rtrim( $s['base_url'] ? $s['base_url'] : 'https://api.openai.com/v1', '/' );
			if ( $search ) {
				$json = self::http( $base . '/responses', array( 'Authorization' => 'Bearer ' . $s['api_key'] ), array(
					'model'             => $model,
					'input'             => $prompt,
					'tools'             => array( array( 'type' => 'web_search' ) ),
					'max_output_tokens' => $max_tokens,
				) );
				if ( is_wp_error( $json ) ) {
					return $json;
				}
				foreach ( (array) ( isset( $json['output'] ) ? $json['output'] : array() ) as $item ) {
					if ( isset( $item['type'] ) && 'message' === $item['type'] ) {
						foreach ( (array) $item['content'] as $c ) {
							if ( isset( $c['type'] ) && 'output_text' === $c['type'] ) {
								$text .= $c['text'];
								foreach ( (array) ( isset( $c['annotations'] ) ? $c['annotations'] : array() ) as $an ) {
									if ( isset( $an['type'], $an['url'] ) && 'url_citation' === $an['type'] ) {
										self::add_source( $an['url'], isset( $an['title'] ) ? $an['title'] : '' );
									}
								}
							}
						}
					}
				}
			} else {
				$json = self::http( $base . '/chat/completions', array( 'Authorization' => 'Bearer ' . $s['api_key'] ), array(
					'model'                 => $model,
					'messages'              => array( array( 'role' => 'user', 'content' => $prompt ) ),
					'max_completion_tokens' => $max_tokens,
					'response_format'       => array( 'type' => 'json_object' ),
				) );
				if ( is_wp_error( $json ) ) {
					return $json;
				}
				$text = isset( $json['choices'][0]['message']['content'] ) ? $json['choices'][0]['message']['content'] : '';
			}
		} elseif ( 'gemini' === $s['provider'] ) {
			$body = array(
				'contents'         => array( array( 'role' => 'user', 'parts' => array( array( 'text' => $prompt ) ) ) ),
				'generationConfig' => array( 'maxOutputTokens' => $max_tokens ),
			);
			if ( $search ) {
				$body['tools'] = array( array( 'google_search' => new stdClass() ) );
			} else {
				$body['generationConfig']['responseMimeType'] = 'application/json';
			}
			$json = self::http( 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent', array( 'x-goog-api-key' => $s['api_key'] ), $body );
			if ( is_wp_error( $json ) ) {
				return $json;
			}
			foreach ( (array) ( isset( $json['candidates'][0]['content']['parts'] ) ? $json['candidates'][0]['content']['parts'] : array() ) as $part ) {
				$text .= isset( $part['text'] ) ? $part['text'] : '';
			}
			foreach ( (array) ( isset( $json['candidates'][0]['groundingMetadata']['groundingChunks'] ) ? $json['candidates'][0]['groundingMetadata']['groundingChunks'] : array() ) as $ch ) {
				if ( isset( $ch['web']['uri'] ) ) {
					self::add_source( $ch['web']['uri'], isset( $ch['web']['title'] ) ? $ch['web']['title'] : '' );
				}
			}
		} else { // anthropic
			$headers  = array( 'x-api-key' => $s['api_key'], 'anthropic-version' => self::VERSION_ANTHROPIC );
			if ( '' !== (string) ( $s['claude_base'] ?? '' ) ) {
				$headers['Authorization'] = 'Bearer ' . $s['api_key']; // sebagian router membaca kunci dari sini
			}
			$messages = array( array( 'role' => 'user', 'content' => $prompt ) );
			$body     = array( 'model' => $model, 'max_tokens' => $max_tokens, 'messages' => $messages );
			if ( $search ) {
				$body['tools'] = array( array( 'type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 6 ) );
			}
			$json = null;
			for ( $round = 0; $round < 4; $round++ ) {
				$json = self::http( self::claude_endpoint( $s ), $headers, $body );
				if ( is_wp_error( $json ) ) {
					return $json;
				}
				foreach ( (array) ( isset( $json['content'] ) ? $json['content'] : array() ) as $block ) {
					$type = isset( $block['type'] ) ? $block['type'] : '';
					if ( 'text' === $type ) {
						$text .= $block['text'];
						foreach ( (array) ( isset( $block['citations'] ) ? $block['citations'] : array() ) as $ci ) {
							if ( isset( $ci['url'] ) ) {
								self::add_source( $ci['url'], isset( $ci['title'] ) ? $ci['title'] : '' );
							}
						}
					} elseif ( 'web_search_tool_result' === $type && isset( $block['content'] ) && is_array( $block['content'] ) ) {
						foreach ( $block['content'] as $res ) {
							if ( isset( $res['url'] ) ) {
								self::add_source( $res['url'], isset( $res['title'] ) ? $res['title'] : '' );
							}
						}
					}
				}
				// Pencarian panjang bisa dijeda (pause_turn): kirim balik apa adanya lalu lanjutkan.
				if ( isset( $json['stop_reason'] ) && 'pause_turn' === $json['stop_reason'] ) {
					$body['messages'][] = array( 'role' => 'assistant', 'content' => $json['content'] );
					continue;
				}
				break;
			}
		}

		if ( '' === trim( $text ) ) {
			return new WP_Error( 'sal_empty', 'AI tidak mengembalikan teks.' );
		}
		return $text;
	}

	/** Ambil objek JSON dari jawaban AI (abaikan ```json pembungkus atau teks tambahan). */
	public static function parse_json( $text ) {
		$text = trim( $text );
		$text = preg_replace( '/^```(?:json)?\s*|\s*```$/i', '', $text );
		$a    = strpos( $text, '{' );
		$b    = strrpos( $text, '}' );
		if ( false === $a || false === $b || $b <= $a ) {
			return null;
		}
		$data = json_decode( substr( $text, $a, $b - $a + 1 ), true );
		return is_array( $data ) ? $data : null;
	}
}

SAL_AI::init();
