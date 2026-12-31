<?php
/**
 * The pictures of the plugin's own blocks get their sizes from WordPress, as an Image block's do.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\Media;

use DX_UI\Seo\Page_Meta;

/**
 * WordPress gives a picture its width, height, `srcset` and `sizes` when it knows which attachment it is: the `wp-image-<id>` class an
 * Image block writes (wp_filter_content_tags()). A design's pictures in the plugin's own blocks (`dx-ui/box` written as an <img>: a
 * hero's full-width background, a card's photo, an icon) carry only their address, so a phone loaded the whole file: Five Star's hero,
 * 2400 px wide, on a 412 px screen — "Properly size images", 539 KiB (docs/PLAN-PERFECT-PAGES.md, T5.1). On a design's page, a picture
 * without that class and without a srcset of its own, whose address is an attachment of this site (or one of its sizes), gets the
 * class while the block renders; WordPress does the rest when it filters the content, as for any Image block — and the width and
 * height it writes keep the room of a picture that loads lazily. `dx_ui_image_sizes` turns it off.
 *
 * Which attachment an address is, WordPress finds with a query that reads the record of every file in the media library
 * (attachment_url_to_postid(), whose `meta_value` has no index), and remembers it nowhere. The page remembers it (IDS_META): a
 * view reads the attachments its pictures were in two queries, checks that each is still that address's picture, and looks up
 * only an address that is not, or that is new.
 */
final class Image_Sizes {

	/** Post meta: a page's picture addresses and the attachment each is (0: none), with what they were read for (key()). */
	public const IDS_META = '_dx_ui_image_ids';

	/** @var array<string, int> Address => attachment, for this request. */
	private static array $ids = array();

	/** @var int The page whose addresses $seen holds. */
	private static int $page = 0;

	/** @var array<string, int> The page's addresses that are in the uploads, and the attachment each is. */
	private static array $seen = array();

	/** @var bool Whether the page has an address it does not remember yet. */
	private static bool $dirty = false;

	public function register(): void {
		add_filter( 'render_block', array( self::class, 'tag' ), 9, 2 );
		add_filter( 'the_content', array( self::class, 'remember' ), PHP_INT_MAX );
	}

	/**
	 * A block's own pictures with the class that names their attachment.
	 *
	 * @param string|mixed               $html
	 * @param array<string, mixed>|mixed $block
	 * @return string|mixed
	 */
	public static function tag( $html, $block ) {
		// A block's own markup only: a block with inner blocks has their pictures in theirs, already seen.
		if ( ! is_string( $html ) || stripos( $html, '<img' ) === false || ! is_array( $block ) || ! empty( $block['innerBlocks'] ) || ! self::applies() ) {
			return $html;
		}
		self::recall( (int) get_queried_object_id() );
		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			if ( preg_match( '/(?:^|\s)wp-image-\d+(?:\s|$)/', (string) $tags->get_attribute( 'class' ) ) === 1 || $tags->get_attribute( 'srcset' ) !== null ) {
				continue;
			}
			$src = (string) $tags->get_attribute( 'src' );
			$id  = self::attachment( $src );
			self::note( $src, $id );
			if ( $id < 1 ) {
				continue;
			}
			$tags->add_class( 'wp-image-' . $id );
			$size = self::drawn_size( $id, $src, (string) $tags->get_attribute( 'style' ), (string) $tags->get_attribute( 'class' ) );
			if ( null !== $size ) {
				$tags->set_attribute( 'width', (string) $size[0] );
				$tags->set_attribute( 'height', (string) $size[1] );
			}
		}

		return $tags->get_updated_html();
	}

	/**
	 * The width and height to write on a picture whose design says how big it is drawn, or null when it does not say.
	 *
	 * WordPress writes the file's own size when a tag has none, and from it `sizes` ("(max-width: 1440px) 100vw, 1440px") and,
	 * for the first pictures of a page, `fetchpriority="high"` by their area. A logo drawn 96 px high from a 1440 × 1000 file
	 * then asked a phone for a file a screen wide and took the page's high priority from its real first picture; an icon drawn
	 * 30 px did the same. The design says how big it draws a picture: its own style (`height:96px;width:auto`, the largest of a
	 * `clamp()`, a `max-width`) or its utility classes (`h-8 w-auto`, `size-10`, `w-[200px]`, the largest of its breakpoints).
	 * The size written keeps the file's proportions, so WordPress offers the same scaled files (a cropped one has other
	 * proportions and is never offered), and is the smallest that covers the drawn box, so no screen gets a picture too small; it
	 * is never more than the file. A width and height the design wrote (often the file's) give way to it. A picture whose size is
	 * the space it is in (`w-full`, `width:100%`) says nothing, and keeps what WordPress writes.
	 *
	 * @return array{0:int, 1:int}|null
	 */
	public static function drawn_size( int $id, string $src, string $style, string $class ): ?array {
		$file = self::file_size( $id, $src );
		if ( null === $file ) {
			return null;
		}
		$from_style = self::style_box( $style );
		$from_class = self::class_box( $class );
		$box        = array( null, null );
		$auto       = array( null, null );
		foreach ( array( 0, 1 ) as $i ) {
			// A style on the element is stronger than a class, dimension by dimension.
			$side = null !== $from_style[ $i ]['state'] ? $from_style[ $i ] : $from_class[ $i ];
			$max  = $from_style[ $i ]['max'] ?? $from_class[ $i ]['max'];
			if ( 'px' === $side['state'] ) {
				$box[ $i ] = (float) $side['px'];
			} elseif ( 'fluid' === $side['state'] ) {
				// As wide as the space it is in: only a maximum the design set says how big that is.
				if ( null === $max ) {
					return null;
				}
				$box[ $i ] = $max;
			} else {
				// Auto, or not said: it follows the other dimension, within a maximum the design set.
				$auto[ $i ] = $max;
			}
		}
		if ( null === $box[0] && null === $box[1] ) {
			// Neither is set: only maxima say how big it can be.
			$box = $auto;
		}
		if ( null === $box[0] && null === $box[1] ) {
			return null;
		}
		$scale = max( null === $box[0] ? 0.0 : $box[0] / $file[0], null === $box[1] ? 0.0 : $box[1] / $file[1] );
		$scale = min( 1.0, $scale );
		if ( $scale <= 0.0 ) {
			return null;
		}

		return array( max( 1, (int) ceil( $file[0] * $scale - 0.01 ) ), max( 1, (int) ceil( $file[1] * $scale - 0.01 ) ) );
	}

	/**
	 * The width and height of the file a picture shows: the attachment's, or the one of its sizes its address names.
	 *
	 * @return array{0:int, 1:int}|null
	 */
	private static function file_size( int $id, string $src ): ?array {
		$meta = wp_get_attachment_metadata( $id );
		if ( ! is_array( $meta ) || empty( $meta['width'] ) || empty( $meta['height'] ) ) {
			return null;
		}
		$name = wp_basename( (string) strtok( $src, '?#' ) );
		foreach ( $meta['sizes'] ?? array() as $size ) {
			if ( $size['file'] === $name ) {
				return array( (int) $size['width'], (int) $size['height'] );
			}
		}

		return array( (int) $meta['width'], (int) $meta['height'] );
	}

	/**
	 * How an element's own style sizes it, dimension by dimension: a length in pixels (`px`), `auto`, anything else (`fluid`: a
	 * percentage, a viewport unit, a calc()), or nothing (state null); and a maximum in pixels it sets, if any.
	 *
	 * @return array{0:array{state:string|null, px:float|null, max:float|null}, 1:array{state:string|null, px:float|null, max:float|null}}
	 */
	private static function style_box( string $style ): array {
		$props = array();
		foreach ( explode( ';', $style ) as $declaration ) {
			$parts = explode( ':', $declaration, 2 );
			if ( count( $parts ) === 2 ) {
				$props[ strtolower( trim( $parts[0] ) ) ] = strtolower( trim( (string) preg_replace( '/\s*!important\s*$/i', '', $parts[1] ) ) );
			}
		}
		$box = array();
		foreach ( array( 0 => 'width', 1 => 'height' ) as $i => $prop ) {
			$value     = $props[ $prop ] ?? null;
			$px        = null === $value ? null : self::px( $value );
			$box[ $i ] = array(
				'state' => null === $value ? null : ( null !== $px ? 'px' : ( 'auto' === $value ? 'auto' : 'fluid' ) ),
				'px'    => $px,
				'max'   => self::px( $props[ 'max-' . $prop ] ?? '' ),
			);
		}

		return $box;
	}

	/** A length in pixels: px, rem (16 px), or the largest a clamp() allows; null for any other. */
	private static function px( string $value ): ?float {
		if ( preg_match( '/^clamp\(.*,\s*([^,()]+)\)$/', $value, $m ) === 1 ) {
			$value = trim( $m[1] );
		}
		if ( preg_match( '/^(\d+(?:\.\d+)?|\.\d+)(px|rem)$/', $value, $m ) !== 1 ) {
			return null;
		}
		$n = (float) $m[1] * ( 'rem' === $m[2] ? 16 : 1 );

		return $n > 0 ? $n : null;
	}

	/**
	 * How an element's utility classes size it, dimension by dimension, at any screen width: the largest length in pixels they
	 * set (`px`), `auto`, any other size (`fluid`: w-full, w-1/2, w-screen…, at any width), or nothing; and the largest maximum in
	 * pixels. A class of a state (hover:, dark:, group-hover:…) is not how it is drawn.
	 *
	 * @return array{0:array{state:string|null, px:float|null, max:float|null}, 1:array{state:string|null, px:float|null, max:float|null}}
	 */
	private static function class_box( string $class ): array {
		$box = array(
			0 => array( 'state' => null, 'px' => null, 'max' => null ),
			1 => array( 'state' => null, 'px' => null, 'max' => null ),
		);
		foreach ( preg_split( '/\s+/', trim( $class ) ) ?: array() as $token ) {
			$token = (string) preg_replace( '/^(?:(?:sm|md|lg|xl|2xl):)?!?/', '', $token, 1 );
			if ( str_contains( $token, ':' ) || preg_match( '/^(max-)?(w|h|size)-(.+)$/', $token, $m ) !== 1 ) {
				continue;
			}
			$n     = self::utility_px( $m[3] );
			$sides = 'size' === $m[2] ? array( 0, 1 ) : array( 'w' === $m[2] ? 0 : 1 );
			foreach ( $sides as $i ) {
				if ( '' !== $m[1] ) {
					if ( null !== $n ) {
						$box[ $i ]['max'] = max( $box[ $i ]['max'] ?? 0.0, $n );
					}
					continue;
				}
				if ( 'fluid' === $box[ $i ]['state'] ) {
					continue;
				}
				if ( null !== $n ) {
					$box[ $i ]['state'] = 'px';
					$box[ $i ]['px']    = max( $box[ $i ]['px'] ?? 0.0, $n );
				} elseif ( 'auto' === $m[3] ) {
					$box[ $i ]['state'] = $box[ $i ]['state'] ?? 'auto';
				} else {
					$box[ $i ]['state'] = 'fluid';
				}
			}
		}

		return $box;
	}

	/** A utility's value in pixels: the spacing scale (4 px a step, `px` 1 px) or an arbitrary length; null for any other. */
	private static function utility_px( string $value ): ?float {
		if ( 'px' === $value ) {
			return 1.0;
		}
		if ( preg_match( '/^\d+(?:\.5)?$/', $value ) === 1 ) {
			return (float) $value * 4 > 0 ? (float) $value * 4 : null;
		}
		if ( preg_match( '/^\[(.+)\]$/', $value, $m ) === 1 ) {
			return self::px( $m[1] );
		}

		return null;
	}

	/**
	 * The attachment an address in this site's uploads is, or one of its sizes is (`photo-768x512.webp` is `photo.webp`'s); 0 for any
	 * other address.
	 */
	public static function attachment( string $src ): int {
		$src = (string) strtok( trim( $src ), '?#' );
		if ( $src === '' ) {
			return 0;
		}
		if ( isset( self::$ids[ $src ] ) ) {
			return self::$ids[ $src ];
		}
		$id = 0;
		if ( self::relative( $src ) !== '' ) {
			$id = (int) attachment_url_to_postid( $src );
			if ( $id < 1 ) {
				$full = (string) preg_replace( '/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $src );
				$id   = $full !== $src ? (int) attachment_url_to_postid( $full ) : 0;
			}
			if ( $id > 0 && ! wp_attachment_is_image( $id ) ) {
				$id = 0;
			}
		}
		self::$ids[ $src ] = $id;

		return $id;
	}

	/** An address of the page's in the uploads, and the attachment it is: remembered on the page if it is not yet. */
	private static function note( string $src, int $id ): void {
		$src = (string) strtok( trim( $src ), '?#' );
		if ( self::$page < 1 || $src === '' || self::relative( $src ) === '' || ( self::$seen[ $src ] ?? null ) === $id ) {
			return;
		}
		self::$seen[ $src ] = $id;
		self::$dirty        = true;
	}

	/** An address's path in the uploads (`2025/06/photo.webp`), or '' when it is not in this site's uploads. */
	private static function relative( string $src ): string {
		$uploads = wp_upload_dir( null, false );
		$base    = (string) preg_replace( '#^https?:#i', '', (string) $uploads['baseurl'] );
		$path    = (string) preg_replace( '#^https?:#i', '', $src );

		return $base !== '' && str_starts_with( $path, $base . '/' ) ? substr( $path, strlen( $base ) + 1 ) : '';
	}

	/** What the page's remembered addresses were read for: the page as last saved, and this site's uploads. */
	private static function key( int $page ): string {
		$uploads = wp_upload_dir( null, false );

		return md5( (string) get_post_field( 'post_modified_gmt', $page ) . '|' . (string) $uploads['baseurl'] );
	}

	/**
	 * The page's remembered addresses, once a request: the attachments they were, read in two queries (the posts, their meta) and
	 * each checked to be that address's picture still, as attachment_url_to_postid() finds it, the file itself or one of its
	 * sizes. An attachment deleted, or another site's (a page brought over from one), is looked up again.
	 */
	private static function recall( int $page ): void {
		if ( $page < 1 || $page === self::$page ) {
			return;
		}
		self::$page  = $page;
		self::$seen  = array();
		self::$dirty = false;
		$saved       = get_post_meta( $page, self::IDS_META, true );
		if ( ! is_array( $saved ) || ( $saved['key'] ?? '' ) !== self::key( $page ) || ! is_array( $saved['ids'] ?? null ) ) {
			return;
		}
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $saved['ids'] ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( $ids !== array() ) {
			_prime_post_caches( $ids, false, true );
		}
		foreach ( $saved['ids'] as $src => $id ) {
			$src  = (string) $src;
			$id   = (int) $id;
			$path = self::relative( $src );
			if ( $path === '' ) {
				continue;
			}
			if ( $id > 0 ) {
				$file = (string) get_post_meta( $id, '_wp_attached_file', true );
				$full = (string) preg_replace( '/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $path );
				if ( ! wp_attachment_is_image( $id ) || ( strcasecmp( $file, $path ) !== 0 && strcasecmp( $file, $full ) !== 0 ) ) {
					continue;
				}
			}
			self::$seen[ $src ] = $id;
			self::$ids[ $src ]  = $id;
		}
	}

	/**
	 * Once the page's content is written, the addresses it looked up are remembered on it, with those it remembered.
	 *
	 * @param string|mixed $content
	 * @return string|mixed
	 */
	public static function remember( $content ) {
		if ( self::$dirty && self::$page > 0 && self::$page === (int) get_queried_object_id() ) {
			ksort( self::$seen, SORT_STRING );
			update_post_meta(
				self::$page,
				self::IDS_META,
				array(
					'key' => self::key( self::$page ),
					'ids' => self::$seen,
				)
			);
			self::$dirty = false;
		}

		return $content;
	}

	/** On the main content of a design's page, unless turned off. */
	private static function applies(): bool {
		if ( ! is_singular() || ! doing_filter( 'the_content' ) ) {
			return false;
		}
		$id = (int) get_queried_object_id();

		/**
		 * Whether the pictures of the plugin's own blocks are named after their attachment, so WordPress writes their width, height,
		 * srcset and sizes.
		 *
		 * @param bool $on Whether the page is a design's.
		 * @param int  $id The page.
		 */
		return (bool) apply_filters( 'dx_ui_image_sizes', $id > 0 && Page_Meta::is_design_page( $id ), $id );
	}
}
