# Releasing

Release automation runs only when a new `vX.Y.Z` Git tag is pushed. A normal branch push does not publish a release.

1. Update `bookstack-module.json` to the desired version (without the `v` prefix).
2. Add exactly one non-empty `## X.Y.Z` section to `CHANGELOG.md` in English. Its contents will be the release notes. Optionally begin the section with `Release title: Short description` on a separate line, followed by a blank line and the actual notes. The published title is `<module name> vX.Y.Z - Short description`, or `<module name> vX.Y.Z` without a summary. The title line is not included in the release notes.
3. If runtime files or directories are added, check the explicit inclusion list in `scripts/package.py`. Tests, screenshots, examples, workflow files and the changelog are not installation assets. Local configuration is never packaged; include shipped defaults if applicable.
4. Commit and push your changes. Then create and push a new tag, for example:

   ```sh
   git tag -a v1.2.3 -m "Release v1.2.3"
   git push origin v1.2.3
   ```

GitHub Actions validates the tag and changelog, runs the standalone tests, builds the installation ZIP using `scripts/package.py`, validates its contents and publishes the ZIP plus its SHA-256 checksum as a **pre-release**, not as the latest stable release. No local Python, Pandoc, browser or personal access token is required for automated publishing. The repository must allow GitHub Actions and the workflow's `contents: write` permission.

Check the **Actions** tab for errors. If validation or tests fail, no release is published. Do not move or recreate pushed version tags, including failed builds and pre-releases; fix the problem and use a new patch version/tag. The workflow never updates or overwrites an existing release. Previously published releases are not rebuilt when automation is added.

## Acceptance and promotion

1. Install the pre-release by its exact asset URL, for example `https://github.com/avmaksimov/bookstack-export-docx/releases/download/v1.2.3/bookstack-export-docx.zip`. Back up the existing module first. Do not use the latest-release URL for acceptance testing.
2. On an actual BookStack installation, verify page, chapter and book exports (including a large illustrated book), embedded images, internal links, clickable and updateable TOC, resource limits, concurrent export rejection and recovery, and application logs. Confirm installation works without manual lock-file creation or application-storage permission changes.
3. If acceptance succeeds, edit the same GitHub release, clear **This is a pre-release**, select **Set as latest release**, and save. Do not change the tag or rebuild the installation asset. The stable release URL will then point to the accepted version.
4. If acceptance fails, leave the release marked as a pre-release and publish a new patch version after fixing the problem. Never replace the assets of a published release. Roll back to the previous working module if necessary.

Use the named installation ZIP asset, not GitHub's automatically generated source archive. To verify a downloaded asset, place the ZIP and its `.sha256` file in the same directory and run:

```sh
sha256sum -c bookstack-export-docx.zip.sha256
```

The automated tests use standalone fixtures, not a complete BookStack installation. Validate changes on an actual BookStack instance before rolling them out to production.
