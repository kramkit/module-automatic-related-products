'use strict';

const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const {test} = require('node:test');
const {runInNewContext} = require('node:vm');

const source = readFileSync(resolve(__dirname, '../../view/frontend/web/js/variant-shelf.js'), 'utf8');
const dropdowns = {
    11: {id: '11', options: [{id: '31', products: ['101', 102]}, {id: '32', products: ['103']}]},
    12: {id: 12, options: [{id: '41', products: [101, 103]}, {id: '42', products: ['102']}]}
};
const location = new URL('https://shop.example/en_us/product');
const endpoint = 'https://shop.example/en_us/kramkit_related/variant/shelf';

function fixture(options = {}) {
    const swatchMode = options.swatches || false;
    const configuration = {
        productId: options.widgetParentId ?? '100',
        attributes: options.attributes ?? (swatchMode ? Object.values(dropdowns) : dropdowns),
        canDisplayShowOutOfStockStatus: Boolean(options.salable),
        salable: options.salable
    };
    const widget = {options: swatchMode ? {jsonConfig: configuration} : {spConfig: configuration}};
    const controls = new Map();
    const requests = [];
    const handlers = [];
    const shelfElement = {hidden: true, markup: '', updates: 0};
    let initialized = false;
    let initialize;

    const wrap = (element) => ({
        length: element ? 1 : 0,
        attr(name) {
            assert.equal(name, 'data-option-selected');
            return element?.value;
        },
        val() {
            return element?.value;
        },
        data(name, value) {
            const data = element.data ??= {};

            if (arguments.length === 2) {
                data[name] = value;
            }

            return data[name];
        },
        prop(name, value) {
            if (arguments.length === 1) {
                return element?.[name];
            }

            element[name] = value;
            return this;
        },
        empty() {
            element.markup = '';
        },
        html(value) {
            element.markup = value;
            return this;
        },
        trigger(event) {
            assert.equal(event, 'contentUpdated');
            element.updates++;
        }
    });
    const swatchRenderer = {
        length: Number(swatchMode),
        data(name) {
            assert.equal(name, 'mage-SwatchRenderer');
            return initialized ? widget : undefined;
        },
        find(selector) {
            const match = /^\[data-attribute-id="(\d+)"\]$/.exec(selector);

            assert.ok(match);
            return wrap(controls.get(Number(match[1])));
        }
    };
    const form = {
        length: 1,
        data(name) {
            assert.equal(name, 'mage-configurable');
            return initialized ? widget : undefined;
        },
        find(selector) {
            if (selector === '[data-role="swatch-options"]') {
                return swatchRenderer;
            }

            const match = /^select\[name="super_attribute\[(\d+)\]"\]$/.exec(selector);

            assert.ok(match);
            return wrap(controls.get(Number(match[1])));
        },
        on(events, selector, callback) {
            const delegated = typeof selector === 'string';

            for (const event of events.split(' ')) {
                const [name, ...namespaces] = event.split('.');

                handlers.push({name, namespaces, selector: delegated ? selector : null,
                    callback: delegated ? callback : selector});
            }
        }
    };

    function $(element) {
        assert.ok(element === '#product_addtocart_form' || element === shelfElement);
        return element === '#product_addtocart_form' ? form : wrap(element);
    }

    $.ajaxSettings = {xhr: () => ({responseURL: ''})};
    $.ajax = (settings) => {
        const xhr = settings.xhr();
        let done;
        let always;
        const request = {
            settings,
            aborted: false,
            done(callback) {
                done = callback;
                return this;
            },
            always(callback) {
                always = callback;
                return this;
            },
            abort() {
                this.aborted = true;
                always();
            },
            resolve(response, responseUrl = settings.url) {
                xhr.responseURL = responseUrl;
                done(response);
                always();
            },
            reject() {
                always();
            }
        };

        requests.push(request);
        return request;
    };

    runInNewContext(source, {
        define(dependencies, factory) {
            assert.deepEqual(Array.from(dependencies), ['jquery']);
            initialize = factory($);
        },
        window: {location},
        URL
    });

    function emit(event, selector = null) {
        const [name, ...namespaces] = event.split('.');

        for (const handler of handlers) {
            if (handler.name === name && (!handler.selector || handler.selector === selector) &&
                namespaces.every((namespace) => handler.namespaces.includes(namespace))) {
                handler.callback();
            }
        }
    }

    return {
        shelf: shelfElement,
        handlers,
        requests,
        start(url = endpoint) {
            initialize({parentId: 100, url}, shelfElement);
        },
        ready(preselected = {}) {
            for (const [id, value] of Object.entries(preselected)) {
                controls.set(Number(id), {value});
            }
            initialized = true;
            emit(swatchMode ? 'swatch.initialized' : 'configurable.initialized');
        },
        set(attributeId, value, disabled = false) {
            controls.set(attributeId, {value, disabled});
            emit('change', '.super-attribute-select');
        }
    };
}

function assertSelection(request, selectedId) {
    assert.equal(request.settings.data.parent_id, 100);
    assert.equal(request.settings.data.selected_id, selectedId);
    assert.equal(request.settings.url, endpoint);
    assert.equal(request.settings.dataType, 'json');
    assert.equal(request.settings.method, 'GET');
    assert.equal(request.settings.cache, false);
}

function assertEmpty(shelf) {
    assert.equal(shelf.hidden, true);
    assert.equal(shelf.markup, '');
}

test('dropdowns require all attributes and clear rendered content on deselection', () => {
    const {start, ready, set, shelf, requests} = fixture();

    start();
    ready();
    set(11, '32');
    assert.equal(requests.length, 0);
    set(12, '41', true);
    assert.equal(requests.length, 0);
    set(12, '41');
    assertSelection(requests[0], 103);
    requests[0].resolve({html: '<section>Größe 41</section>'});
    assert.equal(shelf.hidden, false);
    assert.equal(shelf.markup, '<section>Größe 41</section>');
    assert.equal(shelf.updates, 1);
    set(12, '');
    assertEmpty(shelf);
    assert.equal(requests.length, 1);
});

test('swatch preselection resolves once after initialization across mixed controls', () => {
    const {start, ready, set, shelf, handlers, requests} = fixture({swatches: true});

    start('/en_us/kramkit_related/variant/shelf');
    set(11, '31');
    assert.equal(requests.length, 0);
    ready({11: '31', 12: '42'});
    start();
    set(12, '42');
    assert.equal(handlers.length, 3);
    assert.equal(requests.length, 1);
    assertSelection(requests[0], 102);
    requests[0].resolve({html: '<section>Blue</section>'});
    set(11, undefined);
    assertEmpty(shelf);
    assert.equal(requests.length, 1);
});

test('dropdowns already initialized with defaults or hash preselection are evaluated on startup', () => {
    const {start, ready, requests} = fixture();

    ready({11: '31', 12: '41'});
    start();
    assert.equal(requests.length, 1);
    assertSelection(requests[0], 101);
});

test('rapid changes and reselecting a previous child ignore every superseded reply', () => {
    const {start, ready, set, shelf, requests} = fixture({swatches: true});

    start();
    ready({11: '31', 12: '41'});
    set(12, '42');
    set(12, '41');
    assert.deepEqual(requests.map((request) => request.settings.data.selected_id), [101, 102, 101]);
    assert.equal(requests[0].aborted, true);
    assert.equal(requests[1].aborted, true);
    requests[0].resolve({html: '<section>Old identical selection</section>'});
    assertEmpty(shelf);
    requests[2].resolve({html: '<section>Current selection</section>'});
    requests[1].resolve({html: '<section>Old different selection</section>'});
    assert.equal(shelf.markup, '<section>Current selection</section>');
    assert.equal(shelf.updates, 1);
});

test('clearing a choice while loading aborts the request and blocks a late success', () => {
    const {start, ready, set, shelf, requests} = fixture();

    start();
    ready({11: '31', 12: '41'});
    set(11, '');
    assert.equal(requests[0].aborted, true);
    requests[0].resolve({html: '<section>Late</section>'});
    assertEmpty(shelf);
    assert.equal(shelf.updates, 0);
});

test('a request error, empty response or malformed response leaves the shelf empty', () => {
    const {start, ready, set, shelf, requests} = fixture();

    start();
    ready({11: '31', 12: '41'});
    requests[0].resolve({html: '<section>First</section>'});
    set(12, '42');
    assertEmpty(shelf);
    requests[1].reject();
    set(12, '42');
    assert.equal(requests.length, 2);
    assertEmpty(shelf);
    set(12, '41');
    requests[2].resolve({html: '  '});
    assertEmpty(shelf);
    set(12, '42');
    requests[3].resolve({html: ['Invalid']});
    assertEmpty(shelf);
    assert.equal(shelf.updates, 1);
});

test('an impossible, ambiguous or out-of-stock selection makes no request', () => {
    const ambiguous = fixture({attributes: {
        11: dropdowns[11],
        12: {id: 12, options: [{id: '41', products: [101, 102]}]}
    }});
    const outOfStock = fixture({swatches: true, salable: {11: {31: [101]}, 12: {41: [101], 42: []}}});
    const mismatchedParent = fixture({widgetParentId: 99});

    ambiguous.start();
    ambiguous.ready({11: '31', 12: '41'});
    ambiguous.set(11, '32');
    assert.equal(ambiguous.requests.length, 0);

    outOfStock.start();
    outOfStock.ready({11: '31', 12: '42'});
    assert.equal(outOfStock.requests.length, 0);

    mismatchedParent.start();
    mismatchedParent.ready({11: '31', 12: '41'});
    assert.equal(mismatchedParent.requests.length, 0);
});

test('the endpoint and final response stay on the trusted origin and endpoint path', () => {
    const {start, ready, set, shelf, requests} = fixture();

    start('https://unrelated.example/en_us/kramkit_related/variant/shelf');
    ready({11: '31', 12: '41'});
    assert.equal(requests.length, 0);
    start();
    requests[0].resolve({html: '<section>Cross origin</section>'}, 'https://unrelated.example/result');
    assertEmpty(shelf);
    set(12, '42');
    requests[1].resolve({html: '<section>Different store</section>'}, endpoint.replace('/en_us/', '/fr_fr/'));
    assertEmpty(shelf);
    set(12, '41');
    requests[2].resolve({html: '<section>Trusted result</section>'}, endpoint + '?_=1');
    assert.equal(shelf.markup, '<section>Trusted result</section>');
    assert.equal(shelf.updates, 1);
});
