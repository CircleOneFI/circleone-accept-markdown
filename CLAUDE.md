# circleone-accept-markdown

CircleOne Accept Markdown, in 0.7.0 CircleOne Markdown-vastaukset and until 0.6.0 Accept Markdown (repo `CircleOneFI/circleone-accept-markdown`). The namespace `AcceptMarkdown`, the `accept_markdown/` filters and the `accept-markdown` post type support feature keep their old names because sites depend on them. Single-file WordPress plugin that serves a public post as Markdown when the `Accept` header prefers `text/markdown`. Read `SPEC.md` before changing behaviour and `README.md` for how it works. Tests are black-box HTTP requests against a running site (`README.md` > Development > Tests). WordPress formatting; `composer lint` (PHPCS with WPCS, `phpcs.xml.dist`) must pass, and a deliberate exception gets `phpcs:ignore <sniff> -- <reason>`.

## Updates and releases

Sites update from this repo's GitHub releases (`update_plugins_github.com`) and install only a zip signed by the maintainer for that release: `verifyDownload()` on `upgrader_pre_download` refuses a package of this plugin that is not `https://github.com/CircleOneFI/circleone-accept-markdown/releases/download/vX.Y.Z/circleone-accept-markdown.zip`, downloads it, fetches `<zip>.sig` and keeps the file only when `verifySignature()` accepts it (OpenSSH SSHSIG, Ed25519, a key in `RELEASE_KEYS`, namespace `circleone-accept-markdown-release-<tag>` with the tag from the URL). The update check offers only a release that carries both the zip and its `.sig`, and offers the package (and the "View details" download link) as `circleone-signed:<zip URL>` (`SIGNED_PACKAGE`, the same in every CircleOne plugin): only `verifyDownload()` strips the prefix and fetches it, so where the plugin is not loaded at install time (deactivated after the check, a network site where it is not network active, `wp --skip-plugins`) WordPress's `download_url()` refuses the address and the update fails instead of installing unchecked. A plain URL from an older cached offer is still verified. The slug in the namespace matters: the CircleOne plugins share one key, so a signature for another plugin must never verify here. These tests are the exception to the HTTP seam: `tests/UpdaterTest.php` loads the plugin file with `tests/wordpress-stubs.php` and needs no site; its fixtures in `tests/fixtures/signature/` come from `ssh-keygen -Y sign` with throwaway keys (never commit a private key).

Release: changelog entry in `readme.txt`, `bin/release X.Y.Z`, `git push origin main vX.Y.Z`; `release.yml` makes a draft release; when it has finished, the maintainer runs `bin/sign-release.sh vX.Y.Z`, which builds the zip from the tag as the workflow does, checks the draft's zip has the same files, signs the local zip with the git signing key, verifies it with the tag's own code, uploads zip and `.sig` and publishes the release, then removes all but the three newest releases (their tags stay). The script signs only a draft: a release published without it, or one that needs fixing, takes a new version. If the workflow's zip build changes, change `bin/sign-release.sh` with it.

## Agent skills

### Issue tracker

Issues live in this repo's GitHub Issues, via the `gh` CLI. See `docs/agents/issue-tracker.md`.

### Triage labels

Default vocabulary: `needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`. See `docs/agents/triage-labels.md`.

### Domain docs

Single-context: `GLOSSARY.md` and `docs/adr/` at the repo root, created lazily. See `docs/agents/domain.md`.
