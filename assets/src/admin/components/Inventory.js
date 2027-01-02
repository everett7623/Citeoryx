import { useState, useEffect, useCallback, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { getApiErrorMessage } from '../apiError';
import { downloadCsv } from '../csvExport';
import { safeHttpUrl } from '../safeUrl';
import { contentStatusLabels, labelFromMap } from '../labels';
import {
	Card,
	CardBody,
	CardHeader,
	Button,
	Spinner,
	TextControl,
	SelectControl,
	Notice,
	Placeholder,
} from '@wordpress/components';
import { postList } from '@wordpress/icons';

const Inventory = () => {
	const canExport = Boolean( window.citeoryxAdmin?.user?.canExport );
	const [ items, setItems ] = useState( [] );
	const [ total, setTotal ] = useState( 0 );
	const [ page, setPage ] = useState( 1 );
	const [ loading, setLoading ] = useState( true );
	const [ filters, setFilters ] = useState( {
		status: '',
		search: '',
	} );
	const [ appliedSearch, setAppliedSearch ] = useState( '' );
	const [ error, setError ] = useState( null );
	const requestIdRef = useRef( 0 );

	const fetchItems = useCallback(
		( currentPage ) => {
			const requestId = ++requestIdRef.current;
			setLoading( true );
			setError( null );
			const query = new URLSearchParams();
			query.set( 'page', currentPage );
			query.set( 'per_page', '20' );
			if ( filters.status ) {
				query.set( 'status', filters.status );
			}
			if ( appliedSearch ) {
				query.set( 'search', appliedSearch );
			}

			apiFetch( { path: `citeoryx/v1/content?${ query.toString() }` } )
				.then( ( response ) => {
					if ( requestId !== requestIdRef.current ) {
						return;
					}
					setItems( response.data.items );
					setTotal( response.data.total );
				} )
				.catch( ( err ) => {
					if ( requestId === requestIdRef.current ) {
						setError(
							getApiErrorMessage(
								err,
								__( '无法加载内容资产。', 'citeoryx' )
							)
						);
					}
				} )
				.finally( () => {
					if ( requestId === requestIdRef.current ) {
						setLoading( false );
					}
				} );
		},
		[ filters.status, appliedSearch ]
	);

	useEffect( () => {
		fetchItems( page );
	}, [ fetchItems, page ] );

	const applySearch = () => {
		if ( 1 === page && appliedSearch === filters.search ) {
			fetchItems( 1 );
			return;
		}
		setAppliedSearch( filters.search );
		setPage( 1 );
	};
	const totalPages = Math.ceil( total / 20 );

	const exportCSV = () => {
		const headers = [
			__( 'ID', 'citeoryx' ),
			__( 'URL', 'citeoryx' ),
			__( '类型', 'citeoryx' ),
			__( '状态', 'citeoryx' ),
			__( '健康分', 'citeoryx' ),
			__( 'AI 准备度', 'citeoryx' ),
			__( '更新于', 'citeoryx' ),
		];
		const rows = items.map( ( item ) => [
			item.id,
			item.canonical_url,
			item.post_type,
			labelFromMap( contentStatusLabels, item.status ),
			item.health_score ?? '',
			item.ai_readiness_score ?? '',
			item.modified_at ?? '',
		] );
		downloadCsv( `citeoryx-inventory-page-${ page }.csv`, [
			headers,
			...rows,
		] );
	};

	return (
		<div className="citeoryx-inventory">
			<Card>
				<CardHeader>{ __( '内容资产', 'citeoryx' ) }</CardHeader>
				<CardBody>
					{ error && (
						<Notice status="error" isDismissible={ false }>
							{ error }
						</Notice>
					) }
					<div className="citeoryx-filters">
						<SelectControl
							label={ __( '状态', 'citeoryx' ) }
							value={ filters.status }
							options={ [
								{ label: __( '全部', 'citeoryx' ), value: '' },
								{
									label: contentStatusLabels.healthy,
									value: 'healthy',
								},
								{
									label: contentStatusLabels.decaying,
									value: 'decaying',
								},
								{
									label: contentStatusLabels.orphaned,
									value: 'orphaned',
								},
								{
									label: contentStatusLabels.opportunity,
									value: 'opportunity',
								},
								{
									label: contentStatusLabels.stale,
									value: 'stale',
								},
								{
									label: contentStatusLabels.broken,
									value: 'broken',
								},
								{
									label: contentStatusLabels.needs_review,
									value: 'needs_review',
								},
							] }
							onChange={ ( value ) => {
								setFilters( { ...filters, status: value } );
								setPage( 1 );
							} }
						/>
						<TextControl
							label={ __( '搜索 URL', 'citeoryx' ) }
							value={ filters.search }
							onChange={ ( value ) =>
								setFilters( { ...filters, search: value } )
							}
							onKeyDown={ ( e ) =>
								e.key === 'Enter' && applySearch()
							}
						/>
						<Button variant="primary" onClick={ applySearch }>
							{ __( '搜索', 'citeoryx' ) }
						</Button>
						{ canExport && (
							<Button
								variant="secondary"
								onClick={ exportCSV }
								disabled={ loading || items.length === 0 }
							>
								{ __( '导出 CSV', 'citeoryx' ) }
							</Button>
						) }
					</div>

					{ loading && <Spinner /> }

					{ ! loading && items.length === 0 && (
						<Placeholder
							icon={ postList }
							label={ __( '暂无内容资产', 'citeoryx' ) }
							instructions={
								appliedSearch || filters.status
									? __(
											'没有找到匹配的内容，请尝试调整筛选条件。',
											'citeoryx'
									  )
									: __(
											'尚未发现任何内容资产。点击总览页的"开始扫描"按钮进行首次内容盘点。',
											'citeoryx'
									  )
							}
						/>
					) }

					{ ! loading && items.length > 0 && (
						<table className="wp-list-table widefat fixed striped table-view-list">
							<thead>
								<tr>
									<th>{ __( 'URL', 'citeoryx' ) }</th>
									<th>{ __( '类型', 'citeoryx' ) }</th>
									<th>{ __( '状态', 'citeoryx' ) }</th>
									<th>{ __( '健康分', 'citeoryx' ) }</th>
									<th>{ __( 'AI 准备度', 'citeoryx' ) }</th>
									<th>{ __( '更新于', 'citeoryx' ) }</th>
								</tr>
							</thead>
							<tbody>
								{ items.map( ( item ) => {
									const safeUrl = safeHttpUrl(
										item.canonical_url
									);
									return (
										<tr key={ item.id }>
											<td>
												{ safeUrl ? (
													<a
														href={ safeUrl }
														target="_blank"
														rel="noopener noreferrer"
													>
														{ item.canonical_url }
													</a>
												) : (
													item.canonical_url
												) }
											</td>
											<td>{ item.post_type }</td>
											<td>
												{ labelFromMap(
													contentStatusLabels,
													item.status
												) }
											</td>
											<td>
												{ item.health_score ?? '-' }
											</td>
											<td>
												{ item.ai_readiness_score ??
													'-' }
											</td>
											<td>{ item.modified_at }</td>
										</tr>
									);
								} ) }
							</tbody>
						</table>
					) }

					{ ! loading && items.length > 0 && totalPages > 1 && (
						<div className="citeoryx-pagination">
							<Button
								disabled={ page <= 1 }
								onClick={ () => setPage( page - 1 ) }
							>
								{ __( '上一页', 'citeoryx' ) }
							</Button>
							<span>
								{ page } / { totalPages || 1 }
							</span>
							<Button
								disabled={ page >= totalPages }
								onClick={ () => setPage( page + 1 ) }
							>
								{ __( '下一页', 'citeoryx' ) }
							</Button>
						</div>
					) }
				</CardBody>
			</Card>
		</div>
	);
};

export default Inventory;
