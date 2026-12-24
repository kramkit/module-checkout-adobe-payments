(() => {
    'use strict';

    const form = document.getElementById('kk-payment');
    const provider = document.getElementById('kk-provider');
    const button = provider?.querySelector('[data-paypal-button]');
    const status = provider?.querySelector('[data-paypal-status]');
    const order = provider?.querySelector('[data-paypal-order]');
    const confirmButton = provider?.querySelector('[data-paypal-confirm]');
    const nonce = document.currentScript?.nonce;
    if (!form || !button || !status || !order || !confirmButton) {
        return;
    }

    let approved = false;
    let submitted = false;
    form.addEventListener('submit', event => {
        if (!approved || submitted) {
            event.preventDefault();
            return;
        }
        submitted = true;
        status.textContent = status.dataset.submit;
    });

    const error = () => {
        if (!approved) {
            status.textContent = status.dataset.error;
        }
    };

    async function render(config) {
        const paypal = await new Promise((resolve, reject) => {
            const script = document.createElement('script');
            const timeout = window.setTimeout(() => {
                script.remove();
                reject(new Error('PayPal SDK timed out.'));
            }, 20000);
            script.async = true;
            script.src = config.sdkUrl;
            for (const [name, value] of Object.entries(config.sdkAttributes)) {
                script.setAttribute(name, value);
            }
            if (nonce) {
                script.nonce = nonce;
                script.setAttribute('data-csp-nonce', nonce);
            }
            script.onload = () => {
                window.clearTimeout(timeout);
                resolve(window.kramkitAdobePayPal);
            };
            script.onerror = () => {
                window.clearTimeout(timeout);
                reject(new Error('PayPal SDK failed to load.'));
            };
            document.head.appendChild(script);
        });

        const buttons = paypal.Buttons({
            fundingSource: paypal.FUNDING.PAYPAL,
            onClick: (data, actions) => form.reportValidity() ? actions.resolve() : actions.reject(),
            createOrder: async () => config.orderId,
            onApprove: data => {
                if (approved) {
                    return;
                }
                if (data?.orderID !== config.orderId) {
                    error();
                    return;
                }
                order.value = data.orderID;
                approved = true;
                if (form.reportValidity()) {
                    form.requestSubmit();
                } else {
                    button.hidden = true;
                    confirmButton.hidden = false;
                    status.textContent = status.dataset.finish;
                }
            },
            onCancel: () => {
                if (!approved) {
                    status.textContent = status.dataset.cancel;
                }
            },
            onError: error,
        });
        if (!buttons.isEligible()) {
            error();
            return;
        }
        status.textContent = '';
        await buttons.render(button);
    }

    try {
        render(JSON.parse(provider.dataset.config)).catch(error);
    } catch {
        error();
    }
})();
