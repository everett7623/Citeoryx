export const safeHttpUrl = ( value ) => {
	if ( typeof value !== 'string' ) {
		return '';
	}
	const trimmed = value.trim();
	if ( ! trimmed ) {
		return '';
	}
	try {
		const parsed = new URL( trimmed, window.location.origin );
		if ( parsed.protocol === 'http:' || parsed.protocol === 'https:' ) {
			return parsed.href;
		}
	} catch {
		return '';
	}
	return '';
};

export const safeGoogleAuthUrl = ( value ) => {
	const safe = safeHttpUrl( value );
	if ( ! safe ) {
		return '';
	}
	try {
		const parsed = new URL( safe );
		return parsed.origin === 'https://accounts.google.com' ? safe : '';
	} catch {
		return '';
	}
};
