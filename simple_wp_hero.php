<?php
/*
Plugin Name: Ultimate Speed Hero Slider
Description: Hybridní slider s pokročilými optimalizacemi: vlastní image size, transient cache, lazy hydration, prefetch, drag&drop admin, neomezený počet slidů, infinity loop.
Version: 3.1.0
Author: Optimized Edition
License: GPLv2 or later
*/

if ( ! defined( 'ABSPATH' ) ) exit;

final class UltimateHeroSlider {
	const OPT_SLIDES     = 'ushs_slides';
	const OPT_SETTINGS   = 'ushs_settings';
	const TRANSIENT_HTML = 'ushs_cache_html';
	const TRANSIENT_HASH = 'ushs_cache_hash';
	const IMAGE_SIZE     = 'ushs_slide';

	private static $assets_enqueued = false;
	private static $will_render = false;

	public static function init(): void {
		add_action( 'admin_menu', [ __CLASS__, 'admin_menu' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'admin_assets' ] );

		add_shortcode( 'hero_slider', [ __CLASS__, 'shortcode' ] );

		add_action( 'wp', [ __CLASS__, 'maybe_setup_auto_front' ] );
		add_action( 'wp_head', [ __CLASS__, 'maybe_preload_first_image' ], 1 );

		register_activation_hook( __FILE__, [ __CLASS__, 'activate' ] );
		
		add_action( 'after_setup_theme', [ __CLASS__, 'register_image_size' ] );
	}

	public static function register_image_size(): void {
		add_image_size( self::IMAGE_SIZE, 1920, 1080, false );
	}

	public static function activate(): void {
		self::register_image_size();
		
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

		set_transient( self::TRANSIENT_HTML, $html, 0 );
		set_transient( self::TRANSIENT_HASH, $hash, 0 );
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
		wp_enqueue_script( 'jquery-ui-sortable' );

		wp_register_script( 'ushs-admin', '', [], '3.1.0', true );
		wp_enqueue_script( 'ushs-admin' );

		$js = <<<'JS'
(function($){
  var slideCounter = 0;

  function createSlideRow(id, link, imgUrl) {
    slideCounter++;
    var tempId = 'new_' + slideCounter;
    
    var previewHtml = imgUrl 
      ? '<img src="' + imgUrl + '" alt="" style="max-width:100%;max-height:100%;display:block">'
      : '<span style="color:#999">Prázdné</span>';

    var html = '<div class="ushs-row" data-temp-id="' + tempId + '">' +
      '<div class="ushs-drag-handle" title="Přetáhni pro změnu pořadí">☰</div>' +
      '<div class="ushs-preview">' + previewHtml + '</div>' +
      '<div class="ushs-grow">' +
        '<strong class="ushs-slide-number">Slide ' + ($('#ushs-slides-container .ushs-row').length + 1) + '</strong><br>' +
        '<input type="hidden" name="slides[' + tempId + '][id]" class="ushs-img-id" value="' + (id || '') + '">' +
        '<div class="ushs-actions">' +
          '<button type="button" class="button ushs-upload">Vybrat obrázek</button>' +
          '<button type="button" class="button ushs-remove-slide" style="color:#a00">Smazat slide</button>' +
        '</div>' +
        '<p style="margin:10px 0 0 0;">' +
          '<input class="ushs-link" type="text" name="slides[' + tempId + '][link]" value="' + (link || '') + '" placeholder="Odkaz (volitelný)">' +
        '</p>' +
      '</div>' +
    '</div>';
    
    return $(html);
  }

  function bindRow(row) {
    var $row = $(row);
    var uploadBtn = $row.find('.ushs-upload')[0];
    var removeSlideBtn = $row.find('.ushs-remove-slide')[0];
    var idInput = $row.find('.ushs-img-id')[0];
    var preview = $row.find('.ushs-preview')[0];

    function setPreview(url) {
      if (!url) {
        preview.innerHTML = '<span style="color:#999">Prázdné</span>';
        return;
      }
      preview.innerHTML = '<img src="' + url + '" alt="" style="max-width:100%;max-height:100%;display:block" />';
    }

    if (uploadBtn) {
      $(uploadBtn).off('click').on('click', function(e) {
        e.preventDefault();
        var frame = wp.media({
          title: 'Vybrat obrázek',
          multiple: false,
          library: { type: 'image' }
        });
        frame.on('select', function() {
          var att = frame.state().get('selection').first().toJSON();
          idInput.value = att.id || '';
          var url = (att.sizes && att.sizes.medium && att.sizes.medium.url) 
            ? att.sizes.medium.url 
            : (att.url || '');
          setPreview(url);
        });
        frame.open();
      });
    }

    if (removeSlideBtn) {
      $(removeSlideBtn).off('click').on('click', function(e) {
        e.preventDefault();
        if (confirm('Opravdu smazat tento slide?')) {
          $row.fadeOut(300, function() {
            $row.remove();
            renumberSlides();
          });
        }
      });
    }
  }

  function renumberSlides() {
    $('#ushs-slides-container .ushs-row').each(function(idx) {
      $(this).find('.ushs-slide-number').text('Slide ' + (idx + 1));
      var tempId = $(this).attr('data-temp-id') || idx;
      $(this).find('.ushs-img-id').attr('name', 'slides[' + tempId + '][id]');
      $(this).find('.ushs-link').attr('name', 'slides[' + tempId + '][link]');
    });
  }

  $(document).ready(function() {
    // Nastavit counter podle existujících slides
    slideCounter = $('#ushs-slides-container .ushs-row').length;

    // Přidat data-temp-id existujícím slides
    $('#ushs-slides-container .ushs-row').each(function(idx) {
      if (!$(this).attr('data-temp-id')) {
        $(this).attr('data-temp-id', idx);
      }
    });

    // Bind existující rows
    $('#ushs-slides-container .ushs-row').each(function() {
      bindRow(this);
    });

    // Sortable
    $('#ushs-slides-container').sortable({
      handle: '.ushs-drag-handle',
      placeholder: 'ushs-placeholder',
      axis: 'y',
      cursor: 'move',
      tolerance: 'pointer',
      update: function(event, ui) {
        renumberSlides();
      }
    });

    // Tlačítko pro přidání nového slide
    $('#ushs-add-slide').on('click', function(e) {
      e.preventDefault();
      var newRow = createSlideRow('', '', '');
      $('#ushs-slides-container').append(newRow);
      bindRow(newRow[0]);
      renumberSlides();
      newRow.hide().fadeIn(300);
    });
  });
})(jQuery);
JS;
		wp_add_inline_script( 'ushs-admin', $js );

		wp_register_style( 'ushs-admin', '', [], '3.1.0' );
		wp_enqueue_style( 'ushs-admin' );
		$css = <<<CSS
.ushs-admin-wrap{max-width:980px}
.ushs-card{background:#fff;border:1px solid #ccd0d4;border-radius:10px;padding:16px;margin-bottom:14px}
.ushs-row{background:#fff;border:1px solid #ccd0d4;border-radius:10px;padding:12px;margin-bottom:10px;display:flex;gap:14px;align-items:center;position:relative}
.ushs-drag-handle{cursor:move;padding:8px;font-size:18px;color:#999;flex-shrink:0}
.ushs-drag-handle:hover{color:#333}
.ushs-preview{width:160px;height:105px;background:#f0f0f1;display:flex;align-items:center;justify-content:center;overflow:hidden;border-radius:8px;flex-shrink:0}
.ushs-grow{flex:1}
.ushs-grow input[type="text"]{width:100%}
.ushs-actions{display:flex;gap:8px;align-items:center;margin-top:8px}
.ushs-placeholder{height:125px;background:#f0f0f1;border:2px dashed #ccc;border-radius:10px;margin-bottom:10px}
#ushs-slides-container .ui-sortable-helper{opacity:0.8;box-shadow:0 2px 8px rgba(0,0,0,0.2)}
.ushs-add-slide-wrap{margin-top:16px;padding-top:16px;border-top:1px solid #ddd}
CSS;
		wp_add_inline_style( 'ushs-admin', $css );
	}

	public static function admin_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) return;

		if ( isset( $_POST['ushs_save'] ) && check_admin_referer( 'ushs_save_action', 'ushs_nonce' ) ) {
			$slides = [];
			$raw_slides = isset( $_POST['slides'] ) && is_array( $_POST['slides'] ) ? $_POST['slides'] : [];

			foreach ( $raw_slides as $slide_data ) {
				if ( ! is_array( $slide_data ) ) continue;
				$id = isset( $slide_data['id'] ) ? absint( $slide_data['id'] ) : 0;
				$link = isset( $slide_data['link'] ) ? esc_url_raw( trim( (string) $slide_data['link'] ) ) : '';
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
					<h2>Slidy (přetáhni pro změnu pořadí)</h2>

					<div id="ushs-slides-container">
						<?php foreach ( $slides as $i => $slide ) :
							$id   = isset( $slide['id'] ) ? absint( $slide['id'] ) : 0;
							$link = isset( $slide['link'] ) ? esc_url( $slide['link'] ) : '';
							$img_src = $id ? wp_get_attachment_image_url( $id, 'medium' ) : '';
							?>
							<div class="ushs-row" data-temp-id="<?php echo (int) $i; ?>">
								<div class="ushs-drag-handle" title="Přetáhni pro změnu pořadí">☰</div>
								<div class="ushs-preview">
									<?php if ( $img_src ) : ?>
										<img src="<?php echo esc_url( $img_src ); ?>" alt="" style="max-width:100%;max-height:100%;display:block">
									<?php else : ?>
										<span style="color:#999">Prázdné</span>
									<?php endif; ?>
								</div>
								<div class="ushs-grow">
									<strong class="ushs-slide-number">Slide <?php echo (int) ( $i + 1 ); ?></strong><br>

									<input type="hidden" name="slides[<?php echo (int) $i; ?>][id]" class="ushs-img-id" value="<?php echo esc_attr( $id ? $id : '' ); ?>">

									<div class="ushs-actions">
										<button type="button" class="button ushs-upload">Vybrat obrázek</button>
										<button type="button" class="button ushs-remove-slide" style="color:#a00">Smazat slide</button>
									</div>

									<p style="margin:10px 0 0 0;">
										<input class="ushs-link" type="text" name="slides[<?php echo (int) $i; ?>][link]" value="<?php echo esc_attr( $link ); ?>" placeholder="Odkaz (volitelný)">
									</p>
								</div>
							</div>
						<?php endforeach; ?>
					</div>

					<div class="ushs-add-slide-wrap">
						<button type="button" id="ushs-add-slide" class="button button-secondary">+ Přidat další slide</button>
					</div>

					<p style="margin-top:20px">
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
		if ( ! self::$will_render ) return;

		$slides = self::get_slides();
		if ( empty( $slides[0]['id'] ) ) return;

		$img_id = absint( $slides[0]['id'] );
		if ( ! $img_id ) return;

		$src = wp_get_attachment_image_src( $img_id, self::IMAGE_SIZE );
		if ( empty( $src[0] ) ) return;

		$srcset = wp_get_attachment_image_srcset( $img_id, self::IMAGE_SIZE );
		$sizes  = wp_get_attachment_image_sizes( $img_id, self::IMAGE_SIZE );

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

		$cache_hash = get_transient( self::TRANSIENT_HASH );
		$cache_html = get_transient( self::TRANSIENT_HTML );

		if ( $cache_html && is_string( $cache_html ) && hash_equals( (string) $cache_hash, $hash ) ) {
			return $cache_html;
		}

		return self::build_slider_html( $slides, $settings );
	}

	private static function build_slider_html( array $slides, array $settings ): string {
		$autoplay = (int) $settings['autoplay'];
		$interval = (int) $settings['interval'];

		$aw = (int) $settings['aspect_w'];
		$ah = (int) $settings['aspect_h'];
		$mobile_square = ! empty( $settings['mobile_square'] ) ? 1 : 0;

		$slide_count = count( $slides );

		$wrap_attrs = sprintf(
			'class="ushs-wrap" data-autoplay="%d" data-interval="%d" data-aspectw="%d" data-aspecth="%d" data-mobile-square="%d" data-slide-count="%d"',
			$autoplay,
			$interval,
			$aw,
			$ah,
			$mobile_square,
			$slide_count
		);

		$slides_html = '';
		$i = 0;

		// Pro infinity loop duplikujeme poslední slide na začátek a první na konec
		$display_slides = $slides;
		if ( $slide_count > 1 ) {
			array_unshift( $display_slides, $slides[ $slide_count - 1 ] );
			$display_slides[] = $slides[0];
		}

		foreach ( $display_slides as $idx => $slide ) {
			$id = isset( $slide['id'] ) ? absint( $slide['id'] ) : 0;
			if ( ! $id ) continue;

			$link = isset( $slide['link'] ) ? esc_url( $slide['link'] ) : '';

			// První reálný slide (index 1 když máme více slidů) má eager loading
			$is_first_real = ( $slide_count > 1 && $idx === 1 ) || ( $slide_count === 1 && $idx === 0 );

			$img_attr = [
				'class'    => 'ushs-img',
				'loading'  => $is_first_real ? 'eager' : 'lazy',
				'decoding' => 'async',
				'sizes'    => '(max-width: 768px) 100vw, 100vw',
			];

			if ( $is_first_real ) {
				$img_attr['fetchpriority'] = 'high';
			}

			$img = wp_get_attachment_image( $id, self::IMAGE_SIZE, false, $img_attr );
			if ( ! $img ) continue;

			if ( $link ) {
				$img = '<a class="ushs-a" href="' . esc_url( $link ) . '">' . $img . '</a>';
			} else {
				$img = '<div class="ushs-a" role="presentation">' . $img . '</div>';
			}

			$is_clone = ( $slide_count > 1 && ( $idx === 0 || $idx === count( $display_slides ) - 1 ) );
			$clone_class = $is_clone ? ' ushs-clone' : '';

			$slides_html .= '<div class="ushs-slide' . $clone_class . '" data-img-id="' . esc_attr( $id ) . '">' . $img . '</div>';
			$i++;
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

		wp_register_style( 'ushs-front', '', [], '3.1.0' );
		wp_enqueue_style( 'ushs-front' );

		$css = <<<CSS
.ushs-wrap{position:relative;width:100%;overflow:hidden;aspect-ratio:var(--ushs-aw,16)/var(--ushs-ah,9)}
.ushs-slider{display:flex;width:100%;height:100%;overflow-x:auto;scroll-snap-type:x mandatory;scroll-behavior:smooth;-webkit-overflow-scrolling:touch;scrollbar-width:none;outline:none}
.ushs-slider.no-smooth{scroll-behavior:auto}
.ushs-slider::-webkit-scrollbar{display:none}
.ushs-slide{flex:0 0 100%;height:100%;scroll-snap-align:start;position:relative}
.ushs-a{display:block;position:absolute;inset:0}
.ushs-img{width:100%;height:100%;object-fit:cover;display:block}
.ushs-nav{position:absolute;top:50%;transform:translateY(-50%);z-index:2;border:0;background:rgba(0,0,0,0.3);color:#fff;padding:10px 14px;cursor:pointer;font-size:20px;line-height:1;border-radius:999px;opacity:0;transition:opacity 0.25s,background 0.2s}
.ushs-wrap:hover .ushs-nav,.ushs-wrap:focus-within .ushs-nav{opacity:1}
.ushs-nav:hover{background:rgba(0,0,0,0.5)}
.ushs-prev{left:10px}
.ushs-next{right:10px}
.ushs-nav:focus{outline:2px solid #fff;outline-offset:2px}
@media(max-width:768px){
  .ushs-nav{display:none}
}
CSS;

		wp_add_inline_style( 'ushs-front', $css );

		wp_register_script( 'ushs-front', '', [], '3.1.0', true );
		wp_enqueue_script( 'ushs-front' );

		$js = <<<'JS'
(function(){
  var initialized = false;
  
  function initWrap(wrap){
    if(wrap.dataset.ushsInit) return;
    wrap.dataset.ushsInit = 'true';
    
    var slider = wrap.querySelector('.ushs-slider');
    var prev = wrap.querySelector('.ushs-prev');
    var next = wrap.querySelector('.ushs-next');
    if(!slider) return;

    var aw = parseInt(wrap.getAttribute('data-aspectw')||'16',10);
    var ah = parseInt(wrap.getAttribute('data-aspecth')||'9',10);
    var mobileSquare = (wrap.getAttribute('data-mobile-square')||'0') === '1';
    var autoplay = (wrap.getAttribute('data-autoplay')||'0') === '1';
    var interval = parseInt(wrap.getAttribute('data-interval')||'5000',10);
    var slideCount = parseInt(wrap.getAttribute('data-slide-count')||'0',10);
    var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    
    var slides = slider.querySelectorAll('.ushs-slide');
    var totalSlides = slides.length;
    var hasClones = slideCount > 1;

    requestAnimationFrame(function(){
      if(aw>0 && ah>0){
        wrap.style.setProperty('--ushs-aw', aw);
        wrap.style.setProperty('--ushs-ah', ah);
      }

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

      // Pokud máme clones, nastav počáteční pozici na první reálný slide
      if(hasClones){
        slider.classList.add('no-smooth');
        slider.scrollLeft = slider.clientWidth;
        setTimeout(function(){
          slider.classList.remove('no-smooth');
        }, 50);
      }
    });

    if(interval <= 0) autoplay = false;
    if(reduced) autoplay = false;

    var isTransitioning = false;

    function getCurrentIndex(){
      var w = slider.clientWidth || 1;
      return Math.round(slider.scrollLeft / w);
    }

    function scrollToIndex(idx, smooth){
      var w = slider.clientWidth || 0;
      if(!w) return;
      
      if(smooth === false){
        slider.classList.add('no-smooth');
      }
      
      slider.scrollLeft = idx * w;
      
      if(smooth === false){
        setTimeout(function(){
          slider.classList.remove('no-smooth');
        }, 50);
      }
    }

    function handleInfiniteLoop(){
      if(!hasClones) return;
      
      var current = getCurrentIndex();
      
      // Pokud jsme na prvním clone (index 0), skočíme na poslední reálný slide
      if(current === 0){
        isTransitioning = true;
        setTimeout(function(){
          scrollToIndex(slideCount, false);
          isTransitioning = false;
        }, 300);
      }
      // Pokud jsme na posledním clone (index slideCount+1), skočíme na první reálný slide
      else if(current === slideCount + 1){
        isTransitioning = true;
        setTimeout(function(){
          scrollToIndex(1, false);
          isTransitioning = false;
        }, 300);
      }
    }

    function scrollByDir(dir){
      var current = getCurrentIndex();
      scrollToIndex(current + dir, true);
      setTimeout(handleInfiniteLoop, 350);
    }

    function prefetchNext(){
      var current = getCurrentIndex();
      var nextIdx = current + 1;
      if(nextIdx < totalSlides && slides[nextIdx]){
        var nextSlide = slides[nextIdx];
        var img = nextSlide.querySelector('img');
        if(img && img.loading === 'lazy' && !img.complete){
          img.loading = 'eager';
        }
      }
    }

    if(prev) prev.addEventListener('click', function(){ 
      if(isTransitioning) return;
      stop(); 
      scrollByDir(-1); 
      start(); 
      prefetchNext(); 
    });
    
    if(next) next.addEventListener('click', function(){ 
      if(isTransitioning) return;
      stop(); 
      scrollByDir(1); 
      start(); 
      prefetchNext(); 
    });

    var timer = null;
    
    function tick(){
      if(isTransitioning) return;
      scrollByDir(1);
      prefetchNext();
    }
    
    function start(){
      if(!autoplay) return;
      stop();
      timer = window.setInterval(tick, Math.max(800, interval));
    }
    
    function stop(){
      if(timer){ window.clearInterval(timer); timer = null; }
    }

    // Sledovat scroll pro infinity loop
    var scrollTimeout;
    slider.addEventListener('scroll', function(){
      clearTimeout(scrollTimeout);
      scrollTimeout = setTimeout(function(){
        if(!isTransitioning){
          handleInfiniteLoop();
        }
      }, 150);
      
      if(!autoplay) prefetchNext();
    }, { passive: true });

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
    if(initialized) return;
    initialized = true;
    var wraps = document.querySelectorAll('.ushs-wrap');
    for(var i=0;i<wraps.length;i++) initWrap(wraps[i]);
  }

  if('IntersectionObserver' in window){
    var lazyObs = new IntersectionObserver(function(entries){
      entries.forEach(function(entry){
        if(entry.isIntersecting){
          initAll();
          lazyObs.disconnect();
        }
      });
    }, { rootMargin: '200px' });
    
    document.addEventListener('DOMContentLoaded', function(){
      var wraps = document.querySelectorAll('.ushs-wrap');
      if(wraps.length > 0){
        wraps.forEach(function(w){ lazyObs.observe(w); });
      }
    });
  } else {
    if(document.readyState === 'loading'){
      document.addEventListener('DOMContentLoaded', initAll);
    } else {
      initAll();
    }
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