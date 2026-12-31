<?php
/**
 * A design's table as the converter writes it (Compiler\Html_To_Blocks): every row it has, those written straight in the table after a
 * `<thead>` (valid HTML: a browser puts them in a body) among them, and a table core/table cannot hold — an attribute of its own, a
 * caption, columns, a row or cell with a class or a style — kept as it was written, as a table with a class is.
 *
 *   bash bin/wp-php.sh bin/verify-html-tables.php        (or: wp eval-file bin/verify-html-tables.php)
 *
 * Writes nothing. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Compiler\Html_To_Blocks;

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

// The table the converter made of one, and the words of its cells, row by row.
$table = static function ( string $html ): array {
	$find = static function ( array $blocks ) use ( &$find ): ?array {
		foreach ( $blocks as $block ) {
			if ( str_contains( (string) $block['innerHTML'], '<table' ) || $block['blockName'] === 'core/table' ) {
				return $block;
			}
			$inner = $find( $block['innerBlocks'] );
			if ( $inner !== null ) {
				return $inner;
			}
		}

		return null;
	};
	$block = $find( parse_blocks( ( new Html_To_Blocks() )->convert( '<section><h2>Prices</h2>' . $html . '</section>' ) ) );
	$saved = $block !== null ? serialize_block( $block ) : '';
	$rows  = array();
	if ( preg_match_all( '/<tr[^>]*>(.*?)<\/tr>/s', $saved, $m ) ) {
		foreach ( $m[1] as $row ) {
			preg_match_all( '/<t[dh][^>]*>(.*?)<\/t[dh]>/s', $row, $cells );
			$rows[] = implode( '|', array_map( 'wp_strip_all_tags', $cells[1] ) );
		}
	}

	return array(
		'name'  => (string) ( $block['blockName'] ?? '' ),
		'saved' => $saved,
		'rows'  => $rows,
	);
};

echo "Every row\n";
$t = $table( '<table><thead><tr><th>Plan</th><th>Price</th></tr></thead><tr><td>Basic</td><td>$10</td></tr><tr><td>Pro</td><td>$20</td></tr></table>' );
$expect( 'rows written straight in the table after its head are its body, in order: Basic and Pro are there', $t['name'] === 'core/table' && $t['rows'] === array( 'Plan|Price', 'Basic|$10', 'Pro|$20' ) && str_contains( $t['saved'], '</thead><tbody><tr><td>Basic' ), wp_json_encode( $t['rows'] ) );
$t = $table( '<table><tbody><tr><td>One</td></tr></tbody><tr><td>Two</td></tr><tbody><tr><td>Three</td></tr></tbody></table>' );
$expect( '…and between bodies, where the page has them', $t['rows'] === array( 'One', 'Two', 'Three' ), wp_json_encode( $t['rows'] ) );
$t = $table( '<table><tr><td>A</td><td>B</td></tr></table>' );
$expect( 'a table of bare rows only is its body, as before', $t['name'] === 'core/table' && $t['rows'] === array( 'A|B' ) );
$t = $table( '<table><thead><tr><th scope="col">H</th></tr></thead><tbody><tr><td colspan="2">V</td></tr></tbody><tfoot><tr><td>F</td></tr></tfoot></table>' );
$expect( 'a plain table with head, body, foot, a header cell\'s scope and a span is an editable table block, all of it kept', $t['name'] === 'core/table' && $t['rows'] === array( 'H', 'V', 'F' ) && str_contains( $t['saved'], 'scope="col"' ) && str_contains( $t['saved'], 'colspan="2"' ) );

echo "\nWhat a table block cannot hold\n";
$kept = array(
	'a cell with a class and a style' => array( '<table><tbody><tr><td style="color:red" class="hl">Hot</td><td>Cold</td></tr></tbody></table>', 'style="color:red" class="hl"' ),
	'a table with a style and an id'  => array( '<table style="width:100%" id="prices"><tbody><tr><td>X</td></tr></tbody></table>', 'style="width:100%" id="prices"' ),
	'a caption and columns'           => array( '<table><caption>Plans</caption><colgroup><col style="width:30%"><col></colgroup><tbody><tr><td>X</td><td>Y</td></tr></tbody></table>', '<caption>Plans</caption><colgroup>' ),
	'a row with a class'              => array( '<table><tbody><tr class="odd"><td>1</td></tr></tbody></table>', '<tr class="odd">' ),
	'a table with a border'           => array( '<table border="1"><tbody><tr><td>1</td></tr></tbody></table>', 'border="1"' ),
	'a body with a class'             => array( '<table><tbody class="b"><tr><td>1</td></tr></tbody></table>', '<tbody class="b">' ),
);
foreach ( $kept as $what => list( $html, $needle ) ) {
	$t = $table( $html );
	$expect( $what . ': kept as it was written, not a table block that loses it', $t['name'] !== 'core/table' && str_contains( $t['saved'], $needle ), $t['name'] . ' ' . substr( $t['saved'], 0, 200 ) );
}
$t = $table( '<table class=""><tbody><tr><!-- a note --><td>1</td></tr></tbody></table>' );
$expect( 'an empty class and a comment are nothing to keep: still a table block', $t['name'] === 'core/table' && $t['rows'] === array( '1' ), $t['name'] );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
