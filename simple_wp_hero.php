<?php
/*
Plugin Name: Ultimate Speed Hero Slider
Description: Hybridní slider: admin s Media Uploaderem, frontend CSS Scroll Snap + malý JS pro šipky a volitelný autoplay. Podmíněné načítání assetů, cache hotového HTML, preload jen při auto vložení na HP.
Version: 2.1.0
Author: Webklient.cz
License: GPLv2 or later
*/

if ( ! defined( 'ABSPATH' ) ) exit;

final class UltimateHeroSlider {
	const OPT_SLIDES     = 'ushs_slides';
	const OPT_SETTINGS   = 'ushs_settings';
	const OPT_CACHE_HTML = 'ushs_cache_html';
	const OPT_CACHE_HASH = 'ushs_cache_hash';

	private static $assets_enqueued = false;
	private static $will_render = false;

	public static function init(): void {
		add_action( 'admin_menu', [ __CLASS__, 'admin_menu' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'admin_assets' ] );

		add_shortcode( 'hero_slider', [ __CLASS__, 'shortcode' ] );

		add_action( 'wp', [ __CLASS__, 'maybe_setup_auto_front' ] );
		add_action( 'wp_head', [ __CLASS__, 'maybe_preload_first_image' ], 1 );

		register_activation_hook( __FILE__, [ __CLASS__, 'activate' ] );
	}

	public static function activate(): void {
		if ( get_option( self::OPT_SLIDES, null ) === null ) {
			update_option( self::OPT_SLIDES, [] );
		}
		if ( get_option( self::OPT_SETTINGS, null ) === null ) {
			update_option( self::OPT_SETTINGS, [
				'auto_on_front' => 0,
				'autoplay'      => 0,
				'interval'      => 5000,
				'aspect_w'      => 16,
				'aspect_h'      => 9,
				'mobile_square' => 1,
			] );
		}
		self::rebuild_cache();
	}

	/* =========================
	 * Settings helpers
	 * ========================= */

	private static function get_slides(): array {
		$slides = get_option( self::OPT_SLIDES, [] );
		return is_array( $slides ) ? $slides : [];
	}

	private static function get_settings(): array {
		$defaults = [
			'auto_on_front' => 0,
			'autoplay'      => 0,
			'interval'      => 5000,
			'aspect_w'      => 16,
			'aspect_h'      => 9,
			'mobile_square' => 1,
		];
		$s = get_option( self::OPT_SETTINGS, [] );
		if ( ! is_array( $s ) ) $s = [];
		$s = array_merge( $defaults, $s );

		$s['auto_on_front'] = ! empty( $s['auto_on_front'] ) ? 1 : 0;
		$s['autoplay']      = ! empty( $s['autoplay'] ) ? 1 : 0;

		$s['interval'] = self::clamp_int( $s['interval'], 0, 30000 );
		if ( $s['interval'] === 0 ) $s['autoplay'] = 0;

		$s['aspect_w'] = self::clamp_int( $s['aspect_w'], 1, 64 );
		$s['aspect_h'] = self::clamp_int( $s['aspect_h'], 1, 64 );

		$s['mobile_square'] = ! empty( $s['mobile_square'] ) ? 1 : 0;

		return $s;
	}

	private static function clamp_int( $val, int $min, int $max ): int {
		$val = is_scalar( $val ) ? (int) preg_replace( '/[^0-9]/', '', (string) $val ) : 0;
		if ( $val < $min ) return $min;
		if ( $val > $max ) return $max;
		return $val;
	}

	private static function slides_hash( array $slides, array $settings ): string {
		return sha1( wp_json_encode( [ $slides, $settings ] ) );
	}

	public static function rebuild_cache(): void {
		$slides = self::get_slides();
		$settings = self::get_settings();
		$hash = self::slides_hash( $slides, $settings );

		$html = self::build_slider_html( $slides, $settings );

		update_option( self::OPT_CACHE_HTML, $html );
		update_option( self::OPT_CACHE_HASH, $hash );
	}

	/* =========================
	 * Admin
	 * ========================= */

	public static function admin_menu(): void {
		add_options_page(
			'Hero Slider',
			'Hero Slider',
			'manage_options',
			'ultimate-hero-slider',
			[ __CLASS__, 'admin_page' ]
		);
	}

	public static function admin_assets( string $hook ): void {
		if ( $hook !== 'settings_page_ultimate-hero-slider' ) return;

		wp_enqueue_media();

		wp_register_script( 'ushs-admin', '', [], '2.1.0', true );
		wp_enqueue_script( 'ushs-admin' );

		$js = <<<JS
(function(){
  function qs(sel, el){ return (el||document).querySelector(sel); }
  function qsa(sel, el){ return Array.prototype.slice.call((el||document).querySelectorAll(sel)); }

  function bindRow(row){
    var uploadBtn = qs('.ushs-upload', row);
    var removeBtn = qs('.ushs-remove', row);
    var idInput   = qs('.ushs-img-id', row);
    var preview   = qs('.ushs-preview', row);

    function setPreview(url){
      if(!url){ preview.innerHTML = '<span style="color:#999">Prázdné</span>'; return; }
      preview.innerHTML = '<img src="'+url+'" alt="" style="max-width:100%;max-height:100%;display:block" />';
    }

    if(uploadBtn){
      uploadBtn.addEventListener('click', function(e){
        e.preventDefault();
        var frame = wp.media({ title: 'Vybrat obrázek', multiple: false, library: { type: 'image' } });
        frame.on('select', function(){
          var att = frame.state().get('selection').first().toJSON();
          idInput.value = att.id || '';
          var url = (att.sizes && att.sizes.medium && att.sizes.medium.url) ? att.sizes.medium.url : (att.url || '');
          setPreview(url);
        });
        frame.open();
      });
    }

    if(removeBtn){
      removeBtn.addEventListener('click', function(e){
        e.preventDefault();
        idInput.value = '';
        qs('.ushs-link', row).value = '';
        setPreview('');
      });
    }
  }

  document.addEventListener('DOMContentLoaded', function(){
    qsa('.ushs-row').forEach(bindRow);
  });
})();
JS;
		wp_add_inline_script( 'ushs-admin', $js );

		wp_register_style( 'ushs-admin', '', [], '2.1.0' );
		wp_enqueue_style( 'ushs-admin' );
		$css = <<<CSS
.ushs-admin-wrap{max-width:980px}
.ushs-card{background:#fff;border:1px solid #ccd0d4;border-radius:10px;padding:16px;margin-bottom:14px}
.ushs-row{background:#fff;border:1px solid #ccd0d4;border-radius:10px;padding:12px;margin-bottom:10px;display:flex;gap:14px;align-items:center}
.ushs-preview{width:160px;height:105px;background:#f0f0f1;display:flex;align-items:center;justify-content:center;overflow:hidden;border-radius:8px}
.ushs-grow{flex:1}
.ushs-grow input[type="text"]{width:100%}
.ushs-actions{display:flex;gap:8px;align-items:center;margin-top:8px}
CSS;
		wp_add_inline_style( 'ushs-admin', $css );
	}

	public static function admin_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) return;

		if ( isset( $_POST['ushs_save'] ) && check_admin_referer( 'ushs_save_action', 'ushs_nonce' ) ) {
			$slides = [];
			$raw_slides = isset( $_POST['slides'] ) && is_array( $_POST['slides'] ) ? $_POST['slides'] : [];

			for ( $i = 0; $i < 5; $i++ ) {
				$id = isset( $raw_slides[ $i ]['id'] ) ? absint( $raw_slides[ $i ]['id'] ) : 0;
				$link = isset( $raw_slides[ $i ]['link'] ) ? esc_url_raw( trim( (string) $raw_slides[ $i ]['link'] ) ) : '';
				if ( $id > 0 ) {
					$slides[] = [ 'id' => $id, 'link' => $link ];
				}
			}
			update_option( self::OPT_SLIDES, $slides );

			$raw_settings = isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ? $_POST['settings'] : [];
			$settings = self::get_settings();

			$settings['auto_on_front'] = ! empty( $raw_settings['auto_on_front'] ) ? 1 : 0;
			$settings['autoplay']      = ! empty( $raw_settings['autoplay'] ) ? 1 : 0;
			$settings['interval']      = self::clamp_int( $raw_settings['interval'] ?? $settings['interval'], 0, 30000 );

			$settings['aspect_w']      = self::clamp_int( $raw_settings['aspect_w'] ?? $settings['aspect_w'], 1, 64 );
			$settings['aspect_h']      = self::clamp_int( $raw_settings['aspect_h'] ?? $settings['aspect_h'], 1, 64 );
			$settings['mobile_square'] = ! empty( $raw_settings['mobile_square'] ) ? 1 : 0;

			if ( $settings['interval'] === 0 ) $settings['autoplay'] = 0;

			update_option( self::OPT_SETTINGS, $settings );

			self::rebuild_cache();

			echo '<div class="notice notice-success is-dismissible"><p>Uloženo.</p></div>';
		}

		$slides = self::get_slides();
		$settings = self::get_settings();
		?>
		<div class="wrap ushs-admin-wrap">
			<h1>Ultimate Speed Hero Slider</h1>

			<form method="post">
				<?php wp_nonce_field( 'ushs_save_action', 'ushs_nonce' ); ?>

				<div class="ushs-card">
					<h2>Nastavení</h2>

					<p>
						<label>
							<input type="checkbox" name="settings[auto_on_front]" value="1" <?php checked( 1, $settings['auto_on_front'] ); ?>>
							Automaticky vložit na úvodní stránku (bez shortcodu)
						</label>
					</p>

					<p>
						<label style="margin-right:16px;">
							<input type="checkbox" name="settings[autoplay]" value="1" <?php checked( 1, $settings['autoplay'] ); ?>>
							Autoplay
						</label>
						<label>
							Interval (ms):
							<input type="number" name="settings[interval]" value="<?php echo esc_attr( (int) $settings['interval'] ); ?>" style="width:110px">
						</label>
					</p>

					<p>
						<label>
							Aspect ratio:
							<input type="number" name="settings[aspect_w]" value="<?php echo esc_attr( (int) $settings['aspect_w'] ); ?>" style="width:70px"> :
							<input type="number" name="settings[aspect_h]" value="<?php echo esc_attr( (int) $settings['aspect_h'] ); ?>" style="width:70px">
						</label>
						<label style="margin-left:16px;">
							<input type="checkbox" name="settings[mobile_square]" value="1" <?php checked( 1, $settings['mobile_square'] ); ?>>
							Na mobilu 1:1
						</label>
					</p>

					<p>Shortcode: <code>[hero_slider]</code></p>
					<p>Šablona: <code>&lt;?php if ( function_exists('display_hero_slider') ) display_hero_slider(); ?&gt;</code></p>
				</div>

				<div class="ushs-card">
					<h2>Slidy (max 5)</h2>

					<?php for ( $i = 0; $i < 5; $i++ ) :
						$id   = isset( $slides[ $i ]['id'] ) ? absint( $slides[ $i ]['id'] ) : 0;
						$link = isset( $slides[ $i ]['link'] ) ? esc_url( $slides[ $i ]['link'] ) : '';
						$img_src = $id ? wp_get_attachment_image_url( $id, 'medium' ) : '';
						?>
						<div class="ushs-row">
							<div class="ushs-preview">
								<?php if ( $img_src ) : ?>
									<img src="<?php echo esc_url( $img_src ); ?>" alt="" style="max-width:100%;max-height:100%;display:block">
								<?php else : ?>
									<span style="color:#999">Prázdné</span>
								<?php endif; ?>
							</div>
							<div class="ushs-grow">
								<strong>Slide <?php echo (int) ( $i + 1 ); ?></strong><br>

								<input type="hidden" name="slides[<?php echo (int) $i; ?>][id]" class="ushs-img-id" value="<?php echo esc_attr( $id ? $id : '' ); ?>">

								<div class="ushs-actions">
									<button type="button" class="button ushs-upload">Vybrat obrázek</button>
									<button type="button" class="button ushs-remove" style="color:#a00">Smazat</button>
								</div>

								<p style="margin:10px 0 0 0;">
									<input class="ushs-link" type="text" name="slides[<?php echo (int) $i; ?>][link]" value="<?php echo esc_attr( $link ); ?>" placeholder="Odkaz (volitelný)">
								</p>
							</div>
						</div>
					<?php endfor; ?>

					<p>
						<button type="submit" name="ushs_save" class="button button-primary button-large">Uložit změny</button>
					</p>
				</div>
			</form>
		</div>
		<?php
	}

	/* =========================
	 * Frontend
	 * ========================= */

	public static function maybe_setup_auto_front(): void {
		$s = self::get_settings();
		if ( empty( $s['auto_on_front'] ) ) return;
		if ( ! is_front_page() ) return;

		self::$will_render = true;

		if ( has_action( 'wp_body_open' ) ) {
			add_action( 'wp_body_open', [ __CLASS__, 'echo_slider' ], 5 );
		} else {
			add_action( 'wp_footer', [ __CLASS__, 'echo_slider' ], 1 );
		}

		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ], 1 );
	}

	public static function maybe_preload_first_image(): void {
		// Preload děláme jen když víme předem, že slider na stránce bude (auto front).
		if ( ! self::$will_render ) return;

		$slides = self::get_slides();
		if ( empty( $slides[0]['id'] ) ) return;

		$img_id = absint( $slides[0]['id'] );
		if ( ! $img_id ) return;

		$src = wp_get_attachment_image_src( $img_id, 'full' );
		if ( empty( $src[0] ) ) return;

		$srcset = wp_get_attachment_image_srcset( $img_id, 'full' );
		$sizes  = wp_get_attachment_image_sizes( $img_id, 'full' );

		echo '<link rel="preload" as="image" href="' . esc_url( $src[0] ) . '" fetchpriority="high"';
		if ( $srcset ) echo ' imagesrcset="' . esc_attr( $srcset ) . '"';
		if ( $sizes )  echo ' imagesizes="' . esc_attr( $sizes ) . '"';
		echo ">\n";
	}

	public static function shortcode( $atts = [] ): string {
		self::enqueue_assets();
		return self::get_slider_html();
	}

	public static function echo_slider(): void {
		self::enqueue_assets();
		echo self::get_slider_html();
	}

	public static function get_slider_html(): string {
		$slides = self::get_slides();
		if ( empty( $slides ) ) return '';

		$settings = self::get_settings();
		$hash = self::slides_hash( $slides, $settings );

		$cache_hash = (string) get_option( self::OPT_CACHE_HASH, '' );
		$cache_html = (string) get_option( self::OPT_CACHE_HTML, '' );

		if ( $cache_html && hash_equals( $cache_hash, $hash ) ) {
			return $cache_html;
		}

		return self::build_slider_html( $slides, $settings );
	}

	private static function build_slider_html( array $slides, array $settings ): string {
		$out = [];

		$autoplay = (int) $settings['autoplay'];
		$interval = (int) $settings['interval'];

		$aw = (int) $settings['aspect_w'];
		$ah = (int) $settings['aspect_h'];
		$mobile_square = ! empty( $settings['mobile_square'] ) ? 1 : 0;

		$wrap_attrs = sprintf(
			'class="ushs-wrap" data-autoplay="%d" data-interval="%d" data-aspectw="%d" data-aspecth="%d" data-mobile-square="%d"',
			$autoplay,
			$interval,
			$aw,
			$ah,
			$mobile_square
		);

		$slides_html = '';
		$i = 0;

		foreach ( $slides as $slide ) {
			$id = isset( $slide['id'] ) ? absint( $slide['id'] ) : 0;
			if ( ! $id ) continue;

			$link = isset( $slide['link'] ) ? esc_url( $slide['link'] ) : '';

			$img_attr = [
				'class'    => 'ushs-img',
				'loading'  => $i === 0 ? 'eager' : 'lazy',
				'decoding' => 'async',
				'sizes'    => '100vw',
			];

			if ( $i === 0 ) {
				$img_attr['fetchpriority'] = 'high';
			}

			$img = wp_get_attachment_image( $id, 'full', false, $img_attr );
			if ( ! $img ) continue;

			if ( $link ) {
				$img = '<a class="ushs-a" href="' . esc_url( $link ) . '">' . $img . '</a>';
			} else {
				$img = '<div class="ushs-a" role="presentation">' . $img . '</div>';
			}

			$slides_html .= '<div class="ushs-slide">' . $img . '</div>';
			$i++;
			if ( $i >= 5 ) break;
		}

		if ( $slides_html === '' ) return '';

		$html  = '<div ' . $wrap_attrs . '>';
		$html .= '<button class="ushs-nav ushs-prev" type="button" aria-label="Zpět">&#10094;</button>';
		$html .= '<div class="ushs-slider" tabindex="0">' . $slides_html . '</div>';
		$html .= '<button class="ushs-nav ushs-next" type="button" aria-label="Vpřed">&#10095;</button>';
		$html .= '</div>';

		return $html;
	}

	public static function enqueue_assets(): void {
		if ( self::$assets_enqueued ) return;
		self::$assets_enqueued = true;

		wp_register_style( 'ushs-front', '', [], '2.1.0' );
		wp_enqueue_style( 'ushs-front' );

		$css = <<<CSS
.ushs-wrap{position:relative;width:100%;overflow:hidden;aspect-ratio:var(--ushs-aw,16)/var(--ushs-ah,9)}
.ushs-slider{display:flex;width:100%;height:100%;overflow-x:auto;scroll-snap-type:x mandatory;scroll-behavior:smooth;-webkit-overflow-scrolling:touch;scrollbar-width:none;outline:none}
.ushs-slider::-webkit-scrollbar{display:none}
.ushs-slide{flex:0 0 100%;height:100%;scroll-snap-align:start;position:relative}
.ushs-a{display:block;position:absolute;inset:0}
.ushs-img{width:100%;height:100%;object-fit:cover;display:block}
.ushs-nav{position:absolute;top:50%;transform:translateY(-50%);z-index:2;border:0;background:rgba(0,0,0,0.3);color:#fff;padding:10px 14px;cursor:pointer;font-size:20px;line-height:1;border-radius:999px;opacity:0;transition:opacity 0.25s}
.ushs-wrap:hover .ushs-nav,.ushs-wrap:focus-within .ushs-nav{opacity:1}
.ushs-prev{left:10px}
.ushs-next{right:10px}
.ushs-nav:focus{outline:2px solid #fff;outline-offset:2px}
@media(max-width:768px){
  .ushs-nav{display:none}
}
CSS;

		wp_add_inline_style( 'ushs-front', $css );

		wp_register_script( 'ushs-front', '', [], '2.1.0', true );
		wp_enqueue_script( 'ushs-front' );

		$js = <<<JS
(function(){
  function initWrap(wrap){
    var slider = wrap.querySelector('.ushs-slider');
    var prev = wrap.querySelector('.ushs-prev');
    var next = wrap.querySelector('.ushs-next');
    if(!slider) return;

    var aw = parseInt(wrap.getAttribute('data-aspectw')||'16',10);
    var ah = parseInt(wrap.getAttribute('data-aspecth')||'9',10);
    if(aw>0 && ah>0){
      wrap.style.setProperty('--ushs-aw', aw);
      wrap.style.setProperty('--ushs-ah', ah);
    }

    var mobileSquare = (wrap.getAttribute('data-mobile-square')||'0') === '1';
    if(mobileSquare){
      var mq = window.matchMedia && window.matchMedia('(max-width: 768px)');
      if(mq && mq.matches){
        wrap.style.aspectRatio = '1 / 1';
      }
      if(mq && mq.addEventListener){
        mq.addEventListener('change', function(e){
          wrap.style.aspectRatio = e.matches ? '1 / 1' : (aw+' / '+ah);
        });
      }
    }

    function scrollByDir(dir){
      var w = slider.clientWidth || 0;
      if(!w) return;
      slider.scrollBy({ left: dir * w, behavior: 'smooth' });
    }

    if(prev) prev.addEventListener('click', function(){ stop(); scrollByDir(-1); start(); });
    if(next) next.addEventListener('click', function(){ stop(); scrollByDir( 1); start(); });

    var autoplay = (wrap.getAttribute('data-autoplay')||'0') === '1';
    var interval = parseInt(wrap.getAttribute('data-interval')||'5000',10);
    if(interval <= 0) autoplay = false;

    var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if(reduced) autoplay = false;

    var timer = null;

    function atEnd(){
      return (slider.scrollLeft + slider.clientWidth) >= (slider.scrollWidth - 5);
    }
    function tick(){
      if(atEnd()){
        slider.scrollTo({ left: 0, behavior: 'smooth' });
      } else {
        scrollByDir(1);
      }
    }
    function start(){
      if(!autoplay) return;
      stop();
      timer = window.setInterval(tick, Math.max(800, interval));
    }
    function stop(){
      if(timer){ window.clearInterval(timer); timer = null; }
    }

    if(autoplay){
      if('IntersectionObserver' in window){
        var obs = new IntersectionObserver(function(entries){
          if(entries[0] && entries[0].isIntersecting) start();
          else stop();
        }, { threshold: 0.5 });
        obs.observe(wrap);
      } else {
        start();
      }

      slider.addEventListener('touchstart', stop, { passive: true });
      wrap.addEventListener('mouseenter', stop);
      wrap.addEventListener('mouseleave', start);
      wrap.addEventListener('focusin', stop);
      wrap.addEventListener('focusout', start);
    }
  }

  function initAll(){
    var wraps = document.querySelectorAll('.ushs-wrap');
    for(var i=0;i<wraps.length;i++) initWrap(wraps[i]);
  }

  if(document.readyState === 'loading'){
    document.addEventListener('DOMContentLoaded', initAll);
  } else {
    initAll();
  }
})();
JS;

		wp_add_inline_script( 'ushs-front', $js );
	}
}

UltimateHeroSlider::init();

/**
 * Template tag bez instanciace třídy (nepřidává znovu hooky).
 */
function display_hero_slider(): void {
	if ( class_exists( 'UltimateHeroSlider' ) ) {
		UltimateHeroSlider::echo_slider();
	}
}
