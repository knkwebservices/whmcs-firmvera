# FirmVera for WHMCS

Keeps [FirmVera](https://firmvera.com) up to date with WHMCS through the FirmVera Workspace Billing API.

Built by [K & K Web Services](https://knkws.com) for FirmVera.

## What it sends

| WHMCS | FirmVera |
|---|---|
| Clients | Companies |
| Client main contact and extra contacts | Contacts |
| Published invoices (not drafts) | Issued invoices, in the client's currency |
| Cancelled invoices | Cancelled (only when nothing has been paid) |
| Payments | Settled payments |
| Credit applied to an invoice | Settled payment, so the balance matches |
| Refunds | Settled refunds against the original payment |
| Active products and services | Services (monthly price) |
| Next due dates of recurring services | Renewals |
| Active domains | Renewals |
| New tickets and orders (optional) | Timeline events |

Sync is one way, from WHMCS to FirmVera.

## Requirements

- WHMCS 8.x, PHP 7.4 or newer with cURL
- A FirmVera workspace with the Billing module
- A FirmVera API key with these permissions: Read billing customer records, Create and update company records, Create and update customer contacts, Import invoices and synchronize their issue or cancellation, Record confirmed payments received outside FirmVera, Record confirmed refunds completed outside FirmVera, Synchronize customer services, Synchronize renewal records, Record customer timeline events

## Install

1. Upload the `firmvera` folder to `modules/addons/` in your WHMCS.
2. In WHMCS go to Setup (System Settings), Addon Modules, find FirmVera and click Activate.
3. Click Configure. Enter your workspace address (for example `yourcompany.firmvera.com`) and the API key. Give your admin role access to the addon and save.
4. Open Addons, FirmVera and click **Test connection**.
5. Use the buttons under **Send existing WHMCS data** once to send what you already have. New changes are sent automatically.

## How it works

- Hooks only add work to a queue, so FirmVera never slows down WHMCS.
- The WHMCS cron sends up to 25 records each time it runs, in order: clients, contacts, services, renewals, invoices, payments, refunds, timeline events.
- FirmVera allows 30 writes a minute per key. If it asks the addon to slow down (HTTP 429), sending pauses for the time FirmVera gives.
- Records that haven't changed are skipped without an API call.
- Every record uses a permanent external ID built from its WHMCS ID, for example `whmcs-client-12` or `whmcs-invoice-1042`, so names and emails can change freely.
- If FirmVera already has a matching company or contact (HTTP 409), the item waits under **Needs your attention**. Enter the FirmVera ID to link it, or remove it.
- Failed items are retried with increasing delays, up to 8 times, then wait for you to click Retry.

## Things to know

- FirmVera invoice numbers are unique per workspace. If another billing system also sends invoices to the same workspace, set an invoice number prefix (for example `W-`) so numbers don't clash.
- Use a separate FirmVera API key (connection) for each WHMCS install. FirmVera links each record to one external ID per connection, so two installs on one key can't share a company.
- FirmVera invoice lines can't be negative. WHMCS promotion lines are negative, so each discount is taken off the item above it (or the largest items). Totals still match.
- FirmVera uses one tax rate per invoice. When WHMCS taxes only some lines, the addon sends the effective rate, which can differ by a cent from WHMCS. The log notes any difference.
- Once an invoice is issued in FirmVera its amounts are fixed, so later line edits in WHMCS are not sent. Payments, credit and refunds still are.
- Payments larger than the invoice balance are capped at the balance (WHMCS keeps overpayments as credit).
- WHMCS draft invoices are sent when they are published.

## License

MIT. See LICENSE.
