<?php
/**
 * Unpack a Lovable ZIP and verify page/chunk selection without an LLM.
 * Run: wp eval-file bin/verify-lovable-zip.php
 *
 * @package DX_UI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require DX_UI_DIR . 'bin/verify-cleanup.php';
$dxui_snapshot = dxui_verify_snapshot();

/**
 * Every "name=ok" / "name=fail" line this check prints is one check: count them, clean up, and exit by the pack's protocol.
 *
 * @param array<int, int> $snapshot The posts that were there before (bin/verify-cleanup.php).
 */
function dxui_lovable_finish( array $snapshot ): void {
	$out = (string) ob_get_clean();
	echo $out;
	dxui_verify_cleanup( $snapshot );
	$pass = preg_match_all( '/^[a-z_]+=ok\b/m', $out );
	$fail = preg_match_all( '/^[a-z_]+=fail\b/m', $out );
	echo "\n$pass passed, $fail failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
ob_start();

/*
 * Where the design ZIPs live is a fact about the checkout. `DXUI_DESIGN_ZIPS`
 * names a directory to look in; `_inbox/` is the in-repo convention. Two
 * absolute Downloads paths used to be hard-coded here, which is why this suite
 * reported "zip not found" on every machine but one.
 */
$candidates = array( DX_UI_DIR . '_inbox/gtm-strategy-hub.zip' );
$zip_dir    = getenv( 'DXUI_DESIGN_ZIPS' );
if ( is_string( $zip_dir ) && $zip_dir !== '' ) {
	$zip_dir = rtrim( str_replace( '\\', '/', $zip_dir ), '/' );
	array_unshift(
		$candidates,
		$zip_dir . '/GTM Strategy Hub.zip',
		$zip_dir . '/gtm-strategy-hub.zip'
	);
}

$zip_path = '';
foreach ( $candidates as $candidate ) {
	if ( is_readable( $candidate ) ) {
		$zip_path = $candidate;
		break;
	}
}

$json = DX_UI\Compiler\Json_Repair::decode( "{\"block_title\":\"Hero\", \"gutenberg_markup\":\"<!-- wp:group -->\\n<div></div>\\n<!-- /wp:group -->\",}" );
echo 'json_repair=' . ( is_array( $json ) && ( $json['block_title'] ?? '' ) === 'Hero' ? 'ok' : 'fail' ) . PHP_EOL;

$truncated = '{"block_title":"Hero","gutenberg_markup":"<!-- wp:heading --><h2 class=\"rv-h2\">Hi</h2><!-- /wp:heading -->"';
$fields    = DX_UI\Compiler\Json_Repair::decode( $truncated );
echo 'json_truncated=' . ( is_array( $fields ) && str_contains( (string) ( $fields['gutenberg_markup'] ?? '' ), 'wp:heading' ) ? 'ok' : 'fail' ) . PHP_EOL;

$tsx = <<<'TSX'
const ITEMS = [{ title: "One" }];
function Header() {
  return <header className="rv-header"><nav>Home</nav></header>;
}
function Hero() {
  return <section className="rv-hero">{ITEMS.map((i) => <h1 key={i.title}>{i.title}</h1>)}</section>;
}
function GtmStrategyPage() {
  return (
    <div className="rv-root">
      <Header />
      <Hero />
      <Problem />
      <Cost />
    </div>
  );
}
TSX;

$sections = DX_UI\Compiler\Tsx_Section_Splitter::sections( $tsx );
$names    = array_map( static fn( array $row ): string => (string) $row['title'], $sections );
echo 'split_names=' . implode( ',', $names ) . PHP_EOL;
echo 'split_skips_composer=' . ( in_array( 'GtmStrategyPage', $names, true ) ? 'fail' : 'ok' ) . PHP_EOL;
echo 'split_has_hero=' . ( in_array( 'Hero', $names, true ) ? 'ok' : 'fail' ) . PHP_EOL;

$css = ':root { --rv-green: #00ff9c; } .rv-header { color: white; } .ignore { display:none; }';
$excerpt = DX_UI\Compiler\Design_Css::excerpt( $css );
echo 'design_css=' . ( str_contains( $excerpt, '.rv-header' ) && str_contains( $excerpt, '--rv-green' ) ? 'ok' : 'fail' ) . PHP_EOL;

// A file-based router's pages, each at the address its path says (Lovable_Connector::route_segments()): nested folders and dotted
// names are segments, a route with a parameter, the catch-all, a pathless layout and the not-found page are no pages, and the page
// `/` only redirects to is the Home — and only `/`'s: a page another route redirects to keeps its own address. Archives made here,
// in the temp folder, and removed again.
if ( class_exists( 'ZipArchive' ) ) {
	$tmp_dir = trailingslashit( get_temp_dir() ) . 'dxui-lovable-routes-' . wp_generate_password( 6, false, false );
	wp_mkdir_p( $tmp_dir );
	$page_of = static fn( string $name ): string => "export default function P() {\n  return (<main className=\"p\"><section><h1>$name page</h1><p>Words of $name.</p></section></main>);\n}\n";
	$routes  = static function ( string $name, array $files ) use ( $tmp_dir ): array {
		$zip = new ZipArchive();
		$zip->open( "$tmp_dir/$name.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$zip->addFromString( 'proj/package.json', '{"name":"x","dependencies":{"react":"^18","@tanstack/react-router":"^1"}}' );
		foreach ( $files as $path => $code ) {
			$zip->addFromString( 'proj/' . $path, $code );
		}
		$zip->close();
		$doc = ( new DX_UI\Connectors\Lovable_Connector() )->import_zip( array( 'tmp_name' => "$tmp_dir/$name.zip", 'name' => "$name.zip" ) );
		wp_delete_file( "$tmp_dir/$name.zip" );
		$out = array();
		foreach ( is_wp_error( $doc ) ? array() : (array) $doc->payload['pages'] as $page ) {
			$out[ (string) preg_replace( '#^.*?/src/#', '', (string) $page['file'] ) ] = (string) $page['slug'] . ' ' . (string) $page['title'];
		}

		return $out;
	};
	$site = $routes(
		'routes',
		array(
			'src/routes/__root.tsx'           => 'export const Route = createRootRoute({ component: () => <Outlet /> });',
			'src/routes/index.tsx'            => $page_of( 'Home' ),
			'src/routes/about/index.tsx'      => $page_of( 'About' ),
			'src/routes/services/index.tsx'   => $page_of( 'Services' ),
			'src/routes/team.members.tsx'     => $page_of( 'Members' ),
			'src/routes/(legal)/privacy.tsx'  => $page_of( 'Privacy' ),
			'src/routes/blog.$slug.tsx'       => $page_of( 'Post' ),
			'src/routes/$.tsx'                => $page_of( 'Anything' ),
			'src/routes/_layout.tsx'          => 'export default function L() { return (<div className="l"><Outlet /></div>); }',
			'src/routes/-helpers/card.tsx'    => $page_of( 'Helper' ),
			'src/pages/NotFound.tsx'          => $page_of( 'Not found' ),
		)
	);
	echo 'routes_nested=' . ( ( $site['routes/about/index.tsx'] ?? '' ) === '/about About' && ( $site['routes/services/index.tsx'] ?? '' ) === '/services Services' ? 'ok' : 'fail ' . wp_json_encode( $site ) ) . PHP_EOL;
	echo 'routes_flat_and_group=' . ( ( $site['routes/team.members.tsx'] ?? '' ) === '/team/members Members' && ( $site['routes/(legal)/privacy.tsx'] ?? '' ) === '/privacy Privacy' ? 'ok' : 'fail ' . wp_json_encode( $site ) ) . PHP_EOL;
	echo 'routes_one_home=' . ( count( array_filter( $site, static fn( string $row ): bool => str_starts_with( $row, '/ ' ) ) ) === 1 && isset( $site['routes/index.tsx'] ) && str_starts_with( $site['routes/index.tsx'], '/ ' ) ? 'ok' : 'fail ' . wp_json_encode( $site ) ) . PHP_EOL;
	echo 'routes_not_pages=' . ( array_intersect( array_keys( $site ), array( 'routes/blog.$slug.tsx', 'routes/$.tsx', 'routes/_layout.tsx', 'routes/-helpers/card.tsx', 'pages/NotFound.tsx', 'routes/__root.tsx' ) ) === array() ? 'ok' : 'fail ' . wp_json_encode( array_keys( $site ) ) ) . PHP_EOL;
	$moved = $routes(
		'redirect',
		array(
			'src/routes/index.tsx'         => "export const Route = createFileRoute('/')({ beforeLoad: () => { throw redirect({ to: \"/about\" }); } });\n",
			'src/routes/about/index.tsx'   => $page_of( 'About' ),
			'src/routes/pricing/index.tsx' => $page_of( 'Pricing' ),
		)
	);
	echo 'routes_redirect_home=' . ( str_starts_with( $moved['routes/about/index.tsx'] ?? '', '/ ' ) && ( $moved['routes/pricing/index.tsx'] ?? '' ) === '/pricing Pricing' ? 'ok' : 'fail ' . wp_json_encode( $moved ) ) . PHP_EOL;
	// An old address kept for its links, and a section's index sent on to its first page: neither makes its target the Home.
	$kept = $routes(
		'redirect-elsewhere',
		array(
			'src/routes/index.tsx'         => $page_of( 'Home' ),
			'src/routes/contact.tsx'       => $page_of( 'Contact' ),
			'src/routes/old-contact.tsx'   => "export const Route = createFileRoute('/old-contact')({ beforeLoad: () => { throw redirect({ to: \"/contact\" }); } });\n",
			'src/routes/services/index.tsx' => "export const Route = createFileRoute('/services/')({ beforeLoad: () => { throw redirect({ to: \"/services/water\" }); } });\n",
			'src/routes/services/water.tsx' => $page_of( 'Water' ),
		)
	);
	echo 'routes_redirect_elsewhere=' . ( ( $kept['routes/contact.tsx'] ?? '' ) === '/contact Contact' && ( $kept['routes/services/water.tsx'] ?? '' ) === '/services/water Water' && str_starts_with( $kept['routes/index.tsx'] ?? '', '/ ' ) ? 'ok' : 'fail ' . wp_json_encode( $kept ) ) . PHP_EOL;
	echo 'routes_redirect_one_home=' . ( 1 === count( array_filter( $kept, static fn( string $row ): bool => str_starts_with( $row, '/ ' ) ) ) && count( $kept ) === count( array_unique( array_map( static fn( string $row ): string => strtok( $row, ' ' ), $kept ) ) ) ? 'ok' : 'fail ' . wp_json_encode( $kept ) ) . PHP_EOL;
	if ( is_dir( $tmp_dir ) ) {
		rmdir( $tmp_dir );
	}
} else {
	echo "routes=not here (no ZipArchive: the seven route checks did not run)\n";
}

if ( $zip_path === '' ) {
	// The archive half did not run: said here, and not counted as passed.
	echo "zip=not here (GTM Strategy Hub.zip is not on this machine: its four checks did not run)\n";
	dxui_lovable_finish( $dxui_snapshot );
}

$file = array(
	'tmp_name' => $zip_path,
	'name'     => 'gtm-strategy-hub.zip',
);
$doc = ( new DX_UI\Connectors\Lovable_Connector() )->import_zip( $file );
if ( is_wp_error( $doc ) ) {
	echo 'zip_read=fail (' . $doc->get_error_message() . ')' . PHP_EOL;
	dxui_lovable_finish( $dxui_snapshot );
}

$files = array_keys( $doc->payload['components'] ?? array() );
$joined = implode( ' ', $files );
echo 'zip_kind=' . $doc->kind . PHP_EOL;
echo 'zip_pages=' . count( $doc->payload['pages'] ?? array() ) . PHP_EOL;
echo 'zip_chunks=' . count( $doc->payload['chunks'] ?? array() ) . PHP_EOL;
echo 'zip_has_index=' . ( str_contains( $joined, 'routes/index.tsx' ) || str_contains( $joined, 'routes\\index.tsx' ) ? 'ok' : 'fail' ) . PHP_EOL;
echo 'zip_skips_ui=' . ( str_contains( $joined, 'components/ui' ) ? 'fail' : 'ok' ) . PHP_EOL;
echo 'zip_design_css=' . ( str_contains( (string) ( $doc->payload['design_css'] ?? '' ), '.rv-header' ) ? 'ok' : 'fail' ) . PHP_EOL;
echo 'zip_tokens=' . ( ! empty( $doc->payload['harvest']['tokens']['variables'] ) ? 'ok' : 'fail' ) . PHP_EOL;

dxui_lovable_finish( $dxui_snapshot );
