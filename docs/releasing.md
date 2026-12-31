# Releasing

Pushing a version tag runs every check, then publishes the plugin, the listing text and the listing images to WordPress.org.

## Set up once

This works only after WordPress.org has approved the plugin.

1. On your WordPress.org profile, open **Account & Security**, then **SVN credentials**, and generate a password. It is separate from your login password.
2. In the GitHub repository, open **Settings > Secrets and variables > Actions** and add two repository secrets:
   - `SVN_USERNAME`: your WordPress.org username, with the same capital letters.
   - `SVN_PASSWORD`: the SVN password.

## Publish a version

1. Set the new version in three places: the `Version` header and `SCSTUDIO_VERSION` in `social-card-studio.php`, and `Stable tag` in `readme.txt`. The build stops if they differ.
2. Add the version to the changelog in `readme.txt`, and check `Tested up to`.
3. Merge to `main`, then tag that commit:

   ```
   git checkout main && git pull
   git tag 1.0.1
   git push origin 1.0.1
   ```

WordPress.org scans each release and holds it back from sites for about six hours. If the scan blocks it, the plugin's committers get an email. If you turned on release confirmation for the plugin, WordPress.org also waits for you to confirm the release.

A published version cannot be changed. To fix one, release the next version.

## See what would change

Run the **Release** workflow by hand from the Actions tab. It lists the changes and publishes nothing.

To rehearse a release on your own machine, run `bin/build-zip.sh` and then `bin/test-deploy-svn.sh`. It uses a temporary repository and needs `svn`.
