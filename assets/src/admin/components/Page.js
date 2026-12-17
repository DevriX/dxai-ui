import { Fragment, useEffect, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { takeRouteFocus } from '../router';
import './page.css';

/*
 * The frame of every screen: the page's title the way wp-admin titles its screens, a breadcrumb when the page is inside
 * another (Designs › Semper Dry), a line of facts under the title, and the page's actions on the right. WordPress draws
 * the menu and the admin bar; this draws nothing twice.
 *
 * When another screen opened in the Designs screen, its title takes the focus once it is drawn with its own name (`ready`:
 * not while the design is being read), so a keyboard or a screen reader goes on from there, not from the top of the page.
 */
export default function Page( { title, crumbs = [], meta = null, actions = null, className = '', ready = true, children } ) {
	const heading = useRef( null );
	useEffect( () => {
		if ( ready && heading.current && takeRouteFocus() ) {
			heading.current.focus();
		}
	}, [ ready ] );
	return (
		<div className={ 'dxui-page' + ( className ? ' ' + className : '' ) }>
			{ crumbs.length > 0 && (
				<nav className="dxui-page__crumbs" aria-label={ __( 'Breadcrumb', 'dx-ui' ) }>
					{ crumbs.map( ( c, i ) => (
						<Fragment key={ i }>
							{ i > 0 && <span className="dxui-page__crumb-sep" aria-hidden="true">›</span> }
							{ c.href ? <a href={ c.href }>{ c.label }</a> : <span>{ c.label }</span> }
						</Fragment>
					) ) }
				</nav>
			) }
			<div className="dxui-page__head">
				<div className="dxui-page__title">
					<h1 className="wp-heading-inline" tabIndex={ -1 } ref={ heading }>{ title }</h1>
					{ meta && <p className="dxui-page__meta">{ meta }</p> }
				</div>
				{ actions && <div className="dxui-page__actions">{ actions }</div> }
			</div>
			{ children }
		</div>
	);
}
