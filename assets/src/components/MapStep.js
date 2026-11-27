import { __, sprintf } from '@wordpress/i18n';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { Button, Spinner } from '@wordpress/components';
import { api, errMsg } from '../api';
import { fieldLabel, useFields } from '../util';
import { ErrorNotice, keepFocus, StepHeading } from './common';

export const PRESETS = {
	all: [],
	price_stock: [ 'regular_price', 'sale_price', 'stock_quantity', 'stock_status', 'manage_stock' ],
	price: [ 'regular_price', 'sale_price' ],
	stock: [ 'stock_quantity', 'stock_status', 'manage_stock' ],
};

/**
 * The thousands separator of the store as one the form offers, never the same as the decimal separator (the server
 * would replace it, while the form went on showing it). Other spaces and apostrophes group thousands like a space.
 *
 * @param {string} th  Thousands separator.
 * @param {string} dec Decimal separator.
 * @return {string} Separator.
 */
const thousandFor = ( th, dec ) => {
	let t = typeof th === 'string' ? th : ',';
	if ( ! [ ',', '.', ' ', '' ].includes( t ) ) {
		t = /^[\s\u00a0\u202f\u2009'\u2019]$/.test( t ) ? ' ' : '';
	}
	if ( t === dec ) {
		t = dec === '.' ? ',' : '.';
	}
	return t;
};

export const defaultOptions = ( cfg ) => {
	const decimal = cfg.decimal === ',' ? ',' : '.';
	return {
		mode: 'create_update',
		preset: 'all',
		custom: [],
		on_error: 'import_valid',
		decimal,
		thousand: thousandFor( cfg.thousand, decimal ),
		skipDiff: false,
	};
};

export const jobOptions = ( o ) => ( {
	mode: o.mode,
	only_fields: o.preset === 'custom' ? o.custom : PRESETS[ o.preset ] || [],
	on_error: o.on_error,
	decimal: o.decimal,
	thousand: o.thousand,
} );

const GROUP_LABELS = () => ( {
	match: __( 'Matching', 'catalogrelay' ),
	structure: __( 'Structure', 'catalogrelay' ),
	content: __( 'Content', 'catalogrelay' ),
	price: __( 'Price', 'catalogrelay' ),
	stock: __( 'Stock', 'catalogrelay' ),
	shipping: __( 'Shipping and size', 'catalogrelay' ),
	tax: __( 'Tax', 'catalogrelay' ),
	taxonomy: __( 'Categories and tags', 'catalogrelay' ),
	media: __( 'Images', 'catalogrelay' ),
	status: __( 'Status', 'catalogrelay' ),
	attributes: __( 'Attributes', 'catalogrelay' ),
	other: __( 'Other', 'catalogrelay' ),
} );

function fieldOptions( fields, cols ) {
	const groups = {};
	fields.fields.forEach( ( f ) => {
		( groups[ f.group ] = groups[ f.group ] || [] ).push( [ f.key, f.label ] );
	} );
	const attrs = new Set();
	for ( let n = 1; n <= 5; n++ ) {
		[ 'name', 'values', 'visible', 'global', 'default' ].forEach( ( p ) => attrs.add( `attr:${ n }:${ p }` ) );
	}
	Object.values( cols ).forEach( ( k ) => k && k.startsWith( 'attr:' ) && attrs.add( k ) );
	groups.attributes = [ ...attrs ].map( ( k ) => [ k, fieldLabel( fields, k ) ] );
	const labels = GROUP_LABELS();
	return Object.entries( groups ).map( ( [ g, list ] ) => ( { label: labels[ g ] || g, list } ) );
}

export default function MapStep( { upload, mapping: mapped, options, setOptions, onBack, onNext } ) {
	const fields = useFields();
	const [ tpl, setTpl ] = useState( undefined );
	const [ apply, setApply ] = useState( null );
	const [ data, setData ] = useState( null );
	const [ cols, setCols ] = useState( {} );
	const [ error, setError ] = useState( '' );
	const [ tplName, setTplName ] = useState( () => __( 'Default', 'catalogrelay' ) );
	const [ tplMsg, setTplMsg ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const keep = useRef( mapped ); // Back from the check: the columns as they were mapped.
	const beforeTpl = useRef( null ); // The options the template replaced (back when it is unticked).

	useEffect( () => {
		api( '/templates' )
			.then( ( r ) => {
				setTpl( r.template );
				if ( r.template ) {
					setTplName( r.template.name );
				}
				setApply( !! r.template );
			} )
			.catch( ( e ) => {
				setError( errMsg( e ) );
				setTpl( null );
				setApply( false );
			} );
	}, [] );

	useEffect( () => {
		if ( apply === null ) {
			return undefined;
		}
		let live = true;
		if ( ! apply && beforeTpl.current ) {
			setOptions( beforeTpl.current );
			beforeTpl.current = null;
		}
		setData( null );
		api( `/uploads/${ upload.upload_ref }/mapping${ apply ? '?template=1' : '' }` )
			.then( ( d ) => {
				if ( ! live ) {
					return; // The template was ticked or unticked again meanwhile.
				}
				setData( d );
				const c = {};
				if ( keep.current ) {
					// The wizard kept the options too: the template's are not applied over them again.
					Object.entries( keep.current ).forEach( ( [ f, idx ] ) => {
						c[ idx ] = f;
					} );
					keep.current = null;
				} else {
					d.columns.forEach( ( col ) => {
						if ( col.field ) {
							c[ col.index ] = col.field;
						}
					} );
					if ( apply && tpl && tpl.options && tpl.options.mode ) {
						beforeTpl.current = beforeTpl.current || options;
						setOptions( ( o ) => ( { ...o, ...tpl.options } ) );
					}
				}
				setCols( c );
			} )
			.catch( ( e ) => live && setError( errMsg( e ) ) );
		return () => {
			live = false;
		};
	}, [ apply, upload.upload_ref ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const mapping = useMemo( () => {
		const m = {};
		Object.entries( cols ).forEach( ( [ idx, f ] ) => {
			if ( f && m[ f ] === undefined ) {
				m[ f ] = Number( idx );
			}
		} );
		return m;
	}, [ cols ] );
	const counts = useMemo( () => {
		const c = {};
		Object.values( cols ).forEach( ( f ) => f && ( c[ f ] = ( c[ f ] || 0 ) + 1 ) );
		return c;
	}, [ cols ] );

	// In the same place while the mapping loads again: ticking it keeps the keyboard focus.
	const tplToggle = tpl && (
		<div className="cr-field">
			<label className="cr-check">
				<input type="checkbox" checked={ !! apply } onChange={ ( e ) => setApply( e.target.checked ) } />{ ' ' }
				<span>
					{ sprintf(
						/* translators: %s: template name */
						__( 'Use my saved template "%s"', 'catalogrelay' ),
						tpl.name
					) }
				</span>
			</label>
		</div>
	);

	if ( ! data || ! fields ) {
		return (
			<section aria-labelledby="cr-step-h">
				<StepHeading id="cr-step-h">{ __( 'Step 2: Match the columns', 'catalogrelay' ) }</StepHeading>
				<ErrorNotice>{ error }</ErrorNotice>
				{ tplToggle }
				{ ! error && (
					<p>
						<Spinner /> { __( 'Loading…', 'catalogrelay' ) }
					</p>
				) }
				<Button variant="tertiary" onClick={ onBack }>
					{ __( 'Back', 'catalogrelay' ) }
				</Button>
			</section>
		);
	}

	const keyOk = mapping.id !== undefined || mapping.sku !== undefined;
	const dupes = Object.keys( counts ).filter( ( f ) => counts[ f ] > 1 );
	// The attribute columns are updated together: one "Attributes" choice stands for all of them.
	const skipKeys = [ 'id', 'sku', 'global_unique_id', 'type', 'parent' ];
	const asChoice = ( k ) => ( k.startsWith( 'attr:' ) ? 'attributes' : k );
	const mappedKeys = [
		...new Set(
			Object.keys( mapping )
				.filter( ( k ) => ! skipKeys.includes( k ) )
				.map( asChoice )
		),
	];
	const noFields =
		options.preset === 'custom' &&
		! options.custom.some( ( k ) => mappedKeys.includes( k ) );
	const noFieldsMsg = noFields
		? __(
				'Choose at least one field to update, or choose "All mapped fields".',
				'catalogrelay'
			)
		: '';
	const blocker = ! keyOk
		? __( 'Map at least one matching column: ID or SKU. Without it, products cannot be matched.', 'catalogrelay' )
		: dupes.length
		? sprintf(
				/* translators: %s: field names */
				__( 'More than one column is mapped to the same field (%s). Choose "Do not import" for the extra columns.', 'catalogrelay' ),
				dupes.map( ( f ) => fieldLabel( fields, f ) ).join( ', ' )
		  )
		: noFieldsMsg;
	const preview = upload.preview[ 0 ] || [];
	const groups = fieldOptions( fields, cols );
	const set = ( patch ) => setOptions( { ...options, ...patch } );

	const saveTemplate = async () => {
		setBusy( true );
		setError( '' );
		setTplMsg( '' );
		try {
			const r = await api( '/templates', {
				method: 'PUT',
				data: { name: tplName, upload_ref: upload.upload_ref, mapping, options },
			} );
			setTpl( r.template );
			setTplMsg( __( 'Template saved. It is applied automatically to your next import.', 'catalogrelay' ) );
		} catch ( e ) {
			setError( errMsg( e ) );
		}
		setBusy( false );
	};
	const deleteTemplate = async () => {
		setBusy( true );
		setError( '' );
		setTplMsg( '' );
		try {
			await api( '/templates', { method: 'DELETE' } );
			setTpl( null );
			setTplMsg( __( 'Template deleted.', 'catalogrelay' ) );
			keepFocus(); // The delete button goes away with the template.
		} catch ( e ) {
			setError( errMsg( e ) );
		}
		setBusy( false );
	};

	return (
		<section aria-labelledby="cr-step-h">
			<StepHeading id="cr-step-h">{ __( 'Step 2: Match the columns', 'catalogrelay' ) }</StepHeading>
			<ErrorNotice>{ error }</ErrorNotice>
			{ tplToggle }
			{ apply && data.missing.length > 0 && (
				<div className="cr-missing" role="alert">
					<strong>
						{ __( 'These columns of your saved template are missing in this file and will NOT be imported:', 'catalogrelay' ) }
					</strong>
					<ul>
						{ data.missing.map( ( m ) => (
							<li key={ m.field }>
								{ sprintf(
									/* translators: 1: column header, 2: field label */
									__( 'Column "%1$s" (mapped to %2$s)', 'catalogrelay' ),
									m.header,
									fieldLabel( fields, m.field )
								) }
							</li>
						) ) }
					</ul>
				</div>
			) }
			<div id="cr-map-blocker">
				<ErrorNotice>{ blocker }</ErrorNotice>
			</div>
			<div className="cr-scroll" role="region" aria-label={ __( 'Column mapping', 'catalogrelay' ) } tabIndex="0">
				<table className="widefat striped cr-table">
					<caption>{ __( 'Which product field each column of your file is imported into', 'catalogrelay' ) }</caption>
					<thead>
						<tr>
							<th scope="col">{ __( 'Column in file', 'catalogrelay' ) }</th>
							<th scope="col">{ __( 'Example value', 'catalogrelay' ) }</th>
							<th scope="col">{ __( 'Import as', 'catalogrelay' ) }</th>
							<th scope="col">{ __( 'State', 'catalogrelay' ) }</th>
						</tr>
					</thead>
					<tbody>
						{ data.columns.map( ( col ) => {
							const f = cols[ col.index ] || '';
							let state = 'mapped';
							let text = __( 'Mapped', 'catalogrelay' );
							let sym = '✓';
							if ( ! f && col.state === 'ignored' ) {
								state = 'ignored';
								text = __( 'Ignored (internal column)', 'catalogrelay' );
								sym = '–';
							} else if ( ! f ) {
								state = 'bad';
								text = __( 'Not mapped: this column will not be imported', 'catalogrelay' );
								sym = '✕';
							} else if ( counts[ f ] > 1 ) {
								state = 'bad';
								text = __( 'Duplicate: another column is mapped to this field', 'catalogrelay' );
								sym = '✕';
							}
							const id = `cr-map-${ col.index }`;
							return (
								<tr key={ col.index } className={ `cr-map--${ state }` }>
									<th scope="row">
										<label htmlFor={ id }>{ col.header || sprintf( /* translators: %s: column number */ __( 'Column %s', 'catalogrelay' ), col.index + 1 ) }</label>
									</th>
									<td>{ preview[ col.index ] }</td>
									<td>
										<select id={ id } value={ f } onChange={ ( e ) => setCols( { ...cols, [ col.index ]: e.target.value } ) }>
											<option value="">{ __( 'Do not import', 'catalogrelay' ) }</option>
											{ groups.map( ( g ) => (
												<optgroup label={ g.label } key={ g.label }>
													{ g.list.map( ( [ k, l ] ) => (
														<option key={ k } value={ k }>{ l }</option>
													) ) }
												</optgroup>
											) ) }
										</select>
									</td>
									<td className="cr-state">
										<span aria-hidden="true">{ sym }</span> { text }
									</td>
								</tr>
							);
						} ) }
					</tbody>
				</table>
			</div>

			<fieldset className="cr-fieldset">
				<legend>{ __( 'What should be imported?', 'catalogrelay' ) }</legend>
				{ [
					[ 'create_update', __( 'Create new products and update existing ones', 'catalogrelay' ) ],
					[ 'update_only', __( 'Update existing products only (never create)', 'catalogrelay' ) ],
					[ 'create_only', __( 'Create new products only (never change existing ones)', 'catalogrelay' ) ],
				].map( ( [ v, l ] ) => (
					<label className="cr-check" key={ v }>
						<input type="radio" name="cr-mode" value={ v } checked={ options.mode === v } onChange={ () => set( { mode: v } ) } /> { l }
					</label>
				) ) }
			</fieldset>
			<div className="cr-field">
				<label htmlFor="cr-preset">{ __( 'Update only these fields', 'catalogrelay' ) }</label>
				<select id="cr-preset" value={ options.preset } onChange={ ( e ) => set( { preset: e.target.value } ) }>
					<option value="all">{ __( 'All mapped fields', 'catalogrelay' ) }</option>
					<option value="price_stock">{ __( 'Price and stock only', 'catalogrelay' ) }</option>
					<option value="price">{ __( 'Price only', 'catalogrelay' ) }</option>
					<option value="stock">{ __( 'Stock only', 'catalogrelay' ) }</option>
					<option value="custom">{ __( 'Choose fields…', 'catalogrelay' ) }</option>
				</select>
			</div>
			{ options.preset === 'custom' && (
				<fieldset className="cr-fieldset">
					<legend>{ __( 'Fields to update', 'catalogrelay' ) }</legend>
					{ mappedKeys.map( ( k ) => (
						<label className="cr-check" key={ k }>
							<input
								type="checkbox"
								checked={ options.custom.includes( k ) }
								onChange={ ( e ) =>
									set( { custom: e.target.checked ? [ ...options.custom, k ] : options.custom.filter( ( x ) => x !== k ) } )
								}
							/>{ ' ' }
							{ fieldLabel( fields, k ) }
						</label>
					) ) }
				</fieldset>
			) }
			<fieldset className="cr-fieldset">
				<legend>{ __( 'If some rows have errors', 'catalogrelay' ) }</legend>
				<label className="cr-check">
					<input type="radio" name="cr-onerr" checked={ options.on_error === 'import_valid' } onChange={ () => set( { on_error: 'import_valid' } ) } />{ ' ' }
					{ __( 'Import the valid rows and skip the bad ones', 'catalogrelay' ) }
				</label>
				<label className="cr-check">
					<input type="radio" name="cr-onerr" checked={ options.on_error === 'block_all' } onChange={ () => set( { on_error: 'block_all' } ) } />{ ' ' }
					{ __( 'Import nothing if any row has an error', 'catalogrelay' ) }
				</label>
			</fieldset>
			<div className="cr-inline-fields">
				<div className="cr-field">
					<label htmlFor="cr-decimal">{ __( 'Decimal separator in the file', 'catalogrelay' ) }</label>
					<select id="cr-decimal" value={ options.decimal } onChange={ ( e ) => set( { decimal: e.target.value, thousand: thousandFor( options.thousand, e.target.value ) } ) }>
						<option value=".">{ __( 'Point (12.50)', 'catalogrelay' ) }</option>
						<option value=",">{ __( 'Comma (12,50)', 'catalogrelay' ) }</option>
					</select>
				</div>
				<div className="cr-field">
					<label htmlFor="cr-thousand">{ __( 'Thousands separator in the file', 'catalogrelay' ) }</label>
					<select id="cr-thousand" value={ options.thousand } onChange={ ( e ) => set( { thousand: e.target.value, ...( e.target.value === options.decimal ? { decimal: options.decimal === '.' ? ',' : '.' } : {} ) } ) }>
						<option value=",">{ __( 'Comma (1,250.00)', 'catalogrelay' ) }</option>
						<option value=".">{ __( 'Point (1.250,00)', 'catalogrelay' ) }</option>
						<option value=" ">{ __( 'Space (1 250.00)', 'catalogrelay' ) }</option>
						<option value="">{ __( 'None (1250.00)', 'catalogrelay' ) }</option>
					</select>
				</div>
			</div>
			<div className="cr-field">
				<label className="cr-check">
					<input type="checkbox" checked={ options.skipDiff } onChange={ ( e ) => set( { skipDiff: e.target.checked } ) } />{ ' ' }
					{ __( 'Skip the list of changes (only check the file for errors; faster for very large files)', 'catalogrelay' ) }
				</label>
			</div>

			<div className="cr-template">
				<div className="cr-field">
					<label htmlFor="cr-tpl-name">{ __( 'Template name', 'catalogrelay' ) }</label>
					<input id="cr-tpl-name" type="text" className="regular-text" value={ tplName } onChange={ ( e ) => setTplName( e.target.value ) } />
				</div>
				<div className="cr-actions">
					<Button variant="secondary" onClick={ saveTemplate } disabled={ busy || ! keyOk } accessibleWhenDisabled>
						{ tpl ? __( 'Replace saved template with this mapping', 'catalogrelay' ) : __( 'Save this mapping as template', 'catalogrelay' ) }
					</Button>
					{ tpl && (
						<Button variant="tertiary" isDestructive onClick={ deleteTemplate } disabled={ busy }>
							{ __( 'Delete saved template', 'catalogrelay' ) }
						</Button>
					) }
				</div>
				<p role="status" aria-live="polite">{ tplMsg }</p>
			</div>

			<div className="cr-actions">
				<Button variant="tertiary" onClick={ onBack }>
					{ __( 'Back', 'catalogrelay' ) }
				</Button>
				<Button
					variant="primary"
					disabled={ !! blocker }
					accessibleWhenDisabled
					aria-describedby={ blocker ? 'cr-map-blocker' : undefined }
					onClick={ () => onNext( mapping ) }
				>
					{ __( 'Check the file and preview changes', 'catalogrelay' ) }
				</Button>
			</div>
		</section>
	);
}
