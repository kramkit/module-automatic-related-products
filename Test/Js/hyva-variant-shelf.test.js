'use strict';

const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const {test} = require('node:test');
const {runInNewContext} = require('node:vm');

const source = readFileSync(resolve(__dirname, '../../view/frontend/web/js/hyva-variant-shelf.js'), 'utf8');
const location = new URL('https://shop.example/en_us/machine.html');
const endpoint = '/en_us/kramkit_related/variant/view/?source=product';

function fixture(dataset = {}) {
    const requests = [];
    const shelf = {
        hidden: true,
        innerHTML: '',
        dataset: {
            variantParentId: '100',
            variantAttributes: '11,12',
            variantUrl: endpoint,
            ...dataset
        },
        replaceChildren() {
            this.innerHTML = '';
        }
    };
    let handler;

    runInNewContext(source, {
        window: {
            location,
            addEventListener(name, callback) {
                assert.equal(name, 'configurable-selection-changed');
                assert.equal(handler, undefined);
                handler = callback;
            }
        },
        document: {currentScript: {previousElementSibling: shelf}},
        URL,
        AbortController,
        fetch(url, options) {
            return new Promise((resolve, reject) => requests.push({
                url: new URL(url), options, resolve, reject
            }));
        }
    });

    return {
        requests,
        shelf,
        emit(selection, details = {}) {
            // The Hyvä option components publish sparse arrays keyed by configurable attribute ID.
            const selectedValues = Object.assign([], selection);
            return handler?.({detail: {
                productId: '100',
                productIndex: 101,
                selectedValues,
                candidates: [101],
                ...details
            }});
        }
    };
}

function succeed(request, html) {
    request.resolve({ok: true, json: async () => ({html})});
}

async function delayJson(request) {
    let resolveBody;
    let rejectBody;
    const body = new Promise((resolve, reject) => {
        resolveBody = resolve;
        rejectBody = reject;
    });
    let reading;
    const started = new Promise((resolve) => { reading = resolve; });

    request.resolve({ok: true, json() {
        reading();
        return body;
    }});
    await started;
    return {resolve: resolveBody, reject: rejectBody};
}

function assertEmpty(shelf) {
    assert.equal(shelf.hidden, true);
    assert.equal(shelf.innerHTML, '');
}

test('Hyvä defaults and swatches require every axis even when a partial choice yields one candidate', async () => {
    const {emit, requests, shelf} = fixture();

    await emit({11: '31'});
    await emit({11: '31', 13: '41'});
    await emit({11: '31', 12: ''});
    assert.equal(requests.length, 0);
    assertEmpty(shelf);

    const completed = emit({11: '31', 12: '41'});
    const request = requests[0];
    assert.equal(request.url.origin, location.origin);
    assert.equal(request.url.pathname, '/en_us/kramkit_related/variant/view/');
    assert.equal(request.url.searchParams.get('source'), 'product');
    assert.equal(request.url.searchParams.get('parent_id'), '100');
    assert.equal(request.url.searchParams.get('selected_id'), '101');
    assert.equal(request.options.headers.Accept, 'application/json');
    assert.equal(request.options.credentials, 'same-origin');
    assert.equal(request.options.cache, 'no-store');
    assert.equal(request.options.redirect, 'error');

    await emit({11: '31', 12: '41'}, {productIndex: '101', candidates: ['101']});
    assert.equal(requests.length, 1);
    succeed(request, '<section>Größe 41</section>');
    await completed;
    assert.equal(shelf.hidden, false);
    assert.equal(shelf.innerHTML, '<section>Größe 41</section>');

    await emit({11: '31'}, {productId: 900});
    assert.equal(shelf.hidden, false);
    await emit({11: '31'});
    assertEmpty(shelf);
});

test('unknown, ambiguous and mismatched candidates keep the shelf hidden', async () => {
    const {emit, requests, shelf} = fixture();
    const complete = {11: '31', 12: '41'};

    await emit(complete, {productId: 999});
    await emit(complete, {candidates: []});
    await emit(complete, {candidates: [101, 102]});
    await emit(complete, {candidates: ['102']});
    await emit(complete, {candidates: [100], productIndex: 100});
    await emit(complete, {candidates: [4294967296], productIndex: 4294967296});
    await emit(complete, {candidates: ['101px'], productIndex: '101px'});
    assert.equal(requests.length, 0);
    assertEmpty(shelf);
});

test('rapid changes and clearing ignore late responses, including a previous request for the same child', async () => {
    const {emit, requests, shelf} = fixture();
    const original = emit({11: '31', 12: '41'});
    const other = emit({11: '32', 12: '41'}, {productIndex: 102, candidates: [102]});
    const current = emit({11: '31', 12: '41'});

    assert.deepEqual(requests.map(({url}) => url.searchParams.get('selected_id')), ['101', '102', '101']);
    assert.equal(requests[0].options.signal.aborted, true);
    assert.equal(requests[1].options.signal.aborted, true);
    succeed(requests[0], '<section>Old</section>');
    await original;
    assertEmpty(shelf);

    succeed(requests[2], '<section>Current</section>');
    await current;
    succeed(requests[1], '<section>Superseded</section>');
    await other;
    assert.equal(shelf.innerHTML, '<section>Current</section>');

    const pending = emit({11: '32', 12: '41'}, {productIndex: 102, candidates: [102]});
    assertEmpty(shelf);
    await emit({11: '32'});
    assert.equal(requests[3].options.signal.aborted, true);
    succeed(requests[3], '<section>Cleared</section>');
    await pending;
    assertEmpty(shelf);
});

test('a superseded response cannot become visible while its JSON body is being read', async () => {
    const {emit, requests, shelf} = fixture();
    const pending = emit({11: '31', 12: '41'});
    let startReading;
    const reading = new Promise((resolve) => { startReading = resolve; });

    requests[0].resolve({ok: true, json: () => new Promise(startReading)});
    const completeJson = await reading;
    await emit({11: '31'});
    completeJson({html: '<section>Stale JSON</section>'});
    await pending;
    assertEmpty(shelf);
});

const completionOrders = [[0, 1, 2], [0, 2, 1], [1, 0, 2], [1, 2, 0], [2, 0, 1], [2, 1, 0]];

for (const order of completionOrders) {
    test(`only the latest ABA request renders when responses arrive in order ${order.join(', ')}`, async () => {
        const {emit, requests, shelf} = fixture();
        const pending = [
            emit({11: '31', 12: '41'}),
            emit({11: '32', 12: '41'}, {productIndex: 102, candidates: [102]}),
            emit({11: '31', 12: '41'})
        ];
        const parsed = [];
        let currentRendered = false;

        assert.equal(requests[0].options.signal.aborted, true);
        assert.equal(requests[1].options.signal.aborted, true);
        assert.equal(requests[2].options.signal.aborted, false);
        for (const index of order) {
            requests[index].resolve({ok: true, json: async () => {
                parsed.push(index);
                return {html: `<section>Response ${index}</section>`};
            }});
            await pending[index];
            currentRendered ||= index === 2;
            if (currentRendered) {
                assert.equal(shelf.hidden, false);
                assert.equal(shelf.innerHTML, '<section>Response 2</section>');
            } else {
                assertEmpty(shelf);
            }
        }
        assert.deepEqual(parsed, [2]);
    });

    test(`only the latest ABA body renders when JSON completes in order ${order.join(', ')}`, async () => {
        const {emit, requests, shelf} = fixture();
        const pending = [];
        const bodies = [];

        pending.push(emit({11: '31', 12: '41'}));
        bodies.push(await delayJson(requests[0]));
        pending.push(emit({11: '32', 12: '41'}, {productIndex: 102, candidates: [102]}));
        bodies.push(await delayJson(requests[1]));
        pending.push(emit({11: '31', 12: '41'}));
        bodies.push(await delayJson(requests[2]));

        let currentRendered = false;
        for (const index of order) {
            bodies[index].resolve({html: `<section>Body ${index}</section>`});
            await pending[index];
            currentRendered ||= index === 2;
            if (currentRendered) {
                assert.equal(shelf.hidden, false);
                assert.equal(shelf.innerHTML, '<section>Body 2</section>');
            } else {
                assertEmpty(shelf);
            }
        }
    });
}

for (const rejectAfterCurrent of [false, true]) {
    for (const delayedBody of [false, true]) {
        test(`an aborted ${delayedBody ? 'JSON body' : 'request'} rejection ${rejectAfterCurrent ? 'after' : 'before'} the current response preserves it`, async () => {
            const {emit, requests, shelf} = fixture();
            const original = emit({11: '31', 12: '41'});
            const rejected = delayedBody ? await delayJson(requests[0]) : requests[0];
            const current = emit({11: '32', 12: '41'}, {productIndex: 102, candidates: [102]});
            const rejectOriginal = async () => {
                const error = new Error('The request was aborted');
                error.name = 'AbortError';
                rejected.reject(error);
                await original;
            };

            assert.equal(requests[0].options.signal.aborted, true);
            if (!rejectAfterCurrent) {
                await rejectOriginal();
                assertEmpty(shelf);
                assert.equal(requests[1].options.signal.aborted, false);
            }
            succeed(requests[1], '<section>Current selection</section>');
            await current;
            if (rejectAfterCurrent) {
                await rejectOriginal();
            }
            assert.equal(shelf.hidden, false);
            assert.equal(shelf.innerHTML, '<section>Current selection</section>');
            await emit({11: '32', 12: '41'}, {productIndex: 102, candidates: [102]});
            assert.equal(requests.length, 2);
        });
    }
}

test('every invalid selection aborts a pending body and allows the same child to recover', async () => {
    const invalidSelections = [
        [{}, {}],
        [{11: '31'}, {}],
        [{11: '31', 12: ''}, {}],
        [{11: '31', 12: '41'}, {candidates: []}],
        [{11: '31', 12: '41'}, {candidates: [101, 102]}],
        [{11: '31', 12: '41'}, {candidates: [102]}],
        [{11: '31', 12: '41'}, {productIndex: null}],
        [{11: '31', 12: '41'}, {productIndex: 100, candidates: [100]}]
    ];

    for (const [selection, details] of invalidSelections) {
        const {emit, requests, shelf} = fixture();
        const original = emit({11: '31', 12: '41'});
        const body = await delayJson(requests[0]);

        await emit(selection, details);
        assertEmpty(shelf);
        assert.equal(requests[0].options.signal.aborted, true);
        const recovered = emit({11: '31', 12: '41'});
        assert.equal(requests.length, 2);
        succeed(requests[1], '<section>Recovered selection</section>');
        await recovered;
        body.resolve({html: '<section>Invalidated selection</section>'});
        await original;
        assert.equal(shelf.hidden, false);
        assert.equal(shelf.innerHTML, '<section>Recovered selection</section>');
    }
});

test('events for a different parent cannot invalidate a request or its visible result', async () => {
    const {emit, requests, shelf} = fixture();
    const pending = emit({11: '31', 12: '41'});

    await emit({}, {productId: 999});
    assert.equal(requests[0].options.signal.aborted, false);
    succeed(requests[0], '<section>Matching parent</section>');
    await pending;
    await emit({11: '32', 12: '41'}, {productId: 999, productIndex: 102, candidates: [102]});
    assert.equal(requests.length, 1);
    assert.equal(shelf.hidden, false);
    assert.equal(shelf.innerHTML, '<section>Matching parent</section>');
});

test('failed responses allow switching away and back to recover the failed child', async () => {
    const failures = [
        (request) => request.reject(new TypeError('Network error')),
        (request) => {
            const error = new Error('The request was aborted');
            error.name = 'AbortError';
            request.reject(error);
        },
        (request) => request.resolve({ok: false}),
        (request) => request.resolve({ok: true, json: async () => { throw new SyntaxError('Invalid JSON'); }}),
        (request) => succeed(request, ''),
        (request) => succeed(request, null),
        (request) => request.resolve({ok: true, json: async () => null})
    ];

    for (const fail of failures) {
        const {emit, requests, shelf} = fixture();
        const failed = emit({11: '31', 12: '41'});
        fail(requests[0]);
        await failed;
        assertEmpty(shelf);

        const other = emit({11: '32', 12: '41'}, {productIndex: 102, candidates: [102]});
        succeed(requests[1], '<section>Other selection</section>');
        await other;
        assert.equal(shelf.hidden, false);
        assert.equal(shelf.innerHTML, '<section>Other selection</section>');

        const recovered = emit({11: '31', 12: '41'});
        assertEmpty(shelf);
        assert.equal(requests.length, 3);
        succeed(requests[2], '<section>Recovered child</section>');
        await recovered;
        assert.equal(shelf.hidden, false);
        assert.equal(shelf.innerHTML, '<section>Recovered child</section>');
    }
});

test('invalid endpoint settings and failed or empty responses leave the shelf hidden', async () => {
    const complete = {11: '31', 12: '41'};

    for (const variantUrl of ['', 'https://other.example/fragment', 'https://user@shop.example/fragment']) {
        const invalid = fixture({variantUrl});
        await invalid.emit(complete);
        assert.equal(invalid.requests.length, 0);
        assertEmpty(invalid.shelf);
    }

    const {emit, requests, shelf} = fixture();
    const outcomes = [
        (request) => request.reject(new TypeError('Network error')),
        (request) => request.resolve({ok: false}),
        (request) => request.resolve({ok: true, json: async () => { throw new SyntaxError('Invalid JSON'); }}),
        (request) => succeed(request, '  '),
        (request) => succeed(request, ['<section>Invalid</section>'])
    ];

    for (const [index, respond] of outcomes.entries()) {
        const pending = emit(complete);
        respond(requests[index]);
        await pending;
        assertEmpty(shelf);
        await emit({});
    }
});
