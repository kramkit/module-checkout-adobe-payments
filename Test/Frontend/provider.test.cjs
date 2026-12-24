'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../view/frontend/web/js/provider.js'), 'utf8');
const config = {
    sdkUrl: 'https://www.paypal.com/sdk/js?client-id=example',
    sdkAttributes: { 'data-namespace': 'kramkitAdobePayPal' },
    orderId: 'TEST-ORDER',
};

async function load({ eligible = true, loadError = false, configText = JSON.stringify(config) } = {}) {
    const calls = { submissions: 0, valid: true };
    const elements = {
        '[data-paypal-button]': { hidden: false },
        '[data-paypal-confirm]': { hidden: true },
        '[data-paypal-order]': { value: '' },
        '[data-paypal-status]': {
            textContent: 'Loading',
            dataset: { error: 'Error', cancel: 'Cancelled', finish: 'Complete required fields', submit: 'Confirming' },
        },
    };
    const form = {
        addEventListener(event, callback) {
            assert.equal(event, 'submit');
            calls.submit = callback;
        },
        requestSubmit() {
            calls.submissions++;
            calls.submit({ preventDefault() { assert.fail('Approved submission was blocked'); } });
        },
        reportValidity() {
            return calls.valid;
        },
    };
    const provider = {
        dataset: { config: configText },
        querySelector(selector) {
            return elements[selector];
        },
    };
    const script = {
        attributes: {},
        setAttribute(name, value) {
            this.attributes[name] = value;
        },
    };
    const document = {
        currentScript: { nonce: 'page-nonce' },
        getElementById(id) {
            return { 'kk-payment': form, 'kk-provider': provider }[id];
        },
        createElement(tag) {
            assert.equal(tag, 'script');
            return script;
        },
        head: {
            appendChild(node) {
                calls.script = node;
                if (loadError) {
                    node.onerror();
                } else {
                    node.onload();
                }
            },
        },
    };
    const window = {
        setTimeout,
        clearTimeout,
        kramkitAdobePayPal: {
            FUNDING: { PAYPAL: 'paypal' },
            Buttons(options) {
                calls.options = options;
                return {
                    isEligible: () => eligible,
                    render(container) {
                        assert.equal(container, elements['[data-paypal-button]']);
                        calls.rendered = true;
                        return Promise.resolve();
                    },
                };
            },
        },
    };
    vm.runInNewContext(source, { document, window });
    await new Promise(resolve => setImmediate(resolve));
    return {
        calls,
        order: elements['[data-paypal-order]'],
        status: elements['[data-paypal-status]'],
        button: elements['[data-paypal-button]'],
        confirmButton: elements['[data-paypal-confirm]'],
    };
}

test('loads the scoped PayPal button and posts approval exactly once', async () => {
    const { calls, order, status } = await load();
    assert.equal(calls.script.src, config.sdkUrl);
    assert.equal(calls.script.nonce, 'page-nonce');
    assert.equal(calls.script.attributes['data-csp-nonce'], 'page-nonce');
    assert.equal(calls.rendered, true);
    assert.equal(calls.options.fundingSource, 'paypal');
    assert.equal(await calls.options.createOrder(), config.orderId);
    assert.equal(status.textContent, '');

    calls.options.onApprove({ orderID: config.orderId, payerID: 'unused' });
    calls.options.onApprove({ orderID: config.orderId });
    assert.equal(calls.submissions, 1);
    assert.equal(order.value, config.orderId);
    assert.equal(status.textContent, 'Confirming');
});

test('rejects unsolicited submissions, cancellations, and mismatched approvals', async () => {
    const { calls, order, status } = await load();
    let prevented = false;
    calls.submit({ preventDefault() { prevented = true; } });
    assert.equal(prevented, true);

    calls.options.onCancel();
    assert.equal(status.textContent, 'Cancelled');
    calls.options.onApprove({ orderID: 'OTHER-ORDER' });
    assert.equal(status.textContent, 'Error');
    assert.equal(order.value, '');
    assert.equal(calls.submissions, 0);
});

test('shows localized error state when the SDK, button, or configuration is unavailable', async () => {
    for (const setup of [{ loadError: true }, { eligible: false }, { configText: '' }]) {
        const { calls, status } = await load(setup);
        assert.equal(status.textContent, 'Error');
        assert.equal(calls.submissions, 0);
        assert.equal(calls.rendered, undefined);
    }
});

test('requires a valid form before PayPal and lets the shopper finish if the form changes', async () => {
    const { calls, order, status, button, confirmButton } = await load();
    const actions = { resolve: () => 'allowed', reject: () => 'blocked' };
    assert.equal(calls.options.onClick({}, actions), 'allowed');
    calls.valid = false;
    assert.equal(calls.options.onClick({}, actions), 'blocked');

    calls.options.onApprove({ orderID: config.orderId });
    assert.equal(calls.submissions, 0);
    assert.equal(order.value, config.orderId);
    assert.equal(button.hidden, true);
    assert.equal(confirmButton.hidden, false);
    assert.equal(status.textContent, 'Complete required fields');
    calls.valid = true;
    calls.submit({ preventDefault() { assert.fail('Corrected submission was blocked'); } });
    assert.equal(status.textContent, 'Confirming');
    let duplicatePrevented = false;
    calls.submit({ preventDefault() { duplicatePrevented = true; } });
    assert.equal(duplicatePrevented, true);
});
