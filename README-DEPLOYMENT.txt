Windels Social Panel — cPanel deployment
=================================

Six steps, no terminal, no Composer, no npm, no symlinks.
These six steps are for a NEW installation. See EXISTING INSTALLATION UPDATE
below when the domain already has customer or transaction data.

1. UPLOAD
   cPanel -> File Manager -> the folder your domain serves (usually
   public_html) -> Upload this zip -> Extract. index.php must end up directly
   in that folder. The framework ships INSIDE this package as real files —
   system/ and vendor/codeigniter/framework/system are both included, so the
   application finds it automatically. "Your system folder path does not
   appear to be set correctly" means the upload was cut short: re-upload and
   re-extract.

2. CREATE THE DATABASE
   cPanel -> MySQL Databases. Create a database, create a user, set a password,
   then "Add User To Database" with ALL PRIVILEGES.

3. IMPORT THE DATABASE
   cPanel -> phpMyAdmin -> select the new database -> Import ->
   choose database/marvysocials.sql -> Go.
   This creates the schema and required core data, but NO user accounts.
   No migration or seed command has to run afterwards.

4. CONFIGURE .env
   In File Manager, copy .env.example to .env and edit it:
       CI_ENV=production
       VP_BASE_URL=https://yourdomain.com
       VP_DB_HOST=localhost
       VP_DB_PORT=3306
       VP_DB_NAME=your_database
       VP_DB_USER=your_database_user
       VP_DB_PASS=your_database_password
       VP_ENCRYPTION_KEY=...   (32+ random characters; when MOVING an existing
       VP_AUTH_SECRET=...       panel, copy these two from the old server)

5. VERIFY THE DEPLOYMENT (browser, one page)
   Open https://yourdomain.com/deploy-verify.php
   It checks the PHP version, extensions, the CodeIgniter system path,
   writable folders, .env and a live database connection, and names the exact
   fix for anything that failed. When everything is green, DELETE
   deploy-verify.php in File Manager.

6. OPEN THE SITE
   https://yourdomain.com

EXISTING INSTALLATION UPDATE
   1. Export a database backup. Pause application requests and workers on ALL
      nodes; do not mix old and new number-purchase code during the upgrade.
   2. Upload/extract the new application package on every node. Preserve the
      existing .env, uploads and storage data.
   3. Check the existing migrations.version. Prefer `php index.php migrate latest`.
      In phpMyAdmin, from version 044 or later, apply in order as needed:
         044/045 -> database/upgrade-046-prestmit.sql -> 046
         046     -> database/upgrade-047-prestmit-payouts.sql -> 047
         047     -> database/upgrade-048-number-claims.sql -> 048
      Check the result after each step; out-of-sequence scripts do nothing.
      Older versions need every missing migration through 044 first. The 042
      repair does not replace intervening migrations. Optionally apply
      database/upgrade-branding-windels-social-panel.sql for legacy branding.
      Do NOT import marvysocials.sql over a live database.
   4. Open /deploy-verify.php. When every check is green, delete that file;
      resume requests and workers only after all nodes and the DB are upgraded.

FIRST LOGIN
   Set a high-entropy VP_SETUP_TOKEN (at least 32 characters) in .env.
   Enforce HTTPS at the web server/edge. Forwarded HTTPS headers are trusted:
   restrict origin access to your trusted proxy and strip/replace headers from
   clients; never expose the origin over untrusted plaintext HTTP.
   Visit https://yourdomain.com/setup, enter the token and create the first
   administrator. Remove the token, then sign in at /admin/login.
   Existing administrators are never replaced; use /forgot-password instead.

FOLDER PERMISSIONS (only if something is not writable)
   Directories 755, files 644. These four must be writable by the web server:
       storage/logs/
       storage/ticket_attachments/
       storage/cache/
       storage/cache/sessions/
       assets/uploads/
   cPanel -> File Manager -> select the folder -> Permissions -> 755 (or 775).

Full guide: docs/cpanel-deployment.md
