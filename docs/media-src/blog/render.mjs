// Renders the blog's SVG art (docs/media-src/blog/<slug>/<name>.svg) into the images the site serves:
//
//   docs/public/media/blog/<slug>/<name>-<width>.avif|webp   responsive variants for <BlogImage> (<picture> srcset)
//   docs/public/media/blog/<slug>/og.jpg                      1200×630 link preview (LinkedIn, X, Slack…): the cover
//                                                             with the post's title over it
//   docs/.vitepress/theme/blog-images/<slug>.json             the manifest: size, widths, average colour and a blurred
//                                                             24 px preview (one file per post, so branches never
//                                                             conflict)
//
// resvg draws the SVG with the fonts below (never the system's, so every machine renders the same pixels);
// ImageMagick encodes. Run from the repository root after adding or changing art:
//
//   node docs/media-src/blog/render.mjs            every post, and the site's own preview (docs/media-src/og.svg →
//                                                  docs/public/og.jpg, the og:image of every page but a post)
//   node docs/media-src/blog/render.mjs <slug>…    only these
//
// Outputs are committed, like docs/public/media's videos: CI never renders.
import { execFileSync } from 'node:child_process'
import { existsSync, mkdirSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

import { Resvg } from '@resvg/resvg-js'

const root = new URL('../../..', import.meta.url).pathname
const sources = join(root, 'docs/media-src/blog')
const output = join(root, 'docs/public/media/blog')
const manifests = join(root, 'docs/.vitepress/theme/blog-images')
// Static instances of the tour's variable fonts (resvg draws a variable font at its default weight only), cut with
// fontTools: uvx --from fonttools fonttools varLib.instancer ../tour/fonts/Figtree.ttf wght=800 -o Figtree-800.ttf
const fontDir = join(root, 'docs/media-src/blog/fonts')
const fontFiles = readdirSync(fontDir).filter(f => f.endsWith('.ttf')).map(f => join(fontDir, f))

// Widths the browser picks from (srcset); a variant wider than twice the art's own width adds bytes, no detail.
const widths = [640, 1280, 1920]
const og = { width: 1200, height: 630 }

const render = (svg, width) =>
  new Resvg(svg, {
    fitTo: { mode: 'width', value: width },
    font: { fontFiles, loadSystemFonts: false, defaultFontFamily: 'Figtree', sansSerifFamily: 'Figtree', monospaceFamily: 'JetBrains Mono' },
  }).render()

const encode = (png, format, file) => {
  const quality = { avif: '52', webp: '82', jpg: '86' }[format]
  execFileSync('magick', [`png:-`, '-strip', '-quality', quality, file], { input: png })
}

// The placeholder shown while an image loads: the art's average colour.
const averageColor = (svg) => {
  const { pixels } = render(svg, 16)
  const sum = [0, 0, 0]
  let count = 0
  for (let i = 0; i < pixels.length; i += 4) {
    if (pixels[i + 3] === 0) continue
    for (let c = 0; c < 3; c++) sum[c] += pixels[i + c]
    count++
  }
  return `#${sum.map(v => Math.round(v / Math.max(count, 1)).toString(16).padStart(2, '0')).join('')}`
}

// The blurred preview shown while an image loads (BlogImage.vue): the art 24 px wide as an inline WebP, a few hundred
// bytes in the page's data, drawn scaled up and blurred until the real image fades in over it.
const placeholder = (svg) => {
  const png = render(svg, 24).asPng()
  const webp = execFileSync('magick', ['png:-', '-strip', '-quality', '40', 'webp:-'], { input: png })
  return `data:image/webp;base64,${webp.toString('base64')}`
}

const viewBox = (svg, file) => {
  const match = svg.match(/viewBox="\s*[-\d.]+[\s,]+[-\d.]+[\s,]+([\d.]+)[\s,]+([\d.]+)\s*"/)
  if (!match) throw new Error(`${file}: the root <svg> needs a viewBox="0 0 <width> <height>"`)
  return { width: Math.round(Number(match[1])), height: Math.round(Number(match[2])) }
}

const escapeXml = text => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')

// The post's title, from its frontmatter (docs/blog/<slug>.md).
const titleOf = (slug) => {
  const post = join(root, 'docs/blog', `${slug}.md`)
  const line = existsSync(post) ? readFileSync(post, 'utf8').match(/^title:\s*(.+)$/m) : null
  if (!line) throw new Error(`docs/blog/${slug}.md needs a title: in its frontmatter for the link preview`)
  const title = line[1].trim()
  if (/^[>|]/.test(title)) throw new Error(`docs/blog/${slug}.md: write the title on one line, not as a block scalar`)
  return title.replace(/^(['"])(.*)\1$/, '$2')
}

// Greedy wrap at roughly the width Figtree Bold 60px fills in 1040px; at most three lines.
const wrap = (text, perLine = 30, maxLines = 3) => {
  const lines = ['']
  for (const word of text.split(/\s+/)) {
    const last = lines.length - 1
    if (lines[last] === '' || `${lines[last]} ${word}`.length <= perLine) {
      lines[last] = lines[last] === '' ? word : `${lines[last]} ${word}`
    } else {
      lines.push(word)
    }
  }
  if (lines.length > maxLines) {
    lines.length = maxLines
    lines[maxLines - 1] = `${lines[maxLines - 1].replace(/[\s,.;:]+$/, '')}…`
  }
  return lines
}

// The link preview: the cover, darkened at the bottom, the title over it and the site's name.
const ogSvg = (coverPng, title) => {
  const lines = wrap(title)
  const lineHeight = 70
  const top = og.height - 84 - lines.length * lineHeight
  return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${og.width} ${og.height}" width="${og.width}" height="${og.height}">
  <defs>
    <linearGradient id="shade" x1="0" y1="0" x2="0" y2="1">
      <stop offset="0.25" stop-color="#0c1a2b" stop-opacity="0"/>
      <stop offset="1" stop-color="#0c1a2b" stop-opacity="0.92"/>
    </linearGradient>
  </defs>
  <image href="data:image/png;base64,${coverPng.toString('base64')}" width="${og.width}" height="${og.height}" preserveAspectRatio="xMidYMid slice"/>
  <rect width="${og.width}" height="${og.height}" fill="url(#shade)"/>
  ${lines.map((line, i) => `<text x="80" y="${top + (i + 1) * lineHeight - 12}" font-family="Figtree" font-weight="800" font-size="60" fill="#ffffff">${escapeXml(line)}</text>`).join('\n  ')}
  <text x="80" y="${og.height - 44}" font-family="Figtree" font-weight="600" font-size="26" fill="#8fc6ec">plumberphp.dev/blog</text>
</svg>`
}

const only = process.argv.slice(2)
const slugs = readdirSync(sources, { withFileTypes: true })
  .filter(entry => entry.isDirectory() && entry.name !== 'fonts' && (only.length === 0 || only.includes(entry.name)))
  .map(entry => entry.name)

for (const missing of only.filter(slug => !slugs.includes(slug))) {
  throw new Error(`no art in docs/media-src/blog/${missing}/`)
}

if (only.length === 0) {
  const logo = readFileSync(join(root, 'docs/public/logo.png')).toString('base64')
  const svg = readFileSync(join(root, 'docs/media-src/og.svg'), 'utf8').replace('href="logo.png"', `href="data:image/png;base64,${logo}"`)
  encode(render(svg, og.width).asPng(), 'jpg', join(root, 'docs/public/og.jpg'))
}

for (const slug of slugs) {
  const out = join(output, slug)
  rmSync(out, { recursive: true, force: true })
  mkdirSync(out, { recursive: true })
  const manifest = {}

  const files = readdirSync(join(sources, slug)).filter(file => file.endsWith('.svg')).sort()
  if (!files.includes('cover.svg')) throw new Error(`docs/media-src/blog/${slug}/ needs a cover.svg (viewBox 0 0 1200 630)`)

  for (const file of files) {
    const name = file.replace(/\.svg$/, '')
    const svg = readFileSync(join(sources, slug, file), 'utf8')
    const size = viewBox(svg, `${slug}/${file}`)
    const fitting = widths.filter(w => w <= size.width * 2)
    const variants = fitting.length > 0 ? fitting : [widths[0]]

    for (const width of variants) {
      const png = render(svg, width).asPng()
      encode(png, 'avif', join(out, `${name}-${width}.avif`))
      encode(png, 'webp', join(out, `${name}-${width}.webp`))
    }

    if (name === 'cover') {
      if (size.width * og.height !== size.height * og.width) {
        throw new Error(`${slug}/cover.svg must be 1200×630 (1.91:1), the link preview's shape; it is ${size.width}×${size.height}`)
      }
      const cover = render(svg, og.width).asPng()
      const preview = new Resvg(ogSvg(cover, titleOf(slug)), {
        font: { fontFiles, loadSystemFonts: false, defaultFontFamily: 'Figtree' },
      }).render().asPng()
      encode(preview, 'jpg', join(out, 'og.jpg'))
    }

    manifest[name] = { ...size, widths: variants, color: averageColor(svg), placeholder: placeholder(svg) }
    console.log(`${slug}/${name}: ${size.width}×${size.height}, ${variants.join('/')}w${name === 'cover' ? ', og.jpg' : ''}`)
  }

  mkdirSync(manifests, { recursive: true })
  writeFileSync(join(manifests, `${slug}.json`), `${JSON.stringify(manifest, null, 2)}\n`)
}
