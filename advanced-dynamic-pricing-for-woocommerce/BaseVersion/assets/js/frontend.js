jQuery(document).ready(function ($) {
	const TABLE_SELECTOR = '.wdp_bulk_table_content';
	const FORM_SELECTOR = '.variations_form';

	// A page can hold many products (product grids), so everything is kept per product.
	const parent_tables = {};
	const pending_requests = {};
	const ready_forms = new WeakSet();

	// The first id is the product itself, the others are its variations.
	function available_ids(wrapper) {
		return $(wrapper).data('available-ids') || [];
	}

	// A product can be on the page twice (e.g. its quick view on its own page), so the form updates the tables
	// in its own product block. The tables printed outside of product blocks ("Above/Below product") are shared.
	function find_wrappers(product_id, form) {
		const $wrappers = $(TABLE_SELECTOR).filter(function () {
			return available_ids(this).includes(product_id);
		});
		const product_block = $(form).closest('.product')[0];
		if (!product_block) {
			return $wrappers;
		}

		const $own_wrappers = $wrappers.filter(function () {
			return product_block.contains(this);
		});

		return $own_wrappers.length > 0 ? $own_wrappers : $wrappers.filter(function () {
			return $(this).closest('.product').length === 0;
		});
	}

	function show_table($wrappers, html) {
		$wrappers.html($(html).children()).trigger('update');
	}

	function selected_attributes(parent_id, form) {
		const attributes = {};
		const $form = form ? $(form).closest('form') : $('form.variations_form[data-product_id="' + parent_id + '"]');

		$form.find('select[data-attribute_name]').each(function () {
			attributes[$(this).attr('data-attribute_name')] = $(this).val();
		});

		return attributes;
	}

	function get_table(product_id, form = null, force_request = false) {
		product_id = parseInt(product_id);

		const $wrappers = find_wrappers(product_id, form);
		if ($wrappers.length === 0) {
			return;
		}

		const parent_id = available_ids($wrappers)[0];
		if (product_id === parent_id && parent_tables[parent_id] && !force_request) {
			show_table($wrappers, parent_tables[parent_id]);
			return;
		}

		const data = {
			action: 'get_table_with_product_bulk_table',
			product_id: product_id,
			attributes: selected_attributes(parent_id, form),
			...$('form.cart').triggerHandler('wdp_get_custom_data')
		};

		const request_key = JSON.stringify(data);
		if (pending_requests[request_key]) {
			return;
		}
		pending_requests[request_key] = true;

		$.ajax({
			url: script_data.ajaxurl,
			data: data,
			dataType: 'json',
			type: 'POST',
			success: function (response) {
				if (!response.success) {
					if (product_id !== parent_id) {
						get_table(parent_id, form);
					}
					return;
				}

				show_table(find_wrappers(product_id, form), response.data);
				if (product_id === parent_id) {
					parent_tables[parent_id] = response.data;
				}
			},
			error: function () {
				if (product_id !== parent_id) {
					get_table(parent_id, form);
				}
			},
			complete: function () {
				delete pending_requests[request_key];
			}
		});
	}

	// The filter wdp_bulk_table_js_init_trigger names an event for the cases when wc_variation_form can be missed
	// (e.g. this script is loaded late): after that event all forms on the page are ready.
	if (script_data.js_init_trigger) {
		$(document).on(script_data.js_init_trigger, function () {
			$(FORM_SELECTOR).each(function () {
				ready_forms.add(this);
			});
		});
	}

	// Delegated handlers also work for the forms and the tables added to the page later (quick view of a theme).
	$(document)
		// WooCommerce fires it after the initial check of the form. The events of that check are skipped:
		// the table printed by the server already matches the initial state of the form.
		.on('wc_variation_form', FORM_SELECTOR, function () {
			ready_forms.add(this);
		})
		.on('found_variation', FORM_SELECTOR, function (event, variation) {
			if (ready_forms.has(this)) {
				get_table(variation ? variation.variation_id : $(this).attr('data-product_id'), this);
			}
		})
		.on('reset_data', FORM_SELECTOR, function () {
			if (ready_forms.has(this)) {
				get_table($(this).attr('data-product_id'), this);
			}
		})
		.on('adp_found_variation', 'form.cart', function (event, { product_id, variation_id }) {
			get_table(variation_id || product_id, this, true);
		})
		.on('get_table', TABLE_SELECTOR, function (event, product_id) {
			get_table(product_id || available_ids(this)[0]);
		});
});
