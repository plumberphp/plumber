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
publishedAt: 2026-12-20                          # required: YYYY-MM-DD (midnight UTC) or 2026-12-24T09:00+01:00
updatedAt: 2026-12-28                            # optional, same format, only for a change readers care about
author: Nandor Dudas                             # optional, this is the default
tags: [database, concurrency]                    # 1-4, lowercase kebab, reuse existing tags (grep docs/blog)
coverAlt: "Two pipes feeding one valve …"        # what the cover shows, for screen readers and previews
references:                                      # required, 3-12: the post's knowledge base, most useful first
  - title: "RFC 9110, HTTP Semantics: 13. Conditional Requests"   # quote a title with a colon in it
    url: https://www.rfc-editor.org/rfc/rfc9110#section-13        # https only; deep-link the exact section
    kind: rfc                                    # rfc | spec | docs | paper | book | article | code
    note: The rules for If-Match and If-None-Match, and when a server must answer 412.   # optional, ≤ 160
---
```

`references:` is what a reader opens next to go deeper: the standard itself (an RFC, a W3C/WHATWG/IETF spec, a
PHP RFC), the official docs (php.net, a PSR at php-fig.org, PostgreSQL's or Redis's manual, the package's own page
on plumberphp.dev), the paper or book a paradigm comes from, and a few strong write-ups. Primary sources first.
Open every URL (WebFetch) before listing it: no guessed anchors, no dead links, no paywalls. The page shows them
as "Further reading" under the post (linked from the byline's "N sources"), and the JSON-LD cites them.

Nothing else: the layout, sidebar, canonical URL, Open Graph, `article:*`, X card, JSON-LD `BlogPosting`, the
Atom feed and the analytics events are all derived from these fields (`docs/.vitepress/blog.ts`, which fails the
build on a missing or malformed one). Never add `head:` tags by hand.

`publishedAt` is also the schedule: until then a build leaves the post out entirely (no page, list entry, feed,
sitemap or search hit; `docs/.vitepress/blog-build.ts`), and once it passes the Blog workflow
(`.github/workflows/blog.yml`) redeploys within the hour. `pnpm docs:dev` shows scheduled posts with a badge
(`BLOG_PREVIEW=1`; `BLOG_PREVIEW=1 pnpm docs:build` for a full preview build, never deployed). A time without an
offset is refused.

## 3. Body

- The body starts with the title for the LLM copies (`/blog/<slug>.md`, `llms-full.txt`), the `title:` exactly;
  the page itself shows none of it (the build fails if it is missing or differs):

  ```md
  <llm-only>

  # Two buyers, one unit left

  </llm-only>
  ```

- No other `# H1`: the layout renders the title over the cover. Open with a two- or three-sentence lede that states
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
- The live site is the latest release tag with main's posts laid over it, so a post merged between releases
  sees the tag's pages and examples: link only to pages the tag has and import only regions it has
  (`git show <tag>:<path>`); otherwise wait for the release. Never link to a post scheduled after this one (it
  isn't built yet); either fails the deploy.
- Figures: `<BlogImage id="<slug>/<name>" alt="…" caption="…" />`, one per idea a picture explains better
  than prose (a timeline, a flow, a before/after); a captioned figure links to its full-size image. Only the post's own images (`<slug>` is this post's): the
  build gives each page just the images it shows. An existing diagram: `<ArchifyDiagram name="…" />`.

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

Images load lazily at the size the layout needs (srcset), over a blurred 24 px preview the renderer stores in
the manifest, and fade in once decoded; nothing to do in the post beyond `<BlogImage>`.

Render, then look at every output before committing:

```sh
node docs/media-src/blog/render.mjs <slug>    # needs ImageMagick (magick) with AVIF and WebP
```

### Interactive diagrams (archify)

Every post has at least one interactive archify diagram for the mechanism it explains (the flow, the race, the
lifecycle, the request through the layers): the reader explores it (pan, zoom, focus a node, its guided story),
where a figure shows one moment. Use the `archify` skill at its fullest: the `showcase` quality profile, a guided
story that walks the post's argument step by step, motion, cards on the nodes that matter, and source links to
the code (pinned to `meta.repository.revision`, like `docs/diagrams/*.json`).

- Source `docs/diagrams/blog/<slug>/<name>.json`, output `docs/public/diagrams/blog/<slug>/<name>.html`
  (`meta.output`), then archify's `finalize`; commit both and the `.finalize*`/`.delivery`/`.browser-check`
  files it writes next to the output, like the existing diagrams.
- Embed: `<ArchifyDiagram name="blog/<slug>/<name>" title="What it shows, in one line" />`. It loads lazily
  behind a skeleton; a scheduled post's diagrams are left out of the build until it goes live.
- `php .claude/skills/plumber-docs-sync/scripts/stale-diagrams.php blog/<slug>/<name>` must pass.
- A diagram complements the SVG figures; it doesn't replace the cover.

## 5. Gates

```sh
php bin/docs-budget.php                                  # ≤ 1,500 words, php blocks ≤ 15 lines, imports resolve
php .claude/skills/plumber-docs-sync/scripts/check-symbols.php   # no dead Plumber\… names
pnpm docs:build                                          # dead links fail the build
php .claude/skills/plumber-docs-sync/scripts/stale-diagrams.php  # diagram source links still point at the code
```

Then open `pnpm docs:dev` at `/blog/` and `/blog/<slug>` (agent-browser screenshot, light and dark, 390px and
1280px wide): the card, the cover, every figure, every code block. Any PHP you typed: run it against the packages.

## 6. Publishing

Merging to main publishes: a post already due goes live on that push, a future one at its `publishedAt` (the Blog
workflow deploys the latest release tag with main's `docs/blog`, `docs/public/media/blog` and
`docs/.vitepress/theme/blog-images` over it). Review on a branch; merge when it is ready. Commit as
`docs(blog): <title in lower case>`. Never push, merge to main or tag without the user.

## 7. Agents

- One post, in this session: the `blog-writer` agent (`.claude/agents/blog-writer.md`).
- Several in parallel, each on its own branch: `.claude/facade/blog.sh write <slug> "<brief>" [date]` (Facade; one
  worktree and branch `blog/<slug>` per post; `status`, `attach`, `tell`, `stop`). Review and merge each branch.
