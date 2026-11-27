import { __, sprintf } from '@wordpress/i18n';
import { useState } from '@wordpress/element';
import { cfg } from '../api';
import UploadStep from './UploadStep';
import MapStep, { defaultOptions } from './MapStep';
import CheckStep from './CheckStep';
import RunStep from './RunStep';

/**
 * Keep the started import in the address (without a new history entry): a reload or Back from its job page returns to it.
 *
 * @param {string} hash Hash.
 */
const mark = ( hash ) => window.history.replaceState( null, '', hash );

export default function Wizard( { importId: started = 0 } ) {
	const [ step, setStep ] = useState( started ? 3 : 0 );
	const [ upload, setUpload ] = useState( null );
	const [ mapping, setMapping ] = useState( null );
	const [ mappedFor, setMappedFor ] = useState( '' ); // The upload (as read) the mapping was made for.
	const [ options, setOptions ] = useState( () => defaultOptions( cfg ) );
	const [ importId, setImportId ] = useState( started );
	const [ phase, setPhase ] = useState( 'import' );
	const [ epoch, setEpoch ] = useState( 0 );

	const names = [
		__( 'Upload', 'catalogrelay' ),
		__( 'Map columns', 'catalogrelay' ),
		__( 'Check and preview', 'catalogrelay' ),
		__( 'Import', 'catalogrelay' ),
		__( 'Result', 'catalogrelay' ),
	];
	const current = step === 3 && phase === 'result' ? 4 : step;
	const mapKey = upload ? upload.upload_ref + upload.encoding + upload.delimiter : '';
	const restart = () => {
		setUpload( null );
		setMapping( null );
		setImportId( 0 );
		setOptions( defaultOptions( cfg ) );
		setStep( 0 );
		setEpoch( epoch + 1 );
		mark( '#/new' );
	};

	return (
		<div className="cr-wizard" key={ epoch }>
			<ol className="cr-steps" aria-label={ __( 'Import steps', 'catalogrelay' ) }>
				{ names.map( ( n, i ) => (
					<li
						key={ n }
						aria-current={ i === current ? 'step' : undefined }
						className={ i === current ? 'is-current' : i < current ? 'is-done' : '' }
					>
						<span className="cr-steps__n" aria-hidden="true">
							{ i < current ? '✓' : i + 1 }
						</span>{ ' ' }
						{ n }
						<span className="screen-reader-text">
							{ ' ' +
								( i < current
									? __( '(done)', 'catalogrelay' )
									: i === current
									? sprintf( /* translators: 1: step number, 2: total */ __( '(current step, %1$s of %2$s)', 'catalogrelay' ), i + 1, names.length )
									: __( '(not started)', 'catalogrelay' ) ) }
						</span>
					</li>
				) ) }
			</ol>
			{ step === 0 && (
				<UploadStep
					upload={ upload }
					setUpload={ setUpload }
					onNext={ () => setStep( 1 ) }
				/>
			) }
			{ step === 1 && upload && (
				<MapStep
					key={ mapKey }
					upload={ upload }
					mapping={ mappedFor === mapKey ? mapping : null }
					options={ options }
					setOptions={ setOptions }
					onBack={ () => setStep( 0 ) }
					onNext={ ( m ) => {
						setMapping( m );
						setMappedFor( mapKey );
						setStep( 2 );
					} }
				/>
			) }
			{ step === 2 && upload && mapping && (
				<CheckStep
					upload={ upload }
					mapping={ mapping }
					options={ options }
					setOptions={ setOptions }
					onBack={ () => setStep( 1 ) }
					onImport={ ( id ) => {
						setImportId( id );
						setPhase( 'import' );
						setStep( 3 );
						mark( `#/new/${ id }` );
					} }
				/>
			) }
			{ step === 3 && (
				<RunStep jobId={ importId } onPhase={ setPhase } onRestart={ restart } />
			) }
		</div>
	);
}
