// The blog's entry point for the theme: the post a page is, its neighbours, its images and its dates. Components
// use this (and post-list.ts for the whole list), never the frontmatter, blog.data.ts or the image manifests.
// Every page loads it, so it holds no list: config.ts puts a post and its neighbours in that post's frontmatter.
import { useData, withBase } from 'vitepress'
import { computed, type ComputedRef } from 'vue'

import type { Post } from '../blog'

export type { Post }

/** What config.ts (transformPageData) stores in a post's frontmatter under `blog`. */
export interface CurrentPost {
  post: Post
  older: Post | null
  newer: Post | null
}

/** A rendered image (docs/media-src/blog/render.mjs), as its manifest describes it. */
export interface ImageMeta {
  width: number
  height: number
  widths: number[]
  color: string
  /** A 24 px WebP data URI, shown blurred while the image loads (absent from a manifest rendered before it). */
  placeholder?: string
}

export interface BlogImage {
  width: number
  height: number
  color: string
  placeholder?: string
  /** The fallback `src`: the WebP closest to 1280 px. */
  src: string
  /** The widest WebP, for a link to the full-size image. */
  full: string
  avif: string
  webp: string
}

/**
 * A rendered image by id (`<slug>/<name>`). config.ts puts the images a page shows in its frontmatter
 * (`blogImages`): a post's own and its neighbours' covers, every cover on /blog/. A missing one fails the build,
 * naming the command that renders it.
 */
export function useImage(id: () => string): ComputedRef<BlogImage> {
  // The page's images as the component was created: a client-side navigation swaps the frontmatter before the old
  // page's components unmount, and they must not look themselves up in the next page's list.
  const images = useData().frontmatter.value.blogImages as Record<string, ImageMeta> | undefined
  return computed(() => {
    const [slug, name] = id().split('/')
    const meta = images?.[id()]
    if (meta === undefined) {
      throw new Error(`No rendered image "${id()}" for this page: a post shows its own images (docs/media-src/blog/${slug}/${name}.svg, rendered by node docs/media-src/blog/render.mjs ${slug})`)
    }

    const url = (width: number, format: 'avif' | 'webp'): string => withBase(`/media/blog/${slug}/${name}-${width}.${format}`)
    const srcset = (format: 'avif' | 'webp'): string => meta.widths.map(w => `${url(w, format)} ${w}w`).join(', ')
    const fallback = meta.widths.reduce((best, w) => Math.abs(w - 1280) < Math.abs(best - 1280) ? w : best)
    return { width: meta.width, height: meta.height, color: meta.color, placeholder: meta.placeholder, src: url(fallback, 'webp'), full: url(Math.max(...meta.widths), 'webp'), avif: srcset('avif'), webp: srcset('webp') }
  })
}

export const coverId = (post: Post): string => `${post.slug}/cover`

/** The post the current page is, with the ones published just before and after it; null off the blog's posts. */
export function useCurrentPost(): ComputedRef<CurrentPost | null> {
  const { frontmatter } = useData()
  return computed(() => (frontmatter.value.blog as CurrentPost | undefined) ?? null)
}

const day = new Intl.DateTimeFormat('en-US', { dateStyle: 'long', timeZone: 'UTC' })
const moment = new Intl.DateTimeFormat('en-US', { dateStyle: 'long', timeStyle: 'short', timeZone: 'UTC' })

/** "December 20, 2026", in UTC so the server render and the browser agree. */
export const formatDate = (iso: string): string => day.format(new Date(iso))

/** "December 24, 2026 at 9:00 AM UTC": when a scheduled post goes live. */
export const formatMoment = (iso: string): string => `${moment.format(new Date(iso))} UTC`

/** The name a post's cover carries through a page transition (view-transitions.ts), list card to article. */
export const coverTransition = (post: Post): string => `post-cover-${post.slug}`
