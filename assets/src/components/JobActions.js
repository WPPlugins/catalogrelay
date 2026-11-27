import { __, _n, sprintf } from '@wordpress/i18n';
import { useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { post, errMsg } from '../api';
import { isDone, num } from '../util';
import {
	ConfirmModal,
	DownloadLink,
	ErrorNotice,
	keepFocus,
	ReasonButton,
} from './common';

export const goto = ( hash ) => {
	window.location.hash = hash;
};

function retryReason( disabled ) {
	if ( disabled === 'source_expired' ) {
		return __(
			'The original file has been deleted, so the failed rows cannot be retried. Upload the corrected failed-rows CSV as a new import instead.',
			'catalogrelay'
		);
	}
	if ( disabled === 'rolled_back' ) {
		return __( 'This import has been rolled back, so its failed rows are not retried.', 'catalogrelay' );
	}
	if ( disabled === 'not_finished' ) {
		return __(
			'Failed rows can be retried when the import has ended.',
			'catalogrelay'
		);
	}
	return '';
}

/** Pause/resume/cancel/recover, failed rows (download, retry), retry images, re-sync. */
export default function JobActions( { job, setJob, refresh } ) {
	const [ busy, setBusy ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ info, setInfo ] = useState( '' );
	const [ confirm, setConfirm ] = useState( false );
	const [ quota, setQuota ] = useState( false );
	const can = job.can || {};
	const done = isDone( job );

	const run = async ( name, fn ) => {
		setBusy( name );
		setError( '' );
		setInfo( '' );
		try {
			await fn();
		} catch ( e ) {
			setError( errMsg( e ) );
		}
		setBusy( '' );
	};
	const control = ( action ) =>
		run( action, async () => {
			const j = await post( `/jobs/${ job.id }/${ action }` );
			setJob( j );
			keepFocus(); // Recover and Cancel go away once used.
		} );
	const retry = ( noRollback ) =>
		run( 'retry', async () => {
			try {
				const r = await post( `/jobs/${ job.id }/retry`, noRollback ? { no_rollback_point: true } : {} );
				goto( `#/jobs/${ r.job_id }` );
			} catch ( e ) {
				if ( e && e.data && e.data.code === 'snapshot_quota' && ! noRollback ) {
					setQuota( true );
					return;
				}
				throw e;
			}
		} );
	const retryImages = () =>
		run( 'images', async () => {
			const r = await post( `/jobs/${ job.id }/retry-images` );
			setInfo(
				sprintf(
					/* translators: %s: number of images */
					_n(
						'%s image download was queued again.',
						'%s image downloads were queued again.',
						r.queued,
						'catalogrelay'
					),
					num( r.queued )
				)
			);
			refresh();
		} );
	const resync = () =>
		run( 'resync', async () => {
			const r = await post( `/jobs/${ job.id }/resync` );
			setInfo(
				sprintf(
					/* translators: %s: number of variable products */
					_n(
						'Re-sync done: %s variable product was synchronised with its variations, and the term counts were updated.',
						'Re-sync done: %s variable products were synchronised with their variations, and the term counts were updated.',
						r.parents,
						'catalogrelay'
					),
					num( r.parents )
				)
			);
		} );

	const stalled = job.status === 'stalled';
	return (
		<div className="cr-actions-block">
			<ErrorNotice>{ error }</ErrorNotice>
			<div className="cr-actions">
				{ can.recover && (
					<Button
						variant="primary"
						onClick={ () => control( 'recover' ) }
						isBusy={ busy === 'recover' }
						disabled={ !! busy }
						accessibleWhenDisabled
					>
						{ __( 'Recover', 'catalogrelay' ) }
					</Button>
				) }
				{ /* One button in one place: Pause turns into Resume (and back) without losing the keyboard focus. */ }
				{ ( ( can.pause && ! stalled ) || can.resume ) && (
					<Button
						variant={ can.resume ? 'primary' : 'secondary' }
						onClick={ () =>
							control( can.resume ? 'resume' : 'pause' )
						}
						isBusy={ busy === 'pause' || busy === 'resume' }
						disabled={ !! busy }
						accessibleWhenDisabled
					>
						{ can.resume
							? __( 'Resume', 'catalogrelay' )
							: __( 'Pause', 'catalogrelay' ) }
					</Button>
				) }
				{ can.cancel && (
					<Button
						variant="secondary"
						isDestructive
						onClick={ () => setConfirm( true ) }
					>
						{ stalled
							? __( 'Abandon', 'catalogrelay' )
							: __( 'Cancel import', 'catalogrelay' ) }
					</Button>
				) }
				{ done && job.failed_rows > 0 && (
					<>
						{ can.download_failed && (
							<DownloadLink kind="failed" jobId={ job.id }>
								{ __( 'Download failed rows (CSV)', 'catalogrelay' ) }
							</DownloadLink>
						) }
						<ReasonButton
							variant="secondary"
							onClick={ () => retry( false ) }
							isBusy={ busy === 'retry' }
							disabled={ !! busy }
							reason={ retryReason(
								can.retry || can.retry_disabled
									? can.retry_disabled
									: 'not_finished'
							) }
						>
							{ sprintf(
								/* translators: %s: number of failed rows */
								__( 'Retry failed rows (%s)', 'catalogrelay' ),
								num( job.failed_rows )
							) }
						</ReasonButton>
					</>
				) }
				{ done && can.retry_images && (
					<Button
						variant="secondary"
						onClick={ retryImages }
						isBusy={ busy === 'images' }
						disabled={ !! busy }
						accessibleWhenDisabled
					>
						{ __( 'Retry images only', 'catalogrelay' ) }
					</Button>
				) }
				{ done && job.processed > 0 && (
					<Button
						variant="tertiary"
						onClick={ resync }
						isBusy={ busy === 'resync' }
						disabled={ !! busy }
						accessibleWhenDisabled
					>
						{ __( 'Re-sync products', 'catalogrelay' ) }
					</Button>
				) }
			</div>
			{ info && (
				<p role="status" aria-live="polite">
					{ info }
				</p>
			) }
			{ quota && (
				<ConfirmModal
					title={ __( 'Retry without a rollback point?', 'catalogrelay' ) }
					confirmLabel={ __( 'Retry without rollback point', 'catalogrelay' ) }
					busy={ busy === 'retry' }
					onCancel={ () => setQuota( false ) }
					onConfirm={ async () => {
						await retry( true );
						setQuota( false );
					} }
				>
					<p>
						{ __( 'There is not enough room to store the snapshots needed for a rollback. You can retry anyway, but then this import, with its retries, can no longer be rolled back.', 'catalogrelay' ) }
					</p>
				</ConfirmModal>
			) }
			{ confirm && (
				<ConfirmModal
					title={
						stalled
							? __( 'Abandon this import?', 'catalogrelay' )
							: __( 'Cancel this import?', 'catalogrelay' )
					}
					confirmLabel={
						stalled
							? __( 'Abandon import', 'catalogrelay' )
							: __( 'Cancel import', 'catalogrelay' )
					}
					busy={ busy === 'cancel' }
					onCancel={ () => setConfirm( false ) }
					onConfirm={ async () => {
						await control( 'cancel' );
						setConfirm( false );
					} }
				>
					<p>
						{ __(
							'Rows that were already imported stay imported (use the rollback after cancelling if you want to undo them). No further rows are processed.',
							'catalogrelay'
						) }
					</p>
				</ConfirmModal>
			) }
		</div>
	);
}
