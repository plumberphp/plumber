# Media sources

Where the site's videos and the hero image come from. None of this is served (`srcExclude` in
`docs/.vitepress/config.ts`).

## `tour/`: the 16-second tour (`docs/public/media/tour.mp4`)

A [nippo](https://herringtondarkholme.github.io/nippo/) project: the video is hd code, every frame a
function of time, drawn on the GPU and encoded with ffmpeg. Needs hd 0.0.11+, ffmpeg and a GPU, so it is
rendered locally, not in CI.

```sh
cd docs/media-src/tour
hd fetch                                                   # nippo and its renderer
hd run --release -- check plumber                          # missing glyphs, text off screen
hd run --release -- still plumber --at 6500 --out f.png    # look at one frame
hd run --release -- render plumber --out ../../public/media/tour.mp4
hd run --release -- still plumber --at 15500 --out poster.png
magick poster.png -resize 1280x720 -quality 85 ../../public/media/tour-poster.webp
```

Scenes, text and code are in `src/plumber.hd`. Fonts: Figtree and JetBrains Mono (SIL OFL, licenses
beside them). `assets/guy.png` and `assets/duo.png` come from the intro scripts below.

## `intro/`: edits to the AI-made intro clip (`docs/public/media/intro.mp4`)

The clip has no source: its text was edited frame by frame. Python 3 with Pillow, NumPy and SciPy
(`uv run --with pillow --with numpy --with scipy python <script>`), ffmpeg and ImageMagick. The paths at
the top of each script are where it last ran: point them at your frames.

1. Frames: `ffmpeg -i intro-original.mp4 frames/%03d.png` (the original is the first version of
   `intro.mp4` in git history).
2. `render_code.py`: replaces the scrolling gibberish with `listing.php` (same scroll, red then green,
   behind the plumber and under the wipe).
3. `render_title.py` (`SRC`/`DST` env vars): replaces the baked-in title with "Plumber PHP".
4. Encode all-keyframe, which the scroll-driven player needs to seek:
   `ffmpeg -framerate 24 -i out/%03d.png -c:v libx264 -pix_fmt yuv420p -crf 30 -g 1 -bf 0 -an intro.mp4`
5. `cut.py`: the bearded plumber cut out of the last frame (`guy.png`); `duo.py`: him next to the mascot,
   the home hero (`docs/public/hero.webp` via `magick hero.png -quality 90 hero.webp`).
