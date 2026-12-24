---
name: psalm
description: Use when running Psalm, fixing its ERROR or SECURITY (taint) issues, writing Psalm type annotations (generics, array shapes, assertions), editing psalm.xml, or checking whether a Psalm result is a bug.
---

# Psalm

Psalm ships the skill for its own version. Before anything else, read the first of these that exists, and follow it:

1. `skills/psalm/SKILL.md`, in a checkout of Psalm itself (its `composer.json` is `vimeo/psalm`).
2. `vendor/vimeo/psalm/skills/psalm/SKILL.md`, in the directory of the project's `composer.json`. If that file sets
   `config.vendor-dir`, look there instead of in `vendor/`.
3. `vimeo/psalm/skills/psalm/SKILL.md` in `vendor-bin/*/vendor/`, `tools/*/vendor/` or `tools/vendor/`.
4. The same path in the global vendor directory, which `composer global config vendor-dir --absolute` prints.

The paths in it (`scripts/…`, `references/…`) are relative to its directory, not to the directory of this file.

If none exists:

- The project has no Psalm: with the user's agreement, install it with the `psalm_install` tool, or
  `composer require --dev vimeo/psalm` and `vendor/bin/psalm --init`. Then read the skill it ships.
- It has a PHAR (`php psalm.phar`), or a Psalm before 7.18: use the `psalm_*` tools if you have them, else
  `--help` and `--explain=<IssueType>` of that Psalm, and the docs at https://psalm.dev/llms.txt. INFO issues are bugs
  too: fix those of the files you change (`--show-info=true` prints them). Ask the user before you add a
  `@psalm-suppress` or a baseline entry, or raise `errorLevel`.
