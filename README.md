# Agent Post Text

> **Deprecated.** This plugin is replaced by [Waygate](https://github.com/imagewize/waygate) 1.6.0 or later,
> which provides `waygate/update-post-text`: the same dry-run-first edit, with whole-text-run
> matching, sanitized replacements, and only pages and posts editable by default. Install Waygate,
> point your agents at the new ability and deactivate this plugin. The repository is archived.

Registers one WordPress ability, `agent/update-post-text`: a **dry-run-first find/replace on the
visible text of a post**, made for AI agents (and careful humans).

Pairs with [Waygate](https://github.com/imagewize/waygate) (patterns and pages) and the WordPress
Abilities API / MCP adapter, so chat clients like Claude, Mistral and ChatGPT can edit copy without
ever touching block markup.

## Safety model

- **Dry run by default.** `apply: false` (the default) returns the planned changes without writing.
- **Text runs only.** Block comments, tags and attributes are never touched; `find` matches a whole
  text run between two tags (the same rule Waygate uses), never part of one.
- **Exactly one match.** A `find` that matches zero or multiple text runs fails instead of guessing.
- **Published posts are refused** unless `allow_published: true` is passed explicitly. Dry runs are
  always allowed.
- **Per-post capability check.** The caller needs `edit_post` for that specific post, re-checked
  inside the execute callback, so PHP and WP-CLI callers cannot bypass it.
- **Plain text only.** Replacement text is plain; markup cannot be injected.
- **Revisions.** WordPress saves a revision on apply; roll back by restoring it.
- **Sequential caveat.** Replacements apply in order; if a later `find` matches text an earlier
  `replace` just inserted, the ability fails with `agent_post_text_ambiguous` rather than corrupting.

## Ability contract

Input: `post_id` (integer), `replacements` (array of `{ find, replace }`), `apply` (boolean,
default false), `allow_published` (boolean, default false).

Output: `applied`, `post_id`, `status`, `changes` (array of `{ before, after }`), and
`revisions_enabled` on apply.

Run it over REST:

```bash
curl -u "user:application password" -X POST \
  https://example.com/wp-json/wp-abilities/v1/abilities/agent/update-post-text/run \
  -H "Content-Type: application/json" \
  -d '{"post_id":42,"replacements":[{"find":"Old copy","replace":"New copy"}]}'
```

Review the `changes` array, then call again with `"apply": true`.

## Requirements

- WordPress 6.9+ (Abilities API), PHP 8.0+.
- A caller with `edit_post` rights and, for REST, an application password.

## Installation

Upload the zip from Releases, or clone into `wp-content/plugins/agent-post-text`, then activate.
Verify with `GET /wp-json/wp-abilities/v1/abilities` after activation.

## Not covered

Product short descriptions and prices are not `post_content`; use the canonical WooCommerce
abilities (WooCommerce 10.9+) for those.

## License

GPL-2.0-or-later. See `LICENSE.md`.
