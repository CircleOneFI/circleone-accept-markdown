# circleone-accept-markdown

CircleOne Accept Markdown, in 0.7.0 CircleOne Markdown-vastaukset and until 0.6.0 Accept Markdown (repo `CircleOneFI/circleone-accept-markdown`). The namespace `AcceptMarkdown`, the `accept_markdown/` filters and the `accept-markdown` post type support feature keep their old names because sites depend on them. Single-file WordPress plugin that serves a public post as Markdown when the `Accept` header prefers `text/markdown`. Read `SPEC.md` before changing behaviour and `README.md` for how it works. Tests are black-box HTTP requests against a running site (`README.md` > Development > Tests). WordPress formatting; `composer lint` (PHPCS with WPCS, `phpcs.xml.dist`) must pass, and a deliberate exception gets `phpcs:ignore <sniff> -- <reason>`.

## Agent skills

### Issue tracker

Issues live in this repo's GitHub Issues, via the `gh` CLI. See `docs/agents/issue-tracker.md`.

### Triage labels

Default vocabulary: `needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`. See `docs/agents/triage-labels.md`.

### Domain docs

Single-context: `GLOSSARY.md` and `docs/adr/` at the repo root, created lazily. See `docs/agents/domain.md`.
