import { __, _n, sprintf } from '@wordpress/i18n';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { Button, Spinner } from '@wordpress/components';
import { api, cfg, downloadHref, errMsg } from '../api';
import { fmtDate, fmtDay, isActive, num, POLL_MS } from '../util';
import { ErrorNotice, StatusLabel } from './common';
import { goto } from './JobActions';

function EmptyState() {
	return (
		<div className="cr-empty">
			<h2 className="cr-step-heading">{ __( 'Import products from a CSV file, safely', 'catalogrelay' ) }</h2>
			<p>
				{ __( 'CatalogRelay checks your file first and shows exactly what would change, so bad rows are found before anything is written.', 'catalogrelay' ) }
			</p>
			<p>
				{ __( 'If something goes wrong, you can retry only the failed rows, and roll the whole import back without undoing the stock your customers already bought.', 'catalogrelay' ) }
			</p>
			<div className="cr-actions">
				<Button variant="primary" onClick={ () => goto( '#/new' ) }>
					{ __( 'Start import', 'catalogrelay' ) }
				</Button>
				<a className="button" href={ downloadHref( 'sample' ) } download>
					{ __( 'Download sample CSV', 'catalogrelay' ) }
				</a>
			</div>
		</div>
	);
}

export default function Home() {
	const [ jobs, setJobs ] = useState( null );
	const [ next, setNext ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ more, setMore ] = useState( false );

	useEffect( () => {
		api( '/jobs?per_page=20' )
			.then( ( r ) => {
				setJobs( r.jobs );
				setNext( r.next_after );
			} )
			.catch( ( e ) => {
				setError( errMsg( e ) );
				setJobs( [] );
			} );
	}, [] );

	const anyActive = !! jobs && jobs.some( isActive );
	const jobsRef = useRef( jobs );
	jobsRef.current = jobs;
	const refreshActive = useCallback( () => {
		( jobsRef.current || [] ).filter( isActive ).forEach( ( j ) => {
			api( `/jobs/${ j.id }` )
				.then( ( fresh ) =>
					setJobs( ( c ) => ( c || [] ).map( ( x ) => ( x.id === fresh.id ? fresh : x ) ) )
				)
				.catch( () => {} );
		} );
	}, [] );
	useEffect( () => {
		if ( ! anyActive ) {
			return undefined;
		}
		const t = setInterval( refreshActive, POLL_MS );
		return () => clearInterval( t );
	}, [ anyActive, refreshActive ] );

	if ( jobs === null ) {
		return (
			<p>
				<Spinner /> { __( 'Loading…', 'catalogrelay' ) }
			</p>
		);
	}
	const loadMore = async () => {
		setMore( true );
		try {
			const r = await api( `/jobs?per_page=20&after_id=${ next }` );
			setJobs( ( c ) => [ ...( c || [] ), ...r.jobs ] );
			setNext( r.next_after );
		} catch ( e ) {
			setError( errMsg( e ) );
		}
		setMore( false );
	};

	if ( ! jobs.length && ! error ) {
		return <EmptyState />;
	}
	return (
		<div className="cr-home">
			<div className="cr-head">
				<h2 className="cr-step-heading">{ __( 'Import history', 'catalogrelay' ) }</h2>
				<Button variant="primary" onClick={ () => goto( '#/new' ) }>
					{ __( 'Start import', 'catalogrelay' ) }
				</Button>
			</div>
			<ErrorNotice>{ error }</ErrorNotice>
			{ cfg.snapshotDays > 0 && (
				<p className="description">
					{ sprintf(
						/* translators: %s: number of days */
						_n(
							'Rollback points are kept for %s day after an import.',
							'Rollback points are kept for %s days after an import.',
							cfg.snapshotDays,
							'catalogrelay'
						),
						num( cfg.snapshotDays )
					) }{ ' ' }
					{ cfg.settingsUrl && <a href={ cfg.settingsUrl }>{ __( 'Change in settings', 'catalogrelay' ) }</a> }
				</p>
			) }
			<div className="cr-scroll" role="region" aria-label={ __( 'Import history', 'catalogrelay' ) } tabIndex="0">
				<table className="widefat striped cr-table">
					<caption>{ __( 'Previous imports, newest first', 'catalogrelay' ) }</caption>
					<thead>
						<tr>
							<th scope="col">{ __( 'Status', 'catalogrelay' ) }</th>
							<th scope="col">{ __( 'File', 'catalogrelay' ) }</th>
							<th scope="col">{ __( 'Rows (failed)', 'catalogrelay' ) }</th>
							<th scope="col">{ __( 'Started', 'catalogrelay' ) }</th>
							<th scope="col">{ __( 'Snapshots expire', 'catalogrelay' ) }</th>
							<th scope="col">{ __( 'Actions', 'catalogrelay' ) }</th>
						</tr>
					</thead>
					<tbody>
						{ jobs.map( ( j ) => (
							<tr key={ j.id }>
								<td>
									<StatusLabel status={ j.status } label={ j.label } />
								</td>
								<td>
									{ j.file_name || '–' }
									{ j.type === 'retry' && (
										<>
											<br />
											<em>{ sprintf( /* translators: %s: job number */ __( 'Retry of #%s', 'catalogrelay' ), j.retry_of ) }</em>
										</>
									) }
								</td>
								<td>
									{ num( j.total ) } ({ num( j.failed ) })
								</td>
								<td>{ fmtDate( j.started_at || j.created_at ) }</td>
								<td>{ fmtDay( j.snapshot_expires ) || '–' }</td>
								<td>
									<a href={ `#/jobs/${ j.id }` }>
										{ __( 'Details', 'catalogrelay' ) }
										<span className="screen-reader-text">{ ' ' + sprintf( /* translators: %s: job number */ __( 'of job %s', 'catalogrelay' ), j.id ) }</span>
									</a>
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			</div>
			{ next && (
				<p>
					<Button variant="secondary" onClick={ loadMore } isBusy={ more } disabled={ more } accessibleWhenDisabled>
						{ __( 'Load older imports', 'catalogrelay' ) }
					</Button>
				</p>
			) }
		</div>
	);
}
