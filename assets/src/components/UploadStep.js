import { __, _n, sprintf } from '@wordpress/i18n';
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, Spinner } from '@wordpress/components';
import { api, cfg, downloadHref, errMsg, post } from '../api';
import { fmtBytes, num } from '../util';
import { ErrorNotice, StepHeading } from './common';

const ENCODINGS = [
	[ 'UTF-8', __( 'UTF-8', 'catalogrelay' ) ],
	[ 'UTF-8-BOM', __( 'UTF-8 with BOM', 'catalogrelay' ) ],
	[ 'UTF-16LE', __( 'UTF-16 (little endian)', 'catalogrelay' ) ],
	[ 'Windows-1252', __( 'Windows-1252 (Western European)', 'catalogrelay' ) ],
];
const DELIMITERS = [
	[ ',', __( 'Comma ( , )', 'catalogrelay' ) ],
	[ ';', __( 'Semicolon ( ; )', 'catalogrelay' ) ],
	[ '\t', __( 'Tab', 'catalogrelay' ) ],
	[ '|', __( 'Pipe ( | )', 'catalogrelay' ) ],
];

export function PreviewTable( { upload } ) {
	return (
		<div className="cr-scroll" role="region" aria-label={ __( 'Preview of the first rows', 'catalogrelay' ) } tabIndex="0">
			<table className="widefat striped cr-table cr-preview">
				<caption>
					{ sprintf(
						/* translators: %s: file name */
						__( 'First rows of %s', 'catalogrelay' ),
						upload.name
					) }
				</caption>
				<thead>
					<tr>
						{ upload.header.map( ( h, i ) => (
							<th scope="col" key={ i }>
								{ h || sprintf( /* translators: %s: column number */ __( 'Column %s', 'catalogrelay' ), i + 1 ) }
							</th>
						) ) }
					</tr>
				</thead>
				<tbody>
					{ upload.preview.map( ( row, r ) => (
						<tr key={ r }>
							{ upload.header.map( ( h, i ) => (
								<td key={ i }>{ row[ i ] }</td>
							) ) }
						</tr>
					) ) }
				</tbody>
			</table>
		</div>
	);
}

export default function UploadStep( { upload, setUpload, onNext } ) {
	const [ file, setFile ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ status, setStatus ] = useState( '' );
	const [ incoming, setIncoming ] = useState( null );
	const [ pick, setPick ] = useState( '' );
	const input = useRef();

	useEffect( () => {
		if ( cfg.incoming ) {
			api( '/uploads/incoming' )
				.then( ( r ) => setIncoming( r.enabled ? r.files : null ) )
				.catch( () => {} );
		}
	}, [] );

	const tooBig = file && cfg.maxUpload && file.size > cfg.maxUpload;
	const accept = ( info ) => {
		setUpload( info );
		setStatus(
			sprintf(
				/* translators: 1: file name, 2: number of rows */
				_n( '%1$s uploaded: %2$s data row found.', '%1$s uploaded: %2$s data rows found.', info.rows, 'catalogrelay' ),
				info.name,
				num( info.rows )
			)
		);
	};
	const doUpload = async () => {
		setError( '' );
		if ( ! file ) {
			setError( __( 'Choose a CSV file first.', 'catalogrelay' ) );
			input.current && input.current.focus();
			return;
		}
		if ( tooBig ) {
			return;
		}
		setBusy( true );
		try {
			const fd = new FormData();
			fd.append( 'file', file );
			accept( await api( '/uploads', { method: 'POST', body: fd } ) );
		} catch ( e ) {
			setUpload( null );
			setError( errMsg( e ) );
		}
		setBusy( false );
	};
	const takeIncoming = async () => {
		setError( '' );
		setBusy( true );
		try {
			accept( await post( '/uploads/incoming', { name: pick } ) );
		} catch ( e ) {
			setUpload( null );
			setError( errMsg( e ) );
		}
		setBusy( false );
	};
	// Another file chosen: the one read before is not taken on by mistake ("Continue" belongs to the new one).
	const choose = ( f ) => {
		setFile( f );
		if ( f && upload ) {
			setUpload( null );
			setStatus( '' );
		}
	};
	const choosePick = ( name ) => {
		setPick( name );
		if ( name && upload ) {
			setUpload( null );
			setStatus( '' );
		}
	};
	const reinterpret = async ( patch ) => {
		if ( busy ) {
			return; // The selects stay focusable while the file is read again; a change meanwhile is not taken.
		}
		const next = { encoding: upload.encoding, delimiter: upload.delimiter, ...patch };
		setError( '' );
		setBusy( true );
		try {
			const info = await post( `/uploads/${ upload.upload_ref }/reinterpret`, next );
			setUpload( info );
			setStatus( __( 'Preview updated.', 'catalogrelay' ) );
		} catch ( e ) {
			setError( errMsg( e ) );
		}
		setBusy( false );
	};

	return (
		<section aria-labelledby="cr-step-h">
			<StepHeading id="cr-step-h">{ __( 'Step 1: Upload your CSV file', 'catalogrelay' ) }</StepHeading>
			<ErrorNotice>{ error }</ErrorNotice>
			<div className="cr-field">
				<label htmlFor="cr-file">{ __( 'CSV file', 'catalogrelay' ) }</label>
				<input
					id="cr-file"
					ref={ input }
					type="file"
					accept=".csv,.tsv,.txt,text/csv,text/plain"
					aria-describedby="cr-file-help"
					onChange={ ( e ) => choose( e.target.files[ 0 ] || null ) }
				/>
				<p id="cr-file-help" className="description">
					{ sprintf(
						/* translators: %s: size */
						__( 'Maximum upload size: %s. Excel exports in UTF-8, UTF-16 or Windows-1252 and the separators comma, semicolon, tab and pipe are detected automatically.', 'catalogrelay' ),
						fmtBytes( cfg.maxUpload || 0 )
					) }{ ' ' }
					<a href={ downloadHref( 'sample' ) } download>
						{ __( 'Download sample CSV', 'catalogrelay' ) }
					</a>
				</p>
				{ tooBig && (
					<ErrorNotice status="warning">
						{ sprintf(
							/* translators: 1: file size, 2: limit */
							__( 'This file is %1$s, larger than the upload limit of %2$s on this server.', 'catalogrelay' ),
							fmtBytes( file.size ),
							fmtBytes( cfg.maxUpload )
						) }{ ' ' }
						{ cfg.incoming
							? __( 'Put it in the server incoming directory and choose it below.', 'catalogrelay' )
							: __( 'Ask your host to raise upload_max_filesize, or have an administrator configure the server incoming directory.', 'catalogrelay' ) }
					</ErrorNotice>
				) }
			</div>
			<div className="cr-actions">
				<Button variant="primary" onClick={ doUpload } isBusy={ busy } disabled={ busy || !! tooBig } accessibleWhenDisabled>
					{ __( 'Upload and preview', 'catalogrelay' ) }
				</Button>
			</div>
			{ incoming && incoming.length > 0 && (
				<div className="cr-field cr-incoming">
					<label htmlFor="cr-incoming">{ __( 'Or choose a file from the server incoming directory', 'catalogrelay' ) }</label>
					<select id="cr-incoming" value={ pick } onChange={ ( e ) => choosePick( e.target.value ) }>
						<option value="">{ __( 'Choose a file…', 'catalogrelay' ) }</option>
						{ incoming.map( ( f ) => (
							<option key={ f.name } value={ f.name }>
								{ f.name } ({ fmtBytes( f.size ) })
							</option>
						) ) }
					</select>{ ' ' }
					<Button variant="secondary" onClick={ takeIncoming } disabled={ ! pick || busy } accessibleWhenDisabled>
						{ __( 'Use this file', 'catalogrelay' ) }
					</Button>
				</div>
			) }
			<p className="cr-live" role="status" aria-live="polite">
				{ busy ? <Spinner /> : null }
				{ status }
			</p>
			{ upload && (
				<div className="cr-preview-block">
					<h3>{ __( 'Check how the file is read', 'catalogrelay' ) }</h3>
					<p>
						{ sprintf(
							/* translators: 1: number of data rows, 2: number of columns */
							_n(
								'%1$s data row, %2$s columns. If the characters or columns look wrong below, change the encoding or the separator.',
								'%1$s data rows, %2$s columns. If the characters or columns look wrong below, change the encoding or the separator.',
								upload.rows,
								'catalogrelay'
							),
							num( upload.rows ),
							num( upload.header.length )
						) }
					</p>
					<div className="cr-inline-fields">
						<div className="cr-field">
							<label htmlFor="cr-encoding">{ __( 'Encoding', 'catalogrelay' ) }</label>
							<select id="cr-encoding" value={ upload.encoding } onChange={ ( e ) => reinterpret( { encoding: e.target.value } ) } aria-disabled={ busy }>
								{ ENCODINGS.map( ( [ v, l ] ) => (
									<option key={ v } value={ v }>{ l }</option>
								) ) }
							</select>
						</div>
						<div className="cr-field">
							<label htmlFor="cr-delimiter">{ __( 'Column separator', 'catalogrelay' ) }</label>
							<select id="cr-delimiter" value={ upload.delimiter } onChange={ ( e ) => reinterpret( { delimiter: e.target.value } ) } aria-disabled={ busy }>
								{ DELIMITERS.map( ( [ v, l ] ) => (
									<option key={ v } value={ v }>{ l }</option>
								) ) }
							</select>
						</div>
					</div>
					<PreviewTable upload={ upload } />
					<div className="cr-actions">
						<Button variant="primary" onClick={ onNext } disabled={ busy } accessibleWhenDisabled>
							{ __( 'Continue to column mapping', 'catalogrelay' ) }
						</Button>
					</div>
				</div>
			) }
		</section>
	);
}
