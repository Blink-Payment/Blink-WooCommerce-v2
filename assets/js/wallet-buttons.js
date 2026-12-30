/* global module */
/**
 * Starts Blink's Google Pay and Apple Pay buttons on every checkout.
 *
 * The server strips scripts and event handlers from Blink's HTML and leaves each
 * wallet's arguments in data-blink-wallet-args, as a JSON list of strings. This file
 * loads the wallet scripts and makes the calls Blink's inline handlers used to make.
 */
(function (root, factory) {
    const walletButtons = factory(root);

    root.blinkWalletButtons = walletButtons;

    if (typeof module === 'object' && module.exports) {
        module.exports = walletButtons;
    }
}(typeof window !== 'undefined' ? window : globalThis, function (root) {
    const googlePaySdk = 'https://pay.google.com/gp/p/js/pay.js';
    const applePaySdk = 'https://applepay.cdn-apple.com/jsapi/1.latest/apple-pay-sdk.js';
    const googlePaySelector = '#blinkGooglePay[data-blink-wallet-args]';
    const applePayButtonSelector = '#apple-pay-btn[data-blink-wallet-args]';
    let latestGooglePay = 0;

    const readArgs = (element) => {
        try {
            const args = JSON.parse(element.getAttribute('data-blink-wallet-args'));
            return Array.isArray(args) ? args : null;
        } catch (error) {
            return null;
        }
    };

    const waitForScript = (script) => new Promise((resolve, reject) => {
        script.addEventListener('load', () => {
            script.dataset.blinkLoaded = 'true';
            resolve(script);
        }, { once: true });
        script.addEventListener('error', (error) => {
            script.remove();
            reject(error);
        }, { once: true });
    });

    const findScript = (key) => root.document.querySelector(`script[data-blink-wallet-script="${key}"]`);

    const addScript = (src, key) => {
        const script = root.document.createElement('script');
        script.src = src;
        script.async = true;
        script.dataset.blinkWalletScript = key;
        const loaded = waitForScript(script);
        root.document.body.appendChild(script);
        return loaded;
    };

    /**
     * Load one instance of a wallet script, however often it is asked for.
     *
     * @param {string} src Script URL.
     * @param {string} key Stable script identifier.
     * @return {Promise<HTMLScriptElement>} The loaded script.
     */
    const loadWalletScriptOnce = (src, key) => {
        const script = findScript(key);
        if (!script) {
            return addScript(src, key);
        }

        return script.dataset.blinkLoaded === 'true' ? Promise.resolve(script) : waitForScript(script);
    };

    // Blink's own scripts fill in the wallet's hidden fields once, when they run, so
    // they have to run again each time the checkout replaces those fields.
    const runWalletScript = (src, key) => {
        const previous = findScript(key);
        if (previous) {
            previous.remove();
        }

        return addScript(src, key);
    };

    /**
     * Show Google Pay in a container that holds Blink's Google Pay element.
     *
     * @param {Element} container Element to look in.
     * @param {string}  hostUrl   Blink's site, without a trailing slash.
     * @return {Promise<boolean>} Whether Blink was asked to add its button.
     */
    const startGooglePay = (container, hostUrl) => {
        const element = container ? container.querySelector(googlePaySelector) : null;
        const args = element ? readArgs(element) : null;
        if (!args) {
            return Promise.resolve(false);
        }

        latestGooglePay += 1;
        const request = latestGooglePay;

        return Promise.all([
            runWalletScript(`${hostUrl}/assets/js/google-pay-api.js`, 'blink-google-pay-api'),
            loadWalletScriptOnce(googlePaySdk, 'google-pay-sdk')
        ]).then(() => {
            // The checkout may have been refreshed while the scripts were loading.
            if (request !== latestGooglePay || !element.isConnected || typeof root.onGooglePayLoaded !== 'function') {
                return false;
            }

            root.document.querySelectorAll('#gpay-button-online-api-id').forEach((button) => button.remove());
            root.onGooglePayLoaded(...args);
            return true;
        }).catch((error) => {
            console.error('Unable to load Google Pay:', error);
            return false;
        });
    };

    // One listener for the page: the button is replaced on every checkout refresh. Apple
    // only opens its sheet during the click itself, so the call must not be delayed.
    const listenForApplePay = () => {
        if (root.blinkApplePayListening) {
            return;
        }

        root.blinkApplePayListening = true;
        root.document.addEventListener('click', (event) => {
            const target = event.target;
            const button = target && typeof target.closest === 'function' ? target.closest(applePayButtonSelector) : null;
            const args = button ? readArgs(button) : null;
            if (args && typeof root.onApplePayButtonClicked === 'function') {
                root.onApplePayButtonClicked(...args);
            }
        }, true);
    };

    // Blink's script reads this flag. Without it, a failed SDK that is already gone from
    // the page looks like one still loading, and the button that can't work stays. A new
    // try clears it, or Blink's script would remove the button while the SDK is loading.
    const loadApplePaySdk = () => {
        if (!findScript('apple-pay-sdk')) {
            delete root.blinkApplePaySdkLoaded;
        }

        return loadWalletScriptOnce(applePaySdk, 'apple-pay-sdk').then((script) => {
            root.blinkApplePaySdkLoaded = true;
            return script;
        }, (error) => {
            root.blinkApplePaySdkLoaded = false;
            throw error;
        });
    };

    /**
     * Load Apple Pay for a container that holds Blink's Apple Pay element.
     *
     * @param {Element} container           Element to look in.
     * @param {string}  hostUrl             Blink's site, without a trailing slash.
     * @param {boolean} runBlinkScriptAgain Whether to run Blink's script even if it already ran.
     * @return {Promise<boolean>} Whether the scripts loaded.
     */
    const startApplePay = (container, hostUrl, runBlinkScriptAgain = true) => {
        if (!container || !container.querySelector(applePayButtonSelector)) {
            return Promise.resolve(false);
        }

        listenForApplePay();
        const loadBlinkScript = runBlinkScriptAgain ? runWalletScript : loadWalletScriptOnce;

        return Promise.all([
            loadApplePaySdk(),
            loadBlinkScript(`${hostUrl}/assets/js/apple-pay-api.js`, 'blink-apple-pay-api')
        ]).then(() => true).catch((error) => {
            console.error('Unable to load Apple Pay:', error);
            return false;
        });
    };

    return { loadWalletScriptOnce, startApplePay, startGooglePay };
}));
