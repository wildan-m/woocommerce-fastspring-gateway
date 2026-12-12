# Local development

## Tests and static analysis

```
composer install
composer test       # PHPUnit 11 with Brain Monkey; WordPress and WooCommerce are mocked
composer analyse    # PHPStan level 9
```

The plugin runs on PHP 8.1+. PHPUnit 11 needs PHP 8.2+ on the machine that runs the tests.

## WordPress Playground

`playground/start.sh` starts a throwaway WordPress site with WooCommerce and the plugin, and
`playground/check.php` drives it over HTTP. Both need Node.js 24.18+, Composer, git, PHP with
the curl extension and an internet connection (WordPress and WooCommerce are downloaded on
start).

1. Commit your changes. The site mounts a copy of the last commit (`git archive HEAD`) with
   `composer install --no-dev`, so dev tools never load inside WordPress.
2. Start the site and wait for "Ready!" (the first start takes a few minutes):

   ```
   ./playground/start.sh
   ```

   `PORT` changes the port (default 9420), `PHP_VERSION` the PHP version (default 8.3), and
   `HPOS=no` keeps orders in posts storage instead of HPOS.
   The script prints the password and webhook secret it seeded. Set `FSG_ADMIN_PASSWORD` and
   `FSG_WEBHOOK_SECRET` to choose them.
3. In another terminal, run the checks:

   ```
   php playground/check.php
   ```

4. Stop the server with Ctrl+C. If it was started in the background, find it with
   `lsof -nP -iTCP:9420 -sTCP:LISTEN` and stop that process. The site lives in memory, so
   the next start seeds a fresh one.

Scratch files go to `.playground/`, which git ignores: the plugin copy, the seed folder
mounted at `/seed`, `state.json` with the seeded ids, the PHP `debug.log`, and `api-log/`
with every API request the gateway made.

### The seeded store

- Store settings: USD, WooCommerce taxes off, the gateway enabled in test mode with the
  storefront `kernfield.onfastspring.com/popup-kernfield`, carrier product `font-licence`,
  local API credentials and the webhook secret.
- Orlen Sans and Tessary Serif, each with a desktop and a web licence (virtual,
  downloadable variations with a ZIP each), and the coupon `kernfield10` (10% off).
- The Checkout block on the checkout page, and the classic shortcode checkout at
  `/classic-checkout/`.
- Logins `admin` (Test Manager) and `customer1` (Test Customer 1), with the printed password.
- Two pending FastSpring orders for Test Customer 1. One is left for the webhook checks.
  The blueprint pays the other with `wp fsg replay ... --in-process`, which exercises the
  WP-CLI command (the server is not listening yet while the blueprint runs).

All people, addresses and orders in the store are fictional test data.

### What the check covers

- The gateway is listed, its settings page saves, a malformed storefront is refused and
  switches the gateway off, and a pasted storefront URL is normalised.
- Webhook deliveries with a wrong or missing signature, or a tampered body, are refused with
  401.
- A signed `order.completed` pays the order, grants both downloads (the ZIP downloads), and
  records FastSpring's total and tax, which the customer sees on the order.
- The same delivery again, and a resend under a new event id, change nothing.
- A signed `return.created` creates one refund of the right amount and revokes the refunded
  licence's download. Sending it again creates no second refund.
- The order screen shows the FastSpring box with the reference and the webhook events.
- A Store API (block) checkout with the coupon creates the session with discounted line
  prices, order tags, buyer email and country, and hands the session to the page. The
  order-pay fallback page opens the same popup. The status endpoint confirms the payment
  through the API before any webhook arrives, and the late webhook is then a no-op.
- A classic checkout returns the session the same way, and "Check with FastSpring" on the
  order screen records the payment from the API.
- The PHP debug log has no errors, warnings or notices from the plugin.

### No FastSpring account

The site never talks to FastSpring. `playground/fastspring-api-stand-in.php` is installed
as a must-use plugin and answers `api.fastspring.com` requests in the documented shapes:
sessions are priced from the request plus an 8% stand-in tax, and `GET /orders/{id}`
returns what the check script wrote to `.playground/seed/api-orders/` once the buyer has
"paid". The popup itself cannot open without a real storefront.

To send a webhook by hand, sign the raw body with the secret printed by `start.sh`:

```
body=$(cat my-event.json)
sig=$(printf '%s' "$body" | openssl dgst -sha256 -hmac "$FSG_WEBHOOK_SECRET" -binary | base64)
curl -i http://127.0.0.1:9420/wp-json/wc-fastspring/v1/webhook \
  -H 'Content-Type: application/json' -H "X-FS-Signature: $sig" --data-binary "$body"
```

On a site with WP-CLI, `wp fsg replay tests/fixtures/order-completed.json --order=<id>`
fills the fixture's placeholders from the order, signs it and posts it.

To receive real FastSpring webhooks on a development machine, expose it through an HTTPS
tunnel: FastSpring posts to port 443, or to 3443, 8282, 9191, 9000 or 9999.
