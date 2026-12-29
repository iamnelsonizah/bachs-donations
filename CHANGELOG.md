# Changelog

## 0.7.0

- New: PDF receipts for each gift, and a yearly summary for each donor. They start switched off. Turn them on under Payment Setup → Receipts and add your organization's details.
- Donors get receipts from the thank-you page, the thank-you email, their monthly gift page, or a private link they ask for by email.
- Administrators can download receipts and yearly summaries from the Donations list.
- Receipts are numbered in order. Test gifts have separate numbers and are marked as tests.
- The CSV export has a new last column with the receipt number.
- The plugin now includes the DejaVu Sans font, so receipts can show the naira sign and Nigerian letters.

## 0.6.0

- Added monthly gifts by card in US dollars. Donors choose once or monthly, and Bachs charges the card.
- Added a private page where donors see and stop their monthly gift without an account, and a way to ask for the link by email.
- Added a Monthly gifts screen with search and a Stop button, a monthly total on the dashboard, and a Type column in the CSV.
- Added recovery of monthly payments whose webhook never arrived.
- Changed the webhook events. Choose **Reconnect** under **Payment Setup** to add subscriptions and invoices.

## 0.5.0

- Fixed gifts that were never marked as paid. Version 0.4.0 compared amounts in two different formats, so an exact payment never matched. After updating, unfinished gifts are checked with Bachs again and real ones are recovered.
- Fixed Payment Setup and Donation Forms, which opened a "page does not exist" error from the menu.
- Fixed a crash on every page after updating the plugin.
- Fixed gifts paid by a card in another currency, and transfers that sent more than was asked, staying unpaid.
- Fixed Sandbox gifts counting towards Live goals and reports.
- Fixed donors on cached pages getting an "expired link" error, and large groups behind one connection being blocked.
- Fixed forms losing their author and publish date when someone else edited them.
- Fixed the short introduction never showing on the public page, missing styles in widgets and page builders, and messages appearing in every form on a page.
- Added automatic recovery of gifts whose webhook never arrived.
- Added refunds and disputes from Bachs.
- Added optional thank-you emails for donors and alerts for your team.
- Added setup steps with a connection test and one-click webhook registration.
- Added a Donation form block, and duplicate, trash with undo, and preview for forms.
- Added search, filters, and paging to the donations list, and totals to the dashboard.
- Redesigned the donor form, thank-you message, and admin screens.
- Added automated tests and a GitHub check that runs them.
- Changed the webhook events. Choose **Reconnect** under **Payment Setup** to add refunds and disputes.

## 0.4.0

- Replaced the editor-first fundraiser flow with a focused, accessible modal builder and live preview.
- Added per-form colors, layout and corner styles, button text, optional donor name and phone fields, campaign image selection, and custom donor questions.
- Added a clear Bachs Payment Setup screen for Sandbox/Live credentials, webhook configuration, and connection status.
- Improved the Fundraising dashboard and forms list so a first-time administrator can create, publish, and share a form without opening the default WordPress editor.
- Added donor phone and custom response handling to checkout, the donation ledger, CSV reports, privacy export, and erasure.
- Updated the installation, payment setup, and form creation guides for the new workflow.

## 0.3.0

- Replaced donation amount dropdowns with accessible, currency-aware suggested amount cards and inline validation.
- Added date-filtered fundraising analytics with USD and NGN totals kept separate, daily trends, top forms, and protected CSV export.
- Improved dashboard shortcuts, reports guidance, and admin page styling.
- Updated the README and WordPress readme with report and donor-flow instructions.

## 0.2.0

- Added a Donation Forms editor with per-form currencies, payment methods, default currency, suggested amounts, custom amount toggle, and optional fundraising goal.
- Published forms now have their own public donation page, with an optional goal progress indicator.
- Donation records now retain the associated form ID and title, and the admin ledger displays the form.
- Added a Fundraising dashboard with onboarding steps, status, and summary counts.
- Added per-form payment method controls and confirmed-gift totals on the Donation Forms list.
- Added a payment gateway contract and Bachs adapter for checkout, reconciliation, webhook verification, and event normalization.
- Added responsive, accessible donation form styling and currency-aware amount presets.
- Updated the README and WordPress readme with form creation and publishing instructions.

## 0.1.0

- Initial standalone donation plugin release.
- Added hosted USD and NGN one-time donation checkout.
- Added signed webhook verification, ledger, reconciliation, and WordPress privacy hooks.
