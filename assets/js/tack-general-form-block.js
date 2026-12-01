/**
 * "TackQuote form" block (1.17.0), editor side.
 *
 * Plain JavaScript, no build step. The picker lists the seller's TackQuote General forms
 * from this site's own REST route (`tackquote/v1/general-forms`, people who can edit
 * posts; the site asks TackQuote at most once in five minutes). Choosing a form saves its
 * id, name and embed link in the block; the front end is rendered by
 * Tack_General_Forms::render_block(), which checks the link again before framing it.
 * The editor shows a placeholder, not the live form: the form submits for real.
 */
( function () {
	'use strict';

	const wp = window.wp || {};
	if ( ! wp.blocks || ! wp.element || ! wp.components || ! wp.apiFetch ) {
		return;
	}
	const el = wp.element.createElement;
	const useState = wp.element.useState;
	const useEffect = wp.element.useEffect;
	const __ = wp.i18n && wp.i18n.__ ? wp.i18n.__ : function ( text ) {
		return text;
	};
	const useWrapperProps =
		wp.blockEditor && wp.blockEditor.useBlockProps
			? wp.blockEditor.useBlockProps
			: function () {
					return {};
			  };
	const InspectorControls = wp.blockEditor ? wp.blockEditor.InspectorControls : null;
	const SelectControl = wp.components.SelectControl;
	const Button = wp.components.Button;
	const Placeholder = wp.components.Placeholder;
	const PanelBody = wp.components.PanelBody;

	function GeneralFormEdit( props ) {
		const attributes = props.attributes;
		const setAttributes = props.setAttributes;
		const state = useState( { loading: true, forms: [], error: '' } );
		const list = state[ 0 ];
		const setList = state[ 1 ];

		function load( refresh ) {
			setList( { loading: true, forms: list.forms, error: '' } );
			wp.apiFetch( { path: '/tackquote/v1/general-forms' + ( refresh ? '?refresh=1' : '' ) } )
				.then( function ( answer ) {
					setList( {
						loading: false,
						forms: answer && Array.isArray( answer.forms ) ? answer.forms : [],
						error: answer && typeof answer.error === 'string' ? answer.error : '',
					} );
				} )
				.catch( function () {
					setList( {
						loading: false,
						forms: [],
						error: __( 'The form list could not be loaded. Try again.', 'tackquote' ),
					} );
				} );
		}

		useEffect( function () {
			load( false );
		}, [] );

		const options = [ { value: '', label: __( 'Choose a form', 'tackquote' ) } ].concat(
			list.forms.map( function ( form ) {
				return { value: form.id, label: form.name };
			} )
		);

		function choose( id ) {
			const form = list.forms.find( function ( f ) {
				return f.id === id;
			} );
			setAttributes(
				form
					? { formId: form.id, formName: form.name, embedUrl: form.embedUrl }
					: { formId: '', formName: '', embedUrl: '' }
			);
		}

		const picker = el(
			'div',
			null,
			el( SelectControl, {
				label: __( 'TackQuote form', 'tackquote' ),
				value: attributes.formId || '',
				options: options,
				disabled: list.loading,
				onChange: choose,
			} ),
			list.error ? el( 'p', { className: 'tackquote-general-form-error' }, list.error ) : null,
			el(
				Button,
				{ variant: 'secondary', isBusy: list.loading, disabled: list.loading, onClick: function () {
					load( true );
				} },
				__( 'Reload the form list', 'tackquote' )
			)
		);

		return el(
			'div',
			useWrapperProps(),
			InspectorControls ? el( InspectorControls, null, el( PanelBody, { title: __( 'Form', 'tackquote' ) }, picker ) ) : null,
			el(
				Placeholder,
				{
					icon: 'feedback',
					label: attributes.formName || __( 'TackQuote form', 'tackquote' ),
					instructions: attributes.embedUrl
						? __( 'This form opens from TackQuote on the published page.', 'tackquote' )
						: __( 'Choose one of your TackQuote forms.', 'tackquote' ),
				},
				picker
			)
		);
	}

	wp.blocks.registerBlockType( 'tackquote/general-form', {
		// Title, description, icon, category, attributes and supports come from the
		// server-side registration (Tack_General_Forms::register_block()).
		apiVersion: 3,
		edit: GeneralFormEdit,
		save() {
			return null;
		},
	} );
} )();
