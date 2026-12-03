---
name: psalm
description: Use when running Psalm, fixing its ERROR or SECURITY (taint) issues, writing Psalm type annotations (generics, array shapes, assertions), editing psalm.xml, or checking whether a Psalm result is a bug.
---

# Psalm

The Psalm of the project ships the skill for its version. Before anything else, read it and follow it:

1. `vendor/vimeo/psalm/skills/psalm/SKILL.md`, in the directory of the project's `composer.json`.
2. Else `vendor-bin/*/vendor/vimeo/psalm/skills/psalm/SKILL.md` or `tools/*/vendor/vimeo/psalm/skills/psalm/SKILL.md`.
3. In a checkout of Psalm itself (its `composer.json` is `vimeo/psalm`), `skills/psalm/SKILL.md`.

The paths in it (`scripts/…`, `references/…`) are relative to its directory, not to the directory of this file.

If there is none, the project has no Psalm (with the user's agreement, install it with the `psalm_install` tool, or
`composer require --dev vimeo/psalm`), a PHAR, or a Psalm before 7.17: use `vendor/bin/psalm --help`, and the docs at https://psalm.dev/llms.txt.
