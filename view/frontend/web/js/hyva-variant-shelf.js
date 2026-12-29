(() => {
    'use strict';

    function positiveId(value) {
        return (typeof value === 'number' || typeof value === 'string') && /^[1-9]\d{0,9}$/.test(String(value)) &&
            Number(value) <= 4294967295 ? Number(value) : null;
    }

    function storeUrl(value) {
        if (typeof value !== 'string' || !value.trim()) {
            return null;
        }

        try {
            const url = new URL(value, window.location.href);

            return url.origin === window.location.origin && /^https?:$/.test(url.protocol) &&
                !url.username && !url.password ? url : null;
        } catch (error) {
            return null;
        }
    }

    const shelf = document.currentScript?.previousElementSibling;
    const parentId = positiveId(shelf?.dataset.variantParentId);
    const endpoint = storeUrl(shelf?.dataset.variantUrl);
    const attributes = shelf?.dataset.variantAttributes?.split(',').map(positiveId) || [];
    let selectedId = null;
    let activeRequest = null;

    if (!parentId || !endpoint || !attributes.length || attributes.includes(null)) {
        return;
    }

    function resolveSelection(detail) {
        const child = positiveId(detail.productIndex);
        const selectedValues = detail.selectedValues;
        const candidates = detail.candidates;

        // Hyvä can report one candidate for a partial selection.
        if (!child || child === parentId || !selectedValues ||
            !attributes.every((attributeId) => Object.prototype.hasOwnProperty.call(selectedValues, attributeId) &&
                positiveId(selectedValues[attributeId])) ||
            !Array.isArray(candidates) || candidates.length !== 1 || positiveId(candidates[0]) !== child) {
            return null;
        }

        return child;
    }

    async function refresh(detail) {
        if (positiveId(detail?.productId) !== parentId) {
            return;
        }

        const child = resolveSelection(detail);

        if (child === selectedId) {
            return;
        }

        selectedId = child;
        activeRequest?.abort();
        activeRequest = null;
        shelf.hidden = true;
        shelf.replaceChildren();

        if (!child) {
            return;
        }

        const request = new AbortController();
        const url = new URL(endpoint.href);
        url.searchParams.set('parent_id', parentId);
        url.searchParams.set('selected_id', child);
        activeRequest = request;

        try {
            const response = await fetch(url.href, {
                headers: {Accept: 'application/json'},
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'error',
                signal: request.signal
            });
            if (activeRequest !== request || !response.ok) {
                return;
            }

            const data = await response.json();
            if (activeRequest === request && typeof data?.html === 'string' && data.html.trim()) {
                // Magento renders escaped card data in the current storefront theme.
                shelf.innerHTML = data.html;
                shelf.hidden = false;
            }
        } catch (error) {
            // A failed or aborted request leaves the shelf empty.
        } finally {
            if (activeRequest === request) {
                activeRequest = null;
            }
        }
    }

    // This deferred script precedes Alpine, so it also receives Hyvä's preselection events.
    window.addEventListener('configurable-selection-changed', (event) => refresh(event.detail));
})();
