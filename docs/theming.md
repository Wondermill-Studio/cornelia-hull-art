# Theming

The public site is shown in one of several themes. A theme is only CSS
variables, scenery images and a registry entry; components never name a
theme, a colour or a font. The studio (dashboard, settings, sign-in) keeps
the neutral shadcn palette and the visitor's light/dark setting.

## Adding a theme

1. **Registry**: an entry in `config/site.php` under `themes`, keyed by the
   slug: `name`, `scheme` (`light` or `dark`), `background` (the page colour,
   painted before CSS loads), `swatch` (the dot colour in the public footer
   theme picker), `description`, `headline` (default home page headline when
   none is set in Site settings), and `fonts`: Bunny font families with the
   weights per style, e.g.
   `'Lora' => ['normal' => [400], 'italic' => [400]]`.
2. **Stylesheet**: `resources/css/themes/{slug}.css`, one
   `[data-theme='{slug}'] { ... }` block that sets `color-scheme` and every
   token below. Copy an existing theme.
3. **Scenery**: `public/themes/{slug}/hero.webp` and `shore.webp`, painted
   on `2424 × 756` (`3.21:1`) panoramic canvases (see `SceneryImage` and
   `SceneryStage`). Keep the upper-centre sky of `hero.webp` calm for the
   tagline, headline and button, and keep the outer left and right flanks
   atmospheric so ultrawide monitors dissolve them cleanly into the horizon
   wash.
   The pages that open on `hero.webp` ask for it in their first response
   where pages are not rendered on the server, as on the host
   (`<link rel="preload">`, `App\Site\HeroScenery`). Add a page that
   opens on the painting to that class's list and to
   `tests/Browser/site-scenery-preload.spec.ts`.

The five themes registered at launch are `morning-mist` (default, light),
`birch-shore` (light), `rose-dawn` (light), `meadow-stone` (light), and
`blue-hour` (dark).

Restart Vite (`make restart`, or save `vite.config.ts`) to pick up a new
stylesheet or font family. `vite.config.ts` finds the stylesheets by listing
the folder and the fonts by running `php artisan theme:fonts` (which merges
weights and styles when multiple themes share a font family). Check the
result at `/styleguide?theme={slug}`. `tests/Feature/ThemeTest.php` checks
that every registered theme has its stylesheet and scenery. To include the
theme in the browser tests, add its slug to `themes` in
`tests/Browser/support.ts`.

## Tokens

Each theme sets these. `:root` in `resources/css/app.css` has neutral
fallbacks, and `@theme inline` there turns them into utilities.

| Token                                        | Utility                                                  | For                                                                             |
| -------------------------------------------- | -------------------------------------------------------- | ------------------------------------------------------------------------------- |
| `--background`, `--foreground`               | `bg-background`, ...                                     | Page and body text                                                              |
| `--card`, `--popover` (+ `-foreground`)      | `bg-card`, ...                                           | Solid panels; menus and dialogs                                                 |
| `--primary` (+ `-foreground`)                | `bg-primary`, ...                                        | Main buttons, the current filter                                                |
| `--secondary` (+ `-foreground`)              | `bg-secondary`, ...                                      | Quiet buttons, other filters                                                    |
| `--muted`, `--muted-foreground`              | `bg-muted`, ...                                          | Quiet surfaces; secondary text                                                  |
| `--accent` (+ `-foreground`)                 | `bg-accent`, ...                                         | Hover on ghost and outline buttons                                              |
| `--destructive`                              | `bg-destructive`                                         | Fill behind white text                                                          |
| `--destructive-foreground`                   | `text-destructive-foreground`                            | Error text on the page                                                          |
| `--border`, `--input`, `--ring`              | `border-border`, ...                                     | Dividers; field edges (3:1); focus                                              |
| `--radius`                                   | `rounded-lg`/`md`/`sm`                                   | Buttons, fields, badges                                                         |
| `--link`                                     | `text-link`                                              | Text links                                                                      |
| `--eyebrow`                                  | `text-eyebrow`                                           | Small caps labels above headings                                                |
| `--glass`, `--glass-border`, `--glass-blur`  | `bg-glass`, `border-glass-border`, `backdrop-blur-glass` | Frosted panels over scenery                                                     |
| `--tile`                                     | `bg-tile`                                                | Artwork tiles on a frosted panel                                                |
| `--header`, `--header-fade`, `--header-blur` | `bg-header`, `bg-header-fade`, `backdrop-blur-header`    | Overlay header fill, top scrim gradient, and optional blur                      |
| `--scenery`, `--scenery-deep`                | `from-scenery`, `via-scenery-deep`                       | Scenery base tones used in gradient fallbacks and previews                      |
| `--ripple`                                   | `via-ripple`, `bg-ripple`                                | Highlight water glint tone                                                      |
| `--hero-cta`, `--hero-cta-hover`             | `bg-hero-cta`, `hover:bg-hero-cta-hover`                 | Translucent hero call-to-action fill and hover state                            |
| `--footer-veil`                              | `via-footer-veil`                                        | Mid-stop translucent veil behind footer links over shoreline scenery            |
| `--hero-wash`, `--footer-wash`               | `bg-hero-wash`, `bg-footer-wash`                         | Horizon-matched atmospheric gradients behind ultrawide mist flanks              |
| `--scenery-text-shadow`                      | `text-shadow-scenery`                                    | Soft halo behind text over hero and shoreline scenery                           |
| `--scenery-logo-shadow`                      | `.site-brand-signature-wrap--scenery`                    | Contour-hugging `drop-shadow` halo behind the signature logo on overlay headers |
| `--panel-radius`, `--tile-radius`            | `rounded-panel`, `rounded-tile`                          | Panels; tiles                                                                   |
| `--heading-font`, `--body-font`              | `font-heading`, `font-body`                              | Font stacks                                                                     |
| `--heading-weight`                           | via `text-display`, `text-h1`–`h4`                       | Heading weight                                                                  |
| `--display-size`                             | `text-display`                                           | Hero headline size                                                              |

Shared, not per theme: `text-h1`–`text-h4`, `text-lead`, `text-body`,
`text-small`, `text-caption`, `tracking-eyebrow`, `tracking-caps`.
Inside a theme, `h1`–`h6` get the heading font and weight by default.

Body and muted text must reach WCAG AA (4.5:1) on `--background`, and
`--input` 3:1. Check text over the hero scenery at phone, tablet, desktop
and ultrawide widths too; set `--scenery-text-shadow` to a soft halo in the
theme's atmospheric background colour where needed (see `blue-hour.css` and
`birch-shore.css`).

On ultrawide monitors, `.scenery-stage` in `resources/css/app.css` uses CSS
container queries (`@container scenery-stage`) so each `3.21:1` panorama
renders edge-to-edge with zero blur overhead below its extended threshold
(`2740px` hero, `2600px` gallery, `2400px` shoreline footer, `1940px` quiet
content footer) and dissolves smoothly into `--hero-wash` / `--footer-wash`,
a blurred ambient echo, and subtle linen grain above it.

Under `prefers-reduced-motion`, `app.css` switches off animations and
transitions inside any `[data-theme]` region, including menus portalled to
`<body>`. The studio is not affected.

Motion has tokens too (`--motion-duration-*`, `--motion-ease-*`,
`--motion-distance-*` and others), set once in `app.css` for all themes. A
theme may override any of them in its own stylesheet. They, the utilities
made from them and the page transitions are described in
[motion.md](motion.md).

## How a page gets its theme

- **Server.** Public routes use the `themed` middleware
  (`App\Http\Middleware\ApplySiteTheme`). The root view then puts
  `data-theme` and `data-scheme` on `<html>` and loads only that theme's
  stylesheet and fonts, so the first paint is right. `App\Support\Themes`
  picks the theme in order: outside production, `?theme={slug}` previews any
  registered theme; otherwise, a valid `site_theme` cookie holds the
  visitor's chosen theme; otherwise, new visitors see the default theme
  stored in Studio -> Site settings (falling back to
  `config('site.default_theme')` and then the first registered theme). Every
  Inertia page gets the active `theme` prop, and themed routes also share
  `siteThemes` for the public picker and home-logo cycling.
- **Client.** Pages in `resources/js/pages/site/` get `ThemedLayout`, which
  wraps them in `ThemeScope` (the same two attributes on a `div`).
  `ThemeScope` can also show a theme inside another page, as long as that
  theme's stylesheet is loaded.
- **Light and dark.** Tailwind's `dark:` variant applies under `.dark` (the
  studio's appearance setting) or `data-scheme="dark"`, and never under
  `data-scheme="light"`. On themed pages the appearance setting is ignored.
- **Crossing over.** The Inertia asset version includes the theme slug (or
  `studio`), so a client-side visit between the studio and the site, or to
  another theme, becomes a full page load and gets the right stylesheet,
  fonts and scheme.

## Styleguide

`/styleguide` (not in production) shows every token, the type scale and the
shared components in the active theme, with a theme switcher. To add a
section, append `{ id, title, component }` to `styleguideSections` in
`resources/js/components/styleguide/sections.ts`.

`/styleguide/home` (also not in production) assembles the home page from
the [public-site components](components.md) with placeholder content and
the images in `public/placeholders/`. Check a theme there with
`?theme={slug}` too.
