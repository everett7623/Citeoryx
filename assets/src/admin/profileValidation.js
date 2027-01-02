import { __ } from '@wordpress/i18n';

export const PROFILE_FIELDS = [
	'site_type',
	'primary_goal',
	'main_language',
	'main_region',
	'update_rhythm',
	'risk_level',
	'review_cycle_days',
	'core_content_types',
];

export const getProfileFieldError = ( fieldName, value ) => {
	switch ( fieldName ) {
		case 'site_type':
		case 'primary_goal':
		case 'update_rhythm':
		case 'risk_level':
		case 'review_cycle_days':
			return value ? null : __( '此字段必填', 'citeoryx' );
		case 'main_language':
			if ( ! value || String( value ).trim() === '' ) {
				return __( '请输入主要语言', 'citeoryx' );
			}
			if ( String( value ).length > 20 ) {
				return __( '语言代码不能超过 20 个字符', 'citeoryx' );
			}
			return null;
		case 'main_region':
			if ( ! value || String( value ).trim() === '' ) {
				return __( '请输入主要地区', 'citeoryx' );
			}
			if ( String( value ).length > 20 ) {
				return __( '地区代码不能超过 20 个字符', 'citeoryx' );
			}
			return null;
		case 'core_content_types':
			return Array.isArray( value ) && value.length > 0
				? null
				: __( '请至少选择一种内容类型', 'citeoryx' );
		default:
			return null;
	}
};

export const validateProfile = ( profile ) => {
	const errors = {};
	PROFILE_FIELDS.forEach( ( field ) => {
		const errorMessage = getProfileFieldError( field, profile?.[ field ] );
		if ( errorMessage ) {
			errors[ field ] = errorMessage;
		}
	} );
	return errors;
};
