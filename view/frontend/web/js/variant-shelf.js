define(['jquery'], function ($) {
    'use strict';

    function positiveId(value) {
        var id = Number(value);

        return /^[1-9]\d*$/.test(String(value)) && Number.isSafeInteger(id) ? id : null;
    }

    function storeUrl(value) {
        if (typeof value !== 'string' || !value.trim()) {
            return null;
        }

        try {
            var url = new URL(value, window.location.href);

            return url.origin === window.location.origin && /^https?:$/.test(url.protocol) &&
                !url.username && !url.password ? url : null;
        } catch (error) {
            return null;
        }
    }

    function selectedProducts($form, $swatches, configuration, attribute) {
        var attributeId = positiveId(attribute.id),
            isSwatchRenderer = $swatches.length > 0,
            $control = isSwatchRenderer ? $swatches.find('[data-attribute-id="' + attributeId + '"]') :
                $form.find('select[name="super_attribute[' + attributeId + ']"]'),
            optionId = positiveId(isSwatchRenderer ? $control.attr('data-option-selected') : $control.val()),
            option,
            products;

        if (!attributeId || !optionId || $control.length !== 1 || $control.prop('disabled')) {
            return [];
        }

        option = (attribute.options || []).find(function (item) {
            return positiveId(item.id) === optionId;
        });
        if (!option) {
            return [];
        }

        products = configuration.canDisplayShowOutOfStockStatus ?
            (((configuration.salable || {})[attributeId] || {})[optionId] || []) : option.products;

        return (products || []).map(positiveId).filter(Boolean);
    }

    function selectedProduct($form, parentId) {
        var $swatches = $form.find('[data-role="swatch-options"]'),
            widget = $swatches.length ? $swatches.data('mage-SwatchRenderer') : $form.data('mage-configurable'),
            configuration = widget && ($swatches.length ? widget.options.jsonConfig : widget.options.spConfig),
            products,
            matching;

        if (!configuration || positiveId(configuration.productId) !== parentId) {
            return null;
        }

        // Even one possible child requires an explicit choice for every attribute.
        products = Object.keys(configuration.attributes || {}).map(function (key) {
            return new Set(selectedProducts($form, $swatches, configuration, configuration.attributes[key]));
        });
        if (!products.length || products.some(function (options) { return options.size === 0; })) {
            return null;
        }

        matching = Array.from(products[0]).filter(function (id) {
            return id !== parentId && products.every(function (options) { return options.has(id); });
        });

        return matching.length === 1 ? matching[0] : null;
    }

    return function (config, element) {
        var $shelf = $(element),
            $form = $('#product_addtocart_form'),
            url = storeUrl(config.url),
            parentId = positiveId(config.parentId),
            selectedId = null,
            request = null;

        if (!url || !parentId || $form.length !== 1 || $shelf.data('kramkitVariantShelf')) {
            return;
        }

        function refresh() {
            var id = selectedProduct($form, parentId),
                previous = request,
                current,
                xhr;

            if (id === selectedId) {
                return;
            }

            selectedId = id;
            request = null;
            $shelf.prop('hidden', true).empty();
            if (previous) {
                previous.abort();
            }
            if (!id) {
                return;
            }

            current = $.ajax({
                url: url.href,
                method: 'GET',
                dataType: 'json',
                cache: false,
                data: {parent_id: parentId, selected_id: id},
                xhr: function () {
                    xhr = $.ajaxSettings.xhr();

                    return xhr;
                }
            });
            request = current;
            current.done(function (response) {
                var responseUrl = storeUrl(xhr && xhr.responseURL);

                if (request === current && responseUrl && responseUrl.pathname === url.pathname &&
                    response && typeof response.html === 'string' && response.html.trim()) {
                    $shelf.html(response.html).prop('hidden', false).trigger('contentUpdated');
                }
            }).always(function () {
                if (request === current) {
                    request = null;
                }
            });
        }

        $shelf.data('kramkitVariantShelf', true);
        $form.on('configurable.initialized.kramkitVariantShelf swatch.initialized.kramkitVariantShelf', refresh);
        $form.on('change.kramkitVariantShelf', '.super-attribute-select', refresh);
        refresh();
    };
});
