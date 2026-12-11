<?php
/**
 * Detail produk dari listing Shopee (judul, harga, deskripsi, spesifikasi, gambar utama).
 *
 * Server WordPress tidak bisa membaca halaman Shopee (dirender JavaScript + anti-bot),
 * jadi data diambil oleh bookmarklet di browser pengguna saat membuka listing,
 * lalu dikirim ke halaman admin ini lewat fragmen URL (#sal=...), yang tidak pernah dikirim ke server.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SAL_Details {

	const SLUG   = 'shopee-auto-linker-details';
	const PREFIX = 'sal_d_';

	public static function init() {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 12 );
		add_action( 'admin_post_sal_details_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_sal_bm_save', array( __CLASS__, 'save_bm' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Penyimpanan                                                        */
	/* ------------------------------------------------------------------ */

	public static function get( $rule_id ) {
		$d = get_option( self::PREFIX . sanitize_key( $rule_id ), array() );
		return is_array( $d ) ? wp_parse_args( $d, array(
			'title'       => '',
			'price'       => '',
			'image'       => '',
			'description' => '',
			'specs'       => '',
			'source'      => '',
			'commission'  => '',
			'updated'     => '',
		) ) : array();
	}

	/** ID listing "TOKO.ITEM" dari URL Shopee (format -i.TOKO.ITEM atau /product/TOKO/ITEM). */
	public static function item_key( $url ) {
		$url = (string) $url;
		if ( preg_match( '/i\.(\d+)\.(\d+)/', $url, $m ) || preg_match( '#/product/(\d+)/(\d+)#', $url, $m ) ) {
			return $m[1] . '.' . $m[2];
		}
		return '';
	}

	/** Cari produk (rule) yang detailnya berasal dari listing ini. */
	public static function find_by_item( $item_id ) {
		$item_id = (string) $item_id;
		if ( '' === $item_id ) {
			return '';
		}
		foreach ( SAL_Plugin::rules() as $r ) {
			$k = self::item_key( self::get( $r['id'] )['source'] );
			if ( $k && substr( $k, strpos( $k, '.' ) + 1 ) === $item_id ) {
				return $r['id'];
			}
		}
		return '';
	}

	public static function has( $rule_id ) {
		$d = self::get( $rule_id );
		return ! empty( $d['description'] ) || ! empty( $d['specs'] ) || ! empty( $d['image'] );
	}

	public static function put( $rule_id, array $d ) {
		$clean = array(
			'title'       => sanitize_text_field( isset( $d['title'] ) ? $d['title'] : '' ),
			'price'       => sanitize_text_field( isset( $d['price'] ) ? $d['price'] : '' ),
			'image'       => esc_url_raw( isset( $d['image'] ) ? trim( $d['image'] ) : '', array( 'http', 'https' ) ),
			'description' => mb_substr( sanitize_textarea_field( isset( $d['description'] ) ? $d['description'] : '' ), 0, 8000 ),
			'specs'       => mb_substr( sanitize_textarea_field( isset( $d['specs'] ) ? $d['specs'] : '' ), 0, 4000 ),
			'source'      => esc_url_raw( isset( $d['source'] ) ? trim( $d['source'] ) : '', array( 'http', 'https' ) ),
			'commission'  => sanitize_text_field( isset( $d['commission'] ) ? $d['commission'] : '' ),
			'updated'     => current_time( 'mysql' ),
		);
		update_option( self::PREFIX . sanitize_key( $rule_id ), $clean, false );
	}

	public static function uninstall() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX ) . '%' ) ); // phpcs:ignore
		delete_option( 'sal_bm_settings' );
	}

	/* ------------------------------------------------------------------ */
	/* Gambar: unduh ke Media Library                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * Unduh gambar dari URL (Shopee tidak memakai ekstensi file di URL-nya,
	 * jadi media_sideload_image() bawaan WordPress tidak bisa dipakai).
	 *
	 * @return int|WP_Error ID attachment.
	 */
	public static function sideload( $url, $post_id, $title ) {
		if ( ! $url ) {
			return new WP_Error( 'sal_no_img', 'Tidak ada URL gambar.' );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		// Pakai ukuran asli, bukan thumbnail (_tn).
		$url = preg_replace( '/_tn(\?|$)/', '$1', $url );

		$tmp = download_url( $url, 60 );
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}
		$mime = function_exists( 'wp_get_image_mime' ) ? wp_get_image_mime( $tmp ) : '';
		$ext  = array( 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif' );
		if ( ! $mime || ! isset( $ext[ $mime ] ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'sal_bad_img', 'File yang diunduh bukan gambar.' );
		}

		$file = array(
			'name'     => sanitize_title( $title ? $title : 'produk' ) . '.' . $ext[ $mime ],
			'tmp_name' => $tmp,
		);
		$id = media_handle_sideload( $file, $post_id, $title );
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			return $id;
		}
		update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( $title ) );
		return $id;
	}

	/* ------------------------------------------------------------------ */
	/* Bookmarklet                                                        */
	/* ------------------------------------------------------------------ */

	/** Tag bawaan dari nama domain: gwigwi.com -> gwigwiweb, ryokotomo.com -> ryokotomoweb. */
	public static function default_tag() {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$host = preg_replace( '/^www\./', '', $host );
		$name = preg_replace( '/[^a-z0-9]/', '', explode( '.', $host )[0] );
		return substr( $name ? $name . 'web' : 'web', 0, 50 );
	}

	public static function bm_settings() {
		$o = get_option( 'sal_bm_settings', array() );
		return wp_parse_args( is_array( $o ) ? $o : array(), array(
			'portal' => 'https://affiliate.shopee.co.id/offer/custom_link',
			'tag'    => self::default_tag(),
		) );
	}

	public static function bookmarklet() {
		$o      = self::bm_settings();
		$target = admin_url( 'admin.php?page=' . self::SLUG . '&cap=1' );
		// Catatan: hindari karakter persen dan pagar di dalam kode bookmarklet.
		$js = <<<'JS'
(function(){
var WP=__TARGET__,PORTAL=__PORTAL__,TAG=__TAG__,H=location.hostname,Q=String.fromCharCode(35);
function pack(d){return encodeURIComponent(JSON.stringify(d));}
if(/(^|\.)affiliate\.shopee\.co\.id$/.test(H)){
var d={},m=location.hash.match(/salx=(.+)$/);
if(m){try{d=JSON.parse(decodeURIComponent(m[1]));}catch(e){}}
if(!d.source&&window.name.indexOf('salx:')===0){try{d=JSON.parse(window.name.slice(5));}catch(e){}}
var ta=document.querySelector('textarea');
if(!ta){alert('Buka menu Link Khusus (Custom Link) di portal affiliate, lalu klik bookmark lagi.');return;}
var src=d.source||ta.value.trim().split(/\s+/)[0];
if(!src){alert('Tempel link produk Shopee di kolom link, lalu klik bookmark lagi.');return;}
d.source=d.source||src;
function setv(el,v){var ds=Object.getOwnPropertyDescriptor(Object.getPrototypeOf(el),'value');ds.set.call(el,v);el.dispatchEvent(new Event('input',{bubbles:true}));el.dispatchEvent(new Event('change',{bubbles:true}));}
setv(ta,src);
if(TAG){var ins=document.querySelectorAll('input');for(var i=0;i<ins.length;i++){if(/SepatuOlahraga|tag/i.test(ins[i].placeholder||'')&&!ins[i].value){setv(ins[i],TAG);break;}}}
var re=/https:\/\/s\.shopee\.co\.id\/[A-Za-z0-9]+/g;
function seen(){var t=document.body.innerText+' ';document.querySelectorAll('input,textarea').forEach(function(x){t+=' '+x.value;});return t.match(re)||[];}
var before=seen();
var btn=[].slice.call(document.querySelectorAll('button')).filter(function(b){return /buat link|get link|dapatkan link/i.test(b.innerText);})[0];
if(!btn){alert('Tombol Buat Link tidak ditemukan.');return;}
setTimeout(function(){btn.click();},400);
var n=0,iv=setInterval(function(){var now=seen().filter(function(x){return before.indexOf(x)<0;});
if(now.length){clearInterval(iv);d.aff=now[0];try{navigator.clipboard.writeText(d.aff);}catch(e){}
var w=window.open(WP+Q+'sal='+pack(d),'_blank');if(!w)alert('Link affiliate: '+d.aff+'  (izinkan pop-up agar otomatis tersimpan)');}
else if(++n>60){clearInterval(iv);alert('Link affiliate belum muncul. Salin manual dari popup Shopee.');}},300);
return;}
if(!/(^|\.)shopee\.co\.id$/.test(H)){alert('Buka halaman produk Shopee dulu.');return;}
var d={source:location.origin+location.pathname,title:'',price:'',image:'',description:'',specs:''};
try{document.querySelectorAll('script[type="application/ld+json"]').forEach(function(s){var j=JSON.parse(s.textContent);(Array.isArray(j)?j:[j]).forEach(function(o){if(o&&o['@type']==='Product'){d.title=o.name||d.title;d.description=o.description||d.description;var im=Array.isArray(o.image)?o.image[0]:o.image;d.image=im||d.image;var f=Array.isArray(o.offers)?o.offers[0]:(o.offers||{});d.price=String(f.price||f.lowPrice||d.price||'');}});});}catch(e){}
var h=document.querySelector('h1');if(h&&!d.title)d.title=h.innerText.trim();
if(!d.image){var og=document.querySelector('meta[property="og:image"]');if(og)d.image=og.content;}
if(!d.image){var b=null,bw=0;document.querySelectorAll('img').forEach(function(i){if(/susercontent|shopee/.test(i.src)&&i.naturalWidth>bw){bw=i.naturalWidth;b=i;}});if(b)d.image=b.src;}
function sec(t){var all=document.querySelectorAll('h1,h2,h3,h4,div,span,section');for(var k=0;k<all.length;k++){var e=all[k];if(e.childElementCount===0&&e.textContent.trim().toLowerCase()===t){var n=e;for(var u=0;u<3&&n;u++){var x='',s=n.nextElementSibling;while(s){if(s.tagName!=='SCRIPT')x+=s.innerText+'\n';s=s.nextElementSibling;}x=x.trim();if(x.length>3)return x;n=n.parentElement;}}}return '';}
var de=sec('deskripsi produk');if(de.length>d.description.length)d.description=de;
d.specs=sec('spesifikasi produk');
if(!d.price){var mm=document.body.innerText.match(/Rp ?[0-9][0-9.]{3,}/);if(mm)d.price=mm[0];}
d.description=d.description.slice(0,6000);d.specs=d.specs.slice(0,3000);
try{navigator.clipboard.writeText(d.source);}catch(e){}
var w=window.open(PORTAL+Q+'salx='+pack(d),'salx:'+JSON.stringify(d));
if(!w)alert('Izinkan pop-up untuk shopee.co.id, lalu klik bookmark lagi.');
})();
JS;
		$js = str_replace(
			array( '__TARGET__', '__PORTAL__', '__TAG__' ),
			array( wp_json_encode( $target ), wp_json_encode( $o['portal'] ), wp_json_encode( $o['tag'] ) ),
			$js
		);
		$js = preg_replace( '/\s*\n\s*/', '', $js );
		return 'javascript:' . $js;
	}

	public static function save_bm() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Tidak diizinkan.' );
		}
		check_admin_referer( 'sal_bm_save' );
		$portal = isset( $_POST['portal'] ) ? esc_url_raw( trim( wp_unslash( $_POST['portal'] ) ) ) : '';
		$host   = strtolower( (string) wp_parse_url( $portal, PHP_URL_HOST ) );
		if ( ! preg_match( '/(^|\.)affiliate\.shopee\.co\.id$/', $host ) ) {
			$portal = self::bm_settings()['portal'];
		}
		update_option( 'sal_bm_settings', array(
			'portal' => $portal,
			'tag'    => isset( $_POST['tag'] ) ? substr( preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_POST['tag'] ) ), 0, 50 ) : '',
		), false );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&bm=1' ) );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Halaman admin                                                      */
	/* ------------------------------------------------------------------ */

	public static function menu() {
		add_submenu_page( SAL_Plugin::SLUG, 'Detail Produk', 'Detail Produk', 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Tidak diizinkan.' );
		}
		check_admin_referer( 'sal_details_save' );
		$in  = wp_unslash( $_POST );
		$rid = isset( $in['rule'] ) ? sanitize_key( $in['rule'] ) : '';

		if ( '__new' === $rid ) {
			$res = SAL_Plugin::upsert_rules( array( array(
				'keywords' => isset( $in['new_name'] ) ? $in['new_name'] : '',
				'url'      => isset( $in['aff_url'] ) ? $in['aff_url'] : '',
				'label'    => isset( $in['title'] ) ? wp_trim_words( $in['title'], 14, '' ) : '',
			) ) );
			if ( empty( $res['results'][0] ) || 'skipped' === $res['results'][0]['status'] ) {
				wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&err=new' ) );
				exit;
			}
			$name = $res['results'][0]['name'];
			foreach ( SAL_Plugin::rules() as $r ) {
				$k = SAL_Plugin::split_keywords( $r['keywords'] );
				if ( $k && mb_strtolower( $k[0], 'UTF-8' ) === mb_strtolower( $name, 'UTF-8' ) ) {
					$rid = $r['id'];
				}
			}
		}

		$exists = false;
		foreach ( SAL_Plugin::rules() as $r ) {
			if ( $r['id'] === $rid ) {
				$exists = true;
			}
		}
		if ( ! $exists ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&err=rule' ) );
			exit;
		}

		// Perbarui link affiliate produk yang sudah ada bila diisi.
		$aff = isset( $in['aff_url'] ) ? esc_url_raw( trim( $in['aff_url'] ), array( 'http', 'https' ) ) : '';
		if ( $aff ) {
			foreach ( SAL_Plugin::rules() as $r ) {
				if ( $r['id'] === $rid && $r['url'] !== $aff ) {
					SAL_Plugin::upsert_rules( array( array( 'keywords' => $r['keywords'], 'url' => $aff, 'label' => $r['label'] ) ) );
				}
			}
		}

		if ( ! isset( $in['commission'] ) ) {
			$in['commission'] = self::get( $rid )['commission'];
		}
		self::put( $rid, $in );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&saved=1&rule=' . $rid ) );
		exit;
	}

	public static function render() {
		$rules  = SAL_Plugin::rules();
		$sel    = isset( $_GET['rule'] ) ? sanitize_key( $_GET['rule'] ) : '';
		$cap    = ! empty( $_GET['cap'] );
		$detail = $sel ? self::get( $sel ) : self::get( '' );
		$names   = array();
		$sel_url = '';
		foreach ( $rules as $r ) {
			$k    = SAL_Plugin::split_keywords( $r['keywords'] );
			$src  = self::get( $r['id'] )['source'];
			$item = self::item_key( $src );
			$names[ $r['id'] ] = array( 'name' => $k ? $k[0] : $r['keywords'], 'all' => $r['keywords'], 'has' => self::has( $r['id'] ), 'item' => $item );
			if ( $r['id'] === $sel ) {
				$sel_url = $r['url'];
			}
		}
		$filled = count( array_filter( $names, static function ( $n ) {
			return $n['has'];
		} ) );
		?>
		<div class="wrap">
			<h1>Detail Produk dari Listing Shopee</h1>
			<?php if ( ! empty( $_GET['saved'] ) ) : ?><div class="notice notice-success is-dismissible"><p>Detail produk disimpan. AI akan memakai data ini saat menulis artikel, dan gambar utamanya dipakai sebagai featured image.</p></div><?php endif; ?>
			<?php if ( isset( $_GET['err'] ) ) : ?><div class="notice notice-error"><p><?php echo 'new' === $_GET['err'] ? 'Untuk produk baru, isi nama produk dan link affiliate.' : 'Pilih produk terlebih dulu.'; ?></p></div><?php endif; ?>

			<style>
				.sal-d-grid{display:grid;grid-template-columns:minmax(300px,1fr) minmax(360px,1.6fr);gap:20px;margin-top:12px}
				.sal-d-card{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:16px}
				.sal-bm{display:inline-block;background:#ee4d2d;color:#fff!important;padding:8px 14px;border-radius:4px;font-weight:600;text-decoration:none;cursor:move}
				.sal-d-card label{display:block;font-weight:600;margin:10px 0 4px}
				.sal-d-card input[type=text],.sal-d-card input[type=url],.sal-d-card textarea,.sal-d-card select{width:100%}
				#sal-d-img{max-width:160px;max-height:160px;border:1px solid #eee;border-radius:4px;margin-top:6px;display:none}
				.sal-d-list{max-height:300px;overflow:auto;margin:6px 0 0;padding:0}
				.sal-d-list li{margin:0;padding:3px 0;border-bottom:1px solid #f3f3f3}
				.sal-d-ok{color:#008a20}.sal-d-no{color:#a7aaad}
				#sal-d-banner{display:none}
				@media(max-width:1000px){.sal-d-grid{grid-template-columns:1fr}}
			</style>

			<div id="sal-d-banner" class="notice notice-info"><p><strong>Data dari listing Shopee sudah masuk.</strong> Pastikan produk di kolom "Simpan ke produk" dan link affiliate-nya sudah benar, lalu klik Simpan.</p></div>

			<div class="sal-d-grid">
				<div class="sal-d-card">
					<h2 style="margin-top:0">Cara cepat: bookmarklet</h2>
					<?php if ( ! empty( $_GET['bm'] ) ) : ?><div class="notice notice-success inline"><p>Pengaturan disimpan. <strong>Seret ulang</strong> tombol di bawah ke bookmark bar, lalu hapus bookmark yang lama.</p></div><?php endif; ?>
					<p><strong>Pasang sekali:</strong> tampilkan bookmark bar (Ctrl+Shift+B), lalu seret tombol ini ke sana:</p>
					<p><a class="sal-bm" href="<?php echo esc_attr( self::bookmarklet() ); ?>" onclick="alert('Jangan diklik di sini. Seret tombol ini ke bookmark bar.');return false;">📦 Shopee → GwiGwi</a></p>
					<p><strong>Setiap menambah produk (2 klik):</strong></p>
					<ol>
						<li>Buka halaman produk di <strong>shopee.co.id</strong>, lalu klik bookmark. Data listing diambil, dan halaman <em>Link Khusus</em> di portal affiliate terbuka di tab baru.</li>
						<li>Di tab portal affiliate itu, klik bookmark <strong>sekali lagi</strong>. Link produk otomatis diisi<?php echo self::bm_settings()['tag'] ? ', Tag ke 1 diisi <code>' . esc_html( self::bm_settings()['tag'] ) . '</code>,' : ''; ?> tombol <em>Buat Link</em> ditekan, dan link affiliate hasilnya dikirim ke halaman ini.</li>
						<li>Cek produk dan link-nya, lalu klik <strong>Simpan</strong>.</li>
					</ol>
					<p class="description">Kalau portal tidak langsung membuka halaman Link Khusus (misalnya diminta login dulu), buka menu <em>Link Khusus</em> secara manual lalu klik bookmark. Link produk sudah otomatis tersalin ke clipboard. Bookmark juga bisa dipakai langsung di halaman Link Khusus setelah kamu menempel link produk sendiri, tapi tanpa data listing.</p>

					<details style="margin:10px 0 16px">
						<summary style="cursor:pointer">Pengaturan bookmarklet</summary>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php wp_nonce_field( 'sal_bm_save' ); ?>
							<input type="hidden" name="action" value="sal_bm_save">
							<label for="sal-bm-tag">Tag link otomatis (Tag ke 1)</label>
							<input type="text" id="sal-bm-tag" name="tag" value="<?php echo esc_attr( self::bm_settings()['tag'] ); ?>" pattern="[A-Za-z0-9]*">
							<p class="description">Huruf dan angka saja. Berguna untuk membedakan klik dari website dan media sosial di laporan Shopee. Kosongkan kalau tidak perlu.</p>
							<label for="sal-bm-portal">URL halaman Link Khusus</label>
							<input type="url" id="sal-bm-portal" name="portal" value="<?php echo esc_attr( self::bm_settings()['portal'] ); ?>">
							<p class="description">Buka menu Link Khusus di portal, lalu salin alamat dari address bar kalau berbeda dari isian ini.</p>
							<?php submit_button( 'Simpan pengaturan', 'secondary', 'submit', false ); ?>
						</form>
					</details>

					<h2>Status data (<?php echo (int) $filled; ?>/<?php echo count( $names ); ?>)</h2>
					<ul class="sal-d-list">
						<?php foreach ( $names as $id => $n ) : ?>
							<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&rule=' . $id ) ); ?>"><?php echo esc_html( $n['name'] ); ?></a>
								<?php echo $n['has'] ? '<span class="sal-d-ok">✔ ada data</span>' : '<span class="sal-d-no">belum</span>'; ?></li>
						<?php endforeach; ?>
					</ul>
				</div>

				<div class="sal-d-card">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="sal-d-form">
						<?php wp_nonce_field( 'sal_details_save' ); ?>
						<input type="hidden" name="action" value="sal_details_save">
						<label for="sal-d-rule">Simpan ke produk</label>
						<select name="rule" id="sal-d-rule">
							<option value="">— Pilih produk —</option>
							<option value="__new">+ Produk baru…</option>
							<?php foreach ( $names as $id => $n ) : ?>
								<option value="<?php echo esc_attr( $id ); ?>" data-q="<?php echo esc_attr( mb_strtolower( $n['all'], 'UTF-8' ) ); ?>" data-item="<?php echo esc_attr( $n['item'] ); ?>" <?php selected( $sel, $id ); ?>><?php echo esc_html( $n['name'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<div id="sal-d-new" style="display:none">
							<label for="sal-d-nn">Nama produk (kata kunci)</label>
							<input type="text" name="new_name" id="sal-d-nn" placeholder="Xiaomi 17T | Xiaomi 17 T">
						</div>
						<label for="sal-d-aff">Link affiliate Shopee</label>
						<input type="url" name="aff_url" id="sal-d-aff" value="<?php echo esc_attr( $sel_url ); ?>" placeholder="https://s.shopee.co.id/xxxx">
						<p class="description" id="sal-d-aff-note">Wajib untuk produk baru. Untuk produk yang sudah ada, link-nya akan diganti dengan isian ini.</p>

						<label for="sal-d-title">Judul listing</label>
						<input type="text" name="title" id="sal-d-title" value="<?php echo esc_attr( $detail['title'] ); ?>">

						<label for="sal-d-price">Harga</label>
						<input type="text" name="price" id="sal-d-price" value="<?php echo esc_attr( $detail['price'] ); ?>" placeholder="Rp4.999.000">

						<label for="sal-d-image">URL gambar utama</label>
						<input type="url" name="image" id="sal-d-image" value="<?php echo esc_attr( $detail['image'] ); ?>">
						<img id="sal-d-img" alt="">

						<label for="sal-d-specs">Spesifikasi</label>
						<textarea name="specs" id="sal-d-specs" rows="6"><?php echo esc_textarea( $detail['specs'] ); ?></textarea>

						<label for="sal-d-desc">Deskripsi produk</label>
						<textarea name="description" id="sal-d-desc" rows="10"><?php echo esc_textarea( $detail['description'] ); ?></textarea>

						<input type="hidden" name="source" id="sal-d-source" value="<?php echo esc_attr( $detail['source'] ); ?>">
						<?php if ( $detail['updated'] ) : ?><p class="description">Terakhir diperbarui: <?php echo esc_html( $detail['updated'] ); ?><?php echo $detail['commission'] ? ' · Komisi: ' . esc_html( $detail['commission'] ) : ''; ?><?php echo $detail['source'] ? ' · <a href="' . esc_url( $detail['source'] ) . '" target="_blank" rel="noopener">buka listing</a>' : ''; ?></p><?php endif; ?>
						<?php submit_button( 'Simpan detail produk' ); ?>
					</form>
				</div>
			</div>
		</div>

		<script>
		(function(){
			const $ = s => document.querySelector(s);
			const sel = $('#sal-d-rule'), img = $('#sal-d-img'), imgUrl = $('#sal-d-image');
			const showNew = () => { $('#sal-d-new').style.display = sel.value === '__new' ? '' : 'none'; };
			sel.addEventListener('change', () => {
				showNew();
				if (sel.value && sel.value !== '__new' && !window.__salCaptured) location.href = <?php echo wp_json_encode( admin_url( 'admin.php?page=' . self::SLUG . '&rule=' ) ); ?> + sel.value;
			});
			const preview = () => { if (imgUrl.value) { img.src = imgUrl.value; img.style.display = 'block'; } else { img.style.display = 'none'; } };
			imgUrl.addEventListener('change', preview); preview(); showNew();

			// Tebak produk yang cocok berdasarkan kata di judul listing.
			function byItem(src) {
				const m = String(src || '').match(/i\.(\d+)\.(\d+)/) || String(src || '').match(/\/product\/(\d+)\/(\d+)/);
				if (!m) return null;
				const o = Array.from(sel.options).find(o => o.dataset.item === m[1] + '.' + m[2]);
				return o ? o.value : null;
			}
			function guess(title) {
				const t = ' ' + title.toLowerCase().replace(/[^a-z0-9+]+/g, ' ') + ' ';
				let best = null, score = 0;
				Array.from(sel.options).forEach(o => {
					if (!o.dataset.q) return;
					o.dataset.q.split('|').forEach(kw => {
						kw = kw.trim().replace(/[^a-z0-9+ ]+/g, ' ').replace(/\s+/g, ' ');
						if (kw.length > 2 && t.includes(' ' + kw + ' ') && kw.length > score) { score = kw.length; best = o.value; }
					});
				});
				return best;
			}

			<?php if ( $cap ) : ?>
			(function(){
				const m = location.hash.match(/^#sal=(.+)$/);
				if (!m) return;
				let d; try { d = JSON.parse(decodeURIComponent(m[1])); } catch(e) { return; }
				history.replaceState(null, '', location.pathname + location.search);
				window.__salCaptured = true;
				$('#sal-d-title').value = d.title || '';
				$('#sal-d-price').value = d.price ? (/^\d+(\.\d+)?$/.test(d.price) ? 'Rp' + Number(d.price).toLocaleString('id-ID') : d.price) : '';
				imgUrl.value = d.image || ''; preview();
				$('#sal-d-specs').value = d.specs || '';
				$('#sal-d-desc').value = d.description || '';
				$('#sal-d-source').value = /^https:\/\/([a-z0-9-]+\.)*shopee\.co\.id\//i.test(d.source || '') ? d.source : '';
				const g = byItem(d.source) || guess(d.title || '');
				if (d.aff && /^https:\/\/(s\.shopee\.co\.id|shope\.ee)\//.test(d.aff)) $('#sal-d-aff').value = d.aff;
				sel.value = g || '__new'; showNew();
				if (!g) $('#sal-d-nn').value = (d.title || '').split(/[|(\-–]/)[0].trim().split(' ').slice(0, 5).join(' ');
				$('#sal-d-banner').style.display = 'block';
			})();
			<?php endif; ?>
		})();
		</script>
		<?php
	}
}

SAL_Details::init();
