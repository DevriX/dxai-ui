import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice, SelectControl, Spinner, TextControl, TextareaControl, ToggleControl } from '@wordpress/components';
import './copy-prompt.css';

/*
 * "Words for the pages": the team's prompt for the copy of a page, filled in from the page (its address, what it is
 * about, the page of the old site it was made after). It can be copied into any assistant, or the engine chosen in
 * Settings writes the words: they are listed block by block, and nothing is saved on the page until they are applied.
 */
const base = '/dx-ui/v1/copy';

const KIND = {
	service: __( 'Service', 'dx-ui' ),
	location: __( 'Location', 'dx-ui' ),
	about: __( 'About', 'dx-ui' ),
	contact: __( 'Contact', 'dx-ui' ),
	faq: __( 'FAQ', 'dx-ui' ),
	testimonials: __( 'Reviews', 'dx-ui' ),
	areas: __( 'Areas', 'dx-ui' ),
	services: __( 'Services', 'dx-ui' ),
	privacy: __( 'Legal', 'dx-ui' ),
	sitemap: __( 'Sitemap', 'dx-ui' ),
	blog: __( 'Blog', 'dx-ui' ),
};

/** Plain text of a line of copy (it may carry <strong> and <br>). */
const plain = ( html ) => {
	const d = document.createElement( 'div' );
	d.innerHTML = html;
	return d.textContent || '';
};

function Row( { page, facts, engine, onChange } ) {
	const [ topic, setTopic ] = useState( page.topic );
	const [ reference, setReference ] = useState( page.reference );
	const [ open, setOpen ] = useState( false );
	// The row's work (the fields, the buttons, the prompt, the proposal) shows when the row is opened; a design has tens of pages.
	const [ shown, setShown ] = useState( false );
	const [ prompt, setPrompt ] = useState( '' );
	const [ busy, setBusy ] = useState( '' );
	// While the words are written: which part of the page is being asked for, when it has more than one.
	const [ progress, setProgress ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ note, setNote ] = useState( '' );
	const [ proposal, setProposal ] = useState( null );
	const [ picked, setPicked ] = useState( {} );
	// Notes on the page: the checks are free; the AI's notes are one request, and what it costs is told first.
	const [ review, setReview ] = useState( null );

	const fields = { topic, reference, facts };

	useEffect( () => {
		setTopic( page.topic );
		setReference( page.reference );
	}, [ page.id, page.topic, page.reference ] );

	function call( action, extra = {} ) {
		return apiFetch( { path: base + '/' + page.id, method: 'POST', data: { action, ...fields, ...extra } } );
	}

	function loadPrompt() {
		return call( 'save' ).then( ( res ) => {
			setPrompt( res.prompt );
			onChange( res );

			return res.prompt;
		} );
	}

	function showPrompt() {
		if ( open ) {
			setOpen( false );

			return;
		}
		setBusy( 'prompt' );
		setError( '' );
		loadPrompt()
			.then( () => setOpen( true ) )
			.catch( ( e ) => setError( e.message ) )
			.finally( () => setBusy( '' ) );
	}

	function copy() {
		setBusy( 'copy' );
		setError( '' );
		loadPrompt()
			.then( ( text ) => navigator.clipboard.writeText( text ) )
			.then( () => setNote( __( 'The prompt is copied.', 'dx-ui' ) ) )
			.catch( ( e ) => setError( e.message || __( 'The prompt could not be copied. Open it and copy it by hand.', 'dx-ui' ) ) )
			.finally( () => setBusy( '' ) );
	}

	function generate() {
		setBusy( 'generate' );
		setError( '' );
		setNote( '' );
		setProgress( '' );
		// One request a part, so none waits for more than one answer; the parts are put together here.
		const got = { blocks: [], flags: [], changed: 0 };
		const ask = ( part ) =>
			call( 'generate', { part } ).then( ( res ) => {
				if ( part > 0 && res.fingerprint !== got.fingerprint ) {
					throw new Error( __( 'The page changed while its words were being written. Write them again.', 'dx-ui' ) );
				}
				got.engine = res.engine;
				got.fingerprint = res.fingerprint;
				got.blocks = got.blocks.concat( res.blocks );
				got.flags = [ ...new Set( got.flags.concat( res.flags ) ) ];
				got.changed += res.changed;
				if ( part + 1 < res.parts ) {
					/* translators: 1: the part being written, 2: how many parts the page has. */
					setProgress( sprintf( __( 'Writing part %1$d of %2$d…', 'dx-ui' ), part + 2, res.parts ) );

					return ask( part + 1 );
				}

				return got;
			} );
		ask( 0 )
			.then( ( res ) => {
				setProposal( res );
				const on = {};
				res.blocks.forEach( ( b ) => {
					if ( b.changed ) {
						on[ b.id ] = b.after;
					}
				} );
				setPicked( on );
			} )
			.catch( ( e ) => setError( e.message ) )
			.finally( () => {
				setBusy( '' );
				setProgress( '' );
			} );
	}

	function check( withAi ) {
		setBusy( withAi ? 'notes' : 'check' );
		setError( '' );
		call( 'critique', { ai: withAi } )
			.then( setReview )
			.catch( ( e ) => setError( e.message ) )
			.finally( () => setBusy( '' ) );
	}

	function apply() {
		setBusy( 'apply' );
		setError( '' );
		call( 'apply', { changes: picked, fingerprint: proposal.fingerprint } )
			.then( ( res ) => {
				setNote( sprintf( /* translators: %d: number of blocks. */ _n( '%d block was rewritten.', '%d blocks were rewritten.', res.applied, 'dx-ui' ), res.applied ) );
				setProposal( null );
				setPrompt( res.prompt );
				onChange( res );
			} )
			.catch( ( e ) => setError( e.message ) )
			.finally( () => setBusy( '' ) );
	}

	function revert() {
		setBusy( 'revert' );
		setError( '' );
		call( 'revert' )
			.then( ( res ) => {
				setNote( __( 'The words are back as they were.', 'dx-ui' ) );
				onChange( res );
			} )
			.catch( ( e ) => setError( e.message ) )
			.finally( () => setBusy( '' ) );
	}

	const count = proposal ? Object.keys( picked ).length : 0;

	return (
		<li className="dxui-copy__page">
			<div className="dxui-copy__head">
				<strong>{ page.title }</strong>
				<span className={ 'dxui-copy__kind dxui-copy__kind--' + page.kind }>{ KIND[ page.kind ] || page.kind }</span>
				{ page.home && <span className="dxui-copy__kind">{ __( 'Home', 'dx-ui' ) }</span> }
				<span className="dxui-muted">{ sprintf( /* translators: %d: number of blocks. */ _n( '%d block of text', '%d blocks of text', page.blocks, 'dx-ui' ), page.blocks ) }</span>
				{ page.edit && <Button variant="link" href={ page.edit }>{ __( 'Edit', 'dx-ui' ) }</Button> }
				<Button className="dxui-copy__toggle" variant="secondary" size="small" onClick={ () => setShown( ! shown ) } aria-expanded={ shown }>
					{ shown ? __( 'Close', 'dx-ui' ) : __( 'Open', 'dx-ui' ) }
				</Button>
			</div>

			{ shown && (
			<>
			<div className="dxui-copy__fields">
				<TextControl
					label={ __( 'The page is about', 'dx-ui' ) }
					value={ topic }
					onChange={ setTopic }
					onBlur={ () => call( 'save' ).then( onChange ).catch( () => {} ) }
					__nextHasNoMarginBottom
				/>
				<TextControl
					label={ __( 'Page to take inspiration from', 'dx-ui' ) }
					help={ page.reference_guessed ? __( 'Worked out from the page address; check it.', 'dx-ui' ) : undefined }
					value={ reference }
					onChange={ setReference }
					onBlur={ () => call( 'save' ).then( onChange ).catch( () => {} ) }
					placeholder="https://"
					__nextHasNoMarginBottom
				/>
			</div>

			<div className="dxui-actions">
				<Button variant="secondary" onClick={ copy } isBusy={ busy === 'copy' } disabled={ !! busy }>
					{ __( 'Copy prompt', 'dx-ui' ) }
				</Button>
				<Button variant="tertiary" onClick={ showPrompt } disabled={ !! busy }>
					{ open ? __( 'Hide prompt', 'dx-ui' ) : __( 'Show prompt', 'dx-ui' ) }
				</Button>
				<Button
					variant="primary"
					onClick={ generate }
					isBusy={ busy === 'generate' }
					disabled={ !! busy || ! engine.ready || page.blocks === 0 }
					title={ engine.ready ? undefined : engine.message }
				>
					{ busy === 'generate' ? progress || __( 'Writing…', 'dx-ui' ) : __( 'Write with AI', 'dx-ui' ) }
				</Button>
				<Button variant="tertiary" onClick={ () => check( false ) } isBusy={ busy === 'check' } disabled={ !! busy }>
					{ __( 'Check the page', 'dx-ui' ) }
				</Button>
				{ page.revert && (
					<Button variant="link" isDestructive onClick={ revert } disabled={ !! busy }>
						{ __( 'Put the old words back', 'dx-ui' ) }
					</Button>
				) }
			</div>

			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ note && <Notice status="success" onRemove={ () => setNote( '' ) }>{ note }</Notice> }

			{ open && (
				<TextareaControl
					label={ __( 'Prompt', 'dx-ui' ) }
					value={ prompt }
					readOnly
					rows={ 16 }
					onChange={ () => {} }
					__nextHasNoMarginBottom
				/>
			) }

			{ review && (
				<div className="dxui-copy__review">
					{ review.checks.length === 0 ? (
						<p className="dxui-muted">{ __( 'The checks found nothing to say about this page.', 'dx-ui' ) }</p>
					) : (
						<Notice status="warning" isDismissible={ false }>
							<strong>{ __( 'What the checks found', 'dx-ui' ) }</strong>
							<ul>
								{ review.checks.map( ( n, i ) => <li key={ i }>{ n }</li> ) }
							</ul>
						</Notice>
					) }
					{ review.notes && (
						<Notice status="info" isDismissible={ false }>
							<strong>{ __( 'Notes from the AI (nothing was changed)', 'dx-ui' ) }</strong>
							<ul>
								{ review.notes.map( ( n, i ) => <li key={ i }>{ n }</li> ) }
							</ul>
						</Notice>
					) }
					{ ! review.notes && (
						<div className="dxui-actions">
							<Button
								variant="secondary"
								onClick={ () => check( true ) }
								isBusy={ busy === 'notes' }
								disabled={ !! busy || ! engine.ready }
								title={ engine.ready ? undefined : engine.message }
							>
								{ sprintf(
									/* translators: %s: number of tokens. */
									__( 'Ask the AI for notes (one request, about %s tokens)', 'dx-ui' ),
									( review.estimate.tokens || 0 ).toLocaleString()
								) }
							</Button>
							<span className="dxui-muted">
								{ review.estimate.cost !== null && review.estimate.cost !== undefined
									? sprintf( /* translators: %s: dollars. */ __( 'About US$%s.', 'dx-ui' ), Number( review.estimate.cost ).toFixed( 3 ) )
									: __( 'Set the price of a million tokens under "AI" in Pages in the team\'s style to see the cost in dollars.', 'dx-ui' ) }
							</span>
						</div>
					) }
				</div>
			) }

			{ proposal && (
				<div className="dxui-copy__proposal">
					<p className="dxui-muted">
						{ sprintf(
							/* translators: 1: engine name, 2: number of blocks. */
							_n( '%1$s rewrote %2$d block. Nothing is saved until you apply it.', '%1$s rewrote %2$d blocks. Nothing is saved until you apply it.', proposal.changed, 'dx-ui' ),
							engine.label || proposal.engine,
							proposal.changed
						) }
					</p>
					{ proposal.flags.length > 0 && (
						<Notice status="warning" isDismissible={ false }>
							<strong>{ __( 'Mismatches it noticed', 'dx-ui' ) }</strong>
							<ul>
								{ proposal.flags.map( ( f, i ) => <li key={ i }>{ f }</li> ) }
							</ul>
						</Notice>
					) }
					<ul className="dxui-copy__blocks">
						{ proposal.blocks.filter( ( b ) => b.changed ).map( ( b ) => (
							<li key={ b.id }>
								<label>
									<input
										type="checkbox"
										checked={ picked[ b.id ] !== undefined }
										onChange={ ( e ) => {
											const next = { ...picked };
											if ( e.target.checked ) {
												next[ b.id ] = b.after;
											} else {
												delete next[ b.id ];
											}
											setPicked( next );
										} }
									/>
									<span className="dxui-copy__where">{ b.section } · { b.kind }</span>
								</label>
								<del>{ plain( b.before ) }</del>
								<ins>{ plain( b.after ) }</ins>
							</li>
						) ) }
					</ul>
					<div className="dxui-actions">
						<Button variant="primary" onClick={ apply } isBusy={ busy === 'apply' } disabled={ !! busy || count === 0 }>
							{ sprintf( /* translators: %d: number of blocks. */ _n( 'Apply %d block', 'Apply %d blocks', count, 'dx-ui' ), count ) }
						</Button>
						<Button variant="tertiary" onClick={ () => setProposal( null ) } disabled={ !! busy }>
							{ __( 'Discard', 'dx-ui' ) }
						</Button>
					</div>
				</div>
			) }
			</>
			) }
		</li>
	);
}

export default function CopyPrompt( { design: fixed = 0 } ) {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ facts, setFacts ] = useState( false );

	function load( design = 0 ) {
		apiFetch( { path: base + ( design ? '?design=' + design : '' ) } )
			.then( setData )
			.catch( ( e ) => setError( e.message || __( 'The pages could not be read.', 'dx-ui' ) ) );
	}

	useEffect( () => {
		load( fixed );
	}, [ fixed ] );

	if ( error ) {
		return <Notice status="error" isDismissible={ false }>{ error }</Notice>;
	}
	if ( ! data ) {
		return <Spinner />;
	}
	if ( ! data.designs.length ) {
		return null;
	}

	function update( res ) {
		setData( ( d ) => ( { ...d, pages: d.pages.map( ( p ) => ( p.id === res.id ? { ...p, ...res, home: p.home } : p ) ) } ) );
	}

	return (
		<section className="dxui-section dxui-copy" aria-labelledby="dxui-copy-title">
			<div className="dxui-section-head">
				<div>
					<p className="dxui-section-kicker">{ __( 'Your pages', 'dx-ui' ) }</p>
					<h3 id="dxui-copy-title">{ __( 'Words for the pages', 'dx-ui' ) }</h3>
					<p className="dxui-muted">
						{ __( 'The prompt for the copy of a page, filled in from the page. Copy it into any assistant, or let the AI engine chosen in Settings write the words. Only the words change: the blocks and their styles stay.', 'dx-ui' ) }
					</p>
				</div>
			</div>

			{ ! fixed && data.designs.length > 1 && (
				<SelectControl
					label={ __( 'Design', 'dx-ui' ) }
					value={ String( data.design ) }
					options={ data.designs.map( ( d ) => ( { value: String( d.id ), label: d.title } ) ) }
					onChange={ ( v ) => load( Number( v ) ) }
					__nextHasNoMarginBottom
				/>
			) }

			<ToggleControl
				label={ __( 'Add what the Home says about the company (name, phone, e-mail, current site)', 'dx-ui' ) }
				checked={ facts }
				onChange={ setFacts }
				__nextHasNoMarginBottom
			/>

			{ ! data.engine.ready && (
				<Notice status="info" isDismissible={ false }>
					{ data.engine.message } { __( 'The prompt can still be copied.', 'dx-ui' ) }
				</Notice>
			) }

			<ul className="dxui-copy__list">
				{ data.pages.map( ( p ) => (
					<Row key={ p.id } page={ p } facts={ facts } engine={ data.engine } onChange={ update } />
				) ) }
			</ul>
		</section>
	);
}
