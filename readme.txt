=== Bachs Donations ===
Contributors: nelsonizah
Tags: donations, charity, ngo, payments, bachs
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.7.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Create and publish donation forms for one-time USD and NGN gifts, and monthly USD gifts, through Bachs hosted checkout. WooCommerce is not required.

== Description ==

Bachs Donations lets site administrators create donation forms with a focused modal builder, live preview, per-form colors and layout, currencies, payment methods, suggested amounts, configurable donor fields including custom questions, and optional fundraising goals. Forms publish as public cause pages. Payments use Bachs hosted checkout, signed webhooks, and checkout reconciliation. It supports USD card donations and NGN card or bank transfer donations, subject to the merchant's Bachs account setup.

It also recovers gifts whose webhook was lost, records refunds and disputes, and can email donors and your team. Donors can stop a monthly gift themselves, without an account. Optional PDF receipts cover each gift and each year. See README.md for installation, configuration, security, and privacy details.

== Installation ==

1. Upload the plugin ZIP through Plugins > Add New Plugin > Upload Plugin, or copy the bachs-donations folder into wp-content/plugins/.
2. Activate Bachs Donations.
3. Add your Sandbox API key and currencies in Fundraising > Payment Setup, save, and choose Test connection.
4. Choose Connect automatically to register the webhook.
5. Open Fundraising > Donation Forms and click Create a donation form. Configure the cause, giving options, donor fields, and appearance in the modal, then publish. Its page includes the donation form automatically.
6. Optionally embed a form elsewhere with the Donation form block, or [bachs_donation_form id="123"], replacing 123 with the form ID.
7. Open Fundraising > Reports to review date-filtered gifts, confirmation rate, USD and NGN totals, daily performance, top forms, or export a CSV.

== Changelog ==

= 0.7.0 =
* Added PDF receipts for each gift and yearly summaries for each donor. They start switched off. Turn them on under Payment Setup > Receipts.
* Added receipt links to the thank-you page, thank-you email, and monthly gift page, and a way to ask for all receipts by email.
* Added receipt and yearly summary downloads to the Donations list, and a receipt number column to the CSV.

= 0.6.0 =
* Added monthly gifts by card in US dollars. Donors choose once or monthly, and Bachs charges the card.
* Added a private page where donors see and stop their monthly gift without an account, and a way to ask for the link by email.
* Added a Monthly gifts screen with search and a Stop button, a monthly total on the dashboard, and a Type column in the CSV.
* Added recovery of monthly payments whose webhook never arrived.
* Changed the webhook events. Choose Reconnect under Payment Setup to add subscriptions and invoices.

= 0.5.0 =
* Fixed gifts that were never marked as paid. Version 0.4.0 compared amounts in two different formats, so an exact payment never matched. After updating, unfinished gifts are checked with Bachs again and real ones are recovered.
* Fixed Payment Setup and Donation Forms, which opened a "page does not exist" error from the menu.
* Fixed a crash on every page after updating the plugin.
* Fixed gifts paid by a card in another currency, and transfers that sent more than was asked, staying unpaid.
* Fixed Sandbox gifts counting towards Live goals and reports.
* Fixed donors on cached pages getting an "expired link" error, and large groups behind one connection being blocked.
* Fixed forms losing their author and publish date when someone else edited them.
* Fixed the short introduction never showing on the public page, missing styles in widgets and page builders, and messages appearing in every form on a page.
* Added automatic recovery of gifts whose webhook never arrived.
* Added refunds and disputes from Bachs.
* Added optional thank-you emails for donors and alerts for your team.
* Added setup steps with a connection test and one-click webhook registration.
* Added a Donation form block, and duplicate, trash with undo, and preview for forms.
* Added search, filters, and paging to the donations list, and totals to the dashboard.
* Redesigned the donor form, thank-you message, and admin screens.
* Added automated tests and a GitHub check that runs them.
* Changed the webhook events. Choose Reconnect under Payment Setup to add refunds and disputes.

= 0.4.0 =
* Add accessible modal donation-form builder with live preview, campaign image, giving and donor field controls, custom text/paragraph/dropdown/consent questions, and per-form branding.
* Add a clear Bachs Payment Setup screen for API keys, webhook secrets, currencies, and connection status.
* Improve the Fundraising dashboard, forms list, phone collection, privacy export and erasure, and documentation.

= 0.3.0 =
* Add date-filtered fundraising reports with separate USD and NGN totals, daily performance, top forms, and protected CSV exports.
* Improve donor amount selection with accessible amount cards, currency-aware choices, and inline validation.

= 0.2.0 =
* Added Donation Forms with per-form currency, suggested amount, custom amount, and goal settings.
* Added public donation pages and campaign-linked donation records.
* Added a Fundraising dashboard and form-aware donation ledger.
* Added a payment provider interface for checkout, reconciliation, and normalized webhooks.

= 0.1.0 =
* Initial standalone donation plugin release.
* Added hosted USD and NGN one-time donation checkout.
* Added signed webhook verification, ledger, reconciliation, and WordPress privacy hooks.
