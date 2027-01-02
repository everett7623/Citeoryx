import { __ } from '@wordpress/i18n';

export const contentStatusLabels = {
	unknown: __( '未知', 'citeoryx' ),
	healthy: __( '健康', 'citeoryx' ),
	growing: __( '增长中', 'citeoryx' ),
	opportunity: __( '存在机会', 'citeoryx' ),
	decaying: __( '衰退中', 'citeoryx' ),
	stale: __( '已过时', 'citeoryx' ),
	competing: __( '互相竞争', 'citeoryx' ),
	orphaned: __( '孤立页', 'citeoryx' ),
	broken: __( '链接异常', 'citeoryx' ),
	needs_review: __( '需复核', 'citeoryx' ),
	archived: __( '已归档', 'citeoryx' ),
};

export const issueStatusLabels = {
	open: __( '待处理', 'citeoryx' ),
	in_progress: __( '处理中', 'citeoryx' ),
	resolved: __( '已解决', 'citeoryx' ),
	ignored: __( '已忽略', 'citeoryx' ),
};

export const severityLabels = {
	critical: __( '严重', 'citeoryx' ),
	high: __( '高', 'citeoryx' ),
	medium: __( '中', 'citeoryx' ),
	low: __( '低', 'citeoryx' ),
};

export const categoryLabels = {
	discoverability: __( '可发现性', 'citeoryx' ),
	content: __( '内容质量', 'citeoryx' ),
	structure: __( '结构', 'citeoryx' ),
	links: __( '链接', 'citeoryx' ),
	aeo: __( 'AI 准备度', 'citeoryx' ),
	seo: __( 'SEO', 'citeoryx' ),
	general: __( '常规', 'citeoryx' ),
};

export const scanTypeLabels = {
	full: __( '全量扫描', 'citeoryx' ),
	incremental: __( '增量扫描', 'citeoryx' ),
};

export const scanStatusLabels = {
	queued: __( '排队中', 'citeoryx' ),
	running: __( '运行中', 'citeoryx' ),
	completed: __( '已完成', 'citeoryx' ),
	failed: __( '失败', 'citeoryx' ),
	cancelled: __( '已取消', 'citeoryx' ),
};

export const labelFromMap = ( map, value ) =>
	map[ value ] || value || __( '未知', 'citeoryx' );
