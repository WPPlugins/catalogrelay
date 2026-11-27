import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

export const cfg = window.catalogrelayData || {};
const NS = '/catalogrelay/v1';

export const api = ( path, opts = {} ) => apiFetch( { path: NS + path, ...opts } );
export const post = ( path, data ) => api( path, { method: 'POST', data } );

export function errMsg( e ) {
	return e && e.message ? e.message : __( 'Something went wrong. Please try again.', 'catalogrelay' );
}

/**
 * Download link of a CSV (served by admin-post.php, nonce protected).
 *
 * @param {string} kind  failed|issues|diff|conflicts|sample
 * @param {number} jobId Job id (not needed for sample).
 */
export function downloadHref( kind, jobId ) {
	const q = new URLSearchParams( {
		action: cfg.downloadAction,
		_wpnonce: cfg.downloadNonce,
		kind,
	} );
	if ( jobId ) {
		q.set( 'job_id', String( jobId ) );
	}
	return `${ cfg.downloadUrl }?${ q.toString() }`;
}

/**
 * downloadHref() with a fresh nonce: the page's nonce expires while the page stays open, and a new login (the session
 * expired) invalidates it at once, while the REST calls go on working.
 *
 * @param {string} kind  failed|issues|diff|conflicts|sample
 * @param {number} jobId Job id (not needed for sample).
 * @return {Promise<string>} Link.
 */
export function freshDownloadHref( kind, jobId ) {
	return api( '/download-nonce' )
		.then( ( r ) => {
			cfg.downloadNonce = r.nonce;
		} )
		.catch( () => {} )
		.then( () => downloadHref( kind, jobId ) );
}

/**
 * Cancel a dry run or rollback preview the page no longer follows: it would keep the read group (and its place in the
 * queue) for nothing. A running one takes the cancel at its next chunk; when the background queue is stalled, that chunk
 * is run here.
 *
 * @param {number} id Job id.
 */
export function abandonJob( id ) {
	post( `/jobs/${ id }/cancel` )
		.then(
			( j ) =>
				j &&
				j.raw_status === 'running' &&
				j.as_stalled &&
				post( `/jobs/${ id }/advance` )
		)
		.catch( () => {} );
}

let fieldsCache = null;
export function loadFields() {
	if ( ! fieldsCache ) {
		fieldsCache = api( '/fields' ).catch( ( e ) => {
			fieldsCache = null;
			throw e;
		} );
	}
	return fieldsCache;
}
