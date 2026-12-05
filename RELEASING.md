# Releasing

Release automation runs only when a new `vX.Y.Z` Git tag is pushed. A normal branch push does not publish a release.

1. Update `bookstack-module.json` to the desired version (without the `v` prefix).
2. Add exactly one non-empty `## X.Y.Z` section to `CHANGELOG.md` in English. Its contents will be the release notes.
3. If runtime files or directories are added, check the explicit inclusion list in `scripts/package.py`. Tests, screenshots, examples, workflow files and the changelog are not installation assets. Local configuration is never packaged; include shipped defaults if applicable.
4. Commit and push your changes. Then create and push a new tag, for example:

   ```sh
   git tag -a v1.2.3 -m "Release v1.2.3"
   git push origin v1.2.3
   ```

GitHub Actions validates the tag and changelog, runs the standalone tests, builds the installation ZIP using `scripts/package.py`, validates its contents and publishes the ZIP plus its SHA-256 checksum. No local Python, Pandoc, browser or personal access token is required for publishing. The repository must allow GitHub Actions and the workflow's `contents: write` permission.

Check the **Actions** tab for errors. If validation or tests fail, no release is published. Do not move or recreate already published version tags; fix the problem and use a new version/tag if needed. The workflow never updates or overwrites an existing release. Previously published releases are not rebuilt when automation is added.

Use the named installation ZIP asset, not GitHub's automatically generated source archive. To verify a downloaded asset, place the ZIP and its `.sha256` file in the same directory and run:

```sh
sha256sum -c bookstack-export-docx.zip.sha256
```

The automated tests use standalone fixtures, not a complete BookStack installation. Validate changes on an actual BookStack instance before rolling them out to production.
