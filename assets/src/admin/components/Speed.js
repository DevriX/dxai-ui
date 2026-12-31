import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice, Spinner, ToggleControl } from '@wordpress/components';
import './speed.css';

/*
 * "Page speed": the two things that cost a design's pages their first paint on a phone. Its fonts come from Google
 * through a chain of requests (Font_Host copies them here), and the theme prints all of its stylesheet in every
 * page (Theme_Trim prints only the part the page can use). Both leave the page looking the same.
 */
const kb = ( bytes ) => Math.max( 1, Math.round( bytes / 1024 ) );
const files = ( n, bytes ) => sprintf(
	/* translators: 1: number of files, 2: size in KB. */
	_n( '%1$d file, %2$d KB', '%1$d files, %2$d KB', n, 'dx-ui' ),
	n,
	kb( bytes )
);

/*
 * A design's font files, and of them those its Home's characters ask for: Google declares a family once per subset
 * (cyrillic, greek, latin…), and a browser downloads only the subsets of the characters a page shows.
 */
const fontFiles = ( fonts ) => {
	const page = fonts.page || { files: fonts.files, bytes: fonts.bytes };
	if ( page.files === fonts.files ) {
		return files( fonts.files, fonts.bytes );
	}
	return sprintf(
		/* translators: 1: files and size a visitor of the design's Home downloads at most ("3 files, 106 KB"), 2: all its files on this site ("19 files, 553 KB"). */
		__( '%1$s for the characters its Home shows, of %2$s on this site', 'dx-ui' ),
		files( page.files, page.bytes ),
		files( fonts.files, fonts.bytes )
	);
};

export default function Speed( { design: fixed = 0 } ) {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( '' );
	const [ note, setNote ] = useState( '' );
	// What an action could not do: said beside its buttons, and the panel stays. `error` is for the panel that could not be read.
	const [ failed, setFailed ] = useState( '' );

	useEffect( () => {
		apiFetch( { path: '/dx-ui/v1/speed' } )
			.then( setData )
			.catch( ( e ) => setError( e.message || __( 'The page speed could not be read.', 'dx-ui' ) ) );
	}, [] );

	if ( error ) {
		return <Notice status="error" isDismissible={ false }>{ error }</Notice>;
	}
	if ( ! data ) {
		return <Spinner />;
	}
	if ( ! data.designs.length ) {
		return null;
	}

	function run( action, design = 0 ) {
		setBusy( action + design );
		setNote( '' );
		setFailed( '' );
		apiFetch( { path: '/dx-ui/v1/speed', method: 'POST', data: { action, design } } )
			.then( ( report ) => {
				setData( report );
				if ( action === 'fonts-apply' ) {
					setNote(
						report.done && report.done.complete
							? __( 'The fonts are on this site now.', 'dx-ui' )
							: __( 'Some font files could not be fetched from Google just now. The page still shows them; the rest is copied the next time it is viewed.', 'dx-ui' )
					);
				}
			} )
			.catch( ( e ) => setFailed( e.message || __( 'Could not change the page speed.', 'dx-ui' ) ) )
			.finally( () => setBusy( '' ) );
	}

	const label = {
		local: __( 'From this site', 'dx-ui' ),
		partial: __( 'Partly from this site', 'dx-ui' ),
		remote: __( 'From Google', 'dx-ui' ),
		theme: __( 'From the theme', 'dx-ui' ),
		none: __( 'No web fonts', 'dx-ui' ),
	};

	return (
		<section className="dxui-section dxui-speed" aria-labelledby="dxui-speed-title">
			<div className="dxui-section-head">
				<div>
					<p className="dxui-section-kicker">{ __( 'Your pages', 'dx-ui' ) }</p>
					<h3 id="dxui-speed-title">{ __( 'Page speed', 'dx-ui' ) }</h3>
					<p className="dxui-muted">
						{ data.trim.reaches
							? sprintf(
								/* translators: %s: theme name. */
								__( 'A phone waits for the fonts and for the whole of the %s stylesheet before it paints. Both are cut down without changing how the pages look.', 'dx-ui' ),
								data.theme
							)
							: __( 'A phone waits for the fonts before it paints. They come sooner from this site, and the pages look the same.', 'dx-ui' ) }
					</p>
				</div>
			</div>

			<h4>{ __( 'Fonts', 'dx-ui' ) }</h4>
			<ul className="dxui-speed__list">
				{ data.designs.filter( ( d ) => ! fixed || d.id === fixed ).map( ( d ) => (
					<li key={ d.id }>
						<div>
							<strong>{ d.title }</strong>
							<span className="dxui-muted">
								{ d.fonts.follows && d.fonts.theme.body && sprintf(
									/* translators: 1: the theme's headline font, 2: its body font. */
									__( 'Drawn in the theme’s fonts: %1$s for headings, %2$s for the rest', 'dx-ui' ),
									d.fonts.theme.heading,
									d.fonts.theme.body
								) }
								{ ! d.fonts.follows && ( d.fonts.families.length ? d.fonts.families.join( ', ' ) : '' ) }
								{ d.fonts.files > 0 && ' · ' + fontFiles( d.fonts ) }
							</span>
						</div>
						<span className={ 'dxui-speed__state dxui-speed__state--' + d.fonts.state }>{ label[ d.fonts.state ] }</span>
						{ ( d.fonts.state === 'remote' || d.fonts.state === 'partial' ) && ! d.fonts.follows && (
							<Button variant="primary" onClick={ () => run( 'fonts-apply', d.id ) } isBusy={ busy === 'fonts-apply' + d.id } disabled={ !! busy }>
								{ __( 'Copy the fonts here', 'dx-ui' ) }
							</Button>
						) }
						{ d.fonts.follows && (
							<Button variant="tertiary" onClick={ () => run( 'fonts-own', d.id ) } disabled={ !! busy }>
								{ __( 'Use the design’s own fonts', 'dx-ui' ) }
							</Button>
						) }
						{ d.fonts.managed && ! d.fonts.follows && (
							<Button variant="secondary" onClick={ () => run( 'fonts-theme', d.id ) } disabled={ !! busy }>
								{ __( 'Use the theme’s fonts', 'dx-ui' ) }
							</Button>
						) }
						{ ( d.fonts.state === 'local' || d.fonts.state === 'partial' ) && ! d.fonts.follows && (
							<Button variant="tertiary" onClick={ () => run( 'fonts-revert', d.id ) } disabled={ !! busy }>
								{ __( 'Use Google again', 'dx-ui' ) }
							</Button>
						) }
					</li>
				) ) }
			</ul>
			{ note && <Notice status="success" isDismissible={ false }>{ note }</Notice> }
			{ failed && <Notice status="error" onRemove={ () => setFailed( '' ) }>{ failed }</Notice> }

			<h4>{ __( 'Theme stylesheet', 'dx-ui' ) }</h4>
			{ ! data.trim.reaches && (
				<p className="dxui-muted">{ __( 'Nothing to cut down: no page that shows a design is drawn by the theme. DX UI’s templates draw them, and they leave the theme’s stylesheet out.', 'dx-ui' ) }</p>
			) }
			{ data.trim.reaches && <ToggleControl
				label={ __( 'Print only the part of the theme’s stylesheet each page uses', 'dx-ui' ) }
				help={ __( 'Applies to visitors who are not logged in, on pages that show a design. Anything the page needs — hover, open menus, classes a script adds — stays.', 'dx-ui' ) }
				checked={ data.trim.enabled }
				onChange={ ( on ) => run( on ? 'trim-on' : 'trim-off' ) }
				disabled={ !! busy }
			/> }
			{ data.trim.reaches && data.trim.enabled && data.trim.pages.length > 0 && (
				<ul className="dxui-speed__list dxui-speed__list--sizes">
					{ data.trim.pages.map( ( p ) => (
						<li key={ p.id }>
							<span>{ p.title }</span>
							<strong>{ sprintf(
								/* translators: 1: size before in KB, 2: size after in KB. */
								__( '%1$d KB → %2$d KB', 'dx-ui' ),
								kb( p.before ),
								kb( p.after )
							) }</strong>
						</li>
					) ) }
				</ul>
			) }
			{ data.trim.reaches && data.trim.enabled && ! data.trim.pages.length && (
				<p className="dxui-muted">{ __( 'Nothing to show yet: a page is listed after someone who is not logged in opens it, when the theme prints a large stylesheet in it.', 'dx-ui' ) }</p>
			) }
		</section>
	);
}
