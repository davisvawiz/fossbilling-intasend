# IntaSend Payment Gateway for FOSSBilling

A community-focused IntaSend hosted-checkout integration for [FOSSBilling](https://fossbilling.org/).

**Developer:** [Davis Vawiz](https://davisvawiz.space)  
**Version:** 1.0.0  
**Demo:** https://demo.davisvawiz.space  
**Donations:** https://davisvawiz.space/donate  
**License:** MIT

This project is independently maintained and is not an official FOSSBilling or IntaSend product.

## Features

- IntaSend hosted checkout.
- Live and test API key configuration.
- Invoice payment support through the FOSSBilling payment adapter.
- Provider-side checkout/payment verification before crediting an invoice.
- Browser return relay that preserves the customer's same-origin FOSSBilling session during callback processing.
- Responsive, neutral payment-return page without hosting-provider branding.

## Compatibility

- FOSSBilling: developed against the 0.8.9 adapter environment.
- PHP: 8.1 or later.
- PHP cURL extension enabled.
- An active IntaSend account and API credentials.

Compatibility with later FOSSBilling releases should be verified in a staging installation before production use. This first public release has not been independently certified by FOSSBilling or IntaSend.

## Installation

This package contains two files that must be installed in different locations.

1. Back up your FOSSBilling installation and existing gateway files.
2. Copy `library/Payment/Adapter/Intasend.php` to the matching `library/Payment/Adapter/` directory in your FOSSBilling installation.
3. Copy `intasend-return.php` into the same public web directory as FOSSBilling's `ipn.php` file.
4. Ensure both files are readable by PHP and that HTTPS is enabled.
5. In the FOSSBilling admin area, add/configure the **IntaSend** payment gateway.
6. Enter your live publishable and secret keys. For testing, enter the test keys and enable **Test Mode**.
7. Save the gateway and test with a low-value invoice in a staging environment before enabling it for customers.

> The return relay is a companion file and must be placed beside `ipn.php`. Do not put it in the adapter directory.

## Gateway configuration

The gateway provides these settings:

- **Live Publishable Key** — IntaSend live publishable API key.
- **Live Secret Key** — IntaSend live secret API key.
- **Test Publishable Key** — IntaSend test publishable API key.
- **Test Secret Key** — IntaSend test secret API key.
- **Enable Test Mode** — uses the test keys when enabled.

Supported invoice currencies configured in this release: KES, USD, EUR, GBP, UGX, TZS, RWF and CDF. Actual availability is subject to IntaSend account and provider support.

## Payment verification and safety

The browser redirect is not treated as proof of payment. The adapter requests checkout details from IntaSend and checks the provider payment state before applying funds to the FOSSBilling client and paying the invoice.

The return relay validates the encoded callback URL, requires HTTPS, restricts the callback host to the current host, forwards only expected IntaSend return identifiers, and invokes FOSSBilling's callback endpoint. It does not mark invoices paid by itself.

Use HTTPS, protect API credentials, keep FOSSBilling updated, and test payment completion, failed payments, duplicate callbacks, and session behavior in staging. Review server logs if a payment does not complete.

## Demo

Visit the demonstration environment:

https://demo.davisvawiz.space

Do not enter real payment credentials or make real payments in a demo environment unless the operator explicitly confirms that it is configured for live transactions.

## Support, issues and contributions

- Developer website: https://davisvawiz.space
- Demo: https://demo.davisvawiz.space
- Donations: https://davisvawiz.space/donate

For bug reports and contributions, use the issue tracker and pull-request workflow in the public source repository where this project is hosted.

## License

Released under the MIT License. See [LICENSE](LICENSE).

Donations are optional and help support ongoing maintenance. They do not restrict anyone's right to use, modify, or redistribute the software under the MIT License.
