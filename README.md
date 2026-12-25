# KramKit Checkout integration for Adobe Payment Services

Optional Adobe Payment Services PayPal Smart Button support for KramKit Checkout 0.6.2 or a later 0.6 release. The add-on uses the installed Adobe module and displays a PayPal button on a separate approval page after the shopper reviews the order.

## Install with Composer

This release candidate is for staging and provider sandbox testing. From your staging Magento project root, install the exact candidate with Composer.

```sh
composer require 'kramkit/module-checkout-adobe-payments:0.1.0-rc.1'
```

## Requirements

- KramKit Checkout 0.6.2 or a later 0.6 release and Adobe Payment Services PayPal 2.17.1 on an HTTPS storefront with synchronous order placement.
- A configured Commerce Services Connector and an onboarded Adobe Payment Services PayPal account in the applicable store scope.
- PayPal Smart Buttons enabled for the checkout location, with PayPal wallet funding available and App Switch disabled.
- A positive cart total in the store's base currency. The displayed total and the base total must agree.

This add-on supports the PayPal wallet at checkout. Use Magento checkout for Adobe card forms, Pay Later, Venmo, Apple Pay, Google Pay, Fastlane, App Switch and express buttons outside checkout.

## Enable

Install the package after its dependencies and enable `KramKit_CheckoutAdobePayments` through the usual Magento module deployment. Complete `setup:upgrade` and deploy static content for your storefront locales (for example, `en_US`) if your deployment uses prebuilt static assets.

In the Magento admin, enable PayPal Smart Buttons and their checkout placement at the intended scope. Select **Adobe Payment Services PayPal** for KramKit Checkout. Keep Magento checkout available as the fallback for other Adobe Payment Services methods.

## Approval and placement

Adobe Payment Services creates the PayPal order with the saved quote. The PayPal JavaScript SDK loads on the approval page, where the buyer approves the Adobe-created order. The server verifies both native order IDs and the `APPROVED` status and matches the amount, currency, store, customer and order reservation to the current quote. The native create response and persisted quote payment bind the amount. The native status lookup returns the two IDs and approval status.

Magento places the order with its existing PayPal gateway. That gateway applies the merchant's authorization or capture setting and handles invoices, refunds, and payment status updates.

On cancellation, a shopper can select PayPal again on the approval page. If the SDK cannot load, the approval cannot be verified or the quote changes, the shopper can return to checkout and start payment again.

## Sandbox verification

Configure the Commerce Services Connector and select **Sandbox** in Payment Services for the store being tested. Onboard a PayPal Business sandbox account and use a separate Personal sandbox account to approve the payment.

Complete guest and signed-in Magento checkouts through KramKit and confirm each order appears in the Payment Services order payment status report with the expected total and currency. Exercise both payment actions. With **Authorize**, create an invoice to verify capture. With **Authorize and Capture**, verify capture at order placement. Exercise cancellation and retry, and confirm a cancelled approval creates no Magento order. Verify a refund or void in Adobe Payment Services.

For pending captures, Adobe Payment Services can place the order into **Payment Review** and use the scheduled `sync_order_payment_status` job to fetch updates. Enable the native asynchronous payment status updates setting and Magento cron to test that transition. The PayPal wallet approval in this add-on uses the SDK and server-side order lookup. Exercise 3D Secure separately in standard Magento checkout with Adobe Credit Card Fields or Google Pay.

## Provider documentation

- [Adobe Payment Services checkout authorization](https://developer.adobe.com/commerce/webapi/graphql/payment-services-extension/workflows/checkout)
- [Adobe Payment Services payment order lookup](https://developer.adobe.com/commerce/webapi/graphql/payment-services-extension/queries/get-payment-order)
- [Set Up the Testing Sandbox](https://experienceleague.adobe.com/en/docs/commerce/payment-services/get-started/sandbox)
- [Order Payment Status Report](https://experienceleague.adobe.com/en/docs/commerce/payment-services/financial-reports/order-payment-status)
- [Adobe Payment Services 3D Secure](https://experienceleague.adobe.com/en/docs/commerce/payment-services/security-compliance/security#3ds)
- [PayPal JavaScript SDK v5 script configuration](https://developer.paypal.com/sdk/js/v5/configuration)

## Third-party software

KramKit develops this extension independently. Product names identify compatible services and software. The trademarks belong to their respective owners. References to these products do not imply sponsorship or endorsement. The [MIT license](LICENSE) covers KramKit code. Each external package or service retains its own terms.
