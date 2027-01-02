import { useState, useEffect, useCallback, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { getApiErrorMessage } from '../apiError';
import {
	Card,
	CardBody,
	CardHeader,
	Notice,
	Spinner,
} from '@wordpress/components';
import ReportActions from './ReportActions';
import {
	DistributionTable,
	DimensionTable,
	PerformanceHistoryTable,
	RecentScansTable,
	TopIssuesTable,
} from './ReportTables';
import { formatReportScore } from '../reportCsv';
import { categoryLabels, contentStatusLabels, severityLabels } from '../labels';

const Reports = () => {
	const canExport = Boolean( window.citeoryxAdmin?.user?.canExport );
	const [ data, setData ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( null );
	const requestIdRef = useRef( 0 );
	const mountedRef = useRef( true );

	useEffect( () => {
		mountedRef.current = true;
		return () => {
			mountedRef.current = false;
		};
	}, [] );

	const fetchReport = useCallback( () => {
		const requestId = ++requestIdRef.current;
		setLoading( true );
		setError( null );
		apiFetch( { path: 'citeoryx/v1/reports/summary' } )
			.then( ( response ) => {
				if (
					mountedRef.current &&
					requestId === requestIdRef.current
				) {
					setData( response.data );
				}
			} )
			.catch( ( err ) => {
				if (
					mountedRef.current &&
					requestId === requestIdRef.current
				) {
					setError(
						getApiErrorMessage(
							err,
							__( '无法加载报告。', 'citeoryx' )
						)
					);
				}
			} )
			.finally( () => {
				if (
					mountedRef.current &&
					requestId === requestIdRef.current
				) {
					setLoading( false );
				}
			} );
	}, [] );

	useEffect( () => {
		fetchReport();
	}, [ fetchReport ] );

	if ( loading && ! data ) {
		return <Spinner />;
	}

	return (
		<div className="citeoryx-reports">
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<ReportActions
				data={ data }
				loading={ loading }
				onRefresh={ fetchReport }
				canExport={ canExport }
			/>
			{ data && (
				<>
					<Card>
						<CardHeader>
							{ __( '站点摘要', 'citeoryx' ) }
						</CardHeader>
						<CardBody>
							<div className="citeoryx-stat-grid">
								<div className="citeoryx-stat">
									<span className="citeoryx-stat__value">
										{ data.content.total }
									</span>
									<span className="citeoryx-stat__label">
										{ __( '内容资产', 'citeoryx' ) }
									</span>
								</div>
								<div className="citeoryx-stat">
									<span className="citeoryx-stat__value">
										{ formatReportScore(
											data.content.average_health_score
										) }
									</span>
									<span className="citeoryx-stat__label">
										{ __( '平均健康分', 'citeoryx' ) }
									</span>
								</div>
								<div className="citeoryx-stat">
									<span className="citeoryx-stat__value">
										{ formatReportScore(
											data.content
												.average_ai_readiness_score
										) }
									</span>
									<span className="citeoryx-stat__label">
										{ __( '平均 AI 准备度', 'citeoryx' ) }
									</span>
								</div>
								<div className="citeoryx-stat">
									<span className="citeoryx-stat__value">
										{ data.issues.open_total }
									</span>
									<span className="citeoryx-stat__label">
										{ __( '待处理问题', 'citeoryx' ) }
									</span>
								</div>
								<div className="citeoryx-stat">
									<span className="citeoryx-stat__value">
										{ data.performance?.clicks ?? '—' }
									</span>
									<span className="citeoryx-stat__label">
										{ __( '28 天搜索点击', 'citeoryx' ) }
									</span>
								</div>
								<div className="citeoryx-stat">
									<span className="citeoryx-stat__value">
										{ data.performance?.impressions ?? '—' }
									</span>
									<span className="citeoryx-stat__label">
										{ __( '28 天搜索展现', 'citeoryx' ) }
									</span>
								</div>
							</div>
						</CardBody>
					</Card>
					<div className="citeoryx-reports__grid">
						<PerformanceHistoryTable
							items={ data.performance?.history }
						/>
						<DimensionTable
							title={ __( '热门查询', 'citeoryx' ) }
							items={ data.performance?.dimensions?.queries }
						/>
					</div>
					<div className="citeoryx-reports__grid">
						<DimensionTable
							title={ __( '国家', 'citeoryx' ) }
							items={ data.performance?.dimensions?.countries }
						/>
						<DimensionTable
							title={ __( '设备', 'citeoryx' ) }
							items={ data.performance?.dimensions?.devices }
						/>
					</div>
					<div className="citeoryx-reports__grid">
						<DistributionTable
							title={ __( '内容状态', 'citeoryx' ) }
							items={ data.content.status_counts }
							labelMap={ contentStatusLabels }
							emptyLabel={ __(
								'暂无内容状态数据。',
								'citeoryx'
							) }
						/>
						<DistributionTable
							title={ __( '问题严重度', 'citeoryx' ) }
							items={ data.issues.severity_counts }
							labelMap={ severityLabels }
							emptyLabel={ __( '暂无待处理问题。', 'citeoryx' ) }
						/>
						<DistributionTable
							title={ __( '问题分类', 'citeoryx' ) }
							items={ data.issues.category_counts }
							labelMap={ categoryLabels }
							emptyLabel={ __(
								'暂无问题分类数据。',
								'citeoryx'
							) }
						/>
					</div>
					<div className="citeoryx-reports__grid">
						<TopIssuesTable items={ data.issues.top_items } />
						<RecentScansTable items={ data.scans.recent } />
					</div>
					<p className="citeoryx-reports__meta">
						{ __( '生成时间：', 'citeoryx' ) }
						{ data.generated_at }
						{ ' · ' }
						{ __( 'SEO 插件：', 'citeoryx' ) }
						{ data.plugin.seo_plugin ||
							__( '未检测到', 'citeoryx' ) }
					</p>
				</>
			) }
		</div>
	);
};

export default Reports;
