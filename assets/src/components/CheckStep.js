import { __, _n, sprintf } from '@wordpress/i18n';
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { abandonJob, post, errMsg } from '../api';
import { isActive, isDone, num, useFields, useJob, fieldLabel } from '../util';
import {
	CodeTable,
	codeCountsRows,
	ConfirmModal,
	DownloadLink,
	ErrorNotice,
	keepFocus,
	ProgressView,
	QueueNotice,
	ReasonButton,
	RowsTable,
	StepHeading,
	Tiles,
	totalsTiles,
} from './common';
import { jobOptions } from './MapStep';
import { RowCells, RowsHead, useSummary } from './JobDetail';

export default function CheckStep( { upload, mapping, options, setOptions, onBack, onImport } ) {
	const [ jobId, setJobId ] = useState( 0 );
	const [ error, setError ] = useState( '' );
	const [ run, setRun ] = useState( 0 );
	const [ view, setView ] = useState( null );
	const [ field, setField ] = useState( '' );
	const [ starting, setStarting ] = useState( false );
	const [ quota, setQuota ] = useState( false );
	const fields = useFields();
	const { job, setJob, error: jobError, refresh } = useJob( jobId );
	const summary = useSummary( job );
	const started = useRef( 0 );
	const pending = useRef( 0 ); // The check started here until it has ended.
	const [ ranWith, setRanWith ] = useState( '' );

	useEffect( () => {
		started.current += 1;
		const mine = started.current;
		setJobId( 0 );
		setError( '' );
		setView( null );
		setRanWith( JSON.stringify( jobOptions( options ) ) );
		post( '/jobs', {
			type: 'dryrun',
			upload_ref: upload.upload_ref,
			mapping,
			options: jobOptions( options ),
			mode: options.skipDiff ? 'preflight' : 'import_diff',
		} )
			.then( ( r ) => {
				if ( started.current !== mine ) {
					abandonJob( r.job_id ); // Replaced or left while it was being created.
					return;
				}
				pending.current = r.job_id;
				setJobId( r.job_id );
			} )
			.catch( ( e ) => started.current === mine && setError( errMsg( e ) ) );
		// A check left before it ended (Back, another page, a new check) is cancelled: it would hold the read group.
		return () => {
			started.current += 1;
			if ( pending.current ) {
				abandonJob( pending.current );
				pending.current = 0;
			}
		};
	}, [ run ] ); // eslint-disable-line react-hooks/exhaustive-deps
	useEffect( () => {
		if ( job && isDone( job ) && pending.current === job.id ) {
			pending.current = 0;
		}
	}, [ job ] );

	const totals = ( job && job.totals ) || {};
	const finished = job && isDone( job );
	const ready = finished && job.plan;
	const failed = totals.failed || 0;
	const errorCodes = summary ? summary.failed || {} : {};
	const ambiguous = !! errorCodes.ambiguous_decimal;
	const blockAll = options.on_error === 'block_all' && failed > 0;
	const writes = ( totals.created || 0 ) + ( totals.updated || 0 );
	// The decimal separator was changed after this check: its plan does not fit the options any more.
	const outdated = ranWith !== JSON.stringify( jobOptions( options ) );
	let reason = '';
	if ( ready && outdated ) {
		reason = __(
			'The separators were changed: check the file again first.',
			'catalogrelay'
		);
	} else if ( blockAll ) {
		reason = __(
			'Nothing would be imported because rows have errors.',
			'catalogrelay'
		);
	} else if ( ready && ! writes ) {
		reason = failed
			? __( 'Nothing would be imported: every row has an error or is skipped.', 'catalogrelay' )
			: __( 'Nothing would change: the file has no new products and no changes to existing ones.', 'catalogrelay' );
	}
	const again = () => {
		setRun( run + 1 );
		keepFocus();
	};
	const diffMode = ! options.skipDiff;
	const curView = view !== null ? view : failed ? 'failed' : diffMode ? 'changed' : 'warning';

	const startImport = async ( noRollback ) => {
		setStarting( true );
		setError( '' );
		try {
			const r = await post( '/jobs', {
				type: 'import',
				upload_ref: upload.upload_ref,
				mapping,
				options: jobOptions( options ),
				plan_id: job.plan.plan_id,
				plan_hash: job.plan.hash,
				no_rollback_point: !! noRollback,
			} );
			onImport( r.job_id );
		} catch ( e ) {
			if ( e && e.data && e.data.code === 'snapshot_quota' && ! noRollback ) {
				setQuota( true );
			} else {
				setError( errMsg( e ) );
			}
		}
		setStarting( false );
	};

	const views = [
		diffMode && [ 'changed', __( 'Only changes', 'catalogrelay' ) ],
		[ 'failed', __( 'Only errors', 'catalogrelay' ) ],
		[ 'warning', __( 'Only warnings', 'catalogrelay' ) ],
		[ 'skipped', __( 'Only skipped rows', 'catalogrelay' ) ],
		[ '', __( 'Everything', 'catalogrelay' ) ],
	].filter( Boolean );
	const fieldChoices = ( fields ? fields.fields.map( ( f ) => f.key ) : [] ).filter( ( k ) => mapping[ k ] !== undefined );
	if ( Object.keys( mapping ).some( ( k ) => k.startsWith( 'attr:' ) ) ) {
		fieldChoices.push( 'attributes' );
	}

	return (
		<section aria-labelledby="cr-step-h">
			<StepHeading id="cr-step-h">{ __( 'Step 3: Check the file and preview the changes', 'catalogrelay' ) }</StepHeading>
			<p className="cr-live" role="status" aria-live="polite">
				{ ready
					? sprintf(
							/* translators: %s: number of rows */
							_n(
								'Check finished: %s row examined. Nothing has been changed yet.',
								'Check finished: %s rows examined. Nothing has been changed yet.',
								totals.rows || 0,
								'catalogrelay'
							),
							num( totals.rows )
					  )
					: '' }
			</p>
			<ErrorNotice>{ error }</ErrorNotice>
			{ error && ! jobId && (
				<div className="cr-actions">
					<Button variant="secondary" onClick={ again }>
						{ __( 'Try again', 'catalogrelay' ) }
					</Button>
				</div>
			) }
			{ jobId > 0 && ! job && jobError && (
				<>
					<ErrorNotice>{ jobError }</ErrorNotice>
					<div className="cr-actions">
						<Button variant="secondary" onClick={ refresh }>
							{ __( 'Try again', 'catalogrelay' ) }
						</Button>
					</div>
				</>
			) }
			{ job && isActive( job ) && (
				<>
					<ProgressView job={ job } verb={ __( 'Checked %1$s of %2$s rows', 'catalogrelay' ) } />
					<QueueNotice job={ job } onJob={ setJob } />
				</>
			) }
			{ finished && ! job.plan && (
				<ErrorNotice>
					{ job.last_error || __( 'The check did not finish. Go back and try again.', 'catalogrelay' ) }
				</ErrorNotice>
			) }
			{ ready && (
				<>
					<Tiles items={ totalsTiles( totals ) } />
					{ failed > 0 && ( blockAll || writes > 0 ) && (
						<ErrorNotice status="warning">
							{ options.on_error === 'block_all'
								? __( 'Some rows have errors and the import is set to stop when any row has an error, so nothing would be imported. Fix the file, or go back and change this option.', 'catalogrelay' )
								: __( 'Rows with errors will be skipped; all valid rows are imported.', 'catalogrelay' ) }
						</ErrorNotice>
					) }
					{ ambiguous && (
						<div className="cr-missing" role="group" aria-labelledby="cr-amb-h">
							<strong id="cr-amb-h">
								{ __( 'Some prices use a different decimal separator than expected. Choose the separator your file uses and check again.', 'catalogrelay' ) }
							</strong>
							<div className="cr-inline-fields">
								<div className="cr-field">
									<label htmlFor="cr-amb-dec">{ __( 'Decimal separator in the file', 'catalogrelay' ) }</label>
									<select id="cr-amb-dec" value={ options.decimal } onChange={ ( e ) => setOptions( { ...options, decimal: e.target.value, thousand: e.target.value === ',' ? '.' : ',' } ) }>
										<option value=".">{ __( 'Point (12.50)', 'catalogrelay' ) }</option>
										<option value=",">{ __( 'Comma (12,50)', 'catalogrelay' ) }</option>
									</select>
								</div>
							</div>
							<Button variant="secondary" onClick={ again }>
								{ __( 'Check again', 'catalogrelay' ) }
							</Button>
						</div>
					) }
					<CodeTable caption={ __( 'Errors by code', 'catalogrelay' ) } rows={ codeCountsRows( summary && summary.failed, summary && summary.texts ) } />
					<CodeTable caption={ __( 'Warnings by code', 'catalogrelay' ) } rows={ codeCountsRows( summary && summary.warning, summary && summary.texts ) } />
					<CodeTable caption={ __( 'Skipped rows by code', 'catalogrelay' ) } rows={ codeCountsRows( summary && summary.skipped, summary && summary.texts ) } />

					<h3>{ diffMode ? __( 'Rows and changes', 'catalogrelay' ) : __( 'Rows with issues', 'catalogrelay' ) }</h3>
					<div className="cr-inline-fields">
						<div className="cr-field">
							<label htmlFor="cr-view">{ __( 'Show', 'catalogrelay' ) }</label>
							<select id="cr-view" value={ curView } onChange={ ( e ) => setView( e.target.value ) }>
								{ views.map( ( [ v, l ] ) => (
									<option key={ v } value={ v }>{ l }</option>
								) ) }
							</select>
						</div>
						<div className="cr-field">
							<label htmlFor="cr-field">{ __( 'Field', 'catalogrelay' ) }</label>
							<select id="cr-field" value={ field } onChange={ ( e ) => setField( e.target.value ) }>
								<option value="">{ __( 'All fields', 'catalogrelay' ) }</option>
								{ fieldChoices.map( ( k ) => (
									<option key={ k } value={ k.replace( /[^a-z0-9_-]/g, '' ) }>{ fieldLabel( fields, k ) }</option>
								) ) }
							</select>
						</div>
					</div>
					{ totals.diff_overflow > 0 && (
						<p>
							{ sprintf(
								/* translators: %s: number of changes listed */
								_n(
									'Only the first %s change is listed here. The import still applies every change.',
									'Only the first %s changes are listed here. The import still applies every change.',
									totals.diff_rows,
									'catalogrelay'
								),
								num( totals.diff_rows )
							) }
						</p>
					) }
					<RowsTable
						jobId={ job.id }
						query={ { status: curView, field } }
						caption={ __( 'Rows of the check, with the changes the import would make', 'catalogrelay' ) }
						head={ <RowsHead /> }
						renderRow={ ( r ) => <RowCells key={ r.id } row={ r } fields={ fields } /> }
						empty={ __( 'No rows in this view.', 'catalogrelay' ) }
					/>
					<div className="cr-actions">
						<DownloadLink kind="issues" jobId={ job.id }>
							{ __( 'Download issue list (CSV)', 'catalogrelay' ) }
						</DownloadLink>
						{ diffMode && (
							<DownloadLink kind="diff" jobId={ job.id }>
								{ __( 'Download changes (CSV)', 'catalogrelay' ) }
							</DownloadLink>
						) }
					</div>
				</>
			) }
			<div className="cr-actions cr-nav-actions">
				<Button variant="tertiary" onClick={ onBack }>
					{ __( 'Back to column mapping', 'catalogrelay' ) }
				</Button>
				<ReasonButton
					variant="primary"
					isBusy={ starting }
					disabled={ ! ready || starting }
					reason={ reason }
					onClick={ () => startImport( false ) }
				>
					{ __( 'Start import', 'catalogrelay' ) }
				</ReasonButton>
			</div>
			{ quota && (
				<ConfirmModal
					title={ __( 'Import without a rollback point?', 'catalogrelay' ) }
					confirmLabel={ __( 'Import without rollback point', 'catalogrelay' ) }
					busy={ starting }
					onCancel={ () => setQuota( false ) }
					onConfirm={ async () => {
						await startImport( true );
						setQuota( false );
					} }
				>
					<p>
						{ __( 'There is not enough room to store the snapshots needed for a rollback. You can import anyway, but this import cannot be rolled back afterwards.', 'catalogrelay' ) }
					</p>
				</ConfirmModal>
			) }
		</section>
	);
}
