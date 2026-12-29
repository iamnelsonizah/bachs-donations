(function (wp) {
	'use strict';

	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var forms = window.BachsDonationForms || [];

	wp.blocks.registerBlockType('bachs-donations/form', {
		edit: function (props) {
			var id = props.attributes.formId;
			var picker = el(wp.components.SelectControl, {
				label: __('Form', 'bachs-donations'),
				value: id,
				options: [{ value: 0, label: __('Choose a form', 'bachs-donations') }].concat(forms),
				onChange: function (value) {
					props.setAttributes({ formId: parseInt(value, 10) || 0 });
				}
			});
			return el('div', wp.blockEditor.useBlockProps(),
				el(wp.blockEditor.InspectorControls, null, el(wp.components.PanelBody, null, picker)),
				id ? el(wp.components.Disabled, null, el(wp.serverSideRender, { block: 'bachs-donations/form', attributes: props.attributes })) :
					el(wp.components.Placeholder, {
						icon: 'heart',
						label: __('Donation form', 'bachs-donations'),
						instructions: forms.length ? '' : __('Publish a form under Fundraising → Donation Forms first.', 'bachs-donations')
					}, forms.length ? picker : null)
			);
		},
		save: function () {
			return null;
		}
	});
}(window.wp));
