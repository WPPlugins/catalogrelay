import { __, _n, sprintf } from '@wordpress/i18n';
import { useEffect } from '@wordpress/element';
import { isActive, isDone, num, useJob } from '../util';
import { ErrorNotice, ProgressView, QueueNotice, StatusLabel, StepHeading, Tiles } from './common';
import JobActions from './JobActions';
import { jobTiles, SummaryTables, useSummary, verbFor } from './JobDetail';

/** Import progress, then the result. The server does the work; this only polls. */
export default function RunStep( { jobId, onPhase, onRestart } ) {
	const { job, setJob, error, refresh } = useJob( jobId );
	const summary = useSummary( job );
	const done = !! job && isDone( job );
	useEffect( () => {
		onPhase( done ? 'result' : 'import' );
	}, [ done ] ); // eslint-disable-line react-hooks/exhaustive-deps

	if ( ! job ) {
		return (
			<section aria-labelledby="cr-step-h">
				<StepHeading id="cr-step-h">{ __( 'Step 4: Import', 'catalogrelay' ) }</StepHeading>
				<ErrorNotice>{ error }</ErrorNotice>
				<p>{ __( 'Loading…', 'catalogrelay' ) }</p>
			</section>
		);
	}
	if ( ! done ) {
		return (
			<section aria-labelledby="cr-step-h" key="run">
				<StepHeading id="cr-step-h">{ __( 'Step 4: Import', 'catalogrelay' ) }</StepHeading>
				<p>
					<StatusLabel status={ job.status } label={ job.label } />
				</p>
				{ job.status === 'stalled' && (
					<ErrorNotice status="warning">
						{ __( 'This import has not reported progress for more than five minutes. Use Recover to continue it, or Abandon to stop it.', 'catalogrelay' ) }
					</ErrorNotice>
				) }
				<QueueNotice job={ job } onJob={ setJob } />
				<ProgressView job={ job } verb={ verbFor( job ) } />
				<p className="description">
					{ __( 'The import runs in the background. You can close this page and come back later: it keeps going, and its progress is shown in the import history.', 'catalogrelay' ) }
				</p>
				<JobActions job={ job } setJob={ setJob } refresh={ refresh } />
			</section>
		);
	}
	return (
		<section aria-labelledby="cr-step-h" key="result">
			<StepHeading id="cr-step-h">{ __( 'Step 5: Result', 'catalogrelay' ) }</StepHeading>
			<p className="cr-live" role="status" aria-live="polite">
				<StatusLabel status={ job.status } label={ job.label } />
				{ ' ' }
				{ sprintf(
					/* translators: 1: processed, 2: total */
					_n(
						'Processed %1$s of %2$s row.',
						'Processed %1$s of %2$s rows.',
						job.total,
						'catalogrelay'
					),
					num( job.processed ),
					num( job.total )
				) }
			</p>
			{ job.status === 'blocked' && (
				<ErrorNotice status="warning">
					{ __( 'Nothing was imported: the file had errors and the import was set to stop when any row has an error.', 'catalogrelay' ) }
				</ErrorNotice>
			) }
			{ job.last_error && <ErrorNotice>{ job.last_error }</ErrorNotice> }
			<Tiles items={ jobTiles( job ) } />
			{ job.images_pending > 0 && ! isActive( job ) && (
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
			<SummaryTables summary={ summary } />
			<JobActions job={ job } setJob={ setJob } refresh={ refresh } />
			<div className="cr-actions">
				<a className="button" href={ `#/jobs/${ job.id }` }>
					{ __( 'Open import details (rows, rollback)', 'catalogrelay' ) }
				</a>
				<button type="button" className="button" onClick={ onRestart }>
					{ __( 'Import another file', 'catalogrelay' ) }
				</button>
			</div>
		</section>
	);
}
