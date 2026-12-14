# Release checklist

How to cut a TetherPress release. `development` is staging, `main` is production. Releases go from `development` to `main` with a merge commit.

## 1. Prepare on development

1. Make sure everything for the release is merged into `development` and CI is green there.
2. Create a branch from `development`, for example `release/1.2.0`.
3. Bump the version:

   ```sh
   bin/bump-version.sh 1.2.0
   ```

   This updates the plugin header, `TETHERPRESS_VERSION`, the readme.txt Stable tag, `_doing_it_wrong()` version strings in `src/`, `package.json` (if present), and turns `## [Unreleased]` in `CHANGELOG.md` into `## [1.2.0] - <date>`. It prints any other place that still mentions the old version; fix those by hand (for example the status line in README.md).
4. Edit `CHANGELOG.md`: check the 1.2.0 section reads well and lists every user-facing change.
5. Edit `readme.txt`:
   - add a `= 1.2.0 =` entry under `== Changelog ==` in plain words for site owners;
   - add a `= 1.2.0 =` entry under `== Upgrade Notice ==` (one or two sentences, under 300 characters);
   - update `Tested up to` if a new WordPress version came out.
6. Regenerate the translation template:

   ```sh
   bin/make-pot.sh
   ```

7. Build and test the zip locally:

   ```sh
   RELEASE=1 bin/build-zip.sh
   bin/test-zip.sh
   ```

   Then walk the first run on a brand-new site as an administrator would, with real MCP sessions (app key and OAuth):

   ```sh
   TP_KEEP=1 bin/test-zip.sh                                   # keeps the site on port 8896
   TP_URL=http://localhost:8896 CHROME_PATH=/usr/bin/google-chrome node bin/fresh-site.mjs
   ```

   It saves `design/screens/fresh-*.png` and prints PASS/FAIL. Destroy the site with the command `test-zip.sh` printed. If OAuth registration is refused after many runs, delete the `tp_oauth_reg_*` transients with WP-CLI.

8. Commit, push the branch, open a pull request to `development`, wait for CI, and merge it.

## 2. Release to main

1. Open a pull request from `development` to `main`. Wait for CI to pass.
2. Merge it with a **merge commit** (not squash, not rebase).
3. Tag the merge commit on `main` and push the tag:

   ```sh
   git checkout main && git pull
   git tag -a v1.2.0 -m "TetherPress 1.2.0"
   git push origin v1.2.0
   ```

4. The **Release** workflow runs on the tag. It checks that the tag matches the plugin version and is on `main`, builds the zip, installs it into a throwaway WordPress, and creates the GitHub Release with `tetherpress-1.2.0.zip` attached and notes from `CHANGELOG.md`.
5. Check the release page: the zip is attached, and the notes read well. Download the zip and install it on a test site once.

## 3. Hotfixes

Branch from `main`, fix, bump the patch version, and merge back into `main` with a merge commit. Tag and release as above. Then merge `main` back into `development` so the fix is not lost.

## 4. WordPress.org (later)

The owner submits the plugin for review by hand at [wordpress.org/plugins/developers/add](https://wordpress.org/plugins/developers/add/), using a zip built by `bin/build-zip.sh`. Before submitting:

- Replace the `Contributors: tetherpress` placeholder in readme.txt with the real WordPress.org username(s).
- Run the [Plugin Check](https://wordpress.org/plugins/plugin-check/) plugin against the built zip and fix what it reports.

Once the plugin is approved, WordPress.org gives you an SVN repository. For each release:

```sh
svn checkout https://plugins.svn.wordpress.org/tetherpress tetherpress-svn
cd tetherpress-svn

# Replace trunk with the contents of the release zip.
rm -rf trunk/*
unzip -q ../tetherpress-1.2.0.zip -d /tmp/tp && cp -R /tmp/tp/tetherpress/. trunk/

# Screenshots and banners live in assets/ (not in the plugin zip).
# Screenshots are named screenshot-1.png ... in the order listed in readme.txt.
# From design/exports/v2: 01-home-v3, 02-connect-claude, 03-sign-in, 04-activity,
# 05-change-detail, 06-abilities, 07-connected-apps, 08-settings, 09-health.

svn add --force trunk assets
svn status | grep '^!' | awk '{print $2}' | xargs -r svn rm   # removed files
svn cp trunk tags/1.2.0
svn commit -m "TetherPress 1.2.0"
```

The `Stable tag` in `trunk/readme.txt` decides which tag WordPress.org serves, so commit the tag in the same release.

Optional assets: `banner-772x250.png`, `banner-1544x500.png`, `icon-128x128.png`, `icon-256x256.png`.
