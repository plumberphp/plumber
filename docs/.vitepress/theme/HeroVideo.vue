<script setup lang="ts">
import { withBase } from 'vitepress'
import { onBeforeUnmount, onMounted, ref } from 'vue'

// Scroll drives the clip: the stage sticks below the nav while its track scrolls past, and the track's
// progress (0..1) becomes the video's time. The file is all-keyframe H.264, so any frame seeks
// instantly in both directions; it is fetched whole (as a blob) once the track nears the viewport, so
// seeking never waits on range requests. Reduced motion skips all of it and shows the end card.
const track = ref<HTMLElement>()
const stage = ref<HTMLElement>()
const video = ref<HTMLVideoElement>()

const FRAME = 1 / 24
let target = 0
let shown = 0
let raf = 0
let objectUrl: string | undefined
let observer: IntersectionObserver | undefined
let controller: AbortController | undefined

function progress(): number {
  const box = track.value?.getBoundingClientRect()
  const sticky = stage.value
  if (!box || !sticky) {
    return 0
  }

  const top = Number.parseFloat(getComputedStyle(sticky).top) || 0
  const range = box.height - sticky.offsetHeight

  return range > 0 ? Math.min(1, Math.max(0, (top - box.top) / range)) : 0
}

// Eases toward the scroll position and issues at most one seek at a time: queued seeks stutter.
function frame(): void {
  raf = 0
  const element = video.value
  if (!element || !Number.isFinite(element.duration)) {
    return
  }

  shown += (target - shown) * 0.25
  if (Math.abs(target - shown) < 0.0005) {
    shown = target
  }

  const time = shown * Math.max(0, element.duration - FRAME)
  if (!element.seeking && Math.abs(element.currentTime - time) >= FRAME / 2) {
    element.currentTime = time
  }

  if (shown !== target || element.seeking || Math.abs(element.currentTime - time) >= FRAME / 2) {
    raf = requestAnimationFrame(frame)
  }
}

function update(): void {
  target = progress()
  track.value?.style.setProperty('--progress', target.toFixed(4))
  raf ||= requestAnimationFrame(frame)
}

async function load(element: HTMLVideoElement): Promise<void> {
  controller = new AbortController()
  const source = withBase('/media/intro.mp4')
  try {
    const response = await fetch(source, { signal: controller.signal })
    objectUrl = URL.createObjectURL(await response.blob())
    element.src = objectUrl
  } catch {
    if (controller.signal.aborted) {
      return
    }

    element.src = source // streamed: seeks wait on the network, but still work
  }

  element.addEventListener('loadeddata', update, { once: true })
  element.load()
}

onMounted(() => {
  const element = video.value
  if (!element || matchMedia('(prefers-reduced-motion: reduce)').matches) {
    return
  }

  observer = new IntersectionObserver(
    ([entry]) => {
      if (entry?.isIntersecting) {
        observer?.disconnect()
        void load(element)
      }
    },
    { rootMargin: '100% 0px' },
  )
  observer.observe(element)
  addEventListener('scroll', update, { passive: true })
  addEventListener('resize', update, { passive: true })
  update()
})

onBeforeUnmount(() => {
  observer?.disconnect()
  controller?.abort()
  removeEventListener('scroll', update)
  removeEventListener('resize', update)
  cancelAnimationFrame(raf)
  if (objectUrl) {
    URL.revokeObjectURL(objectUrl)
  }
})
</script>

<template>
  <section ref="track" class="hero-video">
    <div ref="stage" class="stage">
      <div class="glow" aria-hidden="true" />
      <div class="frame">
        <video
          ref="video"
          muted
          playsinline
          disablepictureinpicture
          preload="none"
          width="1280"
          height="720"
          :poster="withBase('/media/intro-start.webp')"
          aria-label="Animation: a plumber fixes red failing code into green passing code, then presents Plumber PHP: Fast. Easy. Stable."
        />
        <img
          class="still"
          loading="lazy"
          :src="withBase('/media/intro-poster.webp')"
          width="1280"
          height="720"
          alt="A plumber presents Plumber PHP: Fast. Easy. Stable."
        />
      </div>
      <div class="bar" aria-hidden="true" />
    </div>
  </section>
</template>

<style scoped>
/* The track's height is the scroll distance the clip plays over. */
/*
 * The stage is viewport-tall with the clip centred, so before it pins the clip sits half the spare height
 * below the hero: a blank band on tall screens. Pull the track up by that spare half, keeping --lead between
 * the hero and the clip; pinned, the clip stays centred. Clip height: the frame's width at 16:9, plus the
 * stage's gap and the 3px bar.
 */
.hero-video {
  --progress: 0;
  --clip: calc(min(100vw - 48px, 960px) * 9 / 16 + 23px);
  --lead: clamp(24px, 5svh, 64px);
  position: relative;
  height: 260svh;
  margin-top: calc(-1 * max(0px, (100svh - var(--vp-nav-height) - var(--clip)) / 2 - var(--lead)));
}

.stage {
  position: sticky;
  top: var(--vp-nav-height);
  display: grid;
  place-items: center;
  align-content: center;
  gap: 20px;
  height: calc(100svh - var(--vp-nav-height));
  padding: 0 24px;
  pointer-events: none; /* its empty top overlaps the hero's buttons (see .hero-video's margin) */
  overflow: hidden;
  isolation: isolate;
}

/* The glow shares the clip's grid cell, centred behind it, and opens up as it plays. */
.glow {
  grid-area: 1 / 1;
  align-self: center;
  justify-self: center;
  width: min(125%, 1250px);
  height: 160%;
  z-index: -1;
  background:
    radial-gradient(ellipse 50% 50% at 50% 50%, rgba(41, 148, 210, 0.6), rgba(41, 148, 210, 0.22) 55%, transparent 72%),
    radial-gradient(ellipse 28% 34% at 74% 66%, rgba(176, 116, 60, 0.42), transparent 100%),
    radial-gradient(ellipse 28% 34% at 26% 34%, rgba(60, 82, 114, 0.38), transparent 100%);
  filter: blur(48px);
  opacity: calc(0.65 + var(--progress) * 0.35);
  transform: scale(calc(0.9 + var(--progress) * 0.2));
}

.frame {
  grid-area: 1 / 1;
  width: min(100%, 960px);
  border-radius: 18px;
  padding: 1px;
  background: linear-gradient(135deg, rgba(90, 174, 224, 0.9), rgba(60, 82, 114, 0.35) 50%, rgba(176, 116, 60, 0.6));
  box-shadow:
    0 24px 64px rgba(31, 58, 104, 0.28),
    0 0 0 1px rgba(255, 255, 255, 0.04);
  transform: scale(calc(0.92 + var(--progress) * 0.08));
  will-change: transform;
}

video,
.still {
  display: block;
  width: 100%;
  height: auto;
  border-radius: 17px;
  background: #2b2b2b;
}

.still {
  display: none;
}

.bar {
  grid-area: 2 / 1;
  width: min(40%, 240px);
  height: 3px;
  border-radius: 3px;
  background: linear-gradient(90deg, var(--vp-c-brand-2), var(--vp-c-brand-3)) left / calc(var(--progress) * 100%) 100%
    no-repeat var(--vp-c-default-soft);
}

@media (prefers-reduced-motion: reduce) {
  .hero-video {
    height: auto;
    margin-top: 0;
  }

  .stage {
    position: static;
    height: auto;
    padding: 24px 24px 64px;
  }

  .frame {
    transform: none;
  }

  video,
  .bar {
    display: none;
  }

  .still {
    display: block;
  }
}
</style>
