---
name: plumber-blog
description: Writes and illustrates a post for the Plumber PHP blog (plumberphp.dev/blog) - frontmatter with publishedAt, SVG cover and figures rendered to AVIF/WebP and a link-preview JPEG, code imported from tested examples, the budget and build gates. Use when the user asks for a blog post, article, announcement or release write-up, wants a cookbook recipe told as a story, or asks to fix, retitle, re-date or re-illustrate an existing post.
---

# plumber-blog

A post is a story with a point: one problem, why it is hard, how Plumber PHP solves it, with real code. The
cookbook (`docs/cookbook/`) answers "how"; a post earns its place by the "why" and by what goes wrong without it.
Link the recipe; don't copy it.

## 1. Files

| What | Where |
|---|---|
| Post | `docs/blog/<slug>.md`, served at `/blog/<slug>` |
| Art (source) | `docs/media-src/blog/<slug>/cover.svg` + one SVG per figure |
| Art (served, generated) | `docs/public/media/blog/<slug>/*.{avif,webp}`, `og.jpg`; manifest `docs/.vitepress/theme/blog-images/<slug>.json` |

`<slug>`: lowercase kebab, 3-6 words, the post's subject (`two-buyers-one-unit`), never a date. It is the URL
forever: changing it later needs a `redirects` entry in `docs/.vitepress/config.ts`.

## 2. Frontmatter

```yaml
---
title: Two buyers, one unit left                 # ≤ 65 chars, sentence case: the H1, <title>, og:title
description: "One unit in stock, two orders …"   # 120-160 chars, plain: meta description, preview, list, llms.txt
publishedAt: 2026-12-20                          # required, YYYY-MM-DD: sorts the list, article:published_time
updatedAt: 2026-12-28                            # optional, only for a change a reader would care about
author: Nandor Dudas                             # optional, this is the default
tags: [database, concurrency]                    # 1-4, lowercase kebab, reuse existing tags (grep docs/blog)
coverAlt: "Two pipes feeding one valve …"        # what the cover shows, for screen readers and previews
---
```

Nothing else: the layout, sidebar, canonical URL, Open Graph, `article:*`, X card, JSON-LD `BlogPosting`, the
Atom feed and the analytics events are all derived from these fields (`docs/.vitepress/blog.ts`). Never add
`head:` tags by hand.

## 3. Body

- No `# H1`: the layout renders the title over the cover. Open with a two- or three-sentence lede that states
  the problem in the reader's terms, then `##` sections (they build the outline), `###` sparingly.
- 700-1,500 words (`bin/docs-budget.php` fails a page over 1,500). Short paragraphs; one idea each.
- Voice: the author's, first person singular in announcements, "you" elsewhere. Plain verbs, concrete numbers,
  no hype ("blazing", "powerful", "seamless", "simply"), no rhetorical questions as headings. British/US spelling
  as the docs use (US).
- Code is the truth. Every PHP sample is either imported from a tested example,
  `<<< @/examples/app/src/…#region{php}` (add `// #region name` / `// #endregion name` markers to the example if
  the region doesn't exist, and run its tests), or typed and at most 15 lines (the budget gate). Read the code
  behind every claim; never invent API. Show the failure too: the race, the replay, the memory curve.
- Links by served path (`/cookbook/reserve-stock`, `/database/transactions`), never relative to the file. End with
  where to go next: the recipe, the package page, the example's source on GitHub.
- Figures: `<BlogImage id="<slug>/<name>" alt="…" caption="…" />`, one per idea a picture explains better
  than prose (a timeline, a flow, a before/after). An existing diagram: `<ArchifyDiagram name="…" />`.

## 4. Art

SVG, hand-written, flat vector, drawn in the plumbing vocabulary the brand comes from: pipes with rounded caps,
elbows, tees, valves, gauges, drops. One clear idea per image; no stock-art clichés (gears, rockets, light bulbs).

- Cover: `viewBox="0 0 1200 630"` (the link-preview shape; the renderer refuses any other). No text in it: the
  renderer writes the title onto `og.jpg`, and the page shows the title above it. Keep the subject inside the
  middle 1000×500, away from the bottom third: the link preview darkens it under the title.
- Figure: `viewBox="0 0 1200 H"`, any height. Labels in `font-family="Figtree"` (text) or
  `"JetBrains Mono"` (code), at least 24 units tall. Paint the background yourself (a full rect or rounded
  panel): the image sits on both the light and the dark theme.
- Palette (the plumber's shirt and the site's brand), nothing else:

| Name | Hex | Use |
|---|---|---|
| Night | `#0c1a2b` | dark backgrounds |
| Navy | `#1b2a3f` | panels, pipe shadows |
| Slate | `#3c5272` | secondary pipes, outlines |
| Shirt | `#2994d2` | the main pipe, focus |
| Sky | `#8fc6ec` | highlights, water |
| Mist | `#eaf3fa` | light backgrounds, label text on dark |
| Copper | `#b0743c` | fittings, the one warm accent (a fault, a lock, a moment) |
| Signal | `#e05a4f` | failure only (the race lost, the bad signature) |

Render, then look at every output before committing:

```sh
node docs/media-src/blog/render.mjs <slug>    # needs ImageMagick (magick) with AVIF and WebP
```

## 5. Gates

```sh
php bin/docs-budget.php                                  # ≤ 1,500 words, php blocks ≤ 15 lines, imports resolve
php .claude/skills/plumber-docs-sync/scripts/check-symbols.php   # no dead Plumber\… names
pnpm docs:build                                          # dead links fail the build
```

Then open `pnpm docs:dev` at `/blog/` and `/blog/<slug>` (agent-browser screenshot, light and dark, 390px and
1280px wide): the card, the cover, every figure, every code block. Any PHP you typed: run it against the packages.

## 6. Publishing

The site deploys only from a stable `v*` tag (AGENTS.md), so a post goes live with the next release. Set
`publishedAt` to that day before tagging. Commit as `docs(blog): <title in lower case>`. Never push or tag
without the user.
