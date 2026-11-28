<?php
/**
 * Update otomatis dari GitHub Releases.
 *
 * Alur: push ke main -> GitHub Actions menentukan versi, membuat
 * shopee-auto-linker.zip, menerbitkan Release, lalu memanggil webhook situs ->
 * WordPress langsung mengecek update (filter update_plugins_github.com) dan,
 * bila pembaruan otomatis aktif, memasangnya saat itu juga.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SAL_Updater {

	const OPT       = 'sal_updater';
	const CACHE     = 'sal_gh_release';
	const SLUG      = 'shopee-auto-linker';
	const PAGE      = 'shopee-auto-linker-update';
	const ASSET     = 'shopee-auto-linker.zip';
	const DEF_REPO  = 'txdvil/shopee-affiliate';

	/** @var string plugin_basename, mis. shopee-auto-linker/shopee-auto-linker.php */
	private static $file;

	public static function init( $plugin_file ) {
		self::$file = plugin_basename( $plugin_file );
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'check' ), 10, 4 );
		add_filter( 'plugins_api', array( __CLASS__, 'info' ), 20, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_folder' ), 10, 4 );
		add_filter( 'http_request_args', array( __CLASS__, 'auth_download' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'flush' ), 10, 2 );
		add_action( 'rest_api_init', array( __CLASS__, 'rest' ) );
		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'menu' ), 30 );
			add_action( 'admin_post_sal_updater_save', array( __CLASS__, 'save' ) );
			add_action( 'admin_post_sal_updater_check', array( __CLASS__, 'force_check' ) );
			add_action( 'admin_post_sal_updater_secret', array( __CLASS__, 'new_secret' ) );
			add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		}
	}

	public static function settings() {
		$o = get_option( self::OPT, array() );
		$o = wp_parse_args( is_array( $o ) ? $o : array(), array( 'repo' => self::DEF_REPO, 'token' => '', 'secret' => '' ) );
		if ( '' === $o['secret'] ) {
			$o['secret'] = wp_generate_password( 40, false, false );
			update_option( self::OPT, $o, false );
		}
		return $o;
	}

	public static function uninstall() {
		delete_option( self::OPT );
		delete_site_transient( self::CACHE );
	}

	private static function current_version() {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$d = get_plugin_data( WP_PLUGIN_DIR . '/' . self::$file, false, false );
		return isset( $d['Version'] ) ? $d['Version'] : '0';
	}

	/* ------------------------------------------------------------------ */
	/* GitHub API                                                         */
	/* ------------------------------------------------------------------ */

	private static function headers( $accept = 'application/vnd.github+json' ) {
		$s = self::settings();
		$h = array(
			'Accept'     => $accept,
			'User-Agent' => 'Shopee-Auto-Linker-Updater',
		);
		if ( $s['token'] ) {
			$h['Authorization'] = 'Bearer ' . $s['token'];
		}
		return $h;
	}

	/**
	 * Rilis terbaru (non-draft, non-prerelease), di-cache 3 jam.
	 *
	 * @return array|WP_Error {version, package, url, notes, published}
	 */
	public static function latest( $force = false ) {
		if ( ! $force ) {
			$c = get_site_transient( self::CACHE );
			if ( is_array( $c ) ) {
				return $c;
			}
		}
		$repo = self::settings()['repo'];
		if ( ! preg_match( '~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~', $repo ) ) {
			return new WP_Error( 'sal_repo', 'Nama repo tidak valid. Format: pemilik/nama-repo' );
		}
		$resp = wp_remote_get( 'https://api.github.com/repos/' . $repo . '/releases/latest', array(
			'timeout' => 15,
			'headers' => self::headers(),
		) );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		$code = wp_remote_retrieve_response_code( $resp );
		if ( 404 === $code ) {
			$err = new WP_Error( 'sal_norelease', 'Belum ada Release di repo ini (atau repo privat tanpa token).' );
			set_site_transient( self::CACHE, array( 'error' => $err->get_error_message(), 'version' => '' ), HOUR_IN_SECONDS );
			return $err;
		}
		if ( 200 !== $code ) {
			return new WP_Error( 'sal_gh', 'GitHub menjawab HTTP ' . $code . '.' );
		}
		$r = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( empty( $r['tag_name'] ) ) {
			return new WP_Error( 'sal_gh', 'Data rilis tidak lengkap.' );
		}

		$package = '';
		foreach ( (array) ( isset( $r['assets'] ) ? $r['assets'] : array() ) as $a ) {
			if ( isset( $a['name'] ) && self::ASSET === $a['name'] ) {
				// Repo publik: link langsung. Repo privat: lewat API (butuh token, lihat auth_download).
				$package = self::settings()['token'] ? $a['url'] : $a['browser_download_url'];
				break;
			}
		}
		// Sengaja tanpa cadangan zip source code: isinya bisa berversi beda dengan tag,
		// sehingga WordPress menawarkan update yang sama terus-menerus.

		$data = array(
			'version'   => ltrim( $r['tag_name'], 'vV' ),
			'package'   => $package,
			'url'       => isset( $r['html_url'] ) ? $r['html_url'] : 'https://github.com/' . $repo,
			'notes'     => isset( $r['body'] ) ? (string) $r['body'] : '',
			'published' => isset( $r['published_at'] ) ? $r['published_at'] : '',
			'checked'   => time(),
		);
		set_site_transient( self::CACHE, $data, 3 * HOUR_IN_SECONDS );
		return $data;
	}

	/* ------------------------------------------------------------------ */
	/* Integrasi updater WordPress                                        */
	/* ------------------------------------------------------------------ */

	/** Filter update_plugins_{hostname} (WP 5.8+), aktif karena header "Update URI". */
	public static function check( $update, $plugin_data, $plugin_file, $locales ) {
		if ( $plugin_file !== self::$file ) {
			return $update;
		}
		$rel = self::latest();
		if ( is_wp_error( $rel ) || empty( $rel['version'] ) || empty( $rel['package'] ) ) {
			return $update;
		}
		return array(
			'id'           => 'github.com/' . self::settings()['repo'],
			'slug'         => self::SLUG,
			'plugin'       => self::$file,
			'version'      => $rel['version'],
			'new_version'  => $rel['version'],
			'url'          => $rel['url'],
			'package'      => $rel['package'],
			'requires_php' => '7.4',
			'icons'        => array(),
		);
	}

	/** Popup "Lihat detail versi". */
	public static function info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}
		$rel = self::latest();
		if ( is_wp_error( $rel ) ) {
			return $result;
		}
		$notes = $rel['notes'] ? wpautop( esc_html( $rel['notes'] ) ) : '<p>Tidak ada catatan rilis.</p>';
		return (object) array(
			'name'          => 'Shopee Auto Affiliate Linker',
			'slug'          => self::SLUG,
			'version'       => $rel['version'],
			'author'        => 'GwiGwi',
			'homepage'      => 'https://github.com/' . self::settings()['repo'],
			'download_link' => $rel['package'],
			'requires_php'  => '7.4',
			'last_updated'  => $rel['published'],
			'sections'      => array(
				'changelog'   => $notes,
				'description' => '<p>Otomatis menautkan nama produk di artikel ke link affiliate Shopee, plus generator artikel AI, pelacakan klik, dan saran produk.</p>',
			),
		);
	}

	/**
	 * Pastikan folder hasil ekstrak bernama "shopee-auto-linker", supaya
	 * plugin tidak berpindah folder (zipball GitHub bernama "pemilik-repo-hash").
	 */
	public static function fix_folder( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		if ( empty( $hook_extra['plugin'] ) || $hook_extra['plugin'] !== self::$file ) {
			return $source;
		}
		global $wp_filesystem;
		$want = trailingslashit( $remote_source ) . self::SLUG . '/';
		if ( untrailingslashit( $source ) === untrailingslashit( $want ) ) {
			return $source;
		}
		// Cari folder yang berisi file utama plugin.
		$main = basename( self::$file );
		if ( ! $wp_filesystem->exists( trailingslashit( $source ) . $main ) ) {
			return new WP_Error( 'sal_pkg', 'Paket update tidak berisi ' . $main . '.' );
		}
		if ( $wp_filesystem->move( untrailingslashit( $source ), untrailingslashit( $want ), true ) ) {
			return $want;
		}
		return new WP_Error( 'sal_pkg', 'Gagal merapikan folder plugin hasil update.' );
	}

	/** Repo privat: tambahkan token saat WordPress mengunduh paket dari API GitHub. */
	public static function auth_download( $args, $url ) {
		$s = self::settings();
		if ( ! $s['token'] || 0 !== strpos( $url, 'https://api.github.com/repos/' . $s['repo'] . '/' ) ) {
			return $args;
		}
		$args['headers'] = isset( $args['headers'] ) ? (array) $args['headers'] : array();
		$args['headers']['Authorization'] = 'Bearer ' . $s['token'];
		$args['headers']['User-Agent']    = 'Shopee-Auto-Linker-Updater';
		if ( false !== strpos( $url, '/releases/assets/' ) ) {
			$args['headers']['Accept'] = 'application/octet-stream';
		}
		return $args;
	}

	public static function flush( $upgrader, $extra ) {
		if ( isset( $extra['type'], $extra['plugins'] ) && 'plugin' === $extra['type'] && in_array( self::$file, (array) $extra['plugins'], true ) ) {
			delete_site_transient( self::CACHE );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Webhook dari GitHub Actions                                        */
	/* ------------------------------------------------------------------ */

	public static function webhook_url() {
		return rest_url( 'sal/v1/github-update' );
	}

	public static function rest() {
		register_rest_route( 'sal/v1', '/github-update', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'webhook' ),
			'permission_callback' => '__return_true', // diamankan dengan secret di bawah
		) );
	}

	/**
	 * Dipanggil GitHub Actions setelah Release terbit. Mengecek update saat itu juga
	 * dan, bila "pembaruan otomatis" aktif untuk plugin ini, langsung memasangnya
	 * lewat mekanisme auto-update bawaan WordPress.
	 */
	public static function webhook( WP_REST_Request $req ) {
		$secret = (string) $req->get_header( 'x-sal-secret' );
		if ( '' === $secret || ! hash_equals( self::settings()['secret'], $secret ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => 'Secret tidak cocok.' ), 403 );
		}
		if ( get_transient( 'sal_gh_hook_lock' ) ) {
			return new WP_REST_Response( array( 'ok' => true, 'message' => 'Baru saja dicek, coba lagi sebentar.' ), 429 );
		}
		set_transient( 'sal_gh_hook_lock', 1, 30 );

		self::force_refresh();
		$current = self::current_version();
		$rel     = self::latest();
		$latest  = is_wp_error( $rel ) ? '' : (string) $rel['version'];
		$newer   = $latest && ! empty( $rel['package'] ) && version_compare( $latest, $current, '>' );
		$auto    = in_array( self::$file, (array) get_site_option( 'auto_update_plugins', array() ), true );

		$installing = false;
		if ( $newer && $auto && ! wp_installing() ) {
			// Jalankan auto-update WordPress sekarang (di proses cron terpisah, supaya
			// GitHub tidak menunggu unduhan selesai).
			wp_clear_scheduled_hook( 'wp_maybe_auto_update' );
			wp_schedule_single_event( time(), 'wp_maybe_auto_update' );
			spawn_cron();
			$installing = true;
		}

		update_option( 'sal_gh_hook_last', array(
			'time'   => current_time( 'mysql' ),
			'latest' => $latest,
			'result' => $installing ? 'installing' : ( $newer ? 'available' : 'uptodate' ),
		), false );

		$msg = $installing ? 'Update ' . $latest . ' sedang dipasang otomatis.'
			: ( $newer ? 'Update ' . $latest . ' tersedia. Aktifkan "pembaruan otomatis" agar langsung terpasang.' : 'Sudah versi terbaru.' );
		if ( is_wp_error( $rel ) ) {
			$msg = 'Gagal membaca rilis GitHub: ' . $rel->get_error_message();
		}
		return new WP_REST_Response( array(
			'ok'         => ! is_wp_error( $rel ),
			'current'    => $current,
			'latest'     => $latest,
			'auto'       => $auto,
			'installing' => $installing,
			'message'    => $msg,
		), 200 );
	}

	public static function new_secret() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( 'Tidak diizinkan.' );
		}
		check_admin_referer( 'sal_updater_secret' );
		$o           = self::settings();
		$o['secret'] = wp_generate_password( 40, false, false );
		update_option( self::OPT, $o, false );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&secret=1' ) );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Halaman admin                                                      */
	/* ------------------------------------------------------------------ */

	public static function menu() {
		add_submenu_page( SAL_Plugin::SLUG, 'Update Plugin', 'Update Plugin', 'update_plugins', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function row_meta( $links, $file ) {
		if ( $file === self::$file ) {
			$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">Cek update</a>';
		}
		return $links;
	}

	public static function save() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( 'Tidak diizinkan.' );
		}
		check_admin_referer( 'sal_updater_save' );
		$old   = self::settings();
		$repo  = isset( $_POST['repo'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['repo'] ) ) ) : self::DEF_REPO;
		$repo  = preg_replace( '~^https?://github\.com/~i', '', rtrim( $repo, '/' ) );
		$token = isset( $_POST['token'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['token'] ) ) ) : '';
		if ( '' === $token ) {
			$token = $old['token'];
		}
		if ( ! empty( $_POST['clear_token'] ) ) {
			$token = '';
		}
		update_option( self::OPT, array( 'repo' => $repo, 'token' => $token, 'secret' => $old['secret'] ), false );
		self::force_refresh();
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&saved=1' ) );
		exit;
	}

	private static function force_refresh() {
		delete_site_transient( self::CACHE );
		delete_site_transient( 'update_plugins' );
		if ( function_exists( 'wp_update_plugins' ) ) {
			wp_update_plugins();
		}
	}

	public static function force_check() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( 'Tidak diizinkan.' );
		}
		check_admin_referer( 'sal_updater_check' );
		self::force_refresh();
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&checked=1' ) );
		exit;
	}

	public static function render() {
		$s       = self::settings();
		$current = self::current_version();
		$rel     = self::latest();
		$newer   = ! is_wp_error( $rel ) && ! empty( $rel['version'] ) && version_compare( $rel['version'], $current, '>' );
		$auto    = in_array( self::$file, (array) get_site_option( 'auto_update_plugins', array() ), true );
		?>
		<div class="wrap">
			<h1>Update Plugin dari GitHub</h1>
			<?php if ( ! empty( $_GET['saved'] ) ) : ?><div class="notice notice-success is-dismissible"><p>Pengaturan disimpan dan update sudah dicek ulang.</p></div><?php endif; ?>
			<?php if ( ! empty( $_GET['checked'] ) ) : ?><div class="notice notice-success is-dismissible"><p>Sudah dicek ke GitHub.</p></div><?php endif; ?>

			<table class="widefat striped" style="max-width:720px;margin-top:12px">
				<tbody>
					<tr><th style="width:200px">Versi terpasang</th><td><strong><?php echo esc_html( $current ); ?></strong></td></tr>
					<tr><th>Versi terbaru di GitHub</th><td>
						<?php if ( is_wp_error( $rel ) ) : ?>
							<span style="color:#b32d2e"><?php echo esc_html( $rel->get_error_message() ); ?></span>
						<?php elseif ( ! empty( $rel['error'] ) ) : ?>
							<span style="color:#b32d2e"><?php echo esc_html( $rel['error'] ); ?></span>
						<?php else : ?>
							<strong><?php echo esc_html( $rel['version'] ); ?></strong>
							<?php echo $newer ? ' <span style="color:#d63638">— update tersedia</span>' : ' <span style="color:#008a20">— sudah terbaru</span>'; ?>
							· <a href="<?php echo esc_url( $rel['url'] ); ?>" target="_blank" rel="noopener">lihat rilis</a>
						<?php endif; ?>
					</td></tr>
					<tr><th>Update otomatis</th><td>
						<?php echo $auto ? '<span style="color:#008a20">Aktif</span>' : 'Nonaktif'; ?> ·
						<a href="<?php echo esc_url( admin_url( 'plugins.php' ) ); ?>">atur di halaman Plugin</a> (klik "Aktifkan pembaruan otomatis" di baris plugin ini)
					</td></tr>
				</tbody>
			</table>

			<p style="margin-top:14px">
				<?php if ( $newer ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( self::$file ) ), 'upgrade-plugin_' . self::$file ) ); ?>">Update ke <?php echo esc_html( $rel['version'] ); ?> sekarang</a>
				<?php endif; ?>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sal_updater_check' ), 'sal_updater_check' ) ); ?>">Cek update sekarang</a>
			</p>

			<?php $hook = get_option( 'sal_gh_hook_last', array() ); ?>
			<h2>Update instan dari GitHub</h2>
			<?php if ( ! empty( $_GET['secret'] ) ) : ?><div class="notice notice-warning inline"><p>Secret baru dibuat. <strong>Perbarui juga secret <code>WP_UPDATE_SECRET</code> di GitHub</strong>, kalau tidak webhook akan ditolak.</p></div><?php endif; ?>
			<p>Tanpa ini, WordPress tetap menemukan update sendiri dalam beberapa jam. Dengan ini, setiap kali GitHub menerbitkan rilis, situs langsung diberi tahu, dan update langsung terpasang kalau <em>pembaruan otomatis</em> aktif.</p>
			<p><strong>Satu plugin, banyak website:</strong> semua website yang memakai plugin ini memakai satu secret GitHub bernama <code>WP_UPDATE_TARGETS</code>, berisi satu baris per website.</p>
			<ol>
				<li>Salin baris milik website ini:<br>
					<input type="text" readonly class="large-text code" value="<?php echo esc_attr( self::webhook_url() . ' ' . $s['secret'] ); ?>" onclick="this.select()">
					<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sal_updater_secret' ), 'sal_updater_secret' ) ); ?>" onclick="return confirm('Buat secret baru? Baris di GitHub harus diganti juga.')" style="font-size:12px">buat secret baru</a></li>
				<li>Ulangi di website lain (misalnya ryokotomo.com dan todaykpop.com). Setiap website punya barisnya sendiri.</li>
				<li>Di GitHub, buka repo → <strong>Settings</strong> → <strong>Secrets and variables</strong> → <strong>Actions</strong> → <strong>New repository secret</strong>. Beri nama <code>WP_UPDATE_TARGETS</code>, lalu tempel semua baris itu, satu website per baris.</li>
			</ol>
			<p class="description">Secret lama <code>WP_UPDATE_URL</code> dan <code>WP_UPDATE_SECRET</code> (untuk satu website) masih didukung.</p>
			<p class="description">Webhook terakhir diterima:
				<?php echo $hook ? esc_html( $hook['time'] . ' — versi ' . $hook['latest'] . ' (' . array( 'installing' => 'sedang dipasang', 'available' => 'tersedia, auto-update nonaktif', 'uptodate' => 'sudah terbaru' )[ $hook['result'] ] . ')' ) : 'belum pernah'; ?></p>

			<h2>Pengaturan</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'sal_updater_save' ); ?>
				<input type="hidden" name="action" value="sal_updater_save">
				<table class="form-table" role="presentation">
					<tr><th><label for="sal-u-repo">Repo GitHub</label></th>
						<td><input type="text" id="sal-u-repo" name="repo" class="regular-text" value="<?php echo esc_attr( $s['repo'] ); ?>" placeholder="pemilik/nama-repo"></td></tr>
					<tr><th><label for="sal-u-token">Token GitHub</label></th>
						<td><input type="password" id="sal-u-token" name="token" class="regular-text" autocomplete="new-password" placeholder="<?php echo $s['token'] ? 'Tersimpan — kosongkan untuk tetap memakai' : 'Hanya perlu untuk repo privat'; ?>">
							<?php if ( $s['token'] ) : ?><label style="margin-left:8px"><input type="checkbox" name="clear_token" value="1"> Hapus token</label><?php endif; ?>
							<p class="description">Repo publik tidak butuh token. Untuk repo privat, buat <em>fine-grained token</em> dengan akses baca <strong>Contents</strong> untuk repo ini saja.</p></td></tr>
				</table>
				<?php submit_button( 'Simpan' ); ?>
			</form>
		</div>
		<?php
	}
}
