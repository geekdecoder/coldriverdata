# Cold River Data

AI chat archive and file storage for coldriverdata.net. PHP 8.1+ and MySQL 8 / MariaDB 10.6+, no Composer packages.

Users sign up, pick a plan (card or USDC through Stripe), upload files, and any ChatGPT or Claude
export they upload is filed into a readable, searchable chat archive.

## Layout

    public/      web root (index.php front controller, assets, .htaccess)
    src/         app code and page templates
    bin/         worker.php (cron), stripe-setup.php (one-time)
    schema.sql   database tables
    config.sample.php

## Install on CyberPanel

1. Put this folder at `/home/coldriverdata.net/app` and set the site's document root to
   `/home/coldriverdata.net/app/public` (same pattern as Tradewind). This replaces the page
   currently served from `public_html`.
2. Create a database and user in CyberPanel, then load the tables:
   `mysql -u USER -p DBNAME < schema.sql`
3. `cp config.sample.php config.php` and fill in the database, `app_url` and `storage_dir`.
   Create the storage folder outside the web root, owned by the site user:
   `mkdir -p /home/coldriverdata.net/storage && chmod 750 /home/coldriverdata.net/storage`
4. PHP extensions needed: pdo_mysql, curl, zip, mbstring. Uploads are sent in chunks sized to fit
   `upload_max_filesize`, so the PHP defaults work; raising it to 16M makes big uploads faster.
5. Cron, every minute, as the site user (files large exports into the archive):
   `* * * * * php /home/coldriverdata.net/app/bin/worker.php >> /home/coldriverdata.net/logs/worker.log 2>&1`

## Updating

    cd /home/coldriverdata.net/app
    git pull
    php bin/migrate.php        # applies any new database changes; safe to run every time
    chown -R coldr4180:coldr4180 .

A fresh install loads `schema.sql` first and then runs `php bin/migrate.php`.

## Admin area

`/admin` is visible only to accounts marked as admin. Mark one from the server:

    php bin/make-admin.php you@example.com          # add "remove" to take it away

- **Overview:** accounts, current plans, storage used, and anything waiting or failing.
- **Users:** search by email; per account you can set a plan by hand (no charge), send a password
  reset, suspend or reactivate, and delete the account with all its data (this also cancels its
  Stripe subscription). Admins see file names and sizes, never conversation text.
- **Storage:** add and manage where files are kept (below).
- **Activity log:** every admin action, with who did it and when.

## Sign-up protection

- **Email confirmation:** a new account must click a link emailed to it before it can choose a plan
  or upload. The link lasts 48 hours and can be re-sent. Accounts that never confirm are removed
  by the worker after 7 days. An admin can mark an address as confirmed from the user's page.
  This depends on the server delivering email: test it with `php bin/test-mail.php you@example.com`.
- **Bot check:** set the two `turnstile` keys in `config.php` (free, from Cloudflare > Turnstile)
  to show a check on the sign-up and password-reset forms. With the keys empty there is no check.

## Chat archive organisation, themes and profile

- **Folders and stars:** people file conversations into folders they create, star the ones they
  want to find again, and filter by assistant, month, folder or star. Bulk actions move or star
  many at once. A fresh export keeps each conversation's folder and star.
- **Themes:** Cold River, Night River, Glacier, Sandbar, or "Match my device". Chosen per account
  on the Profile page. Colours live as variables at the top of `public/assets/style.css`; add a
  theme by adding a block there and an entry in `themes()` in `src/lib.php`.
- **Profile and user menu:** the avatar menu at the top right holds Profile, Appearance, Security,
  Plan and billing, Admin and Sign out. Profile photos are re-encoded to a 256px JPEG (needs the
  PHP GD extension) and kept in `storage_dir/avatars`, outside the storage quota.

## Chat reader

Opening a conversation shows it formatted the way the assistant wrote it: headings, tables, lists
and code blocks with highlighting. The toolbar switches between Formatted, Plain, Source (the
exact stored text) and Code only; filters by speaker; changes text size; copies a message, a code
block, the whole conversation, or a "new-chat starter"; shows conversation statistics; and prints
or saves as PDF. Each conversation downloads as Markdown, plain text or JSON.

Formatting runs in the browser with bundled copies of marked, DOMPurify and highlight.js
(`public/assets/vendor`, licenses alongside). Message text is sanitized before display: scripts,
images, forms and event handlers from the original chat are removed. Nothing is loaded from other
sites.

## Data protection

Admin > Protection shows, checked live, which of these are in place. The public `/security` page
only states a protection once it shows as in place there.

**Keep a copy of `app_key` (from `config.php`) somewhere that is not this server.** File keys and
backup keys are derived from it. Without it, encrypted files and backups cannot be recovered.

### Files encrypted at rest

Object storage locations can encrypt every file with its own key (SSE-C): the storage provider
encrypts the object and never keeps the key. New locations have it on by default. For an existing
location, click **Turn on encryption** in Admin > Storage (it first proves that a test object
cannot be read without its key), then bring existing files under it:

    php bin/protect-files.php --dry-run     # see what would change
    php bin/protect-files.php               # queue built-in files to move, re-store plain objects encrypted

Encrypted files are downloaded through this server, since each request needs the file's key.

### Database encrypted at rest

Chat text is in the database. See `docs/DATABASE-ENCRYPTION.md` for the one-time MariaDB setup,
then run `php bin/encrypt-db-tables.php` (and again after any update that adds tables).

### Nightly encrypted backups

1. Create a second private bucket, ideally in a different location, add it in Admin > Storage and
   click **Use for backups**.
2. Run one by hand: `php bin/backup.php`
3. Add a daily cron job as the site user:

       15 8 * * * php /home/coldriverdata.net/app/bin/backup.php >> /home/coldriverdata.net/storage/backup.log 2>&1

Each backup is a compressed database dump, encrypted on this server before upload, kept for
`backup_days` (default 30). To check one restores:

    php bin/restore-backup.php            # list
    php bin/restore-backup.php latest     # writes a .sql file; does not touch the live database

Backups cover the database (accounts, chat archive, file records). The files themselves rely on
the object storage's own redundancy; copying them to a second location is not built yet.

## Two-step sign-in

Any account can add a second step from the **Security** page, and can have both kinds at once:

- **Security keys** (YubiKey and other FIDO2 / WebAuthn keys): plug in, touch, done. Up to 10 keys
  per account. Keys are tied to the site's address in `app_url`, so they must be added and used on
  that exact address over HTTPS; changing the domain later invalidates them.
- **Authenticator app**: a 6-digit code from Google Authenticator, Authy, 1Password and similar.

Adding the first one creates ten one-time recovery codes. Admin pages require a second step
(`require_admin_2fa` in `config.php`). The authenticator secret is encrypted with `app_key`.

If someone loses every key, their phone and their recovery codes, an admin can turn two-step
sign-in off from the user's page, or from the server:

    php bin/reset-2fa.php you@example.com

## Storage locations

Out of the box, files go to `storage_dir` (shown in the admin as "Built-in folder"). In
Admin > Storage you can add more locations and choose which one receives new uploads. Files already
stored stay where they are.

- **Object storage** (Hetzner Object Storage, Backblaze B2, any S3-compatible service): create a
  private bucket and S3 credentials at the provider, then enter the endpoint (for Hetzner,
  `fsn1.your-objectstorage.com`, `nbg1...` or `hel1...`), the region (`fsn1`, `nbg1`, `hel1`), the
  bucket name and the two keys. The secret key is encrypted with `app_key` from `config.php`
  before it is saved, so set `app_key` first and never change it afterwards.
- **Folder on this server:** an extra disk or mounted volume. Give the full path; it must be
  writable by the site user.

How object storage is filled: an upload first lands in the built-in folder, any chat export in it
is filed, and then the cron worker moves the file to the bucket and removes the local copy once
the stored size is confirmed. Downloads from object storage use a private link that expires after
five minutes. If the bucket is unreachable, files simply wait locally and the Overview page shows
them as waiting or failing.

### Moving files back out of a bucket

To run without object storage (for example on a private server), bring every file into the
built-in folder:

    php bin/bring-files-home.php --dry-run        # report only
    php bin/bring-files-home.php                  # move; bucket copies are kept
    php bin/bring-files-home.php --delete-remote  # move and delete the bucket copies

It switches new uploads to the built-in folder first, decrypts encrypted objects on the way down
and checks each file's size before recording the move. Files in the built-in folder are not
encrypted by the site, so Admin > Protection and the public Security page stop listing file
encryption; use an encrypted disk if that matters.

## Stripe

1. Put your secret key in `config.php` (use a test key first).
2. `php bin/stripe-setup.php` creates a product plus monthly and yearly prices per plan and prints
   the Price IDs. Paste them into the `plans` section of `config.php`.
3. In Stripe, add a webhook endpoint `https://coldriverdata.net/webhooks/stripe` with these events:
   `checkout.session.completed`, `checkout.session.async_payment_succeeded`,
   `customer.subscription.created`, `customer.subscription.updated`,
   `customer.subscription.deleted`, `invoice.payment_failed`.
   Put its signing secret in `stripe.webhook_secret`.
4. Turn on the customer portal (Settings > Billing > Customer portal) so people can change plan,
   update their card and cancel.
5. Crypto: turn on the Crypto payment method in Stripe (Settings > Payment methods). It accepts
   stablecoins (USDC), settles to you in USD. Set `crypto_enabled` to false to hide it.

How billing works here: card plans are Stripe subscriptions that renew by themselves. Crypto is a
one-time payment for 12 months that does not renew; paying again extends the date. Either way the
account has a plan and a paid-through date, and uploads stop when that date passes. Stored data
stays readable and downloadable after a plan lapses; nothing is deleted automatically.

## Changing plans and prices

Edit `plans` in `config.php`. Sizes are bytes, prices are cents. If you change a price, create a
new Stripe Price and update the ID (Stripe prices cannot be edited).

## Tested, and not yet

Tested locally against MariaDB 10.11 (object storage against an S3 emulator, with request
signatures checked against the AWS reference signer): sign-up, sign-in, chunked upload, quota, ChatGPT and Claude
import (including a 30 MB export through the worker), search, reader, download, delete, and the
webhook handler with signed sample events.

Not yet run against real Stripe: creating Checkout and portal sessions, and `bin/stripe-setup.php`.
Run the full flow in Stripe test mode before going live. Password-reset email uses PHP `mail()`
and depends on the server's mail setup.

## Not in this version

Email verification, account deletion by the user, moving existing files between storage
locations, and import of exports other than ChatGPT and Claude (those are stored as plain files).
