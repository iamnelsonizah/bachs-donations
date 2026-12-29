# Tests

The suites run the plugin inside a real WordPress. Only Bachs is simulated: no request leaves the computer and no email is sent.

```bash
DB_USER=root DB_PASSWORD=secret tests/setup.sh /tmp/donation-tests
```

```bash
tests/run.sh /tmp/donation-tests
```

Add a suite name to run one, for example `tests/run.sh /tmp/donation-tests payments`.

| Suite | Covers |
| --- | --- |
| `payments` | Webhooks, confirmation, refunds, disputes, recovery, emails, webhook setup |
| `monthly` | Monthly setup, checkout, renewals, refunds, missed events, stopping, private links |
| `donors` | Starting a gift, messages, the form, goal, thank-you panel, block |
| `receipts` | PDF files, numbering, refunds, yearly totals, private links, permissions |
| `admin` | Builder, donations list, settings, permissions, reports, privacy |
| `upgrade` | Updating from 0.4.0 with old records |

Tests refuse to run on a site without `BACHS_DONATIONS_TEST_SITE`, which only `setup.sh` sets. Never add it to a real site. When you are done, delete the folder and its database.
