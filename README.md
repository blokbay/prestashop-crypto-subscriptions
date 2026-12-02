# Blokbay Crypto Subscriptions – Decentralized USDT & USDC Payments for PrestaShop

> **Decentralized crypto payment gateway** by [Blokbay](https://blokbay.com/crypto-payment-gateway): non-custodial, each payment is settled on the blockchain and goes straight to your own wallet, never to a Blokbay wallet. The 1% fee is withheld in the same transaction.

**All Blokbay crypto payment plugins and guides: https://blokbay.com/crypto-payment-gateway#plugins**

Weekly, monthly or yearly plans paid in USDT, USDC, ETH, BTC or SOL. Every payment goes from your customer straight to your wallet: Blokbay never holds the money, withholds 1% of each payment and charges no monthly fee. No documents to send: open your Blokbay account with your email, add your wallet and paste your keys.

## How renewals work
Crypto wallets cannot be charged automatically, and this module never tries to (no pull from the wallet, no new smart contract). Every renewal is an invoice:

1. A few days before the due date (3 by default) the module creates the renewal order (same product, quantity and unit price as at sign-up) and emails the customer a **Pay now** link.
2. The link never expires: every click opens a valid Blokbay payment page (the same one while it is open, a new one after it expired).
3. When the payment is confirmed (signed webhook, or the hourly check through the API) the order is paid and the subscription runs for one more period.
4. Unpaid: reminders on the days you choose (on the due date and 3 days later by default), suspension after the grace period (7 days), expiry later (14 more days); the renewal order is then cancelled. A suspended customer can pay at any time and is reactivated at once.

Month ends are kept (31 January, 28 February, 31 March). A plan can have a fixed number of payments (the first one included) or run until it is cancelled.

## Install
1. Back office > Modules > Module Manager > **Upload a module** > `blokbay-crypto-subscriptions-prestashop.zip` (folder `blokbaysubscriptions`).
2. **Connect**: click **Connect with Blokbay** (or start with just a wallet and an email) and the keys and the webhook are set up for you. If the Blokbay crypto payments module (`blokbay`) or another Blokbay module is already connected, this page shows the status of that account and its keys are shared: a shop has one Blokbay account. API keys by hand stay available under Advanced settings.
3. Webhook: Blokbay has one webhook URL per account. With the `blokbay` module keep its URL (`/module/blokbay/webhook`): renewal payments are read from it too. Without it, set the URL shown on the module page.
4. Add the subscription products (product ID, billing period, number of payments).
5. Optional: call the cron address shown on the module page every hour. Without it, renewals are checked once an hour during the visits of the shop.

## For the customer
- At checkout a cart with a subscription shows **Pay with crypto** (other payment methods are hidden for that cart on PrestaShop 1.7.7 and later).
- **My account > Crypto subscriptions**: status, next payment, **Pay now** and **Cancel**. A cancelled subscription stays active until the end of the period already paid.
- Emails in the language of the customer (16 languages included).

## For the shop
- List of subscriptions on the module page, with **Send payment link now** and **Cancel**.
- Private messages on the orders (subscription started, renewed, reminders).
- Cart currency: USD, EUR, GBP, CHF, JPY, CAD, AUD, SGD, HKD or AED; the customer pays in crypto at the current exchange rate.

You remain the seller: you are responsible for your shop, your products and your obligations towards your customers, including taxes and invoices.

License: MIT (see LICENSE).

## Test mode

In the Blokbay dashboard ([Payments on your site](https://blokbay.com/dashboard/gateway)) turn on Test mode. It is off by default and turns off on its own after 24 hours. While it is on, the payments your site creates are test payments: the payment page says TEST, shows no address or QR code and has a "Simulate payment" button, which sends your site the usual payment.paid webhook with "test": true. No money moves and no fee is charged.

Warning: while test mode is on, real orders on your site can also be marked as paid without any payment. Turn it off before you go back to real sales.

A real payment of 1 USD with USDC on Polygon or Base also stays available, for a few cents of network fee.
