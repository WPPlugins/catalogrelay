import { __, sprintf } from '@wordpress/i18n';
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, Modal, Notice, Spinner } from '@wordpress/components';
import { api, post, errMsg, downloadHref, freshDownloadHref } from '../api';
import { num, tone, isActive, POLL_MS } from '../util';

export function StatusLabel( { status, label } ) {
	const [ t, sym ] = tone( status );
	return (
		<span className={ `cr-status cr-status--${ t }` }>
			<span aria-hidden="true" className="cr-status__sym">
				{ sym }
			</span>{ ' ' }
			{ label || status }
		</span>
	);
}

export function ErrorNotice( { children, status = 'error' } ) {
	if ( ! children ) {
		return null;
	}
	return (
		<Notice status={ status } isDismissible={ false } className="cr-notice">
			{ children }
		</Notice>
	);
}

/** Heading that receives focus when a wizard step opens. */
export function StepHeading( { children, focus = true, id } ) {
	const ref = useRef();
	useEffect( () => {
		if ( focus && ref.current ) {
			ref.current.focus();
		}
	}, [ focus ] );
	return (
		<h2 id={ id } tabIndex="-1" ref={ ref } className="cr-step-heading">
			{ children }
		</h2>
	);
}

/**
 * Keyboard focus after a change that may remove the focused control (the next Tab would otherwise start at the top of
 * the admin page): once the change is shown, focus the target (by default the heading of the view) if the focus was
 * lost.
 *
 * @param {() => ?HTMLElement} [getTarget] Returns the element to focus (tabIndex -1 when it is not a control).
 */
export function keepFocus( getTarget ) {
	window.setTimeout( () => {
		const app = document.getElementById( 'catalogrelay-app' );
		const a = app ? app.ownerDocument.activeElement : null;
		if ( ! app || ( a && a !== app.ownerDocument.body ) ) {
			return;
		}
		const el =
			( getTarget && getTarget() ) ||
			app.querySelector( '.cr-step-heading' );
		if ( el ) {
			el.focus();
		}
	}, 50 );
}

export function DownloadLink( { kind, jobId, children } ) {
	const onClick = ( e ) => {
		if ( e.button || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey ) {
			return; // Open in a new tab or window: the link as it is.
		}
		e.preventDefault();
		freshDownloadHref( kind, jobId ).then( ( href ) =>
			window.location.assign( href )
		);
	};
	return (
		<a
			className="button"
			href={ downloadHref( kind, jobId ) }
			download
			data-kind={ kind }
			onClick={ onClick }
		>
			{ children }
		</a>
	);
}

export function ConfirmModal( {
	title,
	children,
	confirmLabel,
	onConfirm,
	onCancel,
	busy,
} ) {
	return (
		<Modal title={ title } onRequestClose={ onCancel } size="medium">
			<div className="cr-modal-body">{ children }</div>
			<div className="cr-actions">
				<Button
					variant="primary"
					onClick={ onConfirm }
					isBusy={ busy }
					disabled={ busy }
					accessibleWhenDisabled
				>
					{ confirmLabel }
				</Button>
				<Button variant="secondary" onClick={ onCancel }>
					{ __( 'Cancel', 'catalogrelay' ) }
				</Button>
			</div>
		</Modal>
	);
}

/** A button that stays focusable and explains why it is disabled. */
export function ReasonButton( { reason, children, ...props } ) {
	const id = useRef( 'cr-reason-' + Math.random().toString( 36 ).slice( 2 ) );
	return (
		<span className="cr-reason-btn">
			<Button
				{ ...props }
				disabled={ !! reason || props.disabled }
				accessibleWhenDisabled
				aria-describedby={ reason ? id.current : undefined }
			>
				{ children }
			</Button>
			{ reason && (
				<span id={ id.current } className="cr-reason">
					{ reason }
				</span>
			) }
		</span>
	);
}

export function Tiles( { items } ) {
	return (
		<dl className="cr-tiles">
			{ items.map( ( [ label, value, kind ] ) => (
				<div className={ `cr-tile ${ kind ? 'cr-tile--' + kind : '' }` } key={ label }>
					<dt>{ label }</dt>
					<dd>{ typeof value === 'number' ? num( value ) : value }</dd>
				</div>
			) ) }
		</dl>
	);
}

export function totalsTiles( t ) {
	return [
		[ __( 'Rows', 'catalogrelay' ), t.rows || 0 ],
		[ __( 'Created', 'catalogrelay' ), t.created || 0 ],
		[ __( 'Updated', 'catalogrelay' ), t.updated || 0 ],
		[ __( 'Unchanged', 'catalogrelay' ), t.unchanged || 0 ],
		...( t.recovered
			? [
					[
						/* translators: Rows found written after an interruption of the import; whether they were created or updated is not known. */
						__( 'Recovered', 'catalogrelay' ),
						t.recovered,
					],
				]
			: [] ),
		[ __( 'Skipped', 'catalogrelay' ), t.skipped || 0 ],
		[ __( 'Failed', 'catalogrelay' ), t.failed || 0, t.failed ? 'bad' : '' ],
		[ __( 'Warnings', 'catalogrelay' ), t.warnings || 0, t.warnings ? 'warn' : '' ],
	];
}

/** Progress bar plus a polite live announcement of the progress text. */
export function ProgressView( { job, verb } ) {
	let done = job.processed;
	let total = job.total;
	let text;
	const scanning = job.scan && job.scan.total > 0;
	if ( scanning ) {
		done = job.scan.scanned;
		total = job.scan.total;
		text = sprintf(
			/* translators: 1: rows checked, 2: total rows */
			__( 'Checking the file: %1$s of %2$s rows', 'catalogrelay' ),
			num( done ),
			num( total )
		);
	} else if ( job.status === 'queued' ) {
		text = __( 'Waiting in the background queue', 'catalogrelay' );
	} else {
		text = sprintf( verb, num( done ), num( total ) );
	}
	const pct = total > 0 ? Math.min( 100, Math.round( ( done / total ) * 100 ) ) : 0;
	return (
		<div className="cr-progress">
			<div
				className="cr-bar"
				role="progressbar"
				aria-label={ __( 'Progress', 'catalogrelay' ) }
				aria-valuemin={ 0 }
				aria-valuemax={ total || 0 }
				aria-valuenow={ done }
				aria-valuetext={ text }
			>
				<div className="cr-bar__fill" style={ { width: pct + '%' } } />
			</div>
			<p className="cr-live" role="status" aria-live="polite" aria-atomic="true">
				{ text }
				{ job.status === 'queued' && job.queue_pos > 0
					? ' ' +
					  sprintf(
							/* translators: %s: position in queue */
							__( '(position %s)', 'catalogrelay' ),
							num( job.queue_pos )
					  )
					: '' }
			</p>
		</div>
	);
}

/**
 * Queue stalled warning (FR-013 AC3) with the "advance in this page" path.
 *
 * @param {Object}                     props         Props.
 * @param {Object}                     props.job     Job record.
 * @param {(job: Object) => void}      props.onJob   Takes the record each advance returns.
 * @param {() => Promise<?Object>}     props.nextJob Optional: resolves to the job to go on with once this one has ended
 *                                                   (the next rollback job of an import), or null.
 */
export function QueueNotice( { job, onJob, nextJob } ) {
	const [ running, setRunning ] = useState( false );
	const [ waiting, setWaiting ] = useState( false );
	const [ msg, setMsg ] = useState( '' );
	const stop = useRef( false );
	useEffect( () => () => {
		stop.current = true;
	}, [] );
	// The raw state: a running job nobody advanced for five minutes is shown as "stalled", and only this page can move it.
	if (
		! running &&
		( ! job.as_stalled ||
			! [ 'queued', 'running' ].includes( job.raw_status ) )
	) {
		return msg ? <ErrorNotice>{ msg }</ErrorNotice> : null;
	}
	const advance = async () => {
		stop.current = false;
		setRunning( true );
		setMsg( '' );
		let id = job.id;
		try {
			for ( ;; ) {
				const res = await post( `/jobs/${ id }/advance` );
				if ( res.job ) {
					onJob( res.job );
				}
				if (
					! stop.current &&
					res.job &&
					! isActive( res.job ) &&
					nextJob
				) {
					// This job has ended: go on with the next one (the next part of a rollback), if there is one.
					const next = await nextJob();
					if ( next && next.id !== id && isActive( next ) ) {
						id = next.id;
						continue;
					}
				}
				if ( stop.current || ! res.job || ! isActive( res.job ) ) {
					break;
				}
				// Nothing ran (another job of the group goes first, another window holds the job), only retries that
				// are not due yet remain, or a database error stopped the chunk: wait before asking again instead of
				// sending request after request.
				const idle =
					! res.chunks ||
					res.state === 'waiting' ||
					res.state === 'error';
				setWaiting( idle );
				if ( idle ) {
					await new Promise( ( resolve ) =>
						setTimeout( resolve, POLL_MS )
					);
					if ( stop.current ) {
						break;
					}
				}
			}
		} catch ( e ) {
			// The queue runs again, or the job was paused or cancelled meanwhile: nothing to advance (the next poll shows it).
			const code = e && e.data ? e.data.code : '';
			if ( code !== 'queue_running' && code !== 'not_allowed' ) {
				setMsg( errMsg( e ) );
			}
		}
		setWaiting( false );
		setRunning( false );
		keepFocus(); // The notice goes away with the job it advanced.
	};
	return (
		<Notice status="warning" isDismissible={ false } className="cr-notice">
			<p>
				{ __(
					'The background queue does not seem to be running (WP-Cron may be disabled or blocked), so this job will not move on by itself.',
					'catalogrelay'
				) }
			</p>
			<p>
				<Button
					variant="secondary"
					onClick={ advance }
					disabled={ running }
					isBusy={ running }
					accessibleWhenDisabled
				>
					{ __( 'Advance in this page', 'catalogrelay' ) }
				</Button>{ ' ' }
				{ running && (
					<Button
						variant="tertiary"
						onClick={ () => {
							stop.current = true;
						} }
					>
						{ __( 'Stop', 'catalogrelay' ) }
					</Button>
				) }
			</p>
			{ waiting && (
				<p role="status">
					{ __(
						'Nothing could run this time: another job has to finish first, another window is advancing this one, or it waits for a retry. The page tries again every few seconds.',
						'catalogrelay'
					) }
				</p>
			) }
			{ msg && <p role="alert">{ msg }</p> }
		</Notice>
	);
}

/** Keyset paged table of job rows (never loads more than one page). */
export function RowsTable( { jobId, query, caption, head, renderRow, empty, version, onPage } ) {
	const key = JSON.stringify( [ jobId, query, version ] );
	const [ state, setState ] = useState( { key, cursors: [ null ] } );
	if ( state.key !== key ) {
		setState( { key, cursors: [ null ] } ); // Another filter starts on page 1, also when it comes back to an earlier one.
	}
	const cursors = state.key === key ? state.cursors : [ null ];
	const cursor = cursors[ cursors.length - 1 ];
	const [ page, setPage ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( '' );
	const seq = useRef( 0 );
	const cbRef = useRef( onPage );
	cbRef.current = onPage;
	useEffect( () => {
		const n = ++seq.current;
		setLoading( true );
		const q = new URLSearchParams( { per_page: '50' } );
		Object.entries( query || {} ).forEach( ( [ k, v ] ) => v && q.set( k, v ) );
		if ( cursor ) {
			q.set( 'after_row', cursor.row );
			q.set( 'after_id', cursor.id );
		}
		api( `/jobs/${ jobId }/rows?${ q.toString() }` )
			.then( ( r ) => {
				if ( n === seq.current ) {
					setPage( r );
					setError( '' );
					setLoading( false );
					if ( cbRef.current ) {
						cbRef.current( r );
					}
				}
			} )
			.catch( ( e ) => {
				if ( n === seq.current ) {
					setError( errMsg( e ) );
					setLoading( false );
				}
			} );
	}, [ key, cursor ] ); // eslint-disable-line react-hooks/exhaustive-deps
	const go = ( next ) => setState( { key, cursors: next } );
	const rows = page ? page.rows : [];
	return (
		<div className="cr-rows" aria-busy={ loading }>
			<ErrorNotice>{ error }</ErrorNotice>
			<div className="cr-scroll" role="region" aria-label={ caption } tabIndex="0">
				<table className="widefat striped cr-table">
					<caption>{ caption }</caption>
					<thead>{ head }</thead>
					<tbody>
						{ rows.map( renderRow ) }
						{ ! loading && ! rows.length && (
							<tr>
								<td colSpan="9">{ empty || __( 'No rows.', 'catalogrelay' ) }</td>
							</tr>
						) }
					</tbody>
				</table>
			</div>
			<div className="cr-pager">
				{ loading && <Spinner /> }
				<Button
					variant="secondary"
					disabled={ cursors.length < 2 }
					accessibleWhenDisabled
					onClick={ () => go( cursors.slice( 0, -1 ) ) }
				>
					{ __( 'Previous page', 'catalogrelay' ) }
				</Button>
				<span className="cr-pager__n">
					{ sprintf(
						/* translators: %s: page number */
						__( 'Page %s', 'catalogrelay' ),
						cursors.length
					) }
				</span>
				<Button
					variant="secondary"
					disabled={ ! page || ! page.next }
					accessibleWhenDisabled
					onClick={ () => go( [ ...cursors, page.next ] ) }
				>
					{ __( 'Next page', 'catalogrelay' ) }
				</Button>
			</div>
		</div>
	);
}

export const codeCountsRows = ( counts, texts ) =>
	Object.entries( counts || {} ).map( ( [ code, n ] ) => ( {
		code,
		n,
		text: ( texts && texts[ code ] ) || code,
	} ) );

export function CodeTable( { caption, rows } ) {
	if ( ! rows.length ) {
		return null;
	}
	return (
		<table className="widefat striped cr-table cr-codes">
			<caption>{ caption }</caption>
			<thead>
				<tr>
					<th scope="col">{ __( 'Code', 'catalogrelay' ) }</th>
					<th scope="col">{ __( 'What it means', 'catalogrelay' ) }</th>
					<th scope="col">{ __( 'Rows', 'catalogrelay' ) }</th>
				</tr>
			</thead>
			<tbody>
				{ rows.map( ( r ) => (
					<tr key={ r.code }>
						<td>
							<code>{ r.code }</code>
						</td>
						<td>{ r.text }</td>
						<td>{ num( r.n ) }</td>
					</tr>
				) ) }
			</tbody>
		</table>
	);
}
