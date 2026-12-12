# FastSpring Gateway for WooCommerce

A WooCommerce payment gateway for Kernfield Type Foundry, which sells font licences
(desktop and web licences, delivered as downloadable ZIPs) with FastSpring as merchant of
record. FastSpring takes the payment in its popup checkout, on top of the WooCommerce
checkout page, and calculates and collects the tax. WooCommerce keeps the catalogue and
the orders and delivers the downloads.

## Walkthrough

![Walkthrough of the FastSpring gateway: the settings and their storefront check, a licence product, the Checkout block with the FastSpring payment option, orders completed by webhook, the FastSpring order box, a refund from a FastSpring return, a payment recovered with Check with FastSpring, and the customer's downloads and tax](docs/fastspring-gateway-walkthrough.gif)

The recording runs in the WordPress Playground store described below. It shows the gateway
settings and the refusal of a malformed storefront, a licence product and the Checkout block
with the coupon applied, then the orders FastSpring completed: the FastSpring box with the
webhook events, a FastSpring return recorded as a WooCommerce refund, and a payment recorded
through Check with FastSpring when no webhook arrived. It ends on the customer's side, where
the refunded licence no longer downloads and the order shows the tax FastSpring collected.
The popup itself needs a real FastSpring storefront and is not shown. Every person, order and
address in it is fictional test data.

## Payment flow

1. The shopper places the order on the classic checkout or the Checkout block. WooCommerce
   creates it as pending.
2. The plugin creates a FastSpring session through the Sessions API
   (`POST /v2/checkouts/{store}/{checkout}/sessions`). Each order line becomes a session
   line with its quantity, its price after coupons in the store currency and its name. The
   order id and key go in as order tags and line attributes, along with the customer's
   email and country.
3. The session id goes back to the page. The page loads FastSpring's Store Builder Library
   and opens the popup on the same page.
4. When the popup closes, the page polls `POST /wp-json/wc-fastspring/v1/orders/{id}/status`
   until the order is paid, then moves to the order-received page. If the popup reported a
   FastSpring order id and no webhook has arrived yet, that endpoint asks the FastSpring
   API about the order, at most once every 15 seconds.
5. FastSpring posts `order.completed` to the webhook. The plugin finds the order by its
   tags and checks the currency and amount. It stores the FastSpring order id, reference,
   total and tax, then calls `payment_complete()`, which grants the downloads and sends
   the emails. If the payment does not match the order, the order goes on hold with a note.
6. A refund issued in FastSpring posts `return.created`, which becomes a WooCommerce refund.

A shopper who arrives without the checkout scripts, or through a "pay for this order"
link, lands on the order-pay page, which opens the same popup.

## Requirements

WordPress 6.5+, WooCommerce 8.6+ and PHP 8.1+. The plugin supports HPOS and the Cart and
Checkout blocks. On the FastSpring side you need a popup checkout, API credentials and a
carrier product (see below). Carts that need shipping are not offered the gateway:
FastSpring sells digital goods.

## Setup

1. Copy the plugin to `wp-content/plugins/woocommerce-fastspring-gateway` and run
   `composer install --no-dev --optimize-autoloader` in it. The plugin has no runtime
   dependencies. This step only builds the class autoloader, and without `vendor/` the
   plugin uses its own.
2. Activate it and open WooCommerce > Settings > Payments > FastSpring (popup checkout).

| Setting | |
|---|---|
| Enable | Offers FastSpring at checkout. It stays off while a required setting is missing. |
| Title, Description | What shoppers see at checkout. |
| Test mode | Uses the test popup checkout (the `.test` storefront and session path), where FastSpring test cards are accepted. In live mode, test orders reported by webhook are ignored. |
| Popup storefront | From Checkouts > Popup Checkouts, such as `kernfield.onfastspring.com/popup-kernfield`. A pasted storefront URL is accepted and normalised. |
| API username, API password | From Developer Tools > APIs > API Credentials. Used to create sessions and to look up missed payments. |
| Webhook HMAC secret | The secret set on the FastSpring webhook endpoint. |
| Carrier product path | The FastSpring product that carries each order line (next section). |
| Debug log | Writes API calls and webhook events to WooCommerce > Status > Logs, source `fastspring-gateway`. Problems are logged either way. |

Saving checks the settings as a whole. A missing or malformed value keeps the gateway off
and says which one. The settings page also warns when the store currency cannot be
priced in FastSpring or when WooCommerce taxes are on.

### In FastSpring

- **Carrier product.** Create one product, such as `woocommerce-order-line`, with the tax
  category that fits font licences and no fulfilment, since WooCommerce delivers the
  files. Every session line uses this product with the WooCommerce price and name, so the
  catalogue lives only in WooCommerce.
- **Webhook.** In Developer Tools > Webhooks, add a webhook that gets live orders, test
  orders or both, to match test mode. Give it the URL endpoint
  `https://your-store/wp-json/wc-fastspring/v1/webhook` (the settings page shows the exact
  URL). Set an HMAC SHA256 secret, copy it into the gateway settings, and select the
  `order.completed` and `return.created` events.
- **Currencies.** FastSpring can show the popup in the buyer's local currency. To charge
  only the store currency, restrict the popup checkout's currencies under Languages and
  Currencies (see below for what happens otherwise).

## Prices, coupons, tax and currency

- **Prices.** Each line is sent at its WooCommerce line total after discounts, divided by
  the quantity. When that does not divide exactly (three seats for 100.00 after a fixed
  coupon), the line is sent as one unit named "Name × 3", so the charge is exact. Fees
  become lines too. If the order cannot be itemised (a negative fee cannot be a price),
  or FastSpring refuses or reprices the itemised session, the order is sent again as a
  single line named after the order. The amount is right either way.
- **Coupons.** WooCommerce applies them. FastSpring only sees the discounted prices, and
  the webhook check compares the payment with the discounted order total.
- **Tax.** FastSpring calculates and collects tax as merchant of record, so switch
  WooCommerce taxes off. The checkout tells the shopper that tax is calculated in the
  secure FastSpring checkout. After payment the order stores FastSpring's tax and total
  and shows them in the order totals, the customer's account and the order emails.
- **Currency.** Sessions are priced in the store currency, which must be one FastSpring
  prices in (36 currencies; others are refused at checkout). If FastSpring converts the
  session into the buyer's currency, the plugin keeps FastSpring's quote with the order
  and checks the payment against that.
- **Amount check.** A payment is accepted when FastSpring's total less tax matches the
  order total within one cent. A total that matches with tax included is also accepted,
  which covers tax-inclusive pricing. Any other amount, or a currency nothing was quoted
  in, puts the order on hold with a note giving the expected and charged amounts.

## Webhooks

- The `X-FS-Signature` header (base64 HMAC SHA256 of the raw body) is checked in constant
  time before anything else is read. A missing or wrong signature gets 401.
- Each delivery can carry several events, and they are handled oldest first. Every event id
  is claimed atomically and recorded, so a redelivered event is a no-op. A manual resend
  from the FastSpring app has a new event id but the same order id, so it records nothing
  new either. A second FastSpring payment for an order that is already paid is noted for
  refund instead of being recorded.
- The endpoint answers 200 when every event is processed. When only some are, it answers
  202 with the processed ids as plain text. When none could be processed, it answers 500,
  so FastSpring retries only what failed. Events for other systems, unknown orders and
  test events in live mode are acknowledged and logged, so they are not retried for days.
- A return that arrives before its payment is kept on the order and applied as soon as the
  payment is recorded.
- A short order lock stops a webhook, the status endpoint and a store manager's check from
  recording the same payment at the same time.

## Refunds

Refunds are issued in FastSpring, by hand, through the API or by chargeback automation.
`return.created` records them in WooCommerce without calling back to FastSpring.

- The refunded amount is FastSpring's refund as a share of what FastSpring charged,
  applied to the order total. FastSpring's amounts include tax and the WooCommerce total
  does not. A return of everything left refunds the rest of the order, and running totals
  keep a series of partial refunds from drifting by a cent.
- Lines that FastSpring marks `Full Refund` are listed on the WooCommerce refund and lose
  their download access. WooCommerce looks the access up under the parent product, which
  misses licence variations, so the plugin removes theirs itself. Lines that are only
  partly refunded keep their downloads.
- Each return id is stored on the refund and on the order, so a redelivered return never
  refunds twice.

## Admin and WP-CLI

- The FastSpring box on the order screen shows the FastSpring reference, order id, tax,
  total charged, invoice link, session and the webhook events received for the order.
- **Check with FastSpring**, a button in that box and an entry in the order actions, reads
  the order through the API and records the payment if the webhook was missed.
  `GET /orders/{id}` does not document order tags. A FastSpring order id typed by the
  store manager is therefore trusted, while an id reported by the shopper's browser must
  come back with the order's tags.
- `wp fsg replay <file> [--order=<id>]` signs a webhook body with the configured secret and
  posts it to the site's webhook endpoint. `{{order_id}}`, `{{order_key}}` and
  `{{item_N}}` in the file are filled from the order. `--fresh-ids` gives events new ids,
  like a manual resend; `--endpoint=<url>` posts somewhere else; `--in-process` dispatches
  without HTTP; `--print` only prints the signed request.

## Local check in WordPress Playground

`./playground/start.sh` starts WordPress Playground at http://127.0.0.1:9420 with
WooCommerce and the plugin from the last commit, seeded as the Kernfield store. Once it
prints "Ready!", `php playground/check.php` runs the checkout, webhook, refund and admin
checks against it over HTTP. There is no FastSpring account behind it: the webhooks are
signed locally, and a local stand-in answers the API calls. See
[docs/LOCAL-DEVELOPMENT.md](docs/LOCAL-DEVELOPMENT.md).

## Tests

```
composer install
composer test       # PHPUnit with Brain Monkey
composer analyse    # PHPStan level 9 with the WordPress and WooCommerce stubs
```

The webhook fixtures in `tests/fixtures/` follow the `order.completed` and
`return.created` payloads in FastSpring's documentation. The people and records in the
fixtures and in the Playground store are fictional test data.

## License

Proprietary. All rights reserved. See LICENSE.
