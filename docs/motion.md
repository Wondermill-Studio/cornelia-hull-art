# Motion

Motion is part of the design system, beside type, colour and spacing
(`D-137`). This document says what it is built from, how a page or
component chooses and overrides it, and what is deliberately not built.

See it at `/styleguide#motion` (not in production): the tokens as the
active theme sets them, every preset with a Play button, and a playground
for trying other values.

## What does what

One mechanism per responsibility, the simplest that does the job.

| Responsibility                                                        | Mechanism                                                                           |
| --------------------------------------------------------------------- | ----------------------------------------------------------------------------------- |
| Durations, easings, distances, scale, rotation, perspective, spring   | CSS custom properties, `--motion-*`, beside the other theme tokens in `app.css`     |
| Hover, colour, focus and other changes of state                       | CSS transitions (`transition-*` utilities) on the tokens                            |
| Dialogs, sheets, menus, tooltips, the zoom, a view of a piece, a grid | CSS animations from `tw-animate-css` (`animate-in`, `animate-out`) on the tokens    |
| Transitions between public pages                                      | [Motion for React](https://motion.dev) (`motion` 15), in `resources/js/motion`      |
| A photograph swept in over another in a gallery tile, under a drag    | A CSS mask on one custom property; Motion's `animate` carries it when the drag ends |
| The presets and playground in the styleguide                          | The same Motion code                                                                |
| Moving between pages, history, scroll                                 | Inertia, unchanged                                                                  |
| Reduced motion                                                        | CSS: the global rule in `app.css` (`D-050`). Script: an explicit gate, applied last |

No element is animated by two of these at once.

### The evaluation, with reasons

Measured against what is installed: React 19.3, Inertia 3.11, Tailwind
4.3, Radix (dialog 1.3), `tw-animate-css` 1.4.

- **Existing CSS transitions and animations.** Kept for everything a
  component does to itself. Radix waits for a CSS animation to end before
  it removes a closing dialog, so focus management, Escape and the
  semantics stay Radix's. CSS alone cannot animate a page that React has
  already removed, so it cannot do a page's exit.
- **The browser's View Transition API, through Inertia.** Inertia 3 has it
  built in (`viewTransition` on a link or visit; read in
  `node_modules/@inertiajs/core`). It costs no script and gives an exit for
  free, from a snapshot. Not chosen for page transitions because: Inertia
  does not apply it to Back and Forward (its history visits pass no
  `viewTransition`); the page cannot be used while a transition runs; it
  has no springs and no staggering without naming every element; and the
  typed, property-by-property overrides asked for would have to be
  rebuilt as a bridge from script to CSS variables, which is the custom
  framework to avoid. It remains the natural tool for one thing not built
  yet: a picture growing from its place in the gallery into the artwork
  page (see "Not built").
- **Motion's `AnimateView`** (new in Motion 15, on React's
  `<ViewTransition>`). Believed unsuitable, not tried: React starts view
  transitions for updates inside a transition, and Inertia swaps pages
  with `flushSync`.
- **Motion for React.** Chosen for page transitions. `AnimatePresence`
  keeps the page being left until its exit has played; variants, per-value
  transitions, springs and `custom` (for staggering) are the library's own
  way of expressing exactly the overrides asked for, so the layer here
  stays small. It works with the installed React and with Inertia's
  persistent layouts. Used with `LazyMotion` and the `m` components, and
  the animation features are loaded after the page (below).

**Cost.** Only public pages and the styleguide load Motion, in two parts
(`D-151`): 60.0 kB (22.2 kB gzipped) with the pages' shared code, holding
this layer, the `m` components and `AnimatePresence`; and 52.8 kB (20.8 kB
gzipped) of animation features, asked for once the page is on the screen.
Before `D-151` it was one chunk of 112.0 kB (41.5 kB gzipped), all of it
needed before a page showed. The studio loads neither (a browser test
reads the build's manifest and checks). The stylesheet grew from 96.6 to
99.1 kB (15.9 → 16.4 gzipped) with the motion tokens.

### Without the animation code

No page waits for the animation features, and none depends on them
(`resources/js/motion/ready.ts`). `LazyMotion` asks for them after the
first page is drawn. Until they arrive, and for good if the request
fails, the layer builds everything as it does for reduced motion: "as
laid out, at once". Pages are whole and change in one frame; nothing is
left invisible waiting for an entrance. When the features arrive, the
page on the screen is not rebuilt and does not move; the next change of
page animates. Two browser tests hold back, and refuse, the features'
file and go through several pages.

What still stands in front of a page is the 60 kB part: it is in the
same shared code as the public layout, and is as necessary to a page as
React or the layout itself. Loading `AnimatePresence` and the `m`
components late too was considered and not done: when they arrived the
page on the screen would have to be built again inside them (losing a
half-written message or the loaded batches of the gallery), or the first
change of page of every visit would go unanimated.

## Tokens

In `:root` in `resources/css/app.css`; a theme may set any of them in its
own stylesheet. Easings must be written as `cubic-bezier()`, durations in
`ms` or `s`, distances in `px`: the script layer reads the numbers.

| Token                                                  | Value                            | For                                                     |
| ------------------------------------------------------ | -------------------------------- | ------------------------------------------------------- |
| `--motion-duration-fast`                               | 150ms                            | Hover, colour, small menus                              |
| `--motion-duration-base`                               | 220ms                            | Dialogs, a picture changing; a page leaving             |
| `--motion-duration-slow`                               | 420ms                            | A page arriving                                         |
| `--motion-duration-slower`                             | 640ms                            | Long travel: the gallery rising, scenery settling       |
| `--motion-duration-theme`                              | 320ms                            | A change of look: the page fading to the new theme      |
| `--motion-stagger`                                     | 80ms                             | Between parts of a page that arrive in turn             |
| `--motion-ease-standard`                               | `cubic-bezier(0.4, 0, 0.2, 1)`   | Colour, opacity, changes in place                       |
| `--motion-ease-enter`                                  | `cubic-bezier(0.2, 0.7, 0.2, 1)` | Arriving (from the approved boards)                     |
| `--motion-ease-exit`                                   | `cubic-bezier(0.3, 0.6, 0.2, 1)` | Leaving (from the approved boards)                      |
| `--motion-distance-sm`, `-md`, `-lg`, `-xl`            | 8, 16, 40, 96px                  | How far things travel                                   |
| `--motion-scale-subtle`, `--motion-scale-reveal`       | 0.985, 0.94                      | Sizes things shrink to, or grow from                    |
| `--motion-rotate-turn`, `--motion-perspective`         | 14deg, 1400px                    | A pane turning into view, and the viewer's distance     |
| `--motion-spring-stiffness`, `--motion-spring-damping` | 260, 30                          | The default spring, where a preset or page asks for one |

The boards' transition ran for 0.6 to 1.2 seconds. The durations here are
shorter, as asked ("relatively brief"); the easings are the boards'.

**In CSS**, as utilities:

- `duration-fast`, `duration-base`, `duration-slow`, `duration-slower` for
  a transition. A `transition-*` utility without a duration already takes
  `fast` and `standard`.
- `animation-duration-fast` and so on for an `animate-in` or `animate-out`.
  Do not use `duration-*` there: on an element without a `transition-*`
  utility it makes every property transition. (Found the hard way: new
  gallery tiles slid in from the top and could not take focus.)
- `ease-standard`, `ease-enter`, `ease-exit` for either.

**In script**, `useMotionTokens()` (or `readMotionTokens(element)`) from
`@/motion` gives the same values as numbers. They are not written a second
time in TypeScript: where a token cannot be read, the fallback is "nothing
moves", not a copy of the design's values.

### The navigation's own timings

One component keeps timings that are not tokens, on purpose: the public
header's navigation (`SiteNav`). Its glow, bloom and charcoal rail were
tuned together by eye and approved as they are (`D-212`), and their values
fit none of the four durations nor the default spring. They are listed
here so that they are written down once; every easing is a token's.

| What                                               | Value                                | Where                                                                  |
| -------------------------------------------------- | ------------------------------------ | ---------------------------------------------------------------------- |
| The rail's spring, worked out by hand each frame   | stiffness 220, damping 24            | `SPRING_STIFFNESS`, `SPRING_DAMPING` in `components/site/site-nav.tsx` |
| The rail showing and going                         | opacity 220ms                        | `.site-nav__hover-rail`                                                |
| The glow fading where it stands                    | opacity 320ms                        | `.site-nav__active-aura`                                               |
| The glow gliding to the page just opened           | place and width 380ms, opacity 260ms | `.site-nav__active-aura--glide`                                        |
| The bloom on arrival, of the glow and of the words | 720ms                                | `.site-nav__bloom-pulse`, `.site-nav__link--arrived`                   |
| A link's words                                     | shadow 320ms, opacity 220ms          | `.site-nav__link`                                                      |
| The small glow behind the current link             | 360ms arriving, 320ms leaving        | `.site-nav__link--current::before`, `.site-nav__link::before`          |

The rules are in `resources/css/app.css`. Change a value there (or in
`site-nav.tsx`) and here together. Under reduced motion none of it moves.

The whole page fading from one look to the next, when a visitor changes
the theme, is not the navigation's: it is the browser's View Transition
API (`document.startViewTransition`, where the browser has it; without it
the look simply changes), timed by `--motion-duration-theme` above.
`tests/Browser/site-theme-fade.spec.ts` reads the time the browser
actually gives the old and the new page: 320 ms each.

## Presets

In `resources/js/motion/presets.ts`. Each has an arriving half (`enter`)
and a leaving half (`exit`), and says only how it differs from the
defaults (a plain fade: leave in `base`, arrive in `slow`).

| Preset       | Arriving                                                        | Leaving                   | Used by                                |
| ------------ | --------------------------------------------------------------- | ------------------------- | -------------------------------------- |
| `fade-rise`  | Fades in, rising 16px                                           | Fades out                 | The default: her pages, "not found"    |
| `rise`       | Fades in, rising 96px, over `slower`                            | Fades out, sinking 40px   | Gallery; home (rising 40px)            |
| `turn-left`  | Turns in from the left: 14° about its left edge, in perspective | Turns back the same way   | About                                  |
| `turn-right` | The same from the right                                         | The same                  | The commission request, when it exists |
| `reveal`     | Grows from 94% as it fades in; the parts follow in turn         | Fades, shrinking slightly | Artwork page                           |
| `fade`       | Fades in                                                        | Fades out                 | Available                              |
| `none`       | At once                                                         | At once                   | Available                              |

By default the page arriving waits until the page leaving has gone
(`wait`), so one fades out, then the other fades in.

## How a setting is worked out

Four layers, each overriding single properties of the one before:

```
global defaults  →  theme overrides  →  named preset  →  page or component
motionDefaults      themeMotion         motionPresets    publicPage({ transition }), <PageMotion enter exit>
```

It is a plain merge of small typed objects (`resolveTransition`), not an
engine. Reduced motion is not a layer: it is applied after all of them,
when the result becomes an animation, and nothing overrides it.

One half (`MotionHalf`) can set, all optional:

| Property                                  | Meaning                                                                                                                            |
| ----------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------- |
| `duration`                                | A duration token name, or seconds                                                                                                  |
| `easing`                                  | An easing token name, or the four numbers of a cubic Bézier                                                                        |
| `delay`                                   | Seconds before the half starts                                                                                                     |
| `stagger`                                 | Seconds between parts that take turns; the token if left out                                                                       |
| `wait`                                    | Arriving only: `false` to start while the other page is still leaving                                                              |
| `direction`, `distance`                   | The way it travels (`up` arrives from below, or leaves upward); a distance token or pixels                                         |
| `opacity`, `scale`                        | The far state: where an arriving part starts and a leaving part ends                                                               |
| `rotate`, `axis`, `perspective`, `origin` | Degrees (or `'turn'` / `'-turn'` for the token) about `x`, `y` or `z`; the viewer's distance; what it turns about, 0 to 1 each way |
| `spring`                                  | `true` for the token spring, or `{ stiffness, damping, mass }`. Opacity keeps the duration                                         |

### A page chooses

Every public page states its layout in one place, its `layout` property,
with `publicPage()` from `@/layouts/public-layout`. That is also where it
names its header, its scenery and its transition:

```tsx
Gallery.layout = publicPage({
    header: 'overlay',
    scenery: { scale: 1.035, y: -18 },
    transition: { preset: 'rise', scope: 'parts' },
});
```

Arriving and leaving are chosen separately, and a page overrides only
what it needs:

```tsx
publicPage(); // the default preset
publicPage({ transition: { preset: 'turn-left' } });
publicPage({ transition: { enter: 'rise', exit: 'fade' } });
publicPage({
    transition: {
        preset: 'rise',
        enter: { distance: 'lg', delay: 0.1 },
        exit: { duration: 0.3, easing: [0.4, 0, 1, 1] },
    },
});
publicPage({
    transition: { enter: { preset: 'turn-left', rotate: 8, spring: true } },
});
```

Pages that are one page to the visitor although their addresses differ
(the steps of one form, each with its own address) name a `group`:

```tsx
publicPage({ transition: { group: 'made-to-order' } });
```

Pages of the same component and the same group are then one page to the
transition, in place of the path of the address: going from one to
another plays no transition and the page is not built again. What the
page holds (a half-filled form) is kept when the visit asks Inertia for
that too (`preserveState: true`, or a form's own submission); an ordinary
link, Back and Forward make Inertia build the page's component again,
still without a transition, exactly as a gallery filter does today. A
page without a group is told apart by its path, as before.

When the choice depends on what the server sent, `layout` is a function of
the page's props. `pages/site/page.tsx` does this to give About its turn,
from a small map by address. A piece or an article naming one of the
presets later would work the same way: the server sends the name, the
page passes it on. Nothing in the studio or the database does that today.

### A page that moves as one, or in parts

- `scope: 'page'` (the default): the whole page fades and moves together.
  Nothing to do in the page.
- `scope: 'parts'`: the page marks what moves. `<PageMotion>` is a part
  that follows the page's transition; `order` gives its turn (each turn
  one stagger later) and `enter` / `exit` its own overrides.
  `<PageScenery>` is scenery that stays (below). Anything left unmarked
  does not animate at all.

```tsx
const quietly: MotionHalf = { scale: 1, direction: 'up', distance: 'sm' };

<PageMotion>…the picture: the page's reveal…</PageMotion>
<PageMotion order={1} enter={quietly}>…the words, after it…</PageMotion>
```

Pass override objects that keep their identity (constants), as above.

A frosted panel must itself be a part (`<Panel asChild><PageMotion
as="section">`), not sit inside one: the browser drops the blur behind a
panel while anything around it is partly transparent.

Outside a page transition (the styleguide) these components render plain
elements.

## How pages change

`PublicLayout` is a persistent Inertia layout: the header, `<main>` and
the footer are built once and stay while public pages change inside
`<main>`. They never animate and are never rebuilt (a browser test marks
them and finds the marks after five page changes).

`PageTransition`, inside `<main>`:

- **What counts as another page:** the page component and the path of
  the address. A gallery filter, more pieces, or a form coming back with
  errors keep both: the new data is shown at once and no transition plays.
  After a filter the gallery's grid alone fades in (CSS). Pages that name
  the same `group` ("A page chooses") count as one page whatever their
  paths.
- **The first page** of a visit is drawn as it is, with no entrance. It
  does not depend on an animation running to be visible.
- **Two pages at once.** The new page takes its place in the document
  immediately, so the document's height, the footer and the scroll position
  Inertia sets (the top, or the remembered place on Back) are right from
  the first frame. The page being left is taken out of the flow and held
  exactly where the visitor saw it, `inert` and hidden from assistive
  technology, until its exit ends; then it is removed.
- **While a request is slow** nothing has changed yet: the transition
  starts when the new page arrives, not when the link is pressed. The
  page stays in use and Inertia's progress bar shows.
- **Quick successive visits:** each page being left finishes its own exit
  and is removed; only the last one arrives.
- **Focus:** if focus was in the page that left, it moves to `<main>`, so
  the keyboard and a screen reader go on from the top of the new page.
  Focus in the header or footer stays put.
- **Scenery.** Home and gallery both open with the theme's `hero.webp`
  inside `SceneryStage` at matching framing and height (`clamp(34rem, 54vw, 56rem)`).
  Between two pages with scenery, the leaving scenery hides at once so only
  one copy of the scene is ever drawn, while the arriving scenery starts at
  the leaving one's resting place and settles smoothly to its own (drawing
  slightly nearer behind the gallery: scale 1.035, raised 18px, as on the
  boards). Arriving after a page without scenery it fades in; leaving for
  one it fades out with the page.

Page transitions exist on the public site only. The studio's layouts do
not load Motion, and its saving and unsaved-changes safeguards are
untouched.

Inertia notes the scroll position a tenth of a second after scrolling
stops. A visit begun and answered inside that tenth comes Back to the top.
That is Inertia's, with or without a transition.

### A page that is being left

A leaving page is still rendered for a moment after Inertia has moved on.
It keeps its own props, but `usePage()` inside it already describes the
new page: another address, and props the leaving page never asked for.
Three things keep that from doing harm.

**`useOwnPage()`, from `@/motion`, in place of `usePage()`.** The frame
that holds a page keeps the Inertia page it was made for: in step with
Inertia while it is the page of the address (a filter, a form coming
back), and held as it last was from the moment it is left.
`useOwnPage()` gives that page, with the same type as `usePage()`. In the
layout around the pages (header, footer) and outside a page transition it
is the current page, so a shared part can use it wherever it is placed.
The linter refuses `usePage` imported under `resources/js/pages/site`,
`resources/js/components/site` and `resources/js/components/exhibition`
(`no-restricted-imports`, in `vite.config.ts`) and names this hook. A real exception says why on the
line above: `// oxlint-disable-next-line no-restricted-imports -- reason`.
The only one is the sample page that makes the mistake on purpose.
`PageTransition` itself, the themed layout and the styleguide's own
sections are outside those folders and read the current page.

**A leaving page that fails is taken away, alone.** Each frame catches a
failure in its page (an error boundary, `PageBoundary`). While the page
is leaving, it is removed at once, React reports the error in the
console, and the page arriving, the header and the footer are untouched.
Without it one such failure emptied the whole document.

**A page of the address that fails is replaced inside its frame.** The
same boundary then shows what the layout gave `PageTransition` as
`fallback`: for public pages a sentence and the ways on
(`SitePageProblem`, [components.md](components.md)), so the header and
footer stay (`D-163`). The fallback sits in the page's own frame: it
leaves with the page's transition when the visitor goes on. When new
data arrives for the page it is built afresh, once: also when it was that
data which made it fail, since what a page kept from before no longer
fitting what arrived is the likeliest cause. If it fails again the
fallback stays. What it says
is the layout's to decide, not this layer's; without a `fallback` the
failure is passed on unchanged.

**A leaving page must start no visit.** It is `inert`, so a visitor
cannot press anything in it, but its scripts still run: an observer, a
timer, a request coming back. A visit it starts is applied by Inertia to
the page that has taken its place. `useIsLeavingPage()` from `@/motion`
says when a page is in that state; anything in a page that starts a
visit by itself checks it. The gallery does, for loading more pieces
(`D-152`). Found by the independent review's storm of links, Back and
Forward: a gallery on its way out loaded its next batch with
`preserveUrl`, and Inertia then showed the gallery under the address of
the piece that had replaced it, with the browser's history entry still
saying "piece", until the next full page load. It was this layer's
doing, not a race inside Inertia's router: with page transitions
bypassed, and under reduced motion, where no page is ever kept, the same
storm left address and page in agreement in every run (0 of 8 failed,
against 4 of 4 with the transition).

### The gallery's batches and Back

More pieces are loaded with an asynchronous partial visit that keeps the
address (`preserveUrl`). Inertia then leaves the browser's history entry
as it was, so the gallery writes the page as now shown into it after
each batch (`router.replace`, a client-side visit: no request, no
transition). Back from a piece restores every batch she had loaded and
her scroll position from that entry. Asynchronous, because an ordinary
visit for a batch cancelled the visit to a piece she chose meanwhile, and
Inertia cancels the batch by itself once the page has changed.

## Components

These take their timing from the tokens. None was rewritten.

| Component                                                  | Motion                                                                                                                                                                                                                                                                |
| ---------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Dialog, sheet (the phone menu, studio dialogs)             | Radix with `animate-in` / `animate-out`; `base`, sheet opening `slow`                                                                                                                                                                                                 |
| Dropdown menu, select, tooltip                             | The same, `fast`                                                                                                                                                                                                                                                      |
| Zoom on the artwork page                                   | Fades in and out, `base`                                                                                                                                                                                                                                              |
| Choosing another view of a piece, or dragging across it    | The gallery tile's sweep (`photoReveal`), the frame's height going with it to the new view's shape (`D-300`, components.md "The artwork page's picture")                                                                                                              |
| "Turn it over"                                             | The picture fades in, `base`                                                                                                                                                                                                                                          |
| Another featured piece on the home page                    | The picture fades in while the one before fades out; the words fade in, rising 8px; `base`                                                                                                                                                                            |
| The same, narrower than `lg`, to a taller or shorter piece | Put in order (components.md): taller, the panel eases to its height (`slow`), cross-fading meanwhile if the new picture fits, else after, then the words rise; shorter, the cross-fade, then the panel eases up (`slow`) as the words rise. Height by `motionAnimate` |
| Another photograph inside a gallery tile                   | A sweep that follows the drag: Motion, on one value, by `photoReveal` (see "A reveal that follows a drag")                                                                                                                                                            |
| Gallery after a filter; pieces added by "More pieces"      | The grid, or the new tiles, fade in, `slow`                                                                                                                                                                                                                           |
| Filter pills, links, buttons, category cards               | Transitions at the default (`fast`, `standard`)                                                                                                                                                                                                                       |
| The print panel on the artwork page ("Buy a print")        | Radix Collapsible with `animate-collapsible-down` / `-up`: the panel unfolds in place, `base`, `ease-enter`                                                                                                                                                           |
| The theme picker in the footer                             | A CSS transition: the pill grows from the dot (`clip-path`) as it fades in, `base`; back, `fast`                                                                                                                                                                      |

Not changed: toasts (Sonner animates itself with its own timing), the
spinner and the caret in the code field.

The theme picker's pill is the one piece here that script removes after a
CSS transition: it waits for the transition to end, and where the
element has no transition (reduced motion) it does not wait at all.

## A reveal that follows a drag

A gallery tile's photographs change by a sweep, not a fade
(`resources/js/components/exhibition/tile-photos.tsx`; what a visitor can
do is in [components.md](components.md), "Photographs inside a tile"). The
photograph coming in is laid over the one on show and seen through a
mask, `.photo-reveal` in `app.css`: a linear gradient whose soft edge
crosses the frame, from the right for the next photograph and from the
left for the previous.

How far it has crossed is **one number**, from 0 (nothing of it) to 1
(all of it): a Motion `MotionValue` that writes itself to the frame as
the custom property `--photo-reveal`. The edge travels the frame's width
and the feather's, so nothing of the photograph shows at 0 and nothing
of the feather is left at 1.

- **While a pointer drags**, the number is the pointer's distance from
  where it went down, as a part of the frame's width. It is set from the
  pointer's own events. React draws only when a photograph joins or
  leaves the frame (the drag recognised, the neighbour changing as the
  drag goes back through where it began, the end), never for a movement.
- **When the drag is let go**, Motion's `animate` carries the same number
  on to 1, or back to 0, from wherever it is.
- **A dot or a key** is the same sweep from 0 to 1.
- **A sweep still under way** when another begins (a key, a dot, a new
  drag) is finished at once: there is never more than one photograph
  coming in over the one on show.

Its numbers are `photoReveal`, in `resources/js/motion/presets.ts`
beside the presets (it is not a page transition, so it is not one of
them):

| Setting     | Value   | Meaning                                                                                                                                  |
| ----------- | ------- | ---------------------------------------------------------------------------------------------------------------------------------------- |
| `softness`  | 0.3     | The feathered edge's width, as a part of the frame's width. Sent to CSS as `--photo-reveal-soft`.                                        |
| `threshold` | 0.3     | How far across the frame a drag must go to be kept.                                                                                      |
| `flick`     | 0.5     | Pixels a millisecond. Let go this fast or faster, a drag is kept however short; this fast the other way, it is undone however long.      |
| `duration`  | `slow`  | A whole sweep, edge to edge: a duration token, or seconds. A settle takes the part of it that is left to cross.                          |
| `least`     | 0.5     | The least part of `duration` a settle takes, so that a short way left is not a jump.                                                     |
| `easing`    | `enter` | An easing token, or the four numbers of a cubic Bézier.                                                                                  |
| `catchUp`   | `fast`  | A photograph that arrives after the drag began comes up to the pointer over this long instead of appearing under it: a token or seconds. |

The 10 pixels that make a movement a drag, and the 100 ms a pointer may
rest before it is let go and still count as flicked, are the gesture's
own and stay in the component. A gallery tile with one photograph uses the
same 10 pixels: a sideways drag across its picture is not a click there
either, though nothing moves (`useDragIsNotAClick`).

`animate` is part of the animation features loaded after the page
(`motionAnimate()` from `@/motion` gives it, or nothing until it has
arrived). Until then, and under reduced motion, a photograph changes at
once: a drag far enough changes it when it is let go, with nothing drawn
in between.

This is the one gesture, written where it is used. There is no gesture
engine, and `photoReveal` is not a layer of the page transitions'
inheritance: a theme changes its timing through the `--motion-*` tokens
it names.

## Arrival: the first load only

`resources/views/arrival.blade.php`, over a themed page while it is put
together for the first time (`D-303`): the theme's background at once and,
only if it takes more than 0.3 seconds, three pebbles that settle one after
another over a ripple. `lib/arrival.ts` lifts it when the page is drawn and
its typefaces and the painting at its head are in. Nothing further down is
waited for, there is no least time, and a slow or failed file holds it at
most one second after the page is drawn.

It cannot keep anyone out: it takes no press, `<noscript>` removes it, and
its own style hides it after eight seconds if the scripts never run. It is
hidden from a screen reader. Going from page to page never shows it: that
is the page transition's. Under reduced motion the pebbles are simply there
and it goes without a fade. Its style is in the page and its colours are
the theme's tokens, which are there before it.

## Reduced motion

For a visitor who asks for reduced motion nothing animates (`D-050`):

- CSS: the rule at the end of `app.css` switches off every transition and
  animation.
- Script: that rule does not reach a script-driven animation, so the
  layer has its own gate. `buildVariants` and `buildSceneryVariants`
  return "as laid out, at once" whatever the preset, page or component
  asked for, and `PageTransition` keeps no page to play an exit: the new
  page replaces the old in the same frame. A browser test watches every
  frame of three page changes under `prefers-reduced-motion` and finds no
  page dimmed, moved or kept.
- The first page is built as the server built it. The server cannot know
  the visitor's preference, so it wraps the page in `AnimatePresence`;
  the browser does the same for that first page whatever the preference,
  and drops the wrapper only when the next page arrives. Deciding at once
  made the two trees differ by one level, which changed every generated
  id below it (`useId`): React reported a hydration mismatch and, until
  it had repaired the page, labels pointed at ids that were not there
  (the design audit's AU-56). Nothing animates either way: with one page
  inside, the wrapper does nothing.
- A gallery tile's photographs: no sweep. A drag draws nothing in while
  it is held and, if it went far enough, changes the photograph when it
  is let go; a dot or a key changes it at once.

## Server rendering, and no scripts

The development site renders on the server (through Vite); the test
instance and the host do not. The layer is safe either way: the server
cannot read the stylesheet, so it draws with "nothing moves" tokens, and
a page at rest shows no token (the scenery's resting place is plain
numbers for that reason).

Without scripts, a visitor sees a page only where the server rendered
it: on the development site. On the test instance and the host the first
response holds the title, description and share tags and a plain notice
that the site needs JavaScript (`resources/views/app.blade.php`,
`D-151`); the notice is left out where the server did render the page.

## The 3D viewer, later

A 3D viewer (Phase 7) would be a component on a page. It can arrive and
leave like any other part: wrapped in `PageMotion`, or named in a preset,
it fades, travels or turns with the same vocabulary. The `turn-*` presets
are CSS perspective on a flat element; they are not 3D rendering and
share nothing with a 3D renderer. What happens inside the viewer
(orbiting, lighting, its own render loop) belongs to that renderer, and
its library would be loaded with it, not here. No 3D dependency is
installed.

## Not built, on purpose

- An animation editor; motion stored in the database; settings per piece
  in the studio; a choreography or timeline engine.
- **A picture growing from its gallery tile into the artwork page.** The
  artwork page's `reveal` directs attention to the picture instead. A
  true shared-element transition needs either the browser's View
  Transition API (a second engine on the page transition, and none on
  Back and Forward under Inertia) or Motion's layout animations (a larger
  bundle, and at odds with the scroll reset between the two pages). Left
  for the owner to decide.
- Transitions in the studio.
- Animated rearrangement of gallery tiles. The grid's places are fixed
  once measured; a filter replaces the grid.

## Checked by

`tests/Browser/public-motion.spec.ts`, on desktop, tablet and phone:
home, gallery, a piece, Back, Back, Forward; quick successive visits; an
address opened directly; a filter and more pieces without a page
transition; a slow request; scroll and focus; views and zoom by keyboard
after arriving from the gallery; one of her own pages; reduced motion.
On desktop only, from the independent review: a storm of links, Back and
Forward with fixed pauses, six rounds, after each of which one whole
page must match the address; Back and Forward during an entrance; focus
on `<main>` and the skip link after a page change; the animation code
refused, and held back; that the studio loads none of it; the phone
menu, the zoom and a page change under reduced motion; the styleguide's
presets and playground. `public-gallery.spec.ts` checks Back from a
piece in the second batch, a piece chosen while a batch is on its way,
and the grid's places at 320 pixels, after turning the screen and while
pictures arrive slowly.

Also on desktop, with the sample pages at `/styleguide/page-motion/…`
(not in production; `StyleguideController::pageMotion`): a page that
reads `usePage()` and so fails while leaving, after which the gallery
arrives whole in the same header and footer and the site goes on
working; a page that reads `useOwnPage()`, which is seen leaving and
reads its own address and props throughout; three steps in one `group`,
through which what was typed, the frame and the count of transitions
stay as they were (on Back: the frame and the count).

The reveal inside a gallery tile has its own tests,
`tests/Browser/public-tile-photos.spec.ts`: the side a photograph comes
from and how far it has crossed under a drag, a drag kept, undone, taken
back through its start and cancelled, a sweep finished when another
begins, a neighbour that arrives late, and reduced motion.

Not checked in a browser: the About page's `turn-left` on the real About
page (the test instance's About is a draft that other tests rely on; the
preset itself is played in the styleguide test); Firefox and Safari.
