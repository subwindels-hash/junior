# GitHub Actions workflows

The active workflow is `.github/workflows/ci.yml`. After its PHP and Docker
jobs pass, it builds the production deployment package, imports its SQL into a
throwaway MySQL database, and tests its HeroSMS flow against a disposable fake
provider. Once this workflow change
is on `main`, a successful **push to main** publishes an
Actions artifact named `application-deployment-<commit SHA>` for 30 days.
Pull requests exercise the same package build but do not publish it.

To obtain the package: GitHub → **Actions** → **CI** → select a successful
`main` push for the desired commit → **Artifacts** → download
`application-deployment-<commit SHA>`. Extract the downloaded Actions archive
to get `application-deployment.zip`, `PACKAGE_SOURCE_COMMIT.txt` and
`SHA256SUMS.txt`. Check the commit and checksum before deploying the inner ZIP.
An artifact is **not a deployment**: it does not update Namecheap or any live
site. For an existing panel follow [the cPanel upgrade guide](../cpanel-deployment.md),
including backups, preserving `.env`/uploads/storage, pausing all nodes and
applying only the required versioned database upgrades. Never import the fresh
install SQL over live data. A Git-connected cPanel checkout must also be
updated and deployed to the actual document root; pulling the repository does
not itself install dependencies or deploy an Actions artifact.

The two *optional* workflow templates below are not active just because they
live in this folder. In this repository, automation tokens have historically
lacked the `workflows` permission required to create or update workflow files;
a maintainer with appropriate GitHub access may need to apply changes to
`.github/workflows/ci.yml` or activate a template through the GitHub UI.

Two optional workflows are kept here:

| File | What it does |
| --- | --- |
| [`deployment-package.yml`](deployment-package.yml) | Builds `application-deployment.zip` (composer `--no-dev`, compiled CSS, the zip, extract-verification), uploads it as an artifact and attaches it to a GitHub Release on `v*` tags. |
| [`verify.yml`](verify.yml) | The full `tools/verify_all.sh` pipeline on a hosted runner — static checks, JS behaviour tests, the PHP suite, production-SQL freshness, the package build, then every end-to-end check against the real application on the dev database. This closes the "has never run on a hosted runner" gap from `docs/unfinished.md` item 22. |

## Activate either workflow (one-time, ~1 minute each)

1. Open the GitHub repo → **Add file** → **Create new file**.
2. Name it exactly:

   ```text
   .github/workflows/deployment-package.yml     # or verify.yml
   ```

3. Paste the contents of the matching file from this folder and commit to
   `main`.
4. **Actions** → pick the workflow → **Run workflow** (verify.yml also runs
   by itself on every push to `main` and on pull requests).

These templates are optional; the active CI workflow already builds the main-branch artifact. To run equivalent checks locally:

```bash
bash tools/verify_all.sh --admin-password '<demo password>'   # everything
bash tools/verify_all.sh --unit-only                          # no server needed
bash tools/build_deployment_package.sh                        # the zip
```
