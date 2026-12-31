import { __, _n, sprintf } from '@wordpress/i18n';
import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice, Spinner } from '@wordpress/components';
import { askWhenFree } from '../importFlow';

/*
 * The two-click way to a site (docs/PLAN-NETWORK-PAGES.md, section 7 and decisions 7–9): drop the design, then
 * "Build my site". The import wizard does the work as it always does — the upload, the compile, the save in rounds, the
 * menu pages — with the answers already chosen: a design archive, the whole site, the pages its menu names, the header
 * and footer as this theme takes them. What it is about to do is said in a few lines with one button; every choice of the
 * wizard is one link away ("Change something").
 */

/** The first screen: one place to drop the design. */
export function QuickDrop( { canImport, refusal, onFile, onOther } ) {
	const take = ( list ) => {
		const file = list && list[ 0 ];
		if ( file && /\.zip$/i.test( file.name ) ) {
			onFile( file );
		}
	};
	return (
		<section className="dxui-stage-card dxui-quick">
			<h3 className="dxui-step-title">{ __( 'Drop your design', 'dx-ui' ) }</h3>
			<p className="dxui-muted">
				{ __( 'One .zip from Lovable, Claude Design, Vite or React, Next.js or plain HTML. We read it and build the site: the Home, its header and footer, and the pages its menu names.', 'dx-ui' ) }
			</p>
			{ ! canImport && (
				<Notice status="error" isDismissible={ false } className="dxui-cannot-import">
					{ refusal || __( 'Your account may not import designs on this site.', 'dx-ui' ) }
				</Notice>
			) }
			<label
				className="dxui-quick__drop"
				onDragOver={ ( e ) => e.preventDefault() }
				onDrop={ ( e ) => {
					e.preventDefault();
					if ( canImport ) {
						take( e.dataTransfer.files );
					}
				} }
			>
				<input type="file" accept=".zip,application/zip" disabled={ ! canImport } onChange={ ( e ) => take( e.target.files ) } />
				<strong>{ __( 'Drop the .zip here', 'dx-ui' ) }</strong>
				<span>{ __( 'or click to choose it', 'dx-ui' ) }</span>
			</label>
			<p className="dxui-quick__other">
				<button type="button" className="dxui-link" onClick={ onOther }>
					{ __( 'Other ways: a Figma file, a pasted component, or every choice step by step', 'dx-ui' ) }
				</button>
			</p>
		</section>
	);
}

/** The second screen: what is about to be done, in plain words, and one button. */
export function QuickPlan( { plan, canCrawl, crawlWanted, crawlCount, pagesEngine, aiName, chrome, chromeNote, front, sections, onBuild, onChange, busy } ) {
	const lines = [];
	lines.push( {
		key: 'home',
		text: front && front.state === 'own'
			? sprintf( /* translators: %s: the title of the site's front page */ __( 'The Home from the design. Your site keeps its own front page (“%s”); you can make the Home the front page when the site is built.', 'dx-ui' ), front.title )
			: __( 'The Home from the design, as the site’s front page.', 'dx-ui' ),
	} );
	if ( chrome === 'install' ) {
		lines.push( { key: 'chrome', text: __( 'Its header in Appearance › Menus and its footer in Appearance › Widgets.', 'dx-ui' ) } );
	} else if ( chrome === 'keep' ) {
		lines.push( { key: 'chrome', text: chromeNote || __( 'The site keeps its own header and footer.', 'dx-ui' ) } );
	}
	if ( plan && plan.hasMenu ) {
		if ( crawlWanted ) {
			const count = crawlCount > 0 ? crawlCount : ( plan.pages || [] ).length;
			const names = ( plan.pages || [] ).slice( 0, 6 ).map( ( p ) => p.label || p.path ).join( ', ' );
			lines.push( {
				key: 'pages',
				text: ( count > 0
					? sprintf( /* translators: %d: number of pages */ _n( '%d page from the menu', '%d pages from the menu', count, 'dx-ui' ), count ) + ( names ? ' (' + names + ( count > 6 ? ', …' : '' ) + ')' : '' )
					: __( 'The pages the menu names', 'dx-ui' ) ) +
					' — ' + ( plan.host
						? sprintf( /* translators: %s: the old site's host */ __( 'with the words and pictures of their pages on %s, in the look of this Home', 'dx-ui' ), plan.host )
						: __( 'with the words and pictures of the old site’s pages, in the look of this Home', 'dx-ui' ) ) +
					( pagesEngine === 'ai' ? ' ' + __( '(written again by the AI chosen in Settings)', 'dx-ui' ) : '' ) +
					// The Home's sections, their words written place by place in the Home's measure (Slot_Writer).
					( pagesEngine !== 'ai' && aiName
						? '; ' + sprintf( /* translators: %s: the AI's name */ __( 'their words written by %s to the length each place has on the Home', 'dx-ui' ), aiName )
						: '' ) + '.',
			} );
		} else {
			lines.push( {
				key: 'pages',
				text: canCrawl
					? __( 'The menu’s pages are not made now (switched off under “Change something”).', 'dx-ui' )
					: __( 'The pages the menu names, made from the Home’s own sections in the order the team’s pages have, each with its own words (written by the AI chosen in Settings, or left for you with the Home’s words as hints — never words that stand in).', 'dx-ui' ),
			} );
		}
	}
	lines.push( { key: 'look', text: __( 'The fonts and colours of your theme.', 'dx-ui' ) } );

	return (
		<section className="dxui-stage-card dxui-quick">
			<h3 className="dxui-step-title">{ __( 'Your new site', 'dx-ui' ) }</h3>
			<p className="dxui-muted">
				{ /* The pieces the import places (the header, the footer, the sections), not the sections the design's document reads after it. */ }
				{ sprintf( /* translators: %d: pieces of the design (its header, footer and sections) */ _n( 'The design is read: %d piece (its header, footer and sections). This is what will be made.', 'The design is read: %d pieces (its header, footer and sections). This is what will be made.', sections, 'dx-ui' ), sections ) }
			</p>
			<ul className="dxui-quick__plan">
				{ lines.map( ( l ) => (
					<li key={ l.key }>
						<span className="dxui-quick__tick" aria-hidden="true">✓</span>
						{ l.text }
					</li>
				) ) }
			</ul>
			<div className="dxui-actions">
				<Button variant="primary" disabled={ busy } onClick={ onBuild }>{ __( 'Build my site', 'dx-ui' ) }</Button>
				<button type="button" className="dxui-link" onClick={ onChange }>{ __( 'Change something', 'dx-ui' ) }</button>
			</div>
		</section>
	);
}

/*
 * The pages the menu names, when the old site they would come from is not known: made from the Home's own sections in the
 * order the network's pages have (Pages\Team_Pages, recipe `network`), each with its own words (`words` `write`: the AI chosen
 * in Settings, or its own lines left for a person) — one page a request, so a host that ends a request after a minute never
 * cuts one in half. A page asked for while another request still makes the design's pages waits for it (askWhenFree()).
 */
export function MenuPagesRun( { home, onDone } ) {
	const [ state, setState ] = useState( { phase: 'reading', at: 0, of: 0, now: '', waiting: false, done: [], error: '' } );
	useEffect( () => {
		if ( ( state.phase === 'done' || state.phase === 'none' ) && onDone ) {
			onDone();
		}
	}, [ state.phase ] ); // eslint-disable-line react-hooks/exhaustive-deps
	useEffect( () => {
		let live = true;
		( async () => {
			try {
				const info = await apiFetch( { path: '/dx-ui/v1/team-pages?design=' + home } );
				const rows = ( ( info && info.menu && info.menu.pages ) || [] ).filter( ( r ) => ! r.exists || r.mine );
				const s = { phase: rows.length ? 'making' : 'none', at: 0, of: rows.length, now: '', waiting: false, done: [], error: '' };
				if ( live ) {
					setState( { ...s } );
				}
				for ( const row of rows ) {
					if ( ! live ) {
						return;
					}
					s.now = row.title;
					setState( { ...s } );
					try {
						const res = await askWhenFree(
							() => apiFetch( {
								path: '/dx-ui/v1/team-pages',
								method: 'POST',
								data: { action: 'build', design: home, wanted: [ { type: row.type, title: row.title, path: row.path, item: row.item } ], recipe: 'network', words: 'write', library: 'fill' },
							} ),
							{
								wait: ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) ),
								live: () => live,
								onWait: () => {
									if ( ! s.waiting && live ) {
										s.waiting = true;
										setState( { ...s } );
									}
								},
							}
						);
						( res.pages || [] ).forEach( ( p ) => s.done.push( p ) );
					} catch ( e ) {
						s.done.push( { id: 0, title: row.title, error: e.message } );
					}
					s.waiting = false;
					s.at++;
					if ( live ) {
						setState( { ...s } );
					}
				}
				s.phase = 'done';
				if ( live ) {
					setState( { ...s } );
				}
			} catch ( e ) {
				if ( live ) {
					setState( ( x ) => ( { ...x, phase: 'done', error: e.message } ) );
				}
			}
		} )();
		return () => {
			live = false;
		};
	}, [ home ] );

	if ( state.phase === 'none' ) {
		return null;
	}
	return (
		<section className="dxui-quick__pages" aria-live="polite">
			<h4>{ __( 'The menu’s pages, from the Home’s own sections', 'dx-ui' ) }</h4>
			{ state.phase !== 'done' && (
				<p>
					<Spinner />
					{ state.phase === 'reading' && __( 'Reading the menu…', 'dx-ui' ) }
					{ state.phase !== 'reading' && ( state.waiting
						? sprintf( /* translators: 1: pages made, 2: pages in all, 3: the page waiting */ __( '%1$d of %2$d made; %3$s waits for another request that is still making this design’s pages…', 'dx-ui' ), state.at, state.of, state.now )
						: sprintf( /* translators: 1: pages made, 2: pages in all, 3: the page being made */ __( '%1$d of %2$d made; now %3$s…', 'dx-ui' ), state.at, state.of, state.now ) ) }
				</p>
			) }
			{ state.error && <Notice status="warning" isDismissible={ false }>{ state.error }</Notice> }
			{ state.done.length > 0 && (
				<ul className="dxui-done__list-plain">
					{ state.done.map( ( p, i ) => (
						<li key={ ( p.id || 0 ) + '-' + i }>
							<strong>{ p.title }</strong>{ ' ' }
							{ p.error
								? <span className="dxui-done__msg">{ p.error }</span>
								: ( p.words === 'ai'
									? __( 'written', 'dx-ui' )
									: sprintf( /* translators: %d: lines a person writes */ _n( '%d line to write', '%d lines to write', p.places || 0, 'dx-ui' ), p.places || 0 ) ) }
							{ p.id > 0 && (
								<>
									{ ' · ' }<a href={ p.view }>{ __( 'View', 'dx-ui' ) }</a>{ ' · ' }<a href={ p.edit }>{ __( 'Edit', 'dx-ui' ) }</a>
								</>
							) }
							{ p.quality && p.quality.grade !== 'good' && (
								<span className="dxui-done__msg">
									{ ' — ' + p.quality.checks.filter( ( c ) => c.state !== 'ok' ).map( ( c ) => c.text ).join( '; ' ) }
								</span>
							) }
						</li>
					) ) }
				</ul>
			) }
		</section>
	);
}

/**
 * The pages the import of this archive makes from now on are drafts, until the person has seen the whole site and chosen
 * (Network\Site_Review); another import's pages are not held. Resolves to whether they are held: when not, the import must not
 * go on, or its pages would be published unseen.
 */
export function holdNewPages( archive ) {
	return apiFetch( { path: '/dx-ui/v1/site-review', method: 'POST', data: { action: 'hold', archive: archive || '' } } ).then(
		() => true,
		() => false
	);
}

// The kinds the network's pages are told apart by (Network_Model::kind_of()); another kind is shown as its own words.
const KIND_LABELS = {
	home: __( 'Home', 'dx-ui' ),
	service: __( 'Service', 'dx-ui' ),
	'services-index': __( 'All services', 'dx-ui' ),
	location: __( 'Area', 'dx-ui' ),
	'areas-index': __( 'All areas', 'dx-ui' ),
	about: __( 'About', 'dx-ui' ),
	contact: __( 'Contact', 'dx-ui' ),
	reviews: __( 'Reviews', 'dx-ui' ),
	faq: __( 'Questions', 'dx-ui' ),
	'blog-index': __( 'Blog', 'dx-ui' ),
	careers: __( 'Careers', 'dx-ui' ),
	'financing-insurance': __( 'Financing & insurance', 'dx-ui' ),
	gallery: __( 'Gallery', 'dx-ui' ),
	audience: __( 'For whom', 'dx-ui' ),
	legal: __( 'Legal', 'dx-ui' ),
	'thank-you': __( 'Thank you', 'dx-ui' ),
	other: __( 'Page', 'dx-ui' ),
};
const kindLabel = ( kind ) => KIND_LABELS[ kind ] || ( kind ? kind.charAt( 0 ).toUpperCase() + kind.slice( 1 ).replace( /-/g, ' ' ) : __( 'Page', 'dx-ui' ) );

/**
 * How far a page runs wider than the screen at a phone's width (360 px) and a tablet's (768 px): the page loaded out of sight
 * in a frame of that width (the same site, so it can be read), measured once it has laid out, the frame taken away after.
 * Resolves { ok, over, at } — the most it runs over and at which width; ok false when the page could not be read in time.
 *
 * @param {string} url The page's address (a draft's preview).
 * @return {Promise<{ok: boolean, over: number, at: number}>} What was measured.
 */
function measureFit( url ) {
	return new Promise( ( resolve ) => {
		const frame = document.createElement( 'iframe' );
		frame.className = 'dxui-review__probe';
		frame.setAttribute( 'aria-hidden', 'true' );
		frame.tabIndex = -1;
		frame.style.width = '360px';
		let done = false;
		const finish = ( out ) => {
			if ( ! done ) {
				done = true;
				frame.remove();
				resolve( out );
			}
		};
		const timer = window.setTimeout( () => finish( { ok: false, over: 0, at: 0 } ), 45000 );
		const over = () => {
			const doc = frame.contentDocument;
			return doc && doc.documentElement ? Math.max( 0, doc.documentElement.scrollWidth - doc.documentElement.clientWidth ) : 0;
		};
		frame.addEventListener( 'load', () => {
			window.setTimeout( () => {
				try {
					const phone = over();
					frame.style.width = '768px';
					window.setTimeout( () => {
						const tablet = over();
						window.clearTimeout( timer );
						finish( { ok: true, over: Math.max( phone, tablet ), at: phone >= tablet ? 360 : 768 } );
					}, 600 );
				} catch ( e ) {
					window.clearTimeout( timer );
					finish( { ok: false, over: 0, at: 0 } );
				}
			}, 1200 );
		} );
		frame.src = url;
		document.body.appendChild( frame );
	} );
}

/*
 * The whole site before its pages go live (docs/PLAN-NETWORK-PAGES.md, section 11, point 6): the Home and every page the
 * import made, each seen as it is (a live picture of its preview) with how it measures against the team's pages, and the
 * choice — every page, only the Home, or the ones ticked. The chosen ones are published; the others go to the trash
 * (Pages › Trash brings any back), and only pages the import made: a page of the site's own is never touched.
 */
export function SiteReview( { home } ) {
	const [ data, setData ] = useState( null );
	const [ picked, setPicked ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ outcome, setOutcome ] = useState( null );
	const [ error, setError ] = useState( '' );
	// The one page drawn live beside the list (its id; 0: the Home), and at which width.
	const [ shown, setShown ] = useState( 0 );
	const [ width, setWidth ] = useState( 'desktop' );
	// How far each page runs wider than a phone and a tablet (measured here, a page at a time: measureFit()).
	const [ fits, setFits ] = useState( {} );

	const load = () =>
		apiFetch( { path: '/dx-ui/v1/site-review?home=' + home } )
			.then( ( res ) => {
				setData( res );
				const next = {};
				( res.pages || [] ).forEach( ( p ) => {
					if ( ! p.home && p.status === 'draft' ) {
						next[ p.id ] = true;
					}
				} );
				setPicked( next );
				return res;
			} )
			.catch( ( e ) => setError( e.message ) );

	useEffect( () => {
		load().then( ( res ) => {
			// Nothing waits for a choice: pages made from here on are published as they are made.
			if ( res && ! ( res.pages || [] ).some( ( p ) => ! p.home && p.status === 'draft' ) ) {
				apiFetch( { path: '/dx-ui/v1/site-review', method: 'POST', data: { action: 'release' } } ).catch( () => null );
			}
		} );
	}, [ home ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// Each page measured at a phone's width and a tablet's, one after the other, out of sight (docs/PLAN-NETWORK-PAGES.md, 11.5).
	const ids = data ? ( data.pages || [] ).map( ( p ) => p.id + '@' + p.view ).join( ',' ) : '';
	useEffect( () => {
		if ( ! data ) {
			return undefined;
		}
		let live = true;
		( async () => {
			for ( const p of data.pages || [] ) {
				if ( ! live ) {
					return;
				}
				if ( fits[ p.id ] ) {
					continue;
				}
				const got = await measureFit( p.view );
				if ( live ) {
					setFits( ( f ) => ( { ...f, [ p.id ]: got } ) );
				}
			}
		} )();
		return () => {
			live = false;
		};
	}, [ ids ] ); // eslint-disable-line react-hooks/exhaustive-deps

	if ( error && ! data ) {
		return <Notice status="warning" isDismissible={ false }>{ error }</Notice>;
	}
	if ( ! data ) {
		return (
			<section className="dxui-review" aria-busy="true">
				<p><Spinner />{ __( 'Gathering the site’s pages…', 'dx-ui' ) }</p>
			</section>
		);
	}

	const pages = data.pages || [];
	const waiting = pages.filter( ( p ) => ! p.home && p.status === 'draft' );
	if ( waiting.length === 0 && ! outcome ) {
		return null;
	}
	const parentOf = {};
	pages.forEach( ( p ) => {
		parentOf[ p.id ] = p.parent;
	} );
	// A ticked page needs the page it sits under; an unticked page takes the pages under it along.
	const toggle = ( id, on ) => {
		const next = { ...picked, [ id ]: on };
		if ( on ) {
			for ( let up = parentOf[ id ]; up && Object.prototype.hasOwnProperty.call( next, up ); up = parentOf[ up ] ) {
				next[ up ] = true;
			}
		} else {
			const under = ( of ) =>
				waiting.filter( ( p ) => p.parent === of ).forEach( ( p ) => {
					next[ p.id ] = false;
					under( p.id );
				} );
			under( id );
		}
		setPicked( next );
	};
	const decide = ( publish, drop ) => {
		setBusy( true );
		setError( '' );
		apiFetch( { path: '/dx-ui/v1/site-review', method: 'POST', data: { action: 'decide', home, publish, drop } } )
			.then( ( res ) => {
				setOutcome( res );
				// What the choice did, at once (the full list, with each page measured again, follows).
				setData( ( d ) => ( {
					...d,
					holding: false,
					pages: ( d.pages || [] )
						.filter( ( p ) => ! res.trashed.includes( p.id ) )
						.map( ( p ) => ( res.published.includes( p.id ) ? { ...p, status: 'publish', view: p.view.replace( /([?&])preview=true(&?)/, ( m, a, b ) => ( b ? a : '' ) ) } : p ) ),
				} ) );
				return load();
			} )
			.catch( ( e ) => setError( e.message ) )
			.finally( () => setBusy( false ) );
	};
	const made = waiting.filter( ( p ) => p.made ).map( ( p ) => p.id );
	const chosen = waiting.filter( ( p ) => picked[ p.id ] ).map( ( p ) => p.id );
	const left = made.filter( ( id ) => ! picked[ id ] );

	return (
		<section className="dxui-review" aria-live="polite">
			<h3 className="dxui-step-title">{ __( 'Your whole site, before it goes live', 'dx-ui' ) }</h3>
			{ outcome ? (
				<Notice status="success" isDismissible={ false }>
					{ [
						sprintf( /* translators: %d: pages published */ _n( '%d page added to the site.', '%d pages added to the site.', outcome.published.length, 'dx-ui' ), outcome.published.length ),
						outcome.trashed.length > 0
							? sprintf( /* translators: %d: pages moved to the trash */ _n( '%d page moved to the trash (Pages › Trash brings it back).', '%d pages moved to the trash (Pages › Trash brings them back).', outcome.trashed.length, 'dx-ui' ), outcome.trashed.length )
							: '',
						outcome.kept.length > 0
							? sprintf( /* translators: %d: pages kept as drafts */ _n( '%d page kept as a draft: a published page sits under it, or the site had it before.', '%d pages kept as drafts: a published page sits under them, or the site had them before.', outcome.kept.length, 'dx-ui' ), outcome.kept.length )
							: '',
					].filter( Boolean ).join( ' ' ) }
				</Notice>
			) : (
				<p className="dxui-muted">
					{ sprintf( /* translators: %d: pages waiting */ _n( 'The Home is live. %d page waits as a draft for your choice: look at it, then add it or keep only the Home.', 'The Home is live. %d pages wait as drafts for your choice: look at them, then add them all, only the ones you tick, or keep only the Home.', waiting.length, 'dx-ui' ), waiting.length ) }
				</p>
			) }
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<div className="dxui-review__body">
				<ul className="dxui-review__list">
					{ pages.map( ( p ) => {
						const open = ! p.home && p.status === 'draft';
						const issues = p.quality ? p.quality.checks.filter( ( c ) => c.state !== 'ok' ) : [];
						const current = ( shown || pages[ 0 ].id ) === p.id;
						return (
							<li key={ p.id } className={ 'dxui-review__card' + ( open && ! picked[ p.id ] ? ' is-off' : '' ) + ( current ? ' is-shown' : '' ) }>
								<button type="button" className="dxui-review__thumb" onClick={ () => setShown( p.id ) } aria-pressed={ current } aria-label={ sprintf( /* translators: %s: page title */ __( 'Show %s beside the list', 'dx-ui' ), p.title ) }>
									{ p.picture ? <img src={ p.picture } alt="" loading="lazy" /> : <span aria-hidden="true">{ ( p.title || '?' ).slice( 0, 1 ) }</span> }
								</button>
								<div className="dxui-review__meta">
									{ open ? (
										<label className="dxui-review__pick">
											<input type="checkbox" checked={ !! picked[ p.id ] } disabled={ busy } onChange={ ( e ) => toggle( p.id, e.target.checked ) } />
											<strong>{ p.title }</strong>
										</label>
									) : (
										<strong>{ p.title }</strong>
									) }
									<span className="dxui-review__tags">
										<span className="dxui-review__tag">{ kindLabel( p.kind ) }</span>
										{ p.home && <span className="dxui-review__tag is-live">{ __( 'Live', 'dx-ui' ) }</span> }
										{ ! p.home && p.status === 'publish' && <span className="dxui-review__tag is-live">{ __( 'On the site', 'dx-ui' ) }</span> }
										{ fits[ p.id ] && fits[ p.id ].ok && (
											fits[ p.id ].over > 1
												? <span className="dxui-review__tag is-check">{ sprintf( /* translators: 1: pixels, 2: screen width */ __( '%1$d px wider than a %2$d px screen', 'dx-ui' ), fits[ p.id ].over, fits[ p.id ].at ) }</span>
												: <span className="dxui-review__tag is-good">{ __( 'Fits phones', 'dx-ui' ) }</span>
										) }
										{ open && p.quality && (
											<span className={ 'dxui-review__tag ' + ( p.quality.grade === 'good' ? 'is-good' : 'is-check' ) }>
												{ p.quality.grade === 'good' ? __( 'Like the team’s pages', 'dx-ui' ) : __( 'Worth a look', 'dx-ui' ) }
											</span>
										) }
									</span>
									{ open && issues.length > 0 && <span className="dxui-review__issues">{ issues.map( ( c ) => c.text ).join( '; ' ) }</span> }
									<span className="dxui-review__links">
										<a href={ p.view } target="_blank" rel="noreferrer">{ open ? __( 'Preview', 'dx-ui' ) : __( 'View', 'dx-ui' ) }</a>
										{ ' · ' }
										<a href={ p.edit }>{ __( 'Edit', 'dx-ui' ) }</a>
									</span>
								</div>
							</li>
						);
					} ) }
				</ul>
				{ ( () => {
					const p = pages.find( ( x ) => x.id === ( shown || pages[ 0 ].id ) ) || pages[ 0 ];
					return (
						<div className="dxui-review__stage">
							<div className="dxui-review__bar">
								<strong>{ p.title }</strong>
								<span className="dxui-review__widths" role="group" aria-label={ __( 'Width', 'dx-ui' ) }>
									<Button size="compact" variant={ width === 'desktop' ? 'primary' : 'secondary' } aria-pressed={ width === 'desktop' } onClick={ () => setWidth( 'desktop' ) }>{ __( 'Desktop', 'dx-ui' ) }</Button>
									<Button size="compact" variant={ width === 'phone' ? 'primary' : 'secondary' } aria-pressed={ width === 'phone' } onClick={ () => setWidth( 'phone' ) }>{ __( 'Phone', 'dx-ui' ) }</Button>
									<a href={ p.view } target="_blank" rel="noreferrer">{ __( 'Open in a new tab', 'dx-ui' ) }</a>
								</span>
							</div>
							<div className={ 'dxui-review__screen is-' + width }>
								<iframe key={ p.id + width } src={ p.view } title={ sprintf( /* translators: %s: page title */ __( 'Preview of %s', 'dx-ui' ), p.title ) } />
							</div>
						</div>
					);
				} )() }
			</div>
			{ waiting.length > 0 && (
				<div className="dxui-actions">
					<Button variant="primary" disabled={ busy } onClick={ () => decide( waiting.map( ( p ) => p.id ), [] ) }>
						{ sprintf( /* translators: %d: pages */ _n( 'Add the page', 'Add all %d pages', waiting.length, 'dx-ui' ), waiting.length ) }
					</Button>
					{ chosen.length > 0 && chosen.length < waiting.length && (
						<Button variant="secondary" disabled={ busy } onClick={ () => decide( chosen, left ) }>
							{ sprintf( /* translators: %d: pages ticked */ _n( 'Add the %d ticked page', 'Add the %d ticked pages', chosen.length, 'dx-ui' ), chosen.length ) }
						</Button>
					) }
					<Button variant="tertiary" disabled={ busy } onClick={ () => decide( [], made ) }>{ __( 'Only the Home', 'dx-ui' ) }</Button>
					{ busy && <Spinner /> }
				</div>
			) }
		</section>
	);
}
