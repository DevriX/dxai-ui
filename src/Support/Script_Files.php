<?php
/**
 * The copy of a front-end script the plugin serves: minified where the build made one.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\Support;

/**
 * The scripts under assets/js are written by hand and ship as they are, and every visitor of a converted page downloaded
 * them with their comments: interactivity.js was 24 KB where 10 KB does the same. `npm run build` (bin/build-front.cjs)
 * writes a minified copy of each beside it, `<name>.min.js` as WordPress names its own (so load_script_textdomain() finds
 * the source's translations for it), and the release ships them.
 *
 * The readable file stays the source and what a checkout without a build runs, and SCRIPT_DEBUG asks for it the way it
 * asks WordPress for its own unminified scripts. A minified copy older than its source is never served: it would be the
 * code from before an edit.
 */
final class Script_Files {

	/**
	 * URL and version of the copy to serve for a script under assets/js/.
	 *
	 * @param string $name The file's name in assets/js/, e.g. 'interactivity.js'.
	 * @return array{url:string, ver:string}
	 */
	public static function pick( string $name ): array {
		$name   = basename( $name );
		$source = DX_UI_DIR . 'assets/js/' . $name;
		$min    = self::minified( $source );
		$path   = $min !== '' ? $min : $source;
		$time   = is_readable( $path ) ? filemtime( $path ) : false;

		return array(
			'url' => DX_UI_URL . 'assets/js/' . basename( $path ),
			'ver' => $time !== false ? (string) $time : (string) DX_UI_VERSION,
		);
	}

	/** Path of the minified copy to serve, or '' when the readable one is served. */
	private static function minified( string $source ): string {
		if ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) {
			return '';
		}
		$min = (string) preg_replace( '/\.js$/', '.min.js', $source );
		if ( ! is_readable( $min ) ) {
			return '';
		}
		$built  = filemtime( $min );
		$edited = is_readable( $source ) ? filemtime( $source ) : false;

		return $built !== false && ( $edited === false || $built >= $edited ) ? $min : '';
	}
}
