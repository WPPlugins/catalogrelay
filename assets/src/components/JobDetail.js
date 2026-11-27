import { __, _n, isRTL, sprintf } from '@wordpress/i18n';
import { useEffect, useRef, useState } from '@wordpress/element';
import { api, cfg } from '../api';
import { fmtDate, fmtDay, isActive, isDone, useJob, num, useFields, fieldLabel, fmtVal } from '../util';
import {
	CodeTable,
	codeCountsRows,
	ErrorNotice,
	ProgressView,
	QueueNotice,
	RowsTable,
	StatusLabel,
	StepHeading,
	Tiles,
	totalsTiles,
} from './common';
import JobActions from './JobActions';
import Rollback from './Rollback';

export const VERBS = {
	/* translators: 1: rows imported, 2: rows in the file */
	import: __( 'Imported %1$s of %2$s rows', 'catalogrelay' ),
	/* translators: 1: rows retried, 2: rows to retry */
	retry: __( 'Retried %1$s of %2$s rows', 'catalogrelay' ),
	/* translators: 1: rows checked, 2: rows in the file */
	dryrun: __( 'Checked %1$s of %2$s rows', 'catalogrelay' ),
};

export function verbFor( job ) {
	if ( job.mode === 'rollback_preview' ) {
		// The translators comment sits after `return`: the minifier turns these ifs into a ternary and drops comments before `return`.
		return /* translators: 1: entries done, 2: entries of the rollback point */ __( 'Preparing the rollback preview: %1$s of %2$s entries', 'catalogrelay' );
	}
	if ( job.status === 'rolling_back' ) {
		return /* translators: 1: entries done, 2: entries to roll back */ __( 'Rolling back: %1$s of %2$s entries', 'catalogrelay' );
	}
	return VERBS[ job.type ] || VERBS.import;
}

export function jobTiles( job ) {
	if ( job.totals && job.totals.rows !== undefined && ! isActive( job ) ) {
		return totalsTiles( job.totals );
	}
	return [
		[ __( 'Rows in file', 'catalogrelay' ), job.total ],
		[ __( 'Processed', 'catalogrelay' ), job.processed ],
		[ __( 'Skipped', 'catalogrelay' ), job.skipped ],
		[ __( 'Failed', 'catalogrelay' ), job.failed, job.failed ? 'bad' : '' ],
		[ __( 'Warnings', 'catalogrelay' ), job.warnings, job.warnings ? 'warn' : '' ],
	];
}

export function useSummary( job ) {
	const [ summary, setSummary ] = useState( null );
	const key = job ? job.id + ':' + job.status : '';
	useEffect( () => {
		if ( ! job || isActive( job ) ) {
			return undefined;
		}
		let live = true;
		api( `/jobs/${ job.id }/summary` )
			.then( ( s ) => live && setSummary( { id: job.id, data: s } ) )
			.catch( () => {} );
		return () => {
			live = false;
		};
	}, [ key ] ); // eslint-disable-line react-hooks/exhaustive-deps
	// Never another job's summary (a new check of the step until its own arrives).
	return summary && job && summary.id === job.id ? summary.data : null;
}

export function SummaryTables( { summary } ) {
	if ( ! summary ) {
		return null;
	}
	return (
		<div className="cr-summary">
			<CodeTable caption={ __( 'Errors by code', 'catalogrelay' ) } rows={ codeCountsRows( summary.failed, summary.texts ) } />
			<CodeTable caption={ __( 'Warnings by code', 'catalogrelay' ) } rows={ codeCountsRows( summary.warning, summary.texts ) } />
			<CodeTable caption={ __( 'Skipped rows by code', 'catalogrelay' ) } rows={ codeCountsRows( summary.skipped, summary.texts ) } />
		</div>
	);
}

export function JobFacts( { job } ) {
	const exp = fmtDay( job.snapshot_expires );
	const facts = [
		[ __( 'File', 'catalogrelay' ), job.file_name || '–' ],
		[ __( 'Started', 'catalogrelay' ), fmtDate( job.started_at || job.created_at ) || '–' ],
		[ __( 'Finished', 'catalogrelay' ), fmtDate( job.finished_at ) || '–' ],
		[ __( 'Snapshots kept until', 'catalogrelay' ), exp || '–' ],
	];
	if ( job.retry_of ) {
		facts.push( [ __( 'Retry of', 'catalogrelay' ), <a key="r" href={ `#/jobs/${ job.retry_of }` }>{ `#${ job.retry_of }` }</a> ] );
	}
	return (
		<dl className="cr-facts">
			{ facts.map( ( [ k, v ] ) => (
				<div key={ k }>
					<dt>{ k }</dt>
					<dd>{ v }</dd>
				</div>
			) ) }
		</dl>
	);
}

const ROW_STATUSES = {
	failed: __( 'Failed', 'catalogrelay' ),
	warning: __( 'Warning', 'catalogrelay' ),
	skipped: __( 'Skipped', 'catalogrelay' ),
	changed: __( 'Will change', 'catalogrelay' ),
	resolved: __( 'Fixed', 'catalogrelay' ),
};

export function RowCells( { row, fields } ) {
	return (
		<tr key={ row.id }>
			<td>{ row.row }</td>
			<td>
				{ ROW_STATUSES[ row.status ] || row.status }
				{ row.status === 'resolved' && row.resolved_by > 0 && (
					<>
						<br />
						<a href={ `#/jobs/${ row.resolved_by }` }>
							{ sprintf(
								/* translators: %s: job number */
								__( 'by retry #%s', 'catalogrelay' ),
								row.resolved_by
							) }
						</a>
					</>
				) }
			</td>
			<td>
				<code>{ row.code }</code>
				<br />
				{ row.message }
			</td>
			<td>{ row.product_id || '–' }</td>
			<td>
				{ row.diff
					? (
						<ul className="cr-diff">
							{ row.diff.map( ( d, i ) => (
								<li key={ i }>
									<strong>{ fieldLabel( fields, d.f ) }</strong>: { fmtVal( d.old ) } { isRTL() ? '←' : '→' } { fmtVal( d.new ) }
								</li>
							) )}
						</ul>
					)
					: row.fields.map( ( f ) => fieldLabel( fields, f ) ).join( ', ' ) }
			</td>
		</tr>
	);
}

export function RowsHead() {
	return (
		<tr>
			<th scope="col">{ __( 'Row', 'catalogrelay' ) }</th>
			<th scope="col">{ __( 'Status', 'catalogrelay' ) }</th>
			<th scope="col">{ __( 'Code and message', 'catalogrelay' ) }</th>
			<th scope="col">{ __( 'Product ID', 'catalogrelay' ) }</th>
			<th scope="col">{ __( 'Fields', 'catalogrelay' ) }</th>
		</tr>
	);
}

export default function JobDetail( { id } ) {
	const { job, setJob, error, refresh } = useJob( id );
	const summary = useSummary( job );
	const fields = useFields();
	const [ filter, setFilter ] = useState( '' );
	// Announced when the job ends while the page is open (the status in the heading is not read out by itself).
	const [ ended, setEnded ] = useState( '' );
	const wasActive = useRef( false );
	useEffect( () => {
		if ( ! job ) {
			return;
		}
		if ( wasActive.current && isDone( job ) ) {
			setEnded(
				sprintf(
					/* translators: %s: status, e.g. Completed */
					__( 'The job has ended: %s', 'catalogrelay' ),
					job.label || job.status
				)
			);
		}
		wasActive.current = isActive( job );
	}, [ job ] );

	if ( error && ! job ) {
		return (
			<>
				<p><a href="#/">{ __( 'Back to the import history', 'catalogrelay' ) }</a></p>
				<ErrorNotice>{ error }</ErrorNotice>
			</>
		);
	}
	if ( ! job ) {
		return <p>{ __( 'Loading…', 'catalogrelay' ) }</p>;
	}
	const active = isActive( job );
	const isImport = job.type === 'import' || job.type === 'retry';
	const kindLabel = { import: __( 'Import', 'catalogrelay' ), retry: __( 'Retry', 'catalogrelay' ), dryrun: __( 'Check', 'catalogrelay' ) }[ job.type ] || job.type;
	return (
		<div className="cr-detail">
			<p>
				<a href="#/">{ __( '← Import history', 'catalogrelay' ) }</a>
			</p>
			<StepHeading>
				{ sprintf(
					/* translators: 1: Import/Retry, 2: job number */
					__( '%1$s #%2$s', 'catalogrelay' ),
					kindLabel,
					job.id
				) }
				{ ' ' }
				<StatusLabel status={ job.status } label={ job.label } />
			</StepHeading>
			<p className="screen-reader-text" role="status" aria-live="polite">
				{ ended }
			</p>
			{ job.status === 'stalled' && (
				<ErrorNotice status="warning">
					{ __( 'This job has not reported progress for more than five minutes. Use Recover to continue it, or Abandon to stop it.', 'catalogrelay' ) }
				</ErrorNotice>
			) }
			{ job.status === 'blocked' && (
				<ErrorNotice status="warning">
					{ __( 'Nothing was imported: the file had errors and the import was set to stop when any row has an error.', 'catalogrelay' ) }
				</ErrorNotice>
			) }
			{ job.last_error && ! active && (
				<ErrorNotice>{ job.last_error }</ErrorNotice>
			) }
			<QueueNotice job={ job } onJob={ setJob } />
			{ ( active || job.status === 'paused' ) && job.status !== 'rolling_back' && <ProgressView job={ job } verb={ verbFor( job ) } /> }
			{ job.images_pending > 0 && (
				<p role="status">
					{ sprintf(
						/* translators: %s: number of images */
						_n(
							'%s image is still being downloaded in the background.',
							'%s images are still being downloaded in the background.',
							job.images_pending,
							'catalogrelay'
						),
						num( job.images_pending )
					) }
				</p>
			) }
			<Tiles items={ jobTiles( job ) } />
			<JobFacts job={ job } />
			{ isImport && <JobActions job={ job } setJob={ setJob } refresh={ refresh } /> }
			{ isImport && job.can && job.type === 'import' && (
				<Rollback job={ job } refresh={ refresh } />
			) }
			{ isDone( job ) && <SummaryTables summary={ summary } /> }
			{ isImport && (
				<section className="cr-section" aria-labelledby="cr-rows-h">
					<h3 id="cr-rows-h">{ __( 'Rows', 'catalogrelay' ) }</h3>
					<div className="cr-field">
						<label htmlFor="cr-status-filter">{ __( 'Show rows with status', 'catalogrelay' ) }</label>
						<select id="cr-status-filter" value={ filter } onChange={ ( e ) => setFilter( e.target.value ) }>
							<option value="">{ __( 'All recorded rows', 'catalogrelay' ) }</option>
							<option value="failed">{ __( 'Failed', 'catalogrelay' ) }</option>
							<option value="warning">{ __( 'Warning', 'catalogrelay' ) }</option>
							<option value="skipped">{ __( 'Skipped', 'catalogrelay' ) }</option>
						</select>
					</div>
					<RowsTable
						jobId={ job.id }
						query={ { status: filter } }
						caption={ __( 'Recorded rows of this job (failed, warning and skipped rows)', 'catalogrelay' ) }
						head={ <RowsHead /> }
						renderRow={ ( r ) => <RowCells key={ r.id } row={ r } fields={ fields } /> }
						empty={ __( 'No rows with this status.', 'catalogrelay' ) }
						version={ isDone( job ) ? 'done' : 'live' }
					/>
				</section>
			) }
		</div>
	);
}
