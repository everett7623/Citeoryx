export const csvCell = ( value ) => {
	const text = String( value ?? '' );
	const safeText = /^[\s\t\r\n]*[=+\-@]|^[\t\r\n]/.test( text )
		? `'${ text }`
		: text;
	return `"${ safeText.replace( /"/g, '""' ) }"`;
};

export const buildCsv = ( rows ) =>
	rows.map( ( row ) => row.map( csvCell ).join( ',' ) ).join( '\r\n' );

export const downloadCsv = ( filename, rows ) => {
	const content = Array.isArray( rows ) ? buildCsv( rows ) : String( rows );
	const blob = new Blob( [ `\uFEFF${ content }` ], {
		type: 'text/csv;charset=utf-8',
	} );
	const url = URL.createObjectURL( blob );
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = filename;
	document.body.appendChild( link );
	link.click();
	link.remove();
	window.setTimeout( () => URL.revokeObjectURL( url ), 0 );
};
