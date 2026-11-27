import { __, _n, sprintf } from '@wordpress/i18n';
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { abandonJob, cfg, post, errMsg } from '../api';
import { fmtDay, fmtVal, isActive, isDone, num, useJob } from '../util';
import {
	ConfirmModal,
	DownloadLink,
	ErrorNotice,
	keepFocus,
	ProgressView,
	QueueNotice,
	ReasonButton,
	RowsTable,
	Tiles,
} from './common';

const storeKey = ( id ) => `catalogrelay_preview_${ id }`;
const readStored = ( id ) => {
	try {
		return Number( window.sessionStorage.getItem( storeKey( id ) ) ) || 0;
	} catch ( e ) {
		return 0;
	}
};
const writeStored = ( id, v ) => {
	try {
		window.sessionStorage.setItem( storeKey( id ), String( v ) );
	} catch ( e ) {
		// Not available (private mode): the conflict link is just not offered later.
	}
};

function blockedText( job ) {
	const exp = fmtDay( job.snapshot_expires );
	switch ( job.rollback_blocked ) {
		case 'expired':
			return exp
				? sprintf(
						/* translators: %s: date */
						__( 'Rollback is no longer possible: the snapshots of this import expired on %s.', 'catalogrelay' ),
						exp
				  )
				: __( 'Rollback is no longer possible: the snapshots of this import were deleted after their retention period.', 'catalogrelay' );
		case 'already_rolled_back':
			return __( 'This import has already been rolled back.', 'catalogrelay' );
		case 'no_rollback_point':
			return __( 'This import has no rollback point (it was started without one).', 'catalogrelay' );
		case 'rolling_back':
			return __( 'A rollback is running.', 'catalogrelay' );
		case 'not_finished':
			return __( 'Rollback is available when the import has finished.', 'catalogrelay' );
		case 'retry_running':
			return __( 'Rollback is available when the retry of this import has finished.', 'catalogrelay' );
		default:
			return job.rollback_blocked
				? __( 'This import cannot be rolled back.', 'catalogrelay' )
				: '';
	}
}

const ADAPTERS = {
	'catalogrelay.price': __( 'Price', 'catalogrelay' ),
	'catalogrelay.stock': __( 'Stock', 'catalogrelay' ),
	'catalogrelay.status': __( 'Status', 'catalogrelay' ),
	'catalogrelay.created': __( 'Created product', 'catalogrelay' ),
};

const STATUSES = {
	publish: __( 'Published', 'catalogrelay' ),
	future: __( 'Scheduled', 'catalogrelay' ),
	draft: __( 'Draft', 'catalogrelay' ),
	pending: __( 'Pending review', 'catalogrelay' ),
	private: __( 'Private', 'catalogrelay' ),
	trash: __( 'Trash', 'catalogrelay' ),
};

/**
 * A stored price ('.' decimals) in the store's decimal separator.
 *
 * @param {string} v Price.
 * @return {string} Text.
 */
const fmtPrice = ( v ) =>
	v === '' || v === null || v === undefined
		? __( '(empty)', 'catalogrelay' )
		: String( v ).replace( '.', cfg.decimal || '.' );

/**
 * A raw preview value of a ledger field, labelled in the user's language.
 *
 * @param {string}        adapter Ledger adapter id.
 * @param {string|Object} v       Value.
 * @return {string} Text.
 */
function fmtDiff( adapter, v ) {
	if ( adapter === 'catalogrelay.price' && v && typeof v === 'object' ) {
		return sprintf(
			/* translators: 1: regular price, 2: sale price */
			__( 'Regular %1$s, sale %2$s', 'catalogrelay' ),
			fmtPrice( v.reg ),
			fmtPrice( v.sale )
		);
	}
	if ( adapter === 'catalogrelay.status' && STATUSES[ v ] ) {
		return STATUSES[ v ];
	}
	if ( adapter === 'catalogrelay.created' && v === 'active' ) {
		return __( 'Exists', 'catalogrelay' );
	}
	if ( adapter === 'catalogrelay.created' && v === 'trash' ) {
		return __( 'In the trash', 'catalogrelay' );
	}
	return fmtVal( v );
}

/**
 * A "now" or "before import" cell of a preview row ('' when the row has no values).
 *
 * @param {Object} r   Preview row.
 * @param {string} key Value key.
 * @return {string} Text.
 */
const diffCell = ( r, key ) =>
	r.diff ? fmtDiff( r.fields[ 0 ], r.diff[ key ] ) : '';

/**
 * The "after import" cell: only stock keeps the value the import wrote (DEVIATIONS 75).
 *
 * @param {Object} r Preview row.
 * @return {string} Text.
 */
const importedCell = ( r ) => {
	if ( ! r.diff ) {
		return '';
	}
	return 'imported' in r.diff
		? fmtDiff( r.fields[ 0 ], r.diff.imported )
		: __( 'not recorded', 'catalogrelay' );
};

/**
 * The "after rollback" cell of a row that will be restored: the stock the restore sets, else the value before the import.
 *
 * @param {Object} r Preview row.
 * @return {string} Text.
 */
const restoredCell = ( r ) => {
	if ( ! r.diff || r.status === 'conflict' ) {
		return '';
	}
	return 'to' in r.diff
		? fmtDiff( r.fields[ 0 ], r.diff.to )
		: diffCell( r, 'snapshot' );
};

function resultLabel( r ) {
	if ( r.status === 'conflict' ) {
		return __( 'Conflict', 'catalogrelay' );
	}
	if ( r.status === 'changed' ) {
		return __( 'Will restore', 'catalogrelay' );
	}
	if ( r.status === 'warning' ) {
		return __( 'Will restore (clamped to zero)', 'catalogrelay' );
	}
	if ( r.code === 'gone' ) {
		return __( 'Deleted', 'catalogrelay' );
	}
	return __( 'Unchanged', 'catalogrelay' );
}

/** Controls of the running rollback job: it is a job of its own, one per batch of the import. */
function RollbackJobControls( { rb, refresh } ) {
	const [ busy, setBusy ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ confirming, setConfirming ] = useState( false );
	const can = rb.can || {};
	const control = async ( action ) => {
		setBusy( action );
		setError( '' );
		try {
			await post( `/jobs/${ rb.id }/${ action }` );
			refresh();
			keepFocus();
		} catch ( e ) {
			setError( errMsg( e ) );
		}
		setBusy( '' );
	};
	return (
		<>
			{ rb.status === 'needs_manual' && (
				<ErrorNotice status="warning">
					{ rb.last_error || __( 'The rollback stopped and needs attention.', 'catalogrelay' ) }
				</ErrorNotice>
			) }
			<ErrorNotice>{ error }</ErrorNotice>
			<div className="cr-actions">
				{ can.recover && (
					<Button variant="primary" onClick={ () => control( 'recover' ) } isBusy={ busy === 'recover' } disabled={ !! busy } accessibleWhenDisabled>
						{ __( 'Recover', 'catalogrelay' ) }
					</Button>
				) }
				{ can.cancel && (
					<Button variant="secondary" isDestructive onClick={ () => setConfirming( true ) }>
						{ __( 'Cancel rollback', 'catalogrelay' ) }
					</Button>
				) }
			</div>
			{ confirming && (
				<ConfirmModal
					title={ __( 'Cancel this rollback?', 'catalogrelay' ) }
					confirmLabel={ __( 'Cancel rollback', 'catalogrelay' ) }
					busy={ busy === 'cancel' }
					onCancel={ () => setConfirming( false ) }
					onConfirm={ async () => {
						await control( 'cancel' );
						setConfirming( false );
					} }
				>
					<p>
						{ __( 'What was already restored stays restored; the rest of the import stays as it is. You can preview and start the rollback again afterwards.', 'catalogrelay' ) }
					</p>
				</ConfirmModal>
			) }
		</>
	);
}

export default function Rollback( { job, refresh } ) {
	const [ previewId, setPreviewId ] = useState( 0 );
	const [ starting, setStarting ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ forced, setForced ] = useState( {} );
	const [ filter, setFilter ] = useState( '' );
	const [ confirming, setConfirming ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ started, setStarted ] = useState( false );
	const pv = useJob( previewId );
	const preview = pv.job;
	const stored = readStored( job.id );
	const blocked = job.rollback_blocked;
	const pending = useRef( 0 ); // The preview started here until it has ended.
	const head = useRef();
	const focusHead = () => keepFocus( () => head.current );

	useEffect( () => {
		setPreviewId( 0 );
		setForced( {} );
		setStarted( false );
	}, [ job.id ] );

	useEffect( () => {
		if ( preview && isDone( preview ) && pending.current === preview.id ) {
			pending.current = 0;
		}
	}, [ preview ] );
	// A preview left before it ended (page left, preview replaced) is cancelled: it would hold the read group.
	useEffect(
		() => () => {
			if ( previewId && pending.current === previewId ) {
				pending.current = 0;
				abandonJob( previewId );
			}
		},
		[ previewId ]
	);

	// After the rollback ran: offer the conflict list of the preview that was confirmed.
	const rolledBack = job.status === 'rolled_back' || job.status === 'rolled_back_partial';
	if ( rolledBack ) {
		return (
			<section className="cr-section" aria-labelledby="cr-rb-h">
				<h3 id="cr-rb-h" tabIndex="-1" ref={ head }>
					{ __( 'Rollback', 'catalogrelay' ) }
				</h3>
				<p
					className="screen-reader-text"
					role="status"
					aria-live="polite"
				/>
				<ReasonButton variant="secondary" reason={ blockedText( { ...job, rollback_blocked: 'already_rolled_back' } ) }>
					{ __( 'Preview rollback', 'catalogrelay' ) }
				</ReasonButton>
				{ stored > 0 && (
					<p>
						<DownloadLink kind="conflicts" jobId={ stored }>
							{ __( 'Download conflict list (CSV)', 'catalogrelay' ) }
						</DownloadLink>
					</p>
				) }
			</section>
		);
	}
	if ( job.status === 'rolling_back' || started ) {
		return (
			<section className="cr-section" aria-labelledby="cr-rb-h">
				<h3 id="cr-rb-h" tabIndex="-1" ref={ head }>
					{ __( 'Rollback', 'catalogrelay' ) }
				</h3>
				<p
					className="screen-reader-text"
					role="status"
					aria-live="polite"
				>
					{ job.status === 'rolling_back'
						? ''
						: __(
								'The rollback was started. This page updates while it runs.',
								'catalogrelay'
						  ) }
				</p>
				<ErrorNotice>{ error }</ErrorNotice>
				{ job.status === 'rolling_back' ? (
					<>
						<ProgressView job={ job.rollback || job } verb={ __( 'Rolling back: %1$s of %2$s entries', 'catalogrelay' ) } />
						{ job.rollback && (
							<>
								<QueueNotice
									job={ job.rollback }
									onJob={ () => refresh() }
									nextJob={ async () => {
										const j = await refresh();
										return j && j.status === 'rolling_back'
											? j.rollback
											: null;
									} }
								/>
								<RollbackJobControls rb={ job.rollback } refresh={ refresh } />
							</>
						) }
					</>
				) : (
					<p>{ __( 'The rollback was started. This page updates while it runs.', 'catalogrelay' ) }</p>
				) }
			</section>
		);
	}

	const start = async () => {
		setStarting( true );
		setError( '' );
		try {
			const r = await post( `/jobs/${ job.id }/rollback`, { step: 'preview' } );
			writeStored( job.id, r.preview_id );
			setForced( {} );
			pending.current = r.preview_id;
			setPreviewId( r.preview_id );
			focusHead();
		} catch ( e ) {
			setError( errMsg( e ) );
		}
		setStarting( false );
	};

	const totals = ( preview && preview.totals ) || {};
	const ready = preview && isDone( preview ) && preview.plan;
	const forcedIds = Object.keys( forced ).filter( ( k ) => forced[ k ] ).map( Number );
	const toRestore = ( totals.restore || 0 ) + forcedIds.length;

	const confirm = async () => {
		setBusy( true );
		setError( '' );
		try {
			await post( `/jobs/${ job.id }/rollback`, {
				step: 'confirm',
				preview_id: previewId,
				plan_hash: preview.plan.hash,
				force_rows: forcedIds,
			} );
			setConfirming( false );
			setStarted( true );
			focusHead();
			// The preview is used up: when the rollback ends unfinished (cancelled), a new preview is offered.
			setPreviewId( 0 );
			setForced( {} );
			await refresh();
			setStarted( false ); // Only until the import shows that it is rolling back (or how the rollback ended).
		} catch ( e ) {
			setConfirming( false );
			setError( errMsg( e ) );
			// The newer parts are rolling back: this preview is out of date, the page follows their rollback.
			const queued = e && e.data ? e.data.rollback_jobs : null;
			if ( queued && queued.length ) {
				setPreviewId( 0 );
				refresh();
				focusHead();
			}
		}
		setBusy( false );
	};
	const readyText = sprintf(
		/* translators: 1: number of changes, 2: number of conflicts */
		_n(
			'The rollback preview is ready: %1$s change can be restored, %2$s conflicts.',
			'The rollback preview is ready: %1$s changes can be restored, %2$s conflicts.',
			totals.restore || 0,
			'catalogrelay'
		),
		num( totals.restore || 0 ),
		num( totals.conflict || 0 )
	);
	const discard = () => {
		setPreviewId( 0 );
		focusHead();
	};
	// The preview could not be read or created: it can be dropped (and a new one started).
	const failed =
		previewId > 0 &&
		( preview ? isDone( preview ) && ! preview.plan : !! pv.error );

	return (
		<section className="cr-section" aria-labelledby="cr-rb-h">
			<h3 id="cr-rb-h" tabIndex="-1" ref={ head }>
				{ __( 'Rollback', 'catalogrelay' ) }
			</h3>
			<p className="screen-reader-text" role="status" aria-live="polite">
				{ ready ? readyText : '' }
			</p>
			<ErrorNotice>{ error }</ErrorNotice>
			{ previewId > 0 && ! preview && (
				<ErrorNotice>{ pv.error }</ErrorNotice>
			) }
			{ ! previewId && (
				<>
					<p>
						{ blocked
							? blockedText( job )
							: __( 'Roll back restores the prices, stock and status this import changed, and removes the products it created. Products edited after the import are listed as conflicts and are only restored if you choose so. Other fields (names, descriptions, images, SKU, categories, tags, attributes, dimensions and the like) stay as imported.', 'catalogrelay' ) }
					</p>
					{ ! blocked && job.snapshot_expires && (
						<p>
							{ sprintf(
								/* translators: %s: date */
								__( 'The rollback point is kept until %s.', 'catalogrelay' ),
								fmtDay( job.snapshot_expires )
							) }
						</p>
					) }
					<ReasonButton
						variant="secondary"
						onClick={ start }
						isBusy={ starting }
						disabled={ starting }
						reason={ blocked ? blockedText( job ) : '' }
					>
						{ __( 'Preview rollback', 'catalogrelay' ) }
					</ReasonButton>
				</>
			) }
			{ previewId > 0 && preview && isActive( preview ) && (
				<>
					<ProgressView job={ preview } verb={ __( 'Preparing the rollback preview: %1$s of %2$s entries', 'catalogrelay' ) } />
					<QueueNotice job={ preview } onJob={ pv.setJob } />
				</>
			) }
			{ previewId > 0 && preview && isDone( preview ) && ! preview.plan && (
				<ErrorNotice>
					{ preview.last_error || __( 'The rollback preview could not be created.', 'catalogrelay' ) }
				</ErrorNotice>
			) }
			{ failed && (
				<div className="cr-actions">
					<Button variant="secondary" onClick={ discard }>
						{ __( 'Discard preview', 'catalogrelay' ) }
					</Button>
				</div>
			) }
			{ ready && (
				<>
					<h4>{ __( 'Rollback preview', 'catalogrelay' ) }</h4>
					<Tiles
						items={ [
							[ __( 'Will restore', 'catalogrelay' ), totals.restore || 0 ],
							[ __( 'Conflicts', 'catalogrelay' ), totals.conflict || 0, totals.conflict ? 'warn' : '' ],
							[ __( 'Unchanged', 'catalogrelay' ), totals.unchanged || 0 ],
							[ __( 'Deleted since', 'catalogrelay' ), totals.gone || 0 ],
							[ __( 'Stock set to zero', 'catalogrelay' ), totals.clamped || 0, totals.clamped ? 'warn' : '' ],
						] }
					/>
					<p>
						{ __( 'Stock is restored by the difference the import made, not to an old absolute number: if the import added 5 units and customers have bought 3 since, the rollback removes those 5 and the 3 sold units stay sold.', 'catalogrelay' ) }
					</p>
					{ totals.deleted > 0 && (
						<ErrorNotice status="warning">
							{ sprintf(
								/* translators: %s: number of products */
								_n(
									'This site has no trash (EMPTY_TRASH_DAYS is 0): the %s product this import created is deleted for good instead of being moved to the trash.',
									'This site has no trash (EMPTY_TRASH_DAYS is 0): the %s products this import created are deleted for good instead of being moved to the trash.',
									totals.deleted,
									'catalogrelay'
								),
								num( totals.deleted )
							) }
						</ErrorNotice>
					) }
					{ totals.clamped > 0 && (
						<ErrorNotice status="warning">
							{ sprintf(
								/* translators: %s: number of products */
								_n(
									'%s product would end up with negative stock; its stock is set to zero instead.',
									'%s products would end up with negative stock; their stock is set to zero instead.',
									totals.clamped,
									'catalogrelay'
								),
								num( totals.clamped )
							) }
						</ErrorNotice>
					) }
					{ totals.conflict > 0 && (
						<p>
							{ __( 'Conflicts were changed after the import (price or status edited, product edited, or used in orders). They are kept as they are unless you tick "Force restore".', 'catalogrelay' ) }
						</p>
					) }
					<div className="cr-field">
						<label htmlFor="cr-rb-filter">{ __( 'Show', 'catalogrelay' ) }</label>
						<select id="cr-rb-filter" value={ filter } onChange={ ( e ) => setFilter( e.target.value ) }>
							<option value="">{ __( 'Everything', 'catalogrelay' ) }</option>
							<option value="conflict">{ __( 'Conflicts', 'catalogrelay' ) }</option>
							<option value="changed,warning">{ __( 'Will restore', 'catalogrelay' ) }</option>
							<option value="skipped">{ __( 'Unchanged or deleted', 'catalogrelay' ) }</option>
						</select>
					</div>
					<RowsTable
						jobId={ previewId }
						query={ { status: filter } }
						caption={ __( 'What the rollback would do, per product and field', 'catalogrelay' ) }
						head={
							<tr>
								<th scope="col">{ __( 'Product', 'catalogrelay' ) }</th>
								<th scope="col">{ __( 'Field', 'catalogrelay' ) }</th>
								<th scope="col">{ __( 'Result', 'catalogrelay' ) }</th>
								<th scope="col">{ __( 'Now', 'catalogrelay' ) }</th>
								<th scope="col">{ __( 'Before import', 'catalogrelay' ) }</th>
								<th scope="col">{ __( 'After import', 'catalogrelay' ) }</th>
								<th scope="col">{ __( 'After rollback', 'catalogrelay' ) }</th>
								<th scope="col">{ __( 'Force restore', 'catalogrelay' ) }</th>
							</tr>
						}
						empty={ __( 'Nothing in this view.', 'catalogrelay' ) }
						renderRow={ ( r ) => {
							const field = ADAPTERS[ r.fields[ 0 ] ] || r.fields[ 0 ] || '';
							const conflict = r.status === 'conflict';
							return (
								<tr key={ r.id }>
									<td>{ r.product_id ? `#${ r.product_id }` : '–' }</td>
									<td>{ field }</td>
									<td>
										<strong>{ resultLabel( r ) }</strong>
										{ r.status !== 'changed' && r.message && r.message !== r.code ? (
											<>
												<br />
												{ r.message }
											</>
										) : null }
									</td>
									<td>{ diffCell( r, 'cur' ) }</td>
									<td>{ diffCell( r, 'snapshot' ) }</td>
									<td>{ importedCell( r ) }</td>
									<td>{ restoredCell( r ) }</td>
									<td>
										{ conflict && (
											<label className="cr-check">
												<input
													type="checkbox"
													checked={ !! forced[ r.row ] }
													onChange={ ( e ) =>
														setForced( { ...forced, [ r.row ]: e.target.checked } )
													}
												/>{ ' ' }
												<span>
													{ sprintf(
														/* translators: 1: field, 2: product id */
														__( 'Force restore %1$s of product %2$s', 'catalogrelay' ),
														field,
														r.product_id
													) }
												</span>
											</label>
										) }
									</td>
								</tr>
							);
						} }
					/>
					<div className="cr-actions">
						<Button
							variant="primary"
							isDestructive
							onClick={ () => setConfirming( true ) }
							disabled={ toRestore === 0 }
							accessibleWhenDisabled
						>
							{ sprintf(
								/* translators: %s: number of changes */
								_n(
									'Roll back %s change',
									'Roll back %s changes',
									toRestore,
									'catalogrelay'
								),
								num( toRestore )
							) }
						</Button>
						<Button variant="tertiary" onClick={ discard }>
							{ __( 'Discard preview', 'catalogrelay' ) }
						</Button>
						{ totals.conflict > 0 && (
							<DownloadLink kind="conflicts" jobId={ previewId }>
								{ __( 'Download conflict list (CSV)', 'catalogrelay' ) }
							</DownloadLink>
						) }
					</div>
				</>
			) }
			{ confirming && (
				<ConfirmModal
					title={ __( 'Roll back this import?', 'catalogrelay' ) }
					confirmLabel={ __( 'Roll back now', 'catalogrelay' ) }
					busy={ busy }
					onCancel={ () => setConfirming( false ) }
					onConfirm={ confirm }
				>
					<p>
						{ sprintf(
							/* translators: 1: number of changes, 2: number of forced conflicts */
							_n(
								'%1$s change will be restored, including %2$s conflicts you chose to force. This cannot be undone.',
								'%1$s changes will be restored, including %2$s conflicts you chose to force. This cannot be undone.',
								toRestore,
								'catalogrelay'
							),
							num( toRestore ),
							num( forcedIds.length )
						) }
					</p>
				</ConfirmModal>
			) }
		</section>
	);
}
