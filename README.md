# Bachs Donations for WordPress

Take donations on your WordPress site through [Bachs](https://bachs.io). Donors can give once in **US dollars or Nigerian naira**, or every month in **US dollars**. They pay on Bachs' secure page, so card details never touch your website. WooCommerce is not needed.

Made for NGOs, charities, churches, schools, and community groups.

> **Version 0.7.0. If you use 0.4.0, please update.** That version could not mark gifts as paid. After the update, the plugin checks your unfinished gifts with Bachs again and recovers the real ones.
>
> Monthly giving has been tested with simulated Bachs answers, not yet with a real Bachs account. Try it in Sandbox before you offer it to donors.

<p>
<img src="docs/images/donor-form.jpg" width="340" alt="Donation form with a choice of giving once or monthly, currency, amount, name, and email">
<img src="docs/images/stop-gift.jpg" width="300" alt="Private page where a donor sees a monthly gift and can stop it">
</p>

## Contents

- [What it does](#what-it-does)
- [What you need](#what-you-need)
- [Quick start](#quick-start)
- [1. Install](#1-install)
- [2. Connect Bachs](#2-connect-bachs)
- [3. Create a donation form](#3-create-a-donation-form)
- [4. Put the form on your site](#4-put-the-form-on-your-site)
- [5. Test, then go live](#5-test-then-go-live)
- [Monthly giving](#monthly-giving)
- [Receipts](#receipts)
- [Everyday use](#everyday-use)
- [Emails](#emails)
- [How it works](#how-it-works)
- [Troubleshooting](#troubleshooting)
- [Questions and answers](#questions-and-answers)
- [Limits](#limits)
- [Security and privacy](#security-and-privacy)
- [Update or remove the plugin](#update-or-remove-the-plugin)
- [For developers](#for-developers)

## What it does

**For donors**

- Choose a suggested amount or type their own, in dollars or naira.
- Pay on Bachs: dollar card, naira card, or naira bank transfer.
- Give once, or every month by dollar card.
- See or stop a monthly gift from a private link, without an account.
- Download a PDF receipt for each gift, and a summary of each year.

**For your team**

- Build as many donation forms as you like, with a live preview. Each one gets its own page.
- Set a goal, a photo, your brand color, and up to 10 questions of your own.
- See every gift, monthly donor, refund, and dispute in WordPress.
- See reports by date, currency, and form, and export them to a spreadsheet (CSV).
- Send thank-you emails, and get alerts about new gifts.

**Behind the scenes**

- A gift is marked paid only after Bachs confirms it.
- If a message from Bachs gets lost, the plugin asks Bachs itself.
- Test gifts and real gifts never mix.

## What you need

| | |
| --- | --- |
| WordPress | 6.0 or newer |
| PHP | 7.4 or newer |
| Bachs | An account with API access, and the payment methods you want switched on |
| Website | A public address that starts with `https://` |

The plugin will not take payments on a site that runs only on your own computer, because Bachs has to be able to reach it. Use a staging site or a secure tunnel for that.

## Quick start

1. Install and activate the plugin.
2. Open **Fundraising → Payment Setup**. Paste your Bachs **Sandbox** API key and save.
3. Choose **Test connection**, then **Connect automatically**.
4. Open **Fundraising → Donation Forms** and choose **Create a donation form**. Fill it in and publish.
5. Open the form's page and make a test gift. It should turn to **Paid** under **Fundraising → Donations**.
6. Switch to **Live**, add your Live key, and connect again.

The rest of this guide explains each step.

## 1. Install

**From a ZIP file**

1. Open the [Releases page](https://github.com/iamnelsonizah/bachs-donations/releases) and download `bachs-donations.zip`.
2. In WordPress, open **Plugins → Add New Plugin → Upload Plugin**.
3. Choose the ZIP, then **Install Now**, then **Activate Plugin**.

If you use GitHub's green **Code → Download ZIP** button instead, unzip it, rename the folder from `bachs-donations-main` to `bachs-donations`, and zip it again before you upload it. Otherwise WordPress treats your next update as a second plugin.

**With Git**, from `wp-content/plugins/`:

```sh
git clone https://github.com/iamnelsonizah/bachs-donations.git
```

Then activate **Bachs Donations** on the Plugins screen. A **Fundraising** menu appears.

## 2. Connect Bachs

Bachs has two modes. **Sandbox** is for testing and moves no real money. **Live** is real. Start with Sandbox.

### Create an API key

In the Bachs Developer Portal, create a secret API key with these permissions. See [Bachs API keys](https://docs.bachs.io/developer-portal/api-keys).

| Permission | Why |
| --- | --- |
| `payments:write` (shown as **Create & charge**) | Open the payment page |
| `payments:read` (shown as **View payments**) | Check whether a gift was paid |
| `webhooks:read` and `webhooks:write` | Let the plugin connect the webhook for you |
| `products:write` | Only for [monthly giving](#monthly-giving) |

Sandbox keys start with `sk_sandbox_`. Live keys start with `sk_live_`.

### Add it to WordPress

1. Open **Fundraising → Payment Setup**.
2. Set **Mode** to **Sandbox (testing)** and paste the key into **Sandbox API key**.
3. Under **Currencies**, tick what you accept and choose which one is shown first.
4. Choose **Save settings**, then **Test connection**. You should see "The key works."

### Connect the webhook

A webhook is how Bachs tells your site that a gift was paid. Choose **Connect automatically** and the plugin sets it up.

<details>
<summary>Set up the webhook by hand</summary>

1. Copy the address shown under **Connect the webhook**. It usually looks like `https://your-site.org/wp-json/bachs-donations/v1/webhook`.
2. In the Bachs dashboard, in the same mode, create a webhook endpoint with that address.
3. Tick these events: `checkout.completed`, `checkout.expired`, `collection.succeeded`, `refund.paid`, `dispute.created`, `dispute.updated`, `dispute.won`, `dispute.lost`, `customer.subscription.created`, `customer.subscription.updated`, `customer.subscription.deleted`, `invoice.paid`, `invoice.payment_failed`.
4. Copy the signing secret from Bachs into **Sandbox webhook secret** (or **Live webhook secret**) and save.

</details>

Sandbox and Live each need their own key and webhook.

## 3. Create a donation form

Open **Fundraising → Donation Forms** and choose **Create a donation form**. The preview on the right changes as you type.

<img src="docs/images/form-builder.jpg" width="760" alt="The form builder, with the cause details on the left and a live preview on the right">

| Section | What you set |
| --- | --- |
| **Tell your story** | Form name, short introduction, the full story, and a photo |
| **Set up giving** | Currencies, suggested amounts, whether donors can type their own amount, **Offer monthly gifts**, payment methods, and an optional goal |
| **Donor details** | Whether to ask for a name and phone number, and whether they are required. Email is always required |
| **Ask extra questions** | Up to 10 questions: short answer, long answer, dropdown, or consent checkbox |
| **Make it yours** | Brand color, form style, corners, and button text |

Choose **Save as draft** to finish later, or **Publish donation form** to put it online.

**Tips**

- Separate suggested amounts with commas, for example `10, 25, 50, 100`. You can add up to eight per currency.
- For a dropdown question, write one choice per line.
- A goal counts gifts in one currency only. A naira goal does not include dollar gifts.
- Answers to your own questions stay on your website. They are not sent to Bachs.

## 4. Put the form on your site

- **Its own page.** Every published form gets one, usually `https://your-site.org/donate/your-form-name/`. Choose **View page** next to the form, and share that link.
- **On another page, in the WordPress editor.** Add the **Donation form** block and pick a form.
- **In a page builder or widget.** Choose **Copy shortcode** next to the form and paste it in:

```text
[bachs_donation_form id="123"]
```

`[bachs_donation_form]` without an ID shows a general form with standard amounts. Use a form of your own when you can, so each gift is counted for the right cause.

## 5. Test, then go live

**In Sandbox**

- [ ] Give through your form, using Bachs' test payment details.
- [ ] Check that you see the thank-you message.
- [ ] Check that the gift turns to **Paid** by itself under **Fundraising → Donations**.
- [ ] If thank-you emails are on, check that one arrives.
- [ ] If you offer monthly gifts, start one and then stop it.

**Go live**

1. In **Payment Setup**, set **Mode** to **Live (real money)**, add your Live API key, and save.
2. Choose **Test connection**, then **Connect automatically**.
3. If you offer monthly gifts, choose **Set up monthly giving** again. Live needs its own.
4. Give a small real gift yourself, check that it turns to **Paid**, then refund it in Bachs.

Your test gifts stay in the Sandbox view and never count towards goals or reports.

## Monthly giving

Monthly gifts are optional. Bachs keeps the schedule and charges the card. The plugin records each payment as a donation.

### Turn it on

1. Make sure your API key has the `products:write` permission. Bachs does not document a separate permission for subscriptions. If setup says access was refused, ask Bachs which one your key needs.
2. In **Payment Setup**, choose **Set up monthly giving**. This adds one "Monthly gift" product to your Bachs account.
3. If you connected your webhook before version 0.6.0, choose **Reconnect**.
4. Edit each form that should have it and tick **Offer monthly gifts**. The form must accept US dollars.

### What donors see

The form asks **Give once** or **Give monthly**, and says exactly what the card will be charged. When the gift starts, the donor gets an email with a private link to see or stop it. This email is always sent, because it is how they stop the gift.

If they lose the link, they can choose **Manage a monthly gift** under the form to get it again by email.

### What your team sees

**Fundraising → Monthly gifts** lists each donor, amount, status, and next payment.

<img src="docs/images/monthly-gifts.jpg" width="760" alt="List of monthly gifts with status, next payment, and a Stop button">

| Status | Meaning |
| --- | --- |
| **Active** | Payments are going through |
| **Payment failed** | The last payment failed. Bachs emails the donor a link to update the card and tries again over several days |
| **Unpaid** | Bachs stopped trying, but the gift has not ended |
| **Paused** | Paused in Bachs |
| **Ended** | The card will not be charged again |

**Payments** shows everything that donor has given through the gift. **Stop** ends it at once. Earlier payments are not refunded, and the donor gets an email.

To change the amount, the donor stops the gift and starts a new one.

## Receipts

Receipts are optional and start switched off. Each gift can have its own PDF receipt, and each donor a summary of everything they gave in a year.

<img src="docs/images/receipt.jpg" width="480" alt="A sample PDF receipt with the organization's details, amount, receipt number, date, donor, and cause">

### Turn them on

1. Open **Fundraising → Payment Setup → Receipts** and tick **Offer PDF receipts**.
2. Fill in your registered name, address, and registration number.
3. Under **Note at the bottom**, add any wording your tax office asks for, and how to reach you.
4. Choose **Save settings**, then **Download a sample** to see the result.

> **Is it a tax receipt?** That depends on your country and on how your organization is registered. The plugin does not claim it, and does not check it. Ask your tax office or accountant what a receipt has to say, and put that in the note.

### How donors get them

- **After giving,** from the thank-you page.
- **By email,** as a link in the thank-you email. Switch that email on under [Emails](#emails). The email that starts a monthly gift always has the link.
- **Later,** from **Find your receipts** under any of your forms. They enter their email address and get a private link to all their receipts and yearly summaries. The link works for 7 days, and they can ask for a new one at any time.

Gifts you received before you switched receipts on are included.

### How your team gets them

Under **Fundraising → Donations**, choose **Receipt** next to a gift. For the year, open **Details** and choose **All gifts in 2026 (PDF)**, or whichever year the gift was made in.

### Good to know

- **Numbers.** A gift gets the next number the first time its receipt or yearly summary is opened, and keeps it. Numbers follow the order in which receipts are opened, not the order of the gifts. The CSV export lists them.
- **Test gifts** have their own numbers, such as `TEST-000001`, and say that no real money was received.
- **Refunds.** A partly refunded gift shows what you kept. A receipt is always made from the current record, so a new copy shows a refund made since. Copies the donor already saved do not change.
- **No receipt** is given for a fully refunded gift, while a dispute is open, or when Bachs did not say how much of a partial refund was in the gift's currency. The yearly summary says when it leaves such a gift out.
- **Years** run from January to December in your site's time zone. Set it under **Settings → General**. Dollars and naira have separate totals.
- **Changing your details** changes every receipt opened after that, including those for old gifts.
- **Names.** Latin, Greek, and Cyrillic letters print correctly, including Yoruba, Hausa, and Igbo letters. Characters the font does not have, such as Chinese or emoji, print as `?`. Arabic letters are not joined up.

## Everyday use

### Donations

**Fundraising → Donations** lists every gift. Search by name, email, or reference, or filter by status, form, and mode. **Details** shows the donor's answers.

| Status | Meaning |
| --- | --- |
| **Waiting** | The donor went to the payment page, and Bachs has not confirmed the payment yet |
| **Paid** | Bachs confirmed the payment |
| **Not paid** | The payment page expired. The donor most likely left |
| **Failed** | The payment did not go through |
| **Could not start** | The payment page could not be opened. Nothing was taken |
| **Partly refunded** / **Refunded** | Some or all of the money went back to the donor |
| **Disputed** / **Dispute won** / **Dispute lost** | The donor asked their bank for the money back |

If a gift is waiting and you think it was paid, choose **Check with Bachs**.

### Refunds and disputes

Refund a gift, or answer a dispute, in the Bachs dashboard. WordPress updates by itself, and refunds are taken off your totals and goals.

If a partial refund was made in a different currency from the gift, the gift is marked **Partly refunded** without the amount. Look that amount up in Bachs.

### Reports

**Fundraising → Reports** shows confirmed gifts, how many people finished paying, totals and averages, daily results, and your top forms. Choose any period up to 366 days. Dollars and naira are never added together.

The CSV export contains donor names, contact details, and answers, so store it safely.

### Who can do what

| WordPress role | Can do |
| --- | --- |
| Administrator | Everything |
| Editor and Author | Create and publish donation forms |
| Contributor | Prepare forms and submit them for review |

Only administrators can open donations, monthly gifts, reports, and payment settings.

## Emails

Set these under **Fundraising → Payment Setup → Emails**.

| Email | Goes to | When |
| --- | --- | --- |
| Thank you | Donor | A gift is confirmed, if **Send a thank-you email** is on |
| Monthly gift started | Donor | Always. It has the link to stop the gift |
| Monthly gift ended | Donor | Always |
| Link to a monthly gift | Donor | When they ask for it |
| Link to receipts | Donor | When they ask for it, if receipts are on |
| New gift, dispute, or ended monthly gift | Your team | If team alerts are on. Repeat monthly payments do not send an alert |

If [receipts](#receipts) are on, the thank-you email also links to the PDF.

WordPress sends these emails through your web host, and many hosts are unreliable at this. If emails land in spam or never arrive, set up an SMTP plugin.

## How it works

```mermaid
sequenceDiagram
    participant D as Donor
    participant W as Your website
    participant B as Bachs
    D->>W: Chooses an amount and continues
    W->>W: Checks the form and saves the gift as Waiting
    W->>B: Asks for a payment page
    B-->>D: Shows the secure payment page
    D->>B: Pays
    B->>W: Sends a signed message: paid
    W->>W: Checks the signature, amount, and currency
    W->>W: Marks the gift as Paid
    W-->>D: Thank-you message and email
```

- **The donor coming back is not proof of payment.** Only Bachs can confirm a gift.
- **Messages from Bachs are signed.** Your site ignores any message with a wrong or old signature.
- **The amount has to match.** If it differs, for example because the card was in another currency, the plugin asks Bachs what the price was.
- **Each payment counts once,** even if Bachs sends the same message many times.
- **Lost messages are recovered.** A background job runs every 10 minutes. It rechecks unfinished gifts for almost four days, and looks for monthly payments that are overdue.

The background job uses WordPress' own scheduler, which runs when someone visits your site. If your site gets few visitors, ask your host to run `wp-cron.php` every few minutes.

## Troubleshooting

| Problem | What to do |
| --- | --- |
| **Gifts stay on Waiting** | The webhook is not reaching your site. In **Payment Setup**, choose **Reconnect**, then **Check with Bachs** on the gift. Also check that a security plugin or firewall does not block `/wp-json/bachs-donations/` |
| **"A webhook was rejected"** | The signing secret is wrong. Choose **Reconnect**, or copy the secret from Bachs again |
| **"Bachs refused the request"** | Check that the key belongs to the chosen mode and has the [permissions above](#create-an-api-key) |
| **"The API key was not saved"** | A Sandbox key was pasted into the Live box, or the other way round |
| **"We could not open the payment page"** | Bachs could not be reached or refused the payment. Choose **Test connection**. Your site must use a public `https://` address |
| **The donation page shows "not found"** | Open **Settings → Permalinks** and choose **Save Changes** once |
| **No monthly choice on the form** | Check three things: monthly giving is set up for the current mode, the form has **Offer monthly gifts** ticked, and it accepts US dollars |
| **Monthly giving switched off after a new API key** | Choose **Set up monthly giving** again. The new key may belong to another Bachs account |
| **A payment method is missing** | Tick it in the form, and make sure it is switched on in your Bachs account |
| **"Too many attempts"** | One connection can start 40 payments in 15 minutes. Behind a CDN or proxy, all visitors can look like one. See [For developers](#for-developers) |
| **"We could not open this receipt"** | The link is older than 7 days, or the gift was refunded or is being disputed. The donor can ask for a new link |
| **Emails do not arrive** | See [Emails](#emails) |

Still stuck? [Open an issue](https://github.com/iamnelsonizah/bachs-donations/issues). Say which WordPress, PHP, and plugin versions you use. Never post API keys, signing secrets, or donor details.

## Questions and answers

**Do I need WooCommerce?** No. Donations are kept in their own tables, apart from shop orders.

**Do donors need an account?** No, not even for monthly gifts.

**Where does the money go?** Into your Bachs balance. You withdraw it in Bachs. The plugin never moves money. Check which currencies your account can hold and pay out in [Bachs' currency guide](https://docs.bachs.io/for-you/supported-currencies).

**What does it cost?** The plugin is free. Bachs charges its own fees on each payment.

**Can donors get a receipt?** Yes, as a PDF. See [Receipts](#receipts).

**What is the smallest gift?** $1 or ₦100. Bachs sets this.

**Can I run several campaigns?** Yes. Make one form per campaign. Each has its own page, goal, and totals.

**Can donors give monthly in naira?** No. Bachs can only repeat dollar card payments.

**Does it work with caching plugins?** Yes, donation forms work on cached pages.

**What happens to monthly gifts if I remove the plugin?** Bachs keeps charging the cards. Stop the gifts first.

## Limits

- Dollars and naira only. Nothing is converted.
- Monthly is the only repeat option. There is no weekly or yearly giving.
- Receipts are always A4 and have no logo. You decide what they say about tax.
- Refunds are made in Bachs, not in WordPress.
- Which payment methods appear depends on your Bachs account. See [Bachs payment methods](https://docs.bachs.io/guides/payments/payment-method-support).

## Security and privacy

**What is stored on your site:** the donor's name, email, phone number (if you ask for it), answers, amount, status, Bachs reference numbers, a receipt number, and random tokens for the thank-you page, receipt, and monthly gift link. When a donor asks for a link to their receipts, their email address is also kept with that link for 7 days. Card details are never stored.

**What is sent to Bachs:** name, email, phone number, and amount. Not the answers to your questions.

**Privacy requests.** The plugin works with **Tools → Export Personal Data** and **Tools → Erase Personal Data**. Erasing removes the donor's details and keeps the amounts for your accounts. If the donor still has a monthly gift, stop it first. Erasing here does not erase anything at Bachs. Suggested wording for your privacy policy is added under **Settings → Privacy**.

**Rate limiting.** To slow down bots, a scrambled form of the visitor's IP address is kept for up to 15 minutes. The address itself is not stored.

### Keep keys out of the database

For a live site, it is safer to put your keys in `wp-config.php`, above the line that says "stop editing":

```php
define( 'BACHS_DONATIONS_SANDBOX_SECRET_KEY', 'sk_sandbox_your_key' );
define( 'BACHS_DONATIONS_SANDBOX_WEBHOOK_SECRET', 'whsec_your_sandbox_secret' );
define( 'BACHS_DONATIONS_LIVE_SECRET_KEY', 'sk_live_your_key' );
define( 'BACHS_DONATIONS_LIVE_WEBHOOK_SECRET', 'whsec_your_live_secret' );

// Optional: lock the mode to sandbox or live.
define( 'BACHS_DONATIONS_ENVIRONMENT', 'live' );
```

These replace what is saved in the settings. If you define the webhook secret here, create the webhook [by hand](#connect-the-webhook), because the plugin cannot write to this file. Never commit `wp-config.php` to Git.

To change a webhook secret without missing messages, keep the old one for a while as `BACHS_DONATIONS_LIVE_WEBHOOK_SECRET_PREVIOUS` (or `BACHS_DONATIONS_SANDBOX_WEBHOOK_SECRET_PREVIOUS`).

Found a security problem? Please report it privately. See [SECURITY.md](SECURITY.md).

## Update or remove the plugin

**Update**

1. Back up your site.
2. Upload the new ZIP under **Plugins → Add New Plugin → Upload Plugin** and choose **Replace current with uploaded**. Do not delete the old version first, because that removes your saved keys.
3. Open **Payment Setup**. If it says this version listens to more events, choose **Reconnect**.

Forms, donations, and settings are kept. Updating from 0.6.0 needs no other step. See the [changelog](CHANGELOG.md) for what is new.

**Remove**

1. Stop all running gifts under **Fundraising → Monthly gifts**.
2. Export your donations from **Reports**.
3. Deactivate and delete the plugin.

Your keys and settings are deleted. Donation records stay in the database on purpose, so your financial history is not lost by accident. They are in the tables `bachs_donations`, `bachs_donation_plans`, and `bachs_donation_events`, with your site's table prefix in front.

## For developers

No build step and no Composer or npm packages. The code is in `includes/`, one responsibility per file.

| Hook | Type | Use |
| --- | --- | --- |
| `bachs_donations_confirmed` | Action | A gift or monthly payment was confirmed. Receives the donation ID |
| `bachs_donations_disputed` | Action | A donor disputed a gift. Receives the donation ID |
| `bachs_donations_monthly_ended` | Action | A monthly gift ended. Receives the monthly gift ID |
| `bachs_donations_minimum_amount` | Filter | Smallest gift. Receives the amount and currency |
| `bachs_donations_rate_limit` | Filter | Payments one address can start in 15 minutes. Default 40 |
| `bachs_donations_client_ip` | Filter | The visitor's real address, for sites behind a proxy |
| `bachs_donations_payment_gateway` | Filter | Use another payment provider. See [the guide](docs/payment-gateways.md) |

Example for a site behind Cloudflare. Use it only if visitors cannot reach your server directly, because the header can be faked otherwise:

```php
add_filter( 'bachs_donations_client_ip', function ( $ip ) {
	return isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) : $ip;
} );
```

Automated tests run inside a real WordPress with a simulated Bachs. See [tests/README.md](tests/README.md). To contribute, see [CONTRIBUTING.md](CONTRIBUTING.md).

## License

Free and open source under [GPL-2.0-or-later](LICENSE). Receipts use the DejaVu Sans font, which has [its own free license](assets/fonts/LICENSE.txt).
