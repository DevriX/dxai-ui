<?php
/**
 * A menu item whose link holds a title and a line that describes it keeps the title as its label and the line as its
 * description, in every menu the design's menu tree writes.
 *
 *   wp eval-file bin/verify-menu-descriptions.php
 *
 * A dropdown of a designed header often lists each page with a line under its name:
 * `<a href="/water-damage"><span>Water Damage</span><span>Leaks, floods, appliance failures</span></a>`. Menu_Tree read the
 * whole text of the link as the label, the two run together with no space ("Water DamageLeaks, floods, appliance failures"),
 * in the navigation a whole-site import writes for a header kept as a template part, the flat menu, and the design
 * document's navigation. Header_Template, which writes Appearance > Menus when the header is installed, already read the
 * title as the label and the line as the item's description (Header_Html::stack()); Menu_Tree now reads the link the same way.
 *
 * What is checked: the reading (a stack of two elements with words, also inside the one element that holds the words; not a
 * label with a styled word in it, an icon beside the words, or a plain link), that both readers agree on a compiled header,
 * that flatten() keeps the description, and that the navigation block and the classic menu are written with it: the label
 * in the label, the line in the description, which core draws in a span of its own.
 *
 * Writes one wp_navigation post and one classic menu, under a menu location registered for the run, and deletes both; the
 * menu locations are put back as they were. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Chrome\Header_Template;
use DX_UI\Compiler\Menu_Tree;
use DX_UI\Compiler\Source_Compiler;
use DX_UI\Connectors\Lovable_Connector;
use DX_UI\Structures\Navigation_Factory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$fail   = 0;
$pass   = 0;
$expect = static function ( string $what, bool $ok, string $detail = '' ) use ( &$fail, &$pass ): void {
	if ( $ok ) {
		++$pass;
		echo "  ok    $what\n";
	} else {
		++$fail;
		echo "  FAIL  $what" . ( $detail !== '' ? "  — $detail" : '' ) . "\n";
	}
};

// A tree on one line: label, its description after a bar, children in brackets.
$line = static function ( array $tree ) use ( &$line ): string {
	$out = array();
	foreach ( $tree as $item ) {
		$s = (string) ( $item['label'] ?? '' ) . ( ( $item['description'] ?? '' ) !== '' ? ' | ' . $item['description'] : '' );
		if ( ! empty( $item['children'] ) ) {
			$s .= '[' . $line( (array) $item['children'] ) . ']';
		}
		$out[] = $s;
	}

	return implode( ', ', $out );
};
$read   = static fn( string $html ): string => $line( Menu_Tree::from_html( $html ) );
$header = static fn( string $nav ): string => '<header><a href="/"><img src="/logo.png" alt="Acme"></a><nav>' . $nav . '</nav></header>';
$drop   = static fn( string $links ): string => '<a href="/about">About</a><div class="relative group"><a href="/services">Services</a><div class="absolute hidden">' . $links . '</div></div><a href="/contact">Contact</a>';

echo "Reading a link\n";
$got = $read( $header( $drop( '<a href="/water"><span style="font-weight:700">Water Damage</span><span>Leaks, floods</span></a><a href="/fire"><span>Fire &amp; Smoke</span><span>Soot, odor</span></a>' ) ) );
$expect( 'a title and a line under it: the title is the label, the line the description', $got === 'About, Services[Water Damage | Leaks, floods, Fire & Smoke | Soot, odor], Contact', $got );
$got = $read( $header( $drop( '<a href="/water"><svg aria-hidden="true"><path d="M0 0"/></svg><span class="flex flex-col"><strong>Water Damage</strong><small>Leaks, floods</small></span></a><a href="/fire">Fire</a>' ) ) );
$expect( '…also inside the one element beside an icon that holds the words', $got === 'About, Services[Water Damage | Leaks, floods, Fire], Contact', $got );
$got = $read( $header( $drop( '<a href="/quote">Get a <b>free</b> quote</a><a href="/fire">Fire</a>' ) ) );
$expect( 'a label with a styled word in it is one label', $got === 'About, Services[Get a free quote, Fire], Contact', $got );
$tree = Menu_Tree::from_html( $header( '<a href="/reviews"><span aria-hidden="true">★★★★★</span><span>Reviews</span></a><a href="/about"><span>About</span> <span aria-hidden="true">→</span></a>' ) );
$expect( 'a row of stars or an arrow beside the words is no description', count( $tree ) === 2 && ! array_key_exists( 'description', $tree[0] ) && ! array_key_exists( 'description', $tree[1] ), wp_json_encode( $tree ) );
$tree = Menu_Tree::from_html( $header( '<a href="/about">About</a><a href="/contact"><span>Contact</span></a>' ) );
$expect( 'a plain link has no description at all', $line( $tree ) === 'About, Contact' && ! array_key_exists( 'description', $tree[0] ) && ! array_key_exists( 'description', $tree[1] ), wp_json_encode( $tree ) );

$flat = Menu_Tree::flatten( Menu_Tree::from_html( $header( $drop( '<a href="/water"><span>Water Damage</span><span>Leaks, floods</span></a>' ) ) ) );
$expect(
	'flatten() keeps the description of an item that has one, and adds none to the others',
	$flat === array(
		array( 'label' => 'About', 'url' => '/about' ),
		array( 'label' => 'Services', 'url' => '/services' ),
		array( 'label' => 'Water Damage', 'url' => '/water', 'description' => 'Leaks, floods' ),
		array( 'label' => 'Contact', 'url' => '/contact' ),
	),
	wp_json_encode( $flat )
);

echo "\nThrough the compiler, against the menus an installed header writes\n";
$tsx = <<<'TSX'
import { useState } from "react";
const Header = () => {
  const [open, setOpen] = useState(false);
  return (
    <header className="flex items-center justify-between">
      <a href="/"><img src="/logo.png" alt="Acme" /></a>
      <nav className="flex gap-4">
        <a href="/about">About</a>
        <div className="relative">
          <button type="button" aria-expanded={open} onClick={() => setOpen(!open)}>Services</button>
          {open && (
            <div className="absolute">
              <a href="/water" className="flex flex-col"><span className="font-bold">Water Damage</span><span className="text-sm">Leaks, floods, appliance failures</span></a>
              <a href="/fire" className="flex flex-col"><span className="font-bold">Fire &amp; Smoke</span><span className="text-sm">Soot, odor, board-up</span></a>
            </div>
          )}
        </div>
        <a href="/contact">Contact</a>
      </nav>
    </header>
  );
};
const Index = () => (
  <div>
    <Header />
    <main><section className="py-20"><h1>Hello</h1><p>Body text.</p></section></main>
  </div>
);
export default Index;
TSX;
$source   = ( new Lovable_Connector() )->from_code( $tsx, '', 'Menu description check' );
$compiled = null;
if ( ! is_wp_error( $source ) ) {
	foreach ( (array) ( ( new Source_Compiler() )->compile( $source )['structures'] ?? array() ) as $structure ) {
		if ( ( $structure['type'] ?? '' ) === 'header' ) {
			$compiled = $structure;
			break;
		}
	}
}
$want = 'About, Services[Water Damage | Leaks, floods, appliance failures, Fire & Smoke | Soot, odor, board-up], Contact';
$tree = (array) ( $compiled['menu_tree'] ?? array() );
$expect( "the header's menu tree: $want", $line( $tree ) === $want, $line( $tree ) );
$menus = (array) ( Header_Template::build( (string) ( $compiled['gutenberg_markup'] ?? '' ) )['trees'] ?? array() );
$first = (array) ( reset( $menus ) ?: array() );
$expect( 'the same labels and descriptions as the menus an installed header writes (Header_Template)', $line( $first ) === $line( $tree ), $line( $first ) );

echo "\nWritten\n";
$location  = 'dxui-verify-descriptions';
$locations = get_theme_mod( 'nav_menu_locations' );
register_nav_menu( $location, 'DX UI menu descriptions check' );
$factory = new Navigation_Factory();
$title   = 'DX UI menu descriptions check';
$nav     = 0;
$menu    = null;
try {
	$nav     = $factory->save_tree( $title, $tree, array(), $location );
	$content = $nav > 0 ? (string) get_post_field( 'post_content', $nav ) : '';
	$blocks  = array();
	$walk    = static function ( array $list ) use ( &$walk, &$blocks ): void {
		foreach ( $list as $b ) {
			if ( in_array( $b['blockName'] ?? '', array( 'core/navigation-link', 'core/navigation-submenu' ), true ) ) {
				$blocks[ (string) ( $b['attrs']['label'] ?? '' ) ] = $b['attrs'];
			}
			$walk( (array) ( $b['innerBlocks'] ?? array() ) );
		}
	};
	$walk( parse_blocks( $content ) );
	$expect( 'the navigation is written', $nav > 0 && count( $blocks ) === 5, wp_json_encode( array_keys( $blocks ) ) );
	$expect( 'a dropdown item: its title the label, its line the description', ( $blocks['Water Damage']['description'] ?? '' ) === 'Leaks, floods, appliance failures' && ( $blocks['Fire & Smoke']['description'] ?? '' ) === 'Soot, odor, board-up', wp_json_encode( $blocks['Water Damage'] ?? null ) );
	$expect( 'an item without a line has no description', ! isset( $blocks['About']['description'] ) && ! isset( $blocks['Services']['description'] ), wp_json_encode( $blocks['About'] ?? null ) );
	$drawn = do_blocks( '<!-- wp:navigation {"ref":' . $nav . '} /-->' );
	$expect(
		'drawn, the title and the line are each in their own span of the link',
		str_contains( $drawn, '<span class="wp-block-navigation-item__label">Water Damage</span><span class="wp-block-navigation-item__description">Leaks, floods, appliance failures</span>' ),
		preg_match( '#<a[^>]*href="/water"[^>]*>.*?</a>#s', $drawn, $m ) === 1 ? $m[0] : 'no link to /water'
	);

	$menu  = wp_get_nav_menu_object( (int) ( get_theme_mod( 'nav_menu_locations' )[ $location ] ?? 0 ) );
	$items = array();
	foreach ( $menu ? (array) wp_get_nav_menu_items( $menu->term_id ) : array() as $item ) {
		$items[ (string) $item->title ] = (string) $item->post_content;
	}
	$expect( 'the classic menu: the same labels, the line as the item\'s description', ( $items['Water Damage'] ?? null ) === 'Leaks, floods, appliance failures' && ( $items['About'] ?? null ) === '', wp_json_encode( $items ) );

	// The design changes the line: a re-import writes the design's.
	$tree[1]['children'][0]['description'] = 'Leaks and floods';
	$factory->save_tree( $title, $tree, array(), $location );
	$expect( 'a re-import writes the design\'s new line', str_contains( (string) get_post_field( 'post_content', $nav ), '"description":"Leaks and floods"' ) );
} finally {
	if ( $nav > 0 ) {
		wp_delete_post( $nav, true );
	}
	$now = get_theme_mod( 'nav_menu_locations' );
	$id  = is_array( $now ) ? (int) ( $now[ $location ] ?? 0 ) : 0;
	if ( $id > 0 ) {
		wp_delete_nav_menu( $id );
	}
	if ( false === $locations ) {
		remove_theme_mod( 'nav_menu_locations' );
	} else {
		set_theme_mod( 'nav_menu_locations', $locations );
	}
	unregister_nav_menu( $location );
}
$expect( 'nothing is left: the navigation, the menu and the locations are as they were', ( $nav === 0 || null === get_post( $nav ) ) && get_theme_mod( 'nav_menu_locations' ) === $locations && ( ! $menu || ! wp_get_nav_menu_object( $menu->term_id ) ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
