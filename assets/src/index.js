import { createRoot, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import Home from './components/Home';
import Wizard from './components/Wizard';
import JobDetail from './components/JobDetail';
import './style.scss';

function parse( hash ) {
	const h = ( hash || '' ).replace( /^#/, '' );
	if ( h === '/new' ) {
		return { name: 'new' };
	}
	// The wizard after its import was started: a reload or Back from the job page shows that import again.
	const w = /^\/new\/(\d+)$/.exec( h );
	if ( w ) {
		return { name: 'new', importId: Number( w[ 1 ] ) };
	}
	const m = /^\/jobs\/(\d+)$/.exec( h );
	if ( m ) {
		return { name: 'job', id: Number( m[ 1 ] ) };
	}
	return { name: 'home' };
}

function App() {
	const [ route, setRoute ] = useState( parse( window.location.hash ) );
	useEffect( () => {
		const on = () => setRoute( parse( window.location.hash ) );
		window.addEventListener( 'hashchange', on );
		return () => window.removeEventListener( 'hashchange', on );
	}, [] );
	return (
		<div className="cr-app" role="region" aria-label={ __( 'CatalogRelay importer', 'catalogrelay' ) }>
			<nav className="cr-nav" aria-label={ __( 'CatalogRelay', 'catalogrelay' ) }>
				<a href="#/" aria-current={ route.name === 'home' ? 'page' : undefined }>
					{ __( 'Import history', 'catalogrelay' ) }
				</a>
				<a href="#/new" aria-current={ route.name === 'new' ? 'page' : undefined }>
					{ __( 'New import', 'catalogrelay' ) }
				</a>
			</nav>
			{ route.name === 'home' && <Home /> }
			{ route.name === 'new' && (
				<Wizard
					key={ route.importId || 0 }
					importId={ route.importId || 0 }
				/>
			) }
			{ route.name === 'job' && <JobDetail key={ route.id } id={ route.id } /> }
		</div>
	);
}

const el = document.getElementById( 'catalogrelay-app' );
if ( el ) {
	// The server renders a polite live region around the placeholder; the app has its own, targeted ones.
	el.removeAttribute( 'aria-live' );
	createRoot( el ).render( <App /> );
}
