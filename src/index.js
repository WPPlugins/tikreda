import { createRoot, useEffect, useState, useCallback } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Notice,
	SelectControl,
	Spinner,
	TabPanel,
	TextControl,
} from '@wordpress/components';

import './style.css';

const API = '/tikreda/v1';

function useTypes() {
	const [ types, setTypes ] = useState( [] );
	const reload = useCallback( () => {
		apiFetch( { path: `${ API }/types` } ).then( setTypes );
	}, [] );
	useEffect( reload, [ reload ] );
	return [ types, setTypes, reload ];
}

function BalancePills( { balances, types } ) {
	return (
		<span className="flxc-pills">
			{ types.map( ( t ) => (
				<span
					key={ t.slug }
					className={ `flxc-pill ${ ( balances[ t.slug ] || 0 ) < 0 ? 'is-negative' : '' }` }
				>
					{ t.label }: <strong>{ balances[ t.slug ] || 0 }</strong>
				</span>
			) ) }
		</span>
	);
}

function CustomerDetail( { userId, types, onBack } ) {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ success, setSuccess ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ creditType, setCreditType ] = useState( types[ 0 ]?.slug || '' );
	const [ amount, setAmount ] = useState( '' );
	const [ note, setNote ] = useState( '' );

	useEffect( () => {
		apiFetch( { path: `${ API }/customers/${ userId }` } ).then( setData ).catch( ( e ) => setError( e.message ) );
	}, [ userId ] );

	const submit = ( sign ) => {
		const value = parseInt( amount, 10 );
		if ( ! value || value < 1 ) {
			setError( __( 'Enter a whole number of credits.', 'tikreda' ) );
			return;
		}
		setBusy( true );
		setError( '' );
		setSuccess( '' );
		apiFetch( {
			path: `${ API }/customers/${ userId }/adjust`,
			method: 'POST',
			data: { credit_type: creditType, amount: sign * value, note },
		} )
			.then( ( res ) => {
				setData( res );
				setAmount( '' );
				setNote( '' );
				setSuccess( __( 'Balance updated.', 'tikreda' ) );
			} )
			.catch( ( e ) => setError( e.message ) )
			.finally( () => setBusy( false ) );
	};

	if ( ! data ) {
		return error ? <Notice status="error" isDismissible={ false }>{ error }</Notice> : <Spinner />;
	}

	return (
		<div className="flxc-detail">
			<Button variant="link" onClick={ onBack }>
				← { __( 'All customers', 'tikreda' ) }
			</Button>
			<h2>
				{ data.name } <span className="flxc-muted">{ data.email }</span>
			</h2>
			<BalancePills balances={ data.balances } types={ types } />

			<Card className="flxc-card">
				<CardHeader>
					<strong>{ __( 'Add or remove credits', 'tikreda' ) }</strong>
				</CardHeader>
				<CardBody>
					<p className="flxc-muted">
						{ __( 'Use this for front-desk sales paid in cash, goodwill credits or corrections. Every change is logged.', 'tikreda' ) }
					</p>
					{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }
					{ success && <Notice status="success" onRemove={ () => setSuccess( '' ) }>{ success }</Notice> }
					<div className="flxc-adjust">
						<SelectControl
							label={ __( 'Credit type', 'tikreda' ) }
							value={ creditType }
							options={ types.map( ( t ) => ( { label: t.label, value: t.slug } ) ) }
							onChange={ setCreditType }
							__nextHasNoMarginBottom
						/>
						<TextControl
							label={ __( 'Credits', 'tikreda' ) }
							type="number"
							min={ 1 }
							value={ amount }
							onChange={ setAmount }
							__nextHasNoMarginBottom
						/>
						<TextControl
							label={ __( 'Note (shown to the customer)', 'tikreda' ) }
							value={ note }
							onChange={ setNote }
							__nextHasNoMarginBottom
						/>
						<Button variant="primary" isBusy={ busy } disabled={ busy } onClick={ () => submit( 1 ) }>
							{ __( 'Add', 'tikreda' ) }
						</Button>
						<Button variant="secondary" isDestructive isBusy={ busy } disabled={ busy } onClick={ () => submit( -1 ) }>
							{ __( 'Remove', 'tikreda' ) }
						</Button>
					</div>
				</CardBody>
			</Card>

			<h3>{ __( 'History', 'tikreda' ) }</h3>
			{ data.history.length === 0 ? (
				<p>{ __( 'No credit activity yet.', 'tikreda' ) }</p>
			) : (
				<table className="widefat striped">
					<thead>
						<tr>
							<th>{ __( 'Date (UTC)', 'tikreda' ) }</th>
							<th>{ __( 'Type', 'tikreda' ) }</th>
							<th>{ __( 'What', 'tikreda' ) }</th>
							<th>{ __( 'Change', 'tikreda' ) }</th>
							<th>{ __( 'Balance', 'tikreda' ) }</th>
							<th>{ __( 'Order', 'tikreda' ) }</th>
						</tr>
					</thead>
					<tbody>
						{ data.history.map( ( row ) => (
							<tr key={ row.id }>
								<td>{ row.created_at }</td>
								<td>{ row.type_label }</td>
								<td>
									{ row.reason_label }
									{ row.note ? ` — ${ row.note }` : '' }
								</td>
								<td className={ Number( row.amount ) < 0 ? 'flxc-neg' : 'flxc-pos' }>
									{ Number( row.amount ) > 0 ? `+${ row.amount }` : row.amount }
								</td>
								<td>{ row.balance_after }</td>
								<td>
									{ row.order_url ? <a href={ row.order_url }>#{ row.order_id }</a> : '—' }
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }
		</div>
	);
}

function CustomersTab( { types } ) {
	const [ search, setSearch ] = useState( '' );
	const [ query, setQuery ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( null );
	const [ selected, setSelected ] = useState( null );

	useEffect( () => {
		if ( selected ) {
			return;
		}
		setData( null );
		const params = new URLSearchParams( { page: String( page ) } );
		if ( query ) {
			params.set( 'search', query );
		}
		apiFetch( { path: `${ API }/customers?${ params.toString() }` } ).then( setData );
	}, [ query, page, selected ] );

	if ( selected ) {
		return <CustomerDetail userId={ selected } types={ types } onBack={ () => setSelected( null ) } />;
	}

	const pages = data ? Math.max( 1, Math.ceil( data.total / 20 ) ) : 1;

	return (
		<div>
			<form
				className="flxc-search"
				onSubmit={ ( e ) => {
					e.preventDefault();
					setPage( 1 );
					setQuery( search.trim() );
				} }
			>
				<TextControl
					placeholder={ __( 'Find any customer by name or email…', 'tikreda' ) }
					value={ search }
					onChange={ setSearch }
					__nextHasNoMarginBottom
				/>
				<Button variant="secondary" type="submit">
					{ __( 'Search', 'tikreda' ) }
				</Button>
				{ query && (
					<Button
						variant="link"
						onClick={ () => {
							setSearch( '' );
							setQuery( '' );
						} }
					>
						{ __( 'Clear', 'tikreda' ) }
					</Button>
				) }
			</form>

			{ ! data ? (
				<Spinner />
			) : data.items.length === 0 ? (
				<p>
					{ query
						? __( 'No customers match.', 'tikreda' )
						: __( 'No credit activity yet. Sell a credit pack, or search for a customer to add credits manually.', 'tikreda' ) }
				</p>
			) : (
				<table className="widefat striped">
					<thead>
						<tr>
							<th>{ __( 'Customer', 'tikreda' ) }</th>
							<th>{ __( 'Balances', 'tikreda' ) }</th>
							<th />
						</tr>
					</thead>
					<tbody>
						{ data.items.map( ( c ) => (
							<tr key={ c.user_id }>
								<td>
									<strong>{ c.name }</strong>
									<br />
									<span className="flxc-muted">{ c.email }</span>
								</td>
								<td>
									<BalancePills balances={ c.balances } types={ types } />
								</td>
								<td>
									<Button variant="secondary" onClick={ () => setSelected( c.user_id ) }>
										{ __( 'Manage', 'tikreda' ) }
									</Button>
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }

			{ ! query && pages > 1 && (
				<div className="flxc-pages">
					<Button disabled={ page <= 1 } onClick={ () => setPage( page - 1 ) }>
						‹
					</Button>
					<span>{ sprintf( /* translators: 1: page, 2: total pages */ __( 'Page %1$d of %2$d', 'tikreda' ), page, pages ) }</span>
					<Button disabled={ page >= pages } onClick={ () => setPage( page + 1 ) }>
						›
					</Button>
				</div>
			) }
		</div>
	);
}

function TypesTab( { types, onSaved } ) {
	const [ rows, setRows ] = useState( types );
	const [ busy, setBusy ] = useState( false );
	const [ notice, setNotice ] = useState( null );

	useEffect( () => setRows( types ), [ types ] );

	const update = ( i, label ) => {
		const next = rows.slice();
		next[ i ] = { ...next[ i ], label };
		setRows( next );
	};

	const save = () => {
		setBusy( true );
		setNotice( null );
		apiFetch( { path: `${ API }/types`, method: 'POST', data: rows.filter( ( r ) => r.label.trim() ) } )
			.then( ( saved ) => {
				onSaved( saved );
				setNotice( { status: 'success', text: __( 'Credit types saved.', 'tikreda' ) } );
			} )
			.catch( ( e ) => setNotice( { status: 'error', text: e.message } ) )
			.finally( () => setBusy( false ) );
	};

	return (
		<div className="flxc-types">
			<p className="flxc-muted">
				{ __( 'A credit type is a kind of pass, for example "Group class" or "Private lesson". One type can be spent on as many products as you like: set it under Product data → General → Tikreda.', 'tikreda' ) }
			</p>
			{ notice && (
				<Notice status={ notice.status } onRemove={ () => setNotice( null ) }>
					{ notice.text }
				</Notice>
			) }
			{ rows.map( ( row, i ) => (
				<div className="flxc-type-row" key={ row.slug || `new-${ i }` }>
					<TextControl
						label={ i === 0 ? __( 'Name', 'tikreda' ) : undefined }
						value={ row.label }
						onChange={ ( v ) => update( i, v ) }
						__nextHasNoMarginBottom
					/>
					<code className="flxc-muted">{ row.slug || __( '(new)', 'tikreda' ) }</code>
					<Button
						variant="link"
						isDestructive
						disabled={ rows.length <= 1 }
						onClick={ () => setRows( rows.filter( ( _, j ) => j !== i ) ) }
					>
						{ __( 'Remove', 'tikreda' ) }
					</Button>
				</div>
			) ) }
			<p className="flxc-muted">
				{ __( 'Removing a type does not delete customer history, but its balance can no longer be spent.', 'tikreda' ) }
			</p>
			<div className="flxc-type-actions">
				<Button variant="secondary" onClick={ () => setRows( [ ...rows, { slug: '', label: '' } ] ) }>
					{ __( 'Add credit type', 'tikreda' ) }
				</Button>
				<Button variant="primary" isBusy={ busy } disabled={ busy } onClick={ save }>
					{ __( 'Save', 'tikreda' ) }
				</Button>
			</div>
		</div>
	);
}

function App() {
	const [ types, setTypes ] = useTypes();

	return (
		<TabPanel
			className="flxc-tabs"
			tabs={ [
				{ name: 'customers', title: __( 'Customers', 'tikreda' ) },
				{ name: 'types', title: __( 'Credit types', 'tikreda' ) },
			] }
		>
			{ ( tab ) =>
				tab.name === 'customers' ? (
					types.length ? <CustomersTab types={ types } /> : <Spinner />
				) : (
					<TypesTab types={ types } onSaved={ setTypes } />
				)
			}
		</TabPanel>
	);
}

const root = document.getElementById( 'flxc-admin-root' );
if ( root ) {
	createRoot( root ).render( <App /> );
}
