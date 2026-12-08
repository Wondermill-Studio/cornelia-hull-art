# Theming

The public site is shown in one of several themes. A theme is only CSS
variables, scenery images and a registry entry; components never name a
theme, a colour or a font. The studio (dashboard, settings, sign-in) keeps
the neutral shadcn palette and the visitor's light/dark setting.

## Adding a theme

1. **Registry**: an entry in `config/site.php` under `themes`, keyed by the
   slug: `name`, `scheme` (`light` or `dark`), `background` (the page colour,
   painted before CSS loads), `description`, and `fonts`: Bunny font families
   with the weights per style, e.g.
   `'Lora' => ['normal' => [400], 'italic' => [400]]`.
2. **Stylesheet**: `resources/css/themes/{slug}.css`, one
   `[data-theme='{slug}'] { ... }` block that sets `color-scheme` and every
   token below. Copy an existing theme.
3. **Scenery**: `public/themes/{slug}/hero.svg`, `shore.svg` and `cairn.svg`,
   drawn on canvases of 1440 × 940, 1440 × 300 and 1440 × 200 (the
   components place and crop them by these proportions; see
   `SceneryImage`). Keep the top quarter of the hero calm: the tagline,
   headline and button sit there on wide screens.

Restart Vite (`make restart`, or save `vite.config.ts`) to pick up a new
stylesheet or font family. `vite.config.ts` finds the stylesheets by listing
the folder and the fonts by running `php artisan theme:fonts`. Check the
result at `/styleguide?theme={slug}`. `tests/Feature/ThemeTest.php` checks
that every registered theme has its stylesheet and scenery. To include the
theme in the browser tests, add its slug to `themes` in
`tests/Browser/support.ts`.

## Tokens

Each theme sets these. `:root` in `resources/css/app.css` has neutral
fallbacks, and `@theme inline` there turns them into utilities.

| Token                                       | Utility                                                  | For                                                                        |
| ------------------------------------------- | -------------------------------------------------------- | -------------------------------------------------------------------------- |
| `--background`, `--foreground`              | `bg-background`, ...                                     | Page and body text                                                         |
| `--card`, `--popover` (+ `-foreground`)     | `bg-card`, ...                                           | Solid panels; menus and dialogs                                            |
| `--primary` (+ `-foreground`)               | `bg-primary`, ...                                        | Main buttons, the current filter                                           |
| `--secondary` (+ `-foreground`)             | `bg-secondary`, ...                                      | Quiet buttons, other filters                                               |
| `--muted`, `--muted-foreground`             | `bg-muted`, ...                                          | Quiet surfaces; secondary text                                             |
| `--accent` (+ `-foreground`)                | `bg-accent`, ...                                         | Hover on ghost and outline buttons                                         |
| `--destructive`                             | `bg-destructive`                                         | Fill behind white text                                                     |
| `--destructive-foreground`                  | `text-destructive-foreground`                            | Error text on the page                                                     |
| `--border`, `--input`, `--ring`             | `border-border`, ...                                     | Dividers; field edges (3:1); focus                                         |
| `--radius`                                  | `rounded-lg`/`md`/`sm`                                   | Buttons, fields, badges                                                    |
| `--link`                                    | `text-link`                                              | Text links                                                                 |
| `--eyebrow`                                 | `text-eyebrow`                                           | Small caps labels above headings                                           |
| `--glass`, `--glass-border`, `--glass-blur` | `bg-glass`, `border-glass-border`, `backdrop-blur-glass` | Frosted panels over scenery                                                |
| `--tile`                                    | `bg-tile`                                                | Artwork tiles on a frosted panel                                           |
| `--header`, `--header-blur`                 | `bg-header`, `backdrop-blur-header`                      | Site header fill (may be transparent)                                      |
| `--scenery`, `--scenery-deep`               | `from-scenery`, `via-scenery-deep`                       | Scenery tint, e.g. the footer gradient                                     |
| `--ripple`                                  | `via-ripple`, `bg-ripple`                                | Glints on the water in the footer                                          |
| `--scenery-text-shadow`                     | `text-shadow-scenery`                                    | Halo behind text on the hero; `none` unless the text crosses light scenery |
| `--panel-radius`, `--tile-radius`           | `rounded-panel`, `rounded-tile`                          | Panels; tiles                                                              |
| `--heading-font`, `--body-font`             | `font-heading`, `font-body`                              | Font stacks                                                                |
| `--heading-weight`                          | via `text-display`, `text-h1`–`h4`                       | Heading weight                                                             |
| `--display-size`                            | `text-display`                                           | Hero headline size                                                         |

Shared, not per theme: `text-h1`–`text-h4`, `text-lead`, `text-body`,
`text-small`, `text-caption`, `tracking-eyebrow`, `tracking-caps`.
Inside a theme, `h1`–`h6` get the heading font and weight by default.

Body and muted text must reach WCAG AA (4.5:1) on `--background`, and
`--input` 3:1. Check text over the hero scenery at phone, tablet and wide
widths too; if the headline loses contrast where it crosses the scenery,
set `--scenery-text-shadow` to a soft halo in the background colour (see
`alpine-dusk.css`).

Under `prefers-reduced-motion`, `app.css` switches off animations and
transitions inside any `[data-theme]` region, including menus portalled to
`<body>`. The studio is not affected.

Motion has tokens too (`--motion-duration-*`, `--motion-ease-*`,
`--motion-distance-*` and others), set once in `app.css` for all three
themes. A theme may override any of them in its own stylesheet. They, the
utilities made from them and the page transitions are described in
[motion.md](motion.md).

## How a page gets its theme

- **Server.** Public routes use the `themed` middleware
  (`App\Http\Middleware\ApplySiteTheme`). The root view then puts
  `data-theme` and `data-scheme` on `<html>` and loads only that theme's
  stylesheet and fonts, so the first paint is right. `App\Support\Themes`
  picks the theme: `config('site.default_theme')` for now (its `active()`
  method is the place to read a stored setting later); outside production,
  `?theme={slug}` previews another registered theme. Every Inertia page gets
  the theme as the shared `theme` prop.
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
