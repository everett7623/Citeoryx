import { useState, useEffect, useCallback, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { getApiErrorMessage } from '../apiError';
import { downloadCsv } from '../csvExport';
import {
	categoryLabels,
	issueStatusLabels,
	labelFromMap,
	severityLabels,
} from '../labels';
import {
	Card,
	CardBody,
	CardHeader,
	Button,
	Spinner,
	SelectControl,
	Notice,
	Placeholder,
} from '@wordpress/components';
import { warning } from '@wordpress/icons';

const getEmptyInstructions = ( status ) => {
	if ( status === 'resolved' ) {
		return __( '尚无已解决的问题。', 'citeoryx' );
	}
	if ( status === 'ignored' ) {
		return __( '尚无已忽略的问题。', 'citeoryx' );
	}
	return __(
		'太棒了！当前没有待处理的问题。运行扫描以检查内容健康度。',
		'citeoryx'
	);
};

const Issues = () => {
	const canExport = Boolean( window.citeoryxAdmin?.user?.canExport );
	const canManageIssues = Boolean(
		window.citeoryxAdmin?.user?.canManageIssues
	);
	const [ issues, setIssues ] = useState( [] );
	const [ total, setTotal ] = useState( 0 );
	const [ page, setPage ] = useState( 1 );
	const [ loading, setLoading ] = useState( true );
	const [ resolvingId, setResolvingId ] = useState( null );
	const [ status, setStatus ] = useState( 'open' );
	const [ error, setError ] = useState( null );
	const requestIdRef = useRef( 0 );
	const mountedRef = useRef( true );
	const statusRef = useRef( status );
	const pageRef = useRef( page );
	statusRef.current = status;
	pageRef.current = page;

	useEffect( () => {
		mountedRef.current = true;
		return () => {
			mountedRef.current = false;
		};
	}, [] );

	const fetchIssues = useCallback( ( currentPage, requestedStatus ) => {
		const requestId = ++requestIdRef.current;
		setLoading( true );
		setError( null );
		const query = new URLSearchParams();
		query.set( 'page', currentPage );
		query.set( 'per_page', '20' );
		query.set( 'status', requestedStatus );

		apiFetch( { path: `citeoryx/v1/issues?${ query.toString() }` } )
			.then( ( response ) => {
				if ( requestId !== requestIdRef.current ) {
					return;
				}
				const lastPage = Math.max(
					1,
					Math.ceil( response.data.total / 20 )
				);
				if ( currentPage > lastPage ) {
					setPage( lastPage );
					return;
				}
				setIssues( response.data.items );
				setTotal( response.data.total );
			} )
			.catch( ( err ) => {
				if ( requestId === requestIdRef.current ) {
					setError(
						getApiErrorMessage(
							err,
							__( '无法加载问题列表。', 'citeoryx' )
						)
					);
				}
			} )
			.finally( () => {
				if ( requestId === requestIdRef.current ) {
					setLoading( false );
				}
			} );
	}, [] );

	useEffect( () => {
		fetchIssues( page, status );
	}, [ fetchIssues, page, status ] );

	const resolveIssue = ( id ) => {
		if ( resolvingId !== null ) {
			return;
		}
		setResolvingId( id );
		setError( null );
		apiFetch( {
			path: `citeoryx/v1/issues/${ id }`,
			method: 'PATCH',
			data: { status: 'resolved' },
		} )
			.then( () => {
				if ( mountedRef.current ) {
					fetchIssues( pageRef.current, statusRef.current );
				}
			} )
			.catch( ( err ) => {
				if ( mountedRef.current ) {
					setError(
						getApiErrorMessage(
							err,
							__( '无法更新问题。', 'citeoryx' )
						)
					);
				}
			} )
			.finally( () => {
				if ( mountedRef.current ) {
					setResolvingId( null );
				}
			} );
	};

	const totalPages = Math.ceil( total / 20 );

	const exportCSV = () => {
		const headers = [
			__( 'ID', 'citeoryx' ),
			__( '问题代码', 'citeoryx' ),
			__( '标题', 'citeoryx' ),
			__( '分类', 'citeoryx' ),
			__( '严重度', 'citeoryx' ),
			__( '优先级', 'citeoryx' ),
			__( '状态', 'citeoryx' ),
		];
		const rows = issues.map( ( issue ) => [
			issue.id,
			issue.issue_code,
			issue.title,
			labelFromMap( categoryLabels, issue.category ),
			labelFromMap( severityLabels, issue.severity ),
			issue.priority_score ?? '',
			labelFromMap( issueStatusLabels, issue.status ),
		] );
		downloadCsv( `citeoryx-issues-${ status }-page-${ page }.csv`, [
			headers,
			...rows,
		] );
	};

	return (
		<div className="citeoryx-issues">
			<Card>
				<CardHeader>{ __( '问题与机会', 'citeoryx' ) }</CardHeader>
				<CardBody>
					{ error && (
						<Notice status="error" isDismissible={ false }>
							{ error }
						</Notice>
					) }
					<div className="citeoryx-filters">
						<SelectControl
							label={ __( '状态', 'citeoryx' ) }
							value={ status }
							options={ [
								{
									label: issueStatusLabels.open,
									value: 'open',
								},
								{
									label: issueStatusLabels.in_progress,
									value: 'in_progress',
								},
								{
									label: issueStatusLabels.resolved,
									value: 'resolved',
								},
								{
									label: issueStatusLabels.ignored,
									value: 'ignored',
								},
							] }
							onChange={ ( value ) => {
								setStatus( value );
								setPage( 1 );
							} }
						/>
						{ canExport && (
							<Button
								variant="secondary"
								onClick={ exportCSV }
								disabled={ loading || issues.length === 0 }
							>
								{ __( '导出 CSV', 'citeoryx' ) }
							</Button>
						) }
					</div>

					{ loading && <Spinner /> }

					{ ! loading && issues.length === 0 && (
						<Placeholder
							icon={ warning }
							label={ __( '暂无问题', 'citeoryx' ) }
							instructions={ getEmptyInstructions( status ) }
						/>
					) }

					{ ! loading && issues.length > 0 && (
						<table className="wp-list-table widefat fixed striped table-view-list">
							<thead>
								<tr>
									<th>{ __( '问题代码', 'citeoryx' ) }</th>
									<th>{ __( '标题', 'citeoryx' ) }</th>
									<th>{ __( '分类', 'citeoryx' ) }</th>
									<th>{ __( '严重度', 'citeoryx' ) }</th>
									<th>{ __( '优先级', 'citeoryx' ) }</th>
									<th>{ __( '操作', 'citeoryx' ) }</th>
								</tr>
							</thead>
							<tbody>
								{ issues.map( ( issue ) => (
									<tr key={ issue.id }>
										<td>{ issue.issue_code }</td>
										<td>{ issue.title }</td>
										<td>
											{ labelFromMap(
												categoryLabels,
												issue.category
											) }
										</td>
										<td>
											{ labelFromMap(
												severityLabels,
												issue.severity
											) }
										</td>
										<td>{ issue.priority_score ?? '-' }</td>
										<td>
											{ canManageIssues &&
												( status === 'open' ||
													status ===
														'in_progress' ) && (
													<Button
														size="small"
														disabled={
															resolvingId !== null
														}
														isBusy={
															resolvingId ===
															issue.id
														}
														onClick={ () =>
															resolveIssue(
																issue.id
															)
														}
													>
														{ __(
															'解决',
															'citeoryx'
														) }
													</Button>
												) }
										</td>
									</tr>
								) ) }
							</tbody>
						</table>
					) }

					{ ! loading && issues.length > 0 && totalPages > 1 && (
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

export default Issues;
