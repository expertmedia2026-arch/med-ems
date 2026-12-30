# Offline Sync Handbook

This handbook explains the Windows hospital server's sync status, common queue states, and the safe steps for restoring its connection to the Mac central server.

## Open Sync status

On the Windows local app, sign in as a hospital administrator and select **Sync status** in the navigation. The page is only available when `IS_LOCAL_SERVER=true`. If the navigation link is hidden, open the Windows app address and append `/sync/outbox`.

## Read the three areas

### Patient queue

The Pending, Failed, Sending, and Sent cards refer to patient profile changes. For example, **Sent 2, Failed 0, Pending 0, Sending 0** means two patient changes were acknowledged by the central server and no patient changes remain in the queue. It does not report whether invoices or payments synced.

### Other record sync queue

This table contains visits, invoices, invoice items, payments, and other allowlisted records.

- **Pending**: waiting to send.
- **Failed**: the last attempt failed; temporary errors retry after a delay.
- **Conflict / Needs review**: the central record differs from the local server's last synchronized copy. The app must not overwrite either copy automatically.
- **Sent**: the central server acknowledged the item.

An `HTTP 409` with “The central record changed since the local copy last synchronized” is a data conflict, not a network failure. Repeating the command does not reconcile it. Compare both records and preserve the payment receipt; do not collect the same payment again or delete the queue row.

### Central updates

The change ID is the local server's pull cursor. A value of `0` means no central change has been applied yet. A `cURL error 7` means Windows could not connect to the Mac host and port in the message. It is a LAN/server reachability problem; it is separate from an HTTP 409 returned by the central app.

## Restore the Windows-to-Mac connection

1. On the Mac, find its current Wi-Fi address:

   ```bash
   ipconfig getifaddr en0
   ```

   If this prints nothing, inspect the active network interface with `ifconfig`.

2. In the Mac project folder, start Laravel and leave the terminal open:

   ```bash
   php artisan serve --host=0.0.0.0 --port=8000
   ```

3. On Windows, test port 8000 using the Mac's current address:

   ```powershell
   Test-NetConnection <MAC_LAN_IP> -Port 8000
   ```

   Replace `<MAC_LAN_IP>` with the address from step 1. `TcpTestSucceeded` must be `True`. If it is `False`, check that both computers are on the same network, the Mac server is still running, and the Mac firewall allows TCP port 8000.

4. In the Windows project folder, test the pull:

   ```powershell
   php artisan hospital:pull-changes
   ```

   A successful pull should report its applied/deleted/conflict counts. Refresh **Sync status** and confirm the pull error clears or changes to a specific new error.

## Reconcile an invoice conflict safely

1. Do not enter the payment again.
2. In Windows **Sync status**, note the `record_type`, record ID, status, and last error for the `payments`, `invoices`, and `invoice_items` rows.
3. On the Mac, check the matching invoice and payment receipt. The sender summary's “Sent” count does not identify which record was accepted.
4. Compare the invoice balance, payment receipt, and paid invoice items on both servers. Reconcile them with the hospital administrator before retrying any conflicting invoice change.

Never mark a conflicting item as sent or delete it to clear the screen. That can hide an unresolved financial difference. Share only record types, statuses, and error text when requesting support; remove patient details and secrets.

## Manual commands

From the Windows project folder:

```powershell
php artisan hospital:sync-patients
php artisan hospital:sync-records
php artisan hospital:pull-changes
```

These run one patient upload, one general-record upload, and one pull. The scheduler runs them each minute when `IS_LOCAL_SERVER=true`. A conflict needs reconciliation; it will not be repaired by repeated scheduler runs.

## Current application behavior

On builds where the scheduler reports an `HTTP 409` item as **Failed**, it may retry that record after increasing delays and log another scheduler failure. The newer local code changes park 409 items as **Conflict / Needs review**, while keeping the queued data for reconciliation. That change must be merged and pulled onto Windows before the newer label and retry behavior appear.
