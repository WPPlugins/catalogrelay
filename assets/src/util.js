import { __, sprintf } from '@wordpress/i18n';
import { useEffect, useRef, useState, useCallback } from '@wordpress/element';
import { api, cfg, errMsg, loadFields } from './api';

export const POLL_MS = 5000;
export const ACTIVE = [ 'queued', 'running', 'stalled', 'rolling_back' ];
export const isActive = ( job ) => !! job && ACTIVE.includes( job.status );
export const isDone = ( job ) =>
	!! job && ! isActive( job ) && job.status !== 'paused';

// The user's language and the site's time zone (not the browser's), unless the browser does not know them.
let LOCALE;
let TZ = {};
try {
	Intl.NumberFormat( cfg.locale );
	LOCALE = cfg.locale || undefined;
} catch {
	// The browser's own.
}
try {
	Intl.DateTimeFormat( undefined, { timeZone: cfg.timeZone } );
	TZ = { timeZone: cfg.timeZone || undefined };
} catch {
	// The browser's own.
}

export const num = ( n ) => Number( n || 0 ).toLocaleString( LOCALE );

/** 'YYYY-MM-DD HH:MM:SS' (UTC) to a localized date/time element. */
export function utcDate( s ) {
	if ( ! s || s.startsWith( '0000' ) ) {
		return null;
	}
	const d = new Date( s.replace( ' ', 'T' ) + 'Z' );
	return isNaN( d.getTime() ) ? null : d;
}
export function fmtDate( s ) {
	const d = utcDate( s );
	return d ? d.toLocaleString( LOCALE, TZ ) : '';
}
export function fmtDay( s ) {
	const d = utcDate( s );
	return d ? d.toLocaleDateString( LOCALE, TZ ) : '';
}

export function fmtBytes( n ) {
	if ( n >= 1048576 ) {
		return sprintf(
			/* translators: %s: size in megabytes */
			__( '%s MB', 'catalogrelay' ),
			( n / 1048576 ).toLocaleString( LOCALE, {
				minimumFractionDigits: 1,
				maximumFractionDigits: 1,
			} )
		);
	}
	return sprintf(
		/* translators: %s: size in kilobytes */
		__( '%s KB', 'catalogrelay' ),
		num( Math.max( 1, Math.round( n / 1024 ) ) )
	);
}

export function fmtVal( v ) {
	if ( v === null || v === undefined || v === '' ) {
		return __( '(empty)', 'catalogrelay' );
	}
	return typeof v === 'object' ? JSON.stringify( v ) : String( v );
}

/** The symbol is decoration; the label always carries the meaning. */
const TONES = {
	completed: [ 'ok', '✓' ],
	completed_with_warnings: [ 'warn', '⚠' ],
	completed_with_failures: [ 'warn', '⚠' ],
	rolled_back: [ 'ok', '↺' ],
	rolled_back_partial: [ 'warn', '↺' ],
	rollback_unfinished: [ 'warn', '↺' ],
	rolling_back: [ 'info', '↺' ],
	running: [ 'info', '●' ],
	queued: [ 'info', '○' ],
	paused: [ 'warn', 'ǁ' ],
	stalled: [ 'bad', '!' ],
	failed: [ 'bad', '✕' ],
	needs_manual: [ 'bad', '!' ],
	cancelled: [ 'muted', '–' ],
	blocked: [ 'bad', '✕' ],
};
export function tone( status ) {
	return TONES[ status ] || [ 'muted', '•' ];
}

/**
 * Job record kept fresh: one fetch, then every 5 s while the job is active (the next request only after the previous
 * answer), and every 30 s while its images are still being downloaded. A record that could not be read is asked for
 * again every 5 s, unless the job does not exist.
 */
export function useJob( id ) {
	const [ job, setJobState ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ missing, setMissing ] = useState( false );
	const current = useRef( id );
	current.current = id;
	// Each request and each record set by an action gets a number: an answer to an older request is dropped.
	const seq = useRef( 0 );
	const setJob = useCallback( ( j ) => {
		seq.current += 1;
		setJobState( j );
	}, [] );
	const refresh = useCallback( async () => {
		if ( ! id ) {
			return null;
		}
		const n = ++seq.current;
		try {
			const j = await api( `/jobs/${ id }` );
			if ( current.current !== id || n !== seq.current ) {
				return null; // The id changed, or a newer record came, while this request was in flight.
			}
			setJobState( j );
			setError( '' );
			setMissing( false );
			return j;
		} catch ( e ) {
			if ( current.current === id && n === seq.current ) {
				setError( errMsg( e ) );
				setMissing( !! ( e && e.data && e.data.status === 404 ) );
			}
			return null;
		}
	}, [ id ] );
	useEffect( () => {
		setJob( null );
		setError( '' );
		setMissing( false );
		refresh();
	}, [ id, refresh, setJob ] );
	let delay = 0;
	if ( isActive( job ) || ( id && ! job && error && ! missing ) ) {
		delay = POLL_MS;
	} else if ( job && job.images_pending > 0 ) {
		delay = POLL_MS * 6;
	}
	useEffect( () => {
		if ( ! delay ) {
			return undefined;
		}
		let live = true;
		let t = 0;
		const tick = async () => {
			await refresh();
			if ( live ) {
				t = setTimeout( tick, delay );
			}
		};
		t = setTimeout( tick, delay );
		return () => {
			live = false;
			clearTimeout( t );
		};
	}, [ delay, refresh ] );
	return { job, setJob, error, refresh };
}

/** Field catalog (labels). */
export function useFields() {
	const [ data, setData ] = useState( null );
	useEffect( () => {
		let live = true;
		loadFields()
			.then( ( d ) => live && setData( d ) )
			.catch( () => {} );
		return () => {
			live = false;
		};
	}, [] );
	return data;
}

/** Parts of an attribute column (attr:N:part), by attribute number. */
const ATTR_PARTS = {
	/* translators: %s: attribute number */
	name: ( n ) => sprintf( __( 'Attribute %s name', 'catalogrelay' ), n ),
	/* translators: %s: attribute number */
	values: ( n ) => sprintf( __( 'Attribute %s values', 'catalogrelay' ), n ),
	visible: ( n ) =>
		/* translators: %s: attribute number */
		sprintf( __( 'Attribute %s visible', 'catalogrelay' ), n ),
	/* translators: %s: attribute number */
	global: ( n ) => sprintf( __( 'Attribute %s global', 'catalogrelay' ), n ),
	default: ( n ) =>
		/* translators: %s: attribute number */
		sprintf( __( 'Attribute %s default', 'catalogrelay' ), n ),
};

/** Attribute changes in a check's list (a variation's attributes, what it adds to its parent), by name. */
const ATTR_CHANGES = {
	/* translators: %s: attribute name */
	attribute: ( a ) => sprintf( __( 'Attribute "%s"', 'catalogrelay' ), a ),
	parent_attribute: ( a ) =>
		sprintf(
			/* translators: %s: attribute name */
			__( 'Values of the parent attribute "%s"', 'catalogrelay' ),
			a
		),
	parent_variation: ( a ) =>
		sprintf(
			/* translators: %s: attribute name */
			__( 'Parent attribute "%s" used for variations', 'catalogrelay' ),
			a
		),
};

export function fieldLabel( data, key ) {
	const f = data && data.fields.find( ( x ) => x.key === key );
	if ( f ) {
		return f.label;
	}
	const m = /^attr:(\d+):(\w+)$/.exec( key );
	if ( m && ATTR_PARTS[ m[ 2 ] ] ) {
		return ATTR_PARTS[ m[ 2 ] ]( m[ 1 ] );
	}
	if ( key === 'attributes' ) {
		return __( 'Attributes', 'catalogrelay' );
	}
	const img = /^images:(\d+)$/.exec( key );
	if ( img ) {
		return sprintf(
			/* translators: %s: position of the image in the Images column (1 = main image) */
			__( 'Image %s', 'catalogrelay' ),
			Number( img[ 1 ] ) + 1
		);
	}
	const at = /^(attribute|parent_attribute|parent_variation):(.+)$/.exec(
		key
	);
	if ( at ) {
		return ATTR_CHANGES[ at[ 1 ] ]( at[ 2 ] );
	}
	return key.replace( /[_:]/g, ' ' );
}
