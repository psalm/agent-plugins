---
name: psalm
description: Use when running Psalm, fixing its ERROR or SECURITY (taint) issues, writing Psalm type annotations (generics, array shapes, assertions), editing psalm.xml, or checking whether a Psalm result is a bug.
---

# Psalm

Psalm ships the skill for its own version. Before anything else, run this in the directory of the project, with the
directory of this file for `<dir>`:

```bash
php <dir>/../../scripts/server.php skill
```

It prints the path of the skill of the Psalm that the project uses: read that file and follow it. The paths in it
(`scripts/…`, `references/…`) are relative to its directory, not to the directory of this file. If you can't run `php`
here, look for `vendor/vimeo/psalm/skills/psalm/SKILL.md` in the project, then below `vendor-bin/*/` and `tools/*/`; in a
checkout of Psalm itself, it is `skills/psalm/SKILL.md`.

Without a skill, it prints why:

- The project has no Psalm: with the user's agreement, install it with the `psalm_install` tool, or
  `composer require --dev vimeo/psalm`, then `composer exec psalm -- --init` if there is no `psalm.xml` or `psalm.xml.dist`.
  Then run the command above again.
- It has a PHAR, or a Psalm before 7.18: use the `psalm_*` tools if they work, else that Psalm with `--help`, and the
  docs at https://psalm.dev/llms.txt (`--explain=<IssueType>` prints those of an issue from Psalm 7.22). INFO issues are
  bugs too: fix those of the files you change (`--show-info=true` prints them, with those of an
  existing baseline, which can stay). Ask the user before you add a
  `@psalm-suppress` or a baseline entry, or raise `errorLevel`.
