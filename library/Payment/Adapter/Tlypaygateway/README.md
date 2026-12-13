# TLY Pay for FOSSBilling

Accept crypto payments for individual invoices, including renewals. Customers choose when to pay each invoice. Version 1.0.2 targets FOSSBilling 0.8.x with the 0.8.9 billing services, PHP 8.3 through 8.5, cURL, and the normal billing cron. Use a public HTTPS billing URL on port 443. For new payments, the store pricing currency, site default currency and invoice currency must match.

## Install and connect

1. Verify the SHA-256 of the Console ZIP and extract it at your FOSSBilling root. This places the module in **modules/Tlypay** and the gateway in **library/Payment/Adapter/Tlypaygateway**. For installation from separate directory packages, install the **TLY Pay** module first, followed by **TLY Pay Gateway**. Both parts must be on the same version. With the directory module, the 0.8.9 Extensions list may display "Array" as the author. The Console ZIP displays the author name in that list.
2. In **Extensions**, activate **TLY Pay**. In **System > Payment Gateways**, install **Tlypaygateway** from the local list. Give it a checkout title such as **Crypto payment**, choose the store currency, enable one-time payments and turn off subscriptions. Save and enable the gateway.
3. Open **Invoices > TLY Pay > Settings** as an administrator or staff member with **Manage TLY Pay** permission. Select Standard or Test under **Advanced**. Choose **Connect TLY Pay**, sign in and approve your store. The normal connection window lasts 15 minutes. If your browser blocks the popup, continue in the same tab.
4. Check the connection status and wallet, then open an unpaid invoice in the matching currency. Ensure FOSSBilling's scheduled tasks run regularly, normally every five minutes.

The module registers the notification address during consent. Leave the host's generic IPN address out of your TLY Pay store settings. A disabled endpoint with the original binding can be repaired automatically. After moving the billing site or replacing a missing endpoint, reconnect the same store in Settings.

Keep the FOSSBilling configuration salt with the database backup. It protects the saved credentials. Disconnecting or switching sites clears the connection and pauses synchronization. Reconnecting the original store resumes updates for its existing payments. After you connect a different store, an unanswered creation request closes with `store_changed` and the invoice can start a fresh payment. If the original store later returns a Payment ID, Orders keeps it with that store. Reconnect the original store to check the payment. If the response never arrives, check the original store for funds. Each installation has a persistent identity. Copying a connected database also copies that identity.

## Customer experience

The standard invoice theme shows the gateway title and selected coin icons in the payment selector and on the payment page. When the store is disconnected or its wallet is unavailable, the standard invoice selector hides the gateway. A temporary connection error keeps the last known wallet status. Themes with a custom selector may show only the gateway logo until checkout. If you have copied the gateway, select its saved name under **Checkout appearance** to edit and preview that copy. Each copy keeps its own icons and names switch. Select icons, optionally show names, and preview the result before saving. The initial selection follows your store. Save an empty selection to hide the icons. **Sync with TLY Pay store** refreshes the accepted coins and preserves the names switch. Displaying an icon does not enable it in the wallet.

**Embedded payment window** opens on the invoice payment page. Closing it unpaid lets the customer reopen the same payment. If the window cannot load or open, checkout uses the hosted page for that payment. **Hosted payment page** goes there directly. Both provide a return to the invoice. A browser return alone never settles an invoice.

## Invoices and payment history

**Orders** lists local attempts with the invoice number, status, amount, checkout mode and Payment ID. Open an invoice number to see current status, review notes and notification history. **Reconcile** checks the authoritative payment immediately, subject to any retry delay.

- An open or partially paid payment leaves the invoice unpaid. The billed service becomes eligible for activation or renewal only when the full invoice is settled.
- A verified paid or overpaid notification settles the original invoice total once. If the payment cannot be confirmed immediately, the scheduler retries. An overpayment leaves a review note. Only the deposit portion of an Add Funds invoice becomes client balance.
- Expiry or cancellation without funds closes that attempt. A still-payable invoice can start another. Cancelling or deleting the invoice requests cancellation of an open payment. Funds on a changed or closed invoice go to review. For seven days after a payment closes, the scheduler checks for missed late funds or overpayments at intervals that grow from one hour to at most one day.
- A change in store pricing stops new mismatched payments. Previously created payments keep their original currency and amount. Reconcile and cron check those frozen facts before applying money.
- Payments, notification digests and outcomes stay in local history. The scheduler recovers unfinished creation and missed notifications in batches of 25. It honors temporary service delays. The process that settles an invoice sends the payment-received event and then runs its activation or renewal tasks. After an interruption, the plugin can send a pending event. FOSSBilling recovers unfinished tasks through its own activation job once the invoice has been paid for ten minutes. Orders flags an interrupted event delivery for staff to check.

## Known limitation with manual settlement

Use **Orders > Reconcile** to check a TLY Pay payment. Avoid **Mark as paid** on the same invoice while payment or reconciliation is in progress, especially for Add Funds invoices. FOSSBilling 0.8.9 can finish a manual payment using an unpaid invoice it loaded before TLY Pay settled it. In that order, it can add the deposit to the client's balance a second time. If both actions overlapped, compare the invoice's native transactions and positive balance entries before the credit is spent. TLY Pay sends a payment to review when it finds the invoice already closed or an existing posting.

FOSSBilling's scheduled tasks can pay an unpaid invoice from client credit while its TLY Pay payment is in progress or already paid, for example just after an Add Funds invoice settles. TLY Pay flags the crypto payment for review with "Funds received on a changed or closed invoice" and does not apply it again. If the client paid twice, refund or credit the difference.

## Upgrade, rollback and removal

Back up the database and configuration. Replace both directories with the matching release, keeping the installed module and gateway records. After replacing the directories for an upgrade or rollback, go to **System > Settings > Cache Control** and select **Invalidate cache**. Then open **Invoices > TLY Pay** once: the module applies its upgrade steps and the Extensions list shows the new version (otherwise this happens at the next scheduled task run). Do not deactivate the module to upgrade it. If your host runs PHP OPcache with timestamp checks disabled, ask your hosting provider to reload PHP. Reapplying the installer preserves the connection, installation identity, saved appearance and history. To roll back, restore both directories from the previous compatible release. If a later release changes the database incompatibly, follow that release's rollback instructions and restore its matching backup. Before removal, reconcile outstanding payments, disconnect the store, disable the gateway and deactivate the module. Removing the files stops automatic updates.

## Offline verification and builds

Set `FOSSBILLING_SOURCE_DIR` to an unpacked 0.8.9 release including vendor. The tests also discover the reference release in an ancestor's `.tmp/fossbilling/release` directory. The development lock is for PHPUnit only. Tests use the actual host invoice, invoice-item and gateway services, SQLite in memory and a simulated merchant API. No test credentials or external services are needed.

```sh
COMPOSER_DISABLE_NETWORK=1 composer install --no-plugins --no-scripts
composer test
```

To reproduce the three archives, run the packager with the public Standard release inputs. Test origins are taken from the repository's fixed release configuration.

```sh
export TLY_PAY_API_ORIGIN=https://api.tlypay.com
export TLY_PAY_CONSOLE_ORIGIN=https://app.tlypay.com
export TLY_PAY_WIDGET_ORIGIN=https://pay.tlypay.com
export TLY_PAY_CONNECTION_TTL_SECS=900
export TLY_PAY_PAYMENT_RECOVERY_DELAY_SECS=120
export TLY_PAY_WIDGET_ACTION_TIMEOUT_SECS=15
python3 tools/package.py
(cd ../../dist/fossbilling/1.0.2 && sha256sum -c *.zip.sha256)
```

The Console ZIP has both installation paths. The two directory ZIPs each have their own manifest at the root, in the form the FOSSBilling Extension Directory accepts, and the TLY Pay icon as icon.svg. All archives include compiled browser assets and run on the host's dependencies. Each has a checksum and source revision marker. A working-tree build is marked dirty.
