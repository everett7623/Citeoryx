import { buildReportCsv } from './reportCsv';
import { buildCsv, csvCell } from './csvExport';

test( 'shared csvCell neutralizes leading formulas, whitespace prefixes, and nulls', () => {
	expect( csvCell( '=HYPERLINK("https://evil.example","click")' ) ).toBe(
		'"\'=HYPERLINK(""https://evil.example"",""click"")"'
	);
	expect( csvCell( ' +10' ) ).toBe( '"\' +10"' );
	expect( csvCell( '-50%' ) ).toBe( '"\'-50%"' );
	expect( csvCell( '@cmd' ) ).toBe( '"\'@cmd"' );
	expect( csvCell( '\t=1+1' ) ).toBe( '"\'\t=1+1"' );
	expect( csvCell( null ) ).toBe( '""' );
	expect( buildCsv( [ [ 'A', '=1+1' ] ] ) ).toBe( '"A","\'=1+1"' );
} );

test( 'CSV export neutralizes spreadsheet formulas', () => {
	const csv = buildReportCsv( {
		generated_at: '2026-07-21 12:00:00',
		content: {
			total: 1,
			average_health_score: 80,
			average_ai_readiness_score: null,
			status_counts: [ { label: '=SUM(1,1)', count: 1 } ],
		},
		issues: {
			open_total: 0,
			severity_counts: [],
			category_counts: [],
		},
	} );

	expect( csv ).toContain( '"\'=SUM(1,1)"' );
} );

test( 'CSV export includes search dimension summaries', () => {
	const csv = buildReportCsv( {
		generated_at: '2026-07-22 12:00:00',
		content: {
			total: 1,
			average_health_score: 80,
			average_ai_readiness_score: 70,
			status_counts: [],
		},
		issues: {
			open_total: 0,
			severity_counts: [],
			category_counts: [],
		},
		performance: {
			dimensions: {
				queries: [
					{
						label: 'example query',
						source: 'google_search_console',
						clicks: 4,
						impressions: 40,
					},
				],
				countries: [],
				devices: [],
			},
		},
	} );

	expect( csv ).toContain( 'example query (Google)' );
	expect( csv ).toContain( '"4"' );
	expect( csv ).toContain( '"40"' );
} );
