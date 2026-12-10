# SilverShop Stock Alerts

Back-in-stock ("email me when it's back") notifications for [SilverShop](https://github.com/silvershop/silvershop-core),
for **Silverstripe CMS 6**.

A customer subscribes to an out-of-stock product or variation with just an email address, and confirms it with the link
in an email. The moment the item is back in stock, one email goes out and the alert flips to *Notified*. One sign-up is
one email: whoever wants another one signs up again.

Back-in-stock is v1. Price-drop alerts are planned for v2 (the model already carries the `PriceDrop` type and a
`SubscribedPrice` baseline).

## How it works

- **Subscribe** — the storefront buy box / sticky bar shows a *"Notify me when it's back"* button on a sold-out
  product; it discloses an inline email form that POSTs to `stock-alert/subscribe`. The customer gets a confirm email.
  Members only get it the first time, see [Members](#members).
- **Trigger** — a `ProductWarehouseStockExtension::onAfterWrite()` watches every `silvershop/stock` stock-row write and,
  on a genuine out-of-stock → available flip, enqueues an instant `NotifyBackInStockJob`. A recurring
  `ScanStockAlertsJob` is the safety-net for anything a direct write/import misses, and `SendStockAlertsTask` is the
  CLI runner over the same service.
- **Send** — the dispatch gathers the *Verified* waiters for the buyable (variation-level **and** product-level), claims
  them one by one, so two runs at the same time never send the same one, and emails. An alert becomes *Notified* when
  the mail server has taken the email. If that fails, it is written to the log and tried again: five times in about ten
  hours. After that the alert is *Failed*. One that fails doesn't stop the others.

## Requirements

- PHP ^8.3
- silverstripe/framework ^6.0
- silvershop/core ^6.2
- symbiote/silverstripe-queuedjobs ^6.0

Back-in-stock alerts need **silvershop/stock** (suggested): the trigger watches its stock rows, so the feature stays
dormant — no notify UI, no trigger — until it is installed. The storefront UI ships with **silvershop-suite/storefront**.

## Installation

```bash
composer require silvershop-suite/stock-alerts
```

Then run `dev/build?flush=all`.

## Configuration

Set on `SilverShop\StockAlerts\Service\StockAlertService` (see `_config/stock-alerts.yml`):

| Setting | Default | Purpose |
|---|---|---|
| `back_in_stock_enabled` | `true` | Master on/off for back-in-stock alerts. |
| `double_opt_in` | `true` | Guests must confirm via email before the alert is armed. |
| `member_auto_confirm` | `true` | Logged-in members don't confirm an address again that they have confirmed before. |
| `auto_rearm` | `false` | Email the same customer again at every next restock. The texts promise one email: change them too. |
| `verify_ttl_days` | `7` | Unconfirmed alerts older than this are expired by the scan. |
| `renotify_window_mins` | `60` | Suppress a second send to the same alert within this window. |
| `max_per_run` | `100` | Cap on emails sent per dispatch run (throttle a hot restock). The scan sends the rest. |
| `max_send_attempts` | `5` | How often sending one email is tried. |
| `send_retry_mins` | `15` | Wait after the first failed try. Each next wait is three times as long. |
| `from_email` | `''` | Sender address (falls back to store-profile / SiteConfig / admin email). |

`scan_interval_mins` (`30`) on `SilverShop\StockAlerts\Job\ScanStockAlertsJob` is the time between two scans.

## Members

Nobody checks the address in a shop account, so it proves nothing. A member confirms an address once, by opening the
link in the email while logged in. After that, sign-ups with that address are on the list straight away. Any other
address gets a confirm email first. "My alerts" in the account has what the member asked for or confirmed while logged
in, not everything with the same address.

A site that does check the addresses of its members can say so with an extension on `StockAlertService`:

```php
public function updateIsConfirmedAddress(bool &$isConfirmed, Member $member, string $email): void
```

## Routes

| Route | Purpose |
|---|---|
| `stock-alert/subscribe` | POST — subscribe to a back-in-stock alert (CSRF-protected). |
| `stock-alert/confirm/$Token` | One-click double-opt-in confirm. Later on it says how things are: sent, expired, stopped. |
| `stock-alert/resubscribe/$Token` | POST — the "Sign up again" button on that page. |
| `stock-alert/unsubscribe/$Key` | One-click unsubscribe. |

## Sending

The emails go through the queue of `symbiote/silverstripe-queuedjobs`, so a live site needs its cron job, as the user of
the web server:

```
* * * * * cd /path/to/site && vendor/bin/sake tasks:ProcessJobQueueTask
```

That is all: the recurring scan starts by itself on a database build, and again when somebody gets on the list. Both are
in **Jobs** in the CMS. Set `SS_BASE_URL` in `.env` (for the links in the emails) and `SS_ERROR_LOG` (for what goes
wrong).

On a site without that cron job, let this one send everything:

```
*/15 * * * * cd /path/to/site && vendor/bin/sake tasks:SendStockAlertsTask --run
```

The task by hand:

```bash
# list what is waiting (dry run)
vendor/bin/sake tasks:SendStockAlertsTask
# re-check availability and send
vendor/bin/sake tasks:SendStockAlertsTask --run
# arm the recurring scan job
vendor/bin/sake tasks:SendStockAlertsTask --schedule
# emails that never arrived: list the alerts that were marked as sent, or given up, since a date
vendor/bin/sake tasks:SendStockAlertsTask --resend-since=2026-12-01
# put those back on the list, and send what is in stock
vendor/bin/sake tasks:SendStockAlertsTask --resend-since=2026-12-01 --run
```

One alert can be put back in the CMS: set its status to *Verified*.

## License

BSD-3-Clause.

## Credits

Built and maintained by **Remy Vaartjes** (<remy@xd.nl>) — part of the **SilverShop-Suite**.
