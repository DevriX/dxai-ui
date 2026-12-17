<?php
/**
 * A dropdown that opens from a <button> keeps its label and its links in the design's menu tree (Menu_Tree).
 *
 *   wp eval-file bin/verify-menu-button-dropdown.php
 *
 * Menu_Tree read a dropdown only when its trigger was a link: `<div><button>Services</button><div>…links</div></div>`, the
 * usual React, shadcn and Claude Design markup, lost "Services", and its links became items of the level above. That tree is
 * the structure's menu_tree: the pages a whole-site import creates, the navigation it writes for a header kept as a template
 * part, and the design document's navigation. Header_Template, which writes Appearance > Menus when the header is
 * installed, already read such a dropdown; the two now agree.
 *
 * A button that opens the whole menu on phones is not a dropdown, and in a footer a button over a list is the heading of a
 * column folded on phones: both stay as they were.
 *
 * Reads small fragments and compiles one pasted component in memory; writes nothing to the site. Exit code 1 when a check
 * fails.
 *
 * @package DX_UI
 */

use DX_UI\Chrome\Header_Template;
use DX_UI\Compiler\Menu_Tree;
use DX_UI\Compiler\Source_Compiler;
use DX_UI\Connectors\Lovable_Connector;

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

/** A tree as one line: `About, Services[Roofing, Siding], Contact`; urls left out unless asked for. */
$line = static function ( array $tree, bool $urls = false ) use ( &$line ): string {
	$out = array();
	foreach ( $tree as $item ) {
		$kids  = (array) ( $item['children'] ?? array() );
		$out[] = (string) ( $item['label'] ?? '' ) . ( $urls ? ' <' . (string) ( $item['url'] ?? '' ) . '>' : '' ) . ( $kids !== array() ? '[' . $line( $kids, $urls ) . ']' : '' );
	}

	return implode( ', ', $out );
};
$read   = static fn( string $html, string $area = '' ): string => $line( Menu_Tree::from_html( $html, $area ) );
$header = static fn( string $dropdown ): string => '<header><a href="/"><img src="/logo.png" alt="Acme"></a><nav><a href="/about">About</a>' . $dropdown . '<a href="/contact">Contact</a></nav></header>';
$panel  = '<div class="absolute hidden group-hover:block"><a href="/roofing">Roofing</a><a href="/siding">Siding</a></div>';
$want   = 'About, Services[Roofing, Siding], Contact';

echo "A dropdown that opens from a button\n";
$got = $read( $header( '<div class="relative group"><button type="button">Services</button>' . $panel . '</div>' ) );
$expect( "a <button> and its panel: $want", $got === $want, $got );
$got = $read( $header( '<div class="relative"><button type="button" aria-expanded="false" class="dxui-toggle-open">Services <svg aria-hidden="true"><path d="M0 0"/></svg></button><div class="absolute hidden dxui-on-open"><a href="/roofing">Roofing</a><a href="/siding">Siding</a></div></div>' ) );
$expect( 'as the compiler writes a React dropdown (dxui-toggle-open, a dxui-on-open panel), its caret icon aside', $got === $want, $got );
$got = $read( $header( '<div><span role="button" aria-haspopup="true">Services ▾</span>' . $panel . '</div>' ) );
$expect( 'a trigger that says it opens a menu (aria-haspopup), its caret glyph left out', $got === $want, $got );
$got = $read( '<header><nav><ul><li><a href="/about">About</a></li><li><button>Services</button><ul><li><a href="/roofing">Roofing</a></li><li><a href="/siding">Siding</a></li></ul></li><li><a href="/contact">Contact</a></li></ul></nav></header>' );
$expect( 'a list item holding a button and its own list', $got === $want, $got );
$got = $read( $header( '<div><button>Services</button><div hidden><a href="/roofing">Roofing</a></div></div>' ) );
$expect( 'a hidden panel with one link', $got === 'About, Services[Roofing], Contact', $got );
$got = $line( Menu_Tree::from_html( $header( '<div class="relative group"><button type="button">Services</button>' . $panel . '</div>' ) ), true );
$expect( 'the button\'s item has no address of its own (#); its links keep theirs', $got === 'About </about>, Services <#>[Roofing </roofing>, Siding </siding>], Contact </contact>', $got );
$flat = array_map( static fn( array $i ): string => $i['label'], Menu_Tree::flatten( Menu_Tree::from_html( $header( '<div class="relative group"><button type="button">Services</button>' . $panel . '</div>' ) ) ) );
$expect( 'the flat items keep "Services" before its links', $flat === array( 'About', 'Services', 'Roofing', 'Siding', 'Contact' ), implode( ', ', $flat ) );

echo "\nA dropdown that opens from a link is read as before\n";
$got = $read( $header( '<div class="relative group"><a href="/services">Services</a>' . $panel . '</div>' ) );
$expect( "a link and its panel: $want", $got === $want, $got );

echo "\nWhat is not a dropdown stays as it was\n";
$links = '<div class="hidden"><a href="/about">About</a><a href="/contact">Contact</a></div>';
foreach ( array(
	'"Menu"'                       => '<button type="button">Menu</button>',
	'"Toggle navigation"'          => '<button type="button"><span class="sr-only">Toggle navigation</span><svg aria-hidden="true"></svg></button>',
	'"Open main menu"'             => '<button type="button" aria-expanded="false">Open main menu</button>',
	'an icon with no words'        => '<button type="button" aria-label="Menu"><svg aria-hidden="true"><path d="M0 0"/></svg></button>',
) as $what => $button ) {
	$got = $read( '<header><a href="/"><img src="/logo.png" alt="Acme"></a><div class="md:hidden">' . $button . $links . '</div></header>' );
	$expect( "the phone menu's button ($what) is no item: its links stay items", $got === 'About, Contact', $got );
}
$got = $read( '<header><a href="/"><img src="/logo.png" alt="Acme"></a><nav><a href="/about">About</a><div><button>Get a quote</button><div><a href="/contact">Contact</a></div></div></nav></header>' );
$expect( 'a button beside one link that shows is no dropdown', $got === 'About, Contact', $got );
$got = $read( $header( '<div><button><a href="/services">Services</a></button>' . $panel . '</div>' ) );
$expect( 'a button holding a link is read as the link was', $got === $want, $got );
$column = '<footer><div><button type="button" aria-expanded="false">Company</button><ul><li><a href="/about">About</a></li><li><a href="/careers">Careers</a></li></ul></div></footer>';
$got    = $read( $column, 'footer' );
$expect( 'in a footer, a button over a list (a column folded on phones) is no dropdown', $got === 'About, Careers', $got );
$got = $read( $column );
$expect( '…while in a header the same markup is one', $got === 'Company[About, Careers]', $got );

echo "\nThrough the compiler\n";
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
              <a href="/roofing">Roofing</a>
              <a href="/siding">Siding</a>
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
global $wpdb;
$posts  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" );
$source = ( new Lovable_Connector() )->from_code( $tsx, '', 'Menu button check' );
$header = null;
if ( ! is_wp_error( $source ) ) {
	foreach ( (array) ( ( new Source_Compiler() )->compile( $source )['structures'] ?? array() ) as $structure ) {
		if ( ( $structure['type'] ?? '' ) === 'header' ) {
			$header = $structure;
			break;
		}
	}
}
$expect( 'a pasted component compiles to a header', is_array( $header ), is_wp_error( $source ) ? $source->get_error_message() : 'no header structure' );
$tree = (array) ( $header['menu_tree'] ?? array() );
$got  = $line( $tree );
$expect( "its menu tree: $want", $got === $want, $got );
$menus = (array) ( Header_Template::build( (string) ( $header['gutenberg_markup'] ?? '' ) )['trees'] ?? array() );
$first = (array) ( reset( $menus ) ?: array() );
$expect( 'the same tree as the menus an installed header writes (Header_Template)', $tree !== array() && Header_Template::tree_sig( $tree ) === Header_Template::tree_sig( $first ), $line( $first, true ) . ' / ' . $line( $tree, true ) );
$expect( 'nothing was written to the site', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ) === $posts );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
