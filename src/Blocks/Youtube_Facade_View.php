<?php
/**
 * The script and styles of a YouTube facade, on the pages whose theme does not bring them.
 *
 * @package DX_UI\Blocks
 */

declare(strict_types=1);

namespace DX_UI\Blocks;

use DX_UI\Theme\Capabilities;
use DX_UI\Theme\Theme_Compat;

/**
 * A YouTube video is added as a facade (Compiler\Video_Facade): a box with the video's thumbnail and a play button that becomes the player
 * when it is pressed. Drawing it and swapping the player in is the theme's job in the team's example — the American Restoration theme
 * has the script and the styles — but there are two kinds of page where the theme's are not there:
 *
 *  - a converted page (the plugin's blank template): the theme's scripts and styles are detached from it (Theme_Compat), the American
 *    Restoration theme's among them;
 *  - a site on another theme.
 *
 * On those the plugin's own copy (assets/js/youtube-facade.js and assets/css/youtube-facade.css) is printed, and only on a page that has a
 * facade (an HTML block with one, as it is rendered). On a page of a theme that has them it is not printed at all. The two work together
 * if both are loaded.
 */
final class Youtube_Facade_View {

	public const HANDLE = 'dx-ui-youtube-facade';

	public function register(): void {
		add_action( 'init', array( $this, 'register_assets' ) );
		add_filter( 'render_block_core/html', array( $this, 'on_render' ), 10, 1 );
	}

	public function register_assets(): void {
		wp_register_style( self::HANDLE, DX_UI_URL . 'assets/css/youtube-facade.css', array(), DX_UI_VERSION );
		$js = \DX_UI\Support\Script_Files::pick( 'youtube-facade.js' );
		wp_register_script( self::HANDLE, $js['url'], array(), $js['ver'], true );
	}

	/**
	 * Whether the theme draws the facade on this page (Capabilities::brings(): the theme says so with the `dxui-youtube-facade` support, or
	 * its adapter knows it does). Not on a converted page, whatever the theme (it is detached from it).
	 */
	public static function theme_handles(): bool {
		$can = ! Theme_Compat::is_converted_page() && Capabilities::brings( 'video-facade' );

		/**
		 * Whether the active theme brings the facade's script and styles on this page. On, the plugin prints neither.
		 *
		 * @param bool $can The theme is known to, and the page is not a converted one.
		 */
		return (bool) apply_filters( 'dx_ui_theme_has_youtube_facade', $can );
	}

	/**
	 * A rendered HTML block that holds a facade: the script and the styles are asked for (WordPress prints them in the footer).
	 *
	 * @param string $content The block's HTML.
	 */
	public function on_render( $content ): string {
		$content = (string) $content;
		if ( str_contains( $content, 'youtube-facade' ) && ! self::theme_handles() ) {
			wp_enqueue_style( self::HANDLE );
			wp_enqueue_script( self::HANDLE );
		}

		return $content;
	}
}
