# Encryption-key loading hotfix — env-loader-2

## Verified findings

A production dotenv using `CI_ENV`, `VP_BASE_URL`, `VP_DB_*`,
`VP_ENCRYPTION_KEY` and `VP_AUTH_SECRET` works with the current loader. Database
password punctuation such as `;` and `+` does not break this parser. There is no
need to add duplicate canonical and portable keys or generate another key.
Tests use synthetic credentials with the same configuration shape; no operator
credentials are stored in the repository or included in this patch.

The earlier loader fix handled exactly empty hosting-injected secrets. An
additional defect was reproduced with whitespace-only process values: spaces
or tabs could suppress a populated `.env` key or hide a valid canonical key.
Three new regression cases failed before this repair and passed afterwards.
This is a verified repository defect, **not confirmation of the live server's
root cause**. No server credentials or remote diagnostic results are available.

Only empty/whitespace-only encryption/auth/setup variables may be filled from
populated file values or aliases. Real nonblank process secrets retain their
precedence. Empty and whitespace database passwords retain their prior
behaviour and are not trimmed. No key is automatically generated, no encrypted
data is rewritten, and production still refuses missing, short or placeholder
keys. Existing UTF-8 BOM support remains intact.

## Diagnosis on the actual failing request

The production configuration error page now includes **Configuration loading
status**, with revision `env-loader-2` and only redacted flags:

- `env_file`: `missing`, `unreadable`, `read_failed`, or `readable`.
- `file_encryption_key_present`: a nonblank encryption setting was parsed.
- `unsupported_encoding`: e.g. a UTF-16 file instead of UTF-8.
- `escaped_setting_names`: setting names contain copied Markdown backslashes.
- `effective_encryption_key_present`: a nonblank key resolves in this request.

The status is captured by the actual bootstrap, not by a separate diagnostic
request that might reach a different worker. It contains no credentials,
secret lengths, absolute server paths, database results or stack traces. The
error response is marked `Cache-Control: no-store, private`. A status flag is
not a key-strength, database or full application health check.

If the old page has no status block after uploading the patch, verify the
correct domain document root was updated. If the host disables opcode timestamp
checks, request a PHP-worker/opcode-cache restart from cPanel or hosting support.
Do not upload a publicly accessible PHP cache-reset endpoint.

## Install the small patch in cPanel

1. Back up `.env` and `application/core/Env.php` privately, outside the public
   web root. Never place downloadable secret backups beside `index.php`.
2. Upload `env-loader-fix-v2.zip` to the actual domain document root, the folder
   already containing the panel's `index.php`, and extract it **there**, not
   into a new wrapper folder. Allow replacement of `application/core/Env.php`.
3. Do **not** replace `.env`, change encryption/auth keys, import SQL or run
   migrations for this patch. The ZIP contains no credentials or database data.
4. Reload the panel. If it still refuses to start, copy the **Configuration
   loading status** block from the error page. Never share `.env`.
5. Alternatively open `/env-check.php` directly in the browser, outside cPanel
   File Manager. It returns read-only JSON status flags, not source code. Viewing
   source in cPanel is normal; seeing PHP source at the public URL is not. If
   that occurs, remove the diagnostic and ask the host to fix PHP handling.
6. Delete `env-check.php`, the uploaded ZIP and the extracted README when done.

A missing/misnamed/unreadable `.env`, escaped names, or UTF-16 encoding still
requires correction on the host. Save as UTF-8 plain text; filename exactly
`.env`, beside the running `index.php`. Do not copy Markdown code fences, use
permissions 0777, disable production validation, or rotate an existing database's
encryption key just to clear the error.

## Validation

- Loader/production resolution and redacted actual-bootstrap status:
  **18 tests, 50 assertions**, zero failures.
- Read-only standalone diagnostics: **13 tests, 57 assertions**, zero failures.
- `npm run test:env`: **8 isolated production-config HTTP scenarios** covering
  portable configuration, whitespace process overrides, missing files, empty,
  blank, short and placeholder keys, escaped names, redaction and no-cache
  headers. Successful configuration preserves synthetic key/password bytes;
  invalid configurations still return HTTP 503.
- Full offline suite: **2,024 tests, 22,284 assertions**, zero failures, one native
  locking probe skipped under WASM. PHP syntax: **648 files passed**.
- Deployment package builds and validates; generated production SQL is current.

These local PHP-WASM checks are not native hosting/MySQL acceptance or proof
that the patch has been installed on the live server. The HTTP regression test
is also wired into CI for future changes.
