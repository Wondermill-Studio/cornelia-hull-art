# Rich text

One editor and one renderer, reused for artwork descriptions, the bio and
other content pages. They live in `resources/js/components/rich-text/`.

```tsx
import { RichTextContent, RichTextEditor } from '@/components/rich-text';
```

## Loading only what a page needs

The editor (Tiptap) is about 440 kB (140 kB gzipped); `RichTextContent` is
tiny. Keep the editor out of pages that do not edit:

- **Public pages** import the renderer by its own path, so the editor can
  never end up in their bundle:
  `import { RichTextContent } from '@/components/rich-text/rich-text-content';`
- **Studio forms** use `LazyRichTextEditor`, which takes the same props and
  downloads the editor only when the form is shown:

```tsx
import { LazyRichTextEditor } from '@/components/rich-text/lazy-rich-text-editor';

<LazyRichTextEditor value={data.description} onChange={...} name="description" />;
```

Until the code arrives it shows a box of about the editor's size, with the
hidden `name` input already in place, so a form sent early loses nothing.
Import it by its path, not from the `@/components/rich-text` index, which
also exports the editor statically. The production build puts the editor in
its own `rich-text-editor-*.js` chunk; `RichTextDemo` uses this component.

Why not a bare `React.lazy` with `<Suspense>`: pages are server-rendered with
`renderToString`, which cannot wait for lazy code. React then reports
"Switched to client rendering because the server rendering aborted" as an
error in the browser console on some loads. `LazyRichTextEditor` renders
the placeholder on the server and while hydrating, and only then starts the
lazy load.

## The golden rule: sanitize on save

The editor produces HTML, and `RichTextContent` inserts HTML into the page
without escaping it. The browser cannot be trusted (anyone can send any HTML
to a form endpoint), so **every value must go through
`App\Support\RichText::clean()` on the server before it is stored**:

```php
$artwork->description = RichText::clean($request->validated('description'));
```

`clean()` keeps only what the editor can produce and drops everything else
(scripts, styles, iframes, event handlers, `javascript:` and `data:` URLs):

| Element                                                               | Attributes kept                                                                                                     |
| --------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------- |
| `p`, `br`, `h2`, `h3`, `strong`, `em`, `ul`, `ol`, `li`, `blockquote` | none                                                                                                                |
| `a`                                                                   | `href` (http, https, mailto, or relative), `target` (only `_blank`), `rel` (always forced to `noopener noreferrer`) |
| `img`                                                                 | `src` (https or relative only), `alt`, `width`, `height` (digits only)                                              |

Other elements are removed; `div` and `span` are unwrapped and keep their text.
Tests are in `tests/Unit/RichTextTest.php`. If you add a feature to the
editor, extend the allow-list and the tests together.

Stored HTML is therefore safe to render with `RichTextContent`. Never render
HTML that did not pass through `clean()`.

Validating length: `maxLength` limits the number of text characters in the
browser only. Validate on the server too, on the text without tags
(`strip_tags(RichText::clean($value))`). This is a requirement wherever a
limit applies.

What is tested today is the editor in a browser and the sanitizer in PHP,
separately. Nothing stores rich text yet, so saving to the database and
loading it back is not covered; the first screen that persists rich text
must add a browser test of that full round trip. See
[project-status.md](project-status.md#closeout-verification-5-december).

## RichTextEditor

Controlled by `value` (HTML string) and `onChange(html)`. An empty document is
reported as `''`, never `<p></p>`, and empty lines at the very end are not
reported (Tiptap keeps one after a final heading, list, quote or picture so
the cursor can get past it). Changing `value` from outside (a reset, another
record) replaces the content without calling `onChange`.

```tsx
const { data, setData } = useForm({ description: artwork.description });

<RichTextEditor
    value={data.description}
    onChange={(html) => setData('description', html)}
    aria-labelledby="description-label"
    invalid={Boolean(errors.description)}
/>;
```

| Prop                                                | Type                                                     | Notes                                                                                                                                         |
| --------------------------------------------------- | -------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------- |
| `value`                                             | `string`                                                 | Required. HTML.                                                                                                                               |
| `onChange`                                          | `(html: string) => void`                                 | Called on every edit.                                                                                                                         |
| `features`                                          | preset name or feature list                              | Default `'default'`. See below.                                                                                                               |
| `name`                                              | `string`                                                 | Renders a hidden input with the HTML, for plain forms and Inertia `<Form>`. The editor is still controlled, so keep `value` in state.         |
| `id`                                                | `string`                                                 | Placed on the editable area. Generated when omitted.                                                                                          |
| `aria-label`, `aria-labelledby`, `aria-describedby` | `string`                                                 | Name the field. A `<Label htmlFor>` does **not** work (the editable area is not a form control): use `aria-labelledby` with the label's `id`. |
| `placeholder`                                       | `string`                                                 | Shown while empty.                                                                                                                            |
| `disabled`                                          | `boolean`                                                | Read-only, toolbar disabled, hidden input not submitted.                                                                                      |
| `invalid`                                           | `boolean`                                                | Error styling and `aria-invalid`.                                                                                                             |
| `minHeight`                                         | `number \| string`                                       | Pixels or a CSS length. Default `'12rem'`.                                                                                                    |
| `maxLength`                                         | `number`                                                 | Hard limit on text characters; shows a live counter.                                                                                          |
| `showLabels`                                        | `boolean`                                                | Text next to each toolbar icon. Default `true`.                                                                                               |
| `onImageUpload`                                     | `(file: File) => Promise<{ url: string; alt?: string }>` | Enables the Picture button. See below.                                                                                                        |
| `className`                                         | `string`                                                 | On the outer box.                                                                                                                             |

### Features and presets

`features` is `'default'`, `'minimal'` or a list of any of: `headings` (h2 and
h3, shown as Heading and Subheading), `bold`, `italic`, `bulletList`,
`orderedList`, `blockquote`, `link`, `image`, `undoRedo` (the Undo and Redo
buttons; Ctrl/Cmd+Z and Ctrl/Cmd+Shift+Z work in every editor).

- `'default'`: all of them. The Picture button still needs `onImageUpload`.
- `'minimal'`: `bold`, `italic`, `link`. For short fields such as captions.

```tsx
<RichTextEditor features="minimal" minHeight={96} value={v} onChange={set} />
<RichTextEditor features={['bold', 'italic', 'bulletList']} value={v} onChange={set} />
```

Only the buttons for features that are on are shown. A button is greyed out
when it cannot apply where the cursor is (a heading or quote inside a list,
a list inside a heading, Undo with nothing to undo); a pressed button
(`aria-pressed`) shows the formatting under the cursor.

Keyboard: Tab reaches the toolbar once (on the last button used) and then
the writing area; arrow keys, Home and End move along the toolbar. Bold
(Ctrl/Cmd+B), italic (Ctrl/Cmd+I), link (Ctrl/Cmd+K), undo (Ctrl/Cmd+Z) and
redo (Ctrl/Cmd+Shift+Z) have shortcuts, shown in the button tooltips. Inside
a list, Tab and Shift+Tab indent and outdent the item. Escape closes a
dialog, and focus returns to the text.

`features` is read when the editor is created, and changing it re-creates the
editor. A feature that is off also strips that markup from loaded content, so
an editor without `blockquote` will drop blockquotes from existing text when
saved. Pictures are the one exception: with `image` on they are kept even
without `onImageUpload` (only the button is hidden).

### Links

The Link button (or Ctrl/Cmd+K) opens a dialog. Only `http`, `https` and
`mailto` are accepted; `example.com` becomes `https://example.com` and
`me@example.com` becomes `mailto:me@example.com`. "Open in a new tab" sets
`target="_blank"`.
Typing a web address does not turn it into a link by itself (Tiptap's
autolink is off: with it on, text typed right after a link joined the
link); pasting a web address does.

### Image upload contract

```ts
onImageUpload: (file: File) => Promise<{ url: string; alt?: string }>;
```

- Called with the chosen file (JPEG, PNG, WebP or GIF) after the person has
  typed a description (alt text), or ticked "only decoration".
- Upload it to the server (validate type and size there, too) and resolve with
  the public `url`: relative (`/storage/...`) or `https`. Anything else is
  removed by the sanitizer.
- `alt` is only a fallback if the person left the description empty.
- Reject with an `Error` to show its message in the dialog.
- Pictures are never embedded as base64. Pasted or loaded pictures are kept
  only with an `https` or site-relative address, the same rule as `clean()`,
  so nothing that shows in the editor disappears on save. Pasting or
  dropping a picture file does nothing: pictures come in through the dialog.
- Only the dialog inserts other addresses (the demo's `blob:` previews); a
  real handler must return a URL that `clean()` keeps.

## RichTextContent

```tsx
<RichTextContent html={artwork.description} className="max-w-prose" />
```

Renders nothing for empty input. Uses the same `.rich-text` class as the
editor (`rich-text.css`), so text looks identical when written and when
published: body text at `text-body`, Heading at `text-h3`, Subheading at
`text-h4` in the theme's heading font, links in `--link`. The styles use
design tokens only and sit in the `components` layer, so utilities passed as
`className` (a colour, a size, `max-w-prose`) win. Extra props (`id`,
`aria-*`, `data-*`) go to the wrapping `div`. An empty line
(`<p></p>`) is as tall as in the editor. `html` must be sanitized on the
server (see above).

Tiptap's own injected stylesheet is turned off (`injectCSS: false`): it is
unlayered and would override the theme. `rich-text.css` carries the parts
the editor needs.

## Demo

`RichTextDemo` shows the default, minimal, character-limited and disabled
editors inside one form, plus a live `RichTextContent` preview. "Send the
form" shows what the hidden `name` inputs submit (the disabled editor sends
nothing); "Restore the sample text" and "Clear" change the default editor's
`value` from outside. It is exported for the styleguide page and has no
route of its own. Browser tests: `tests/Browser/rich-text-*.spec.ts`.

## Storage rules (Phase 3)

- **Cleaning never shortens text.** The sanitizer library truncates input
  over 20,000 bytes unless told otherwise; `RichText::clean()` turns that
  off. Size is a validation matter, decided before cleaning.
- **Two limits, both on the server.** `RichTextMaxLength` counts the
  characters a reader sees, after cleaning. A plain `max` on the raw markup
  comes first, so an enormous submission is refused without being parsed.
  The editor's counter is a convenience and takes its number from the same
  constant (for pages, `PageForm::BODY_MAX`).
- **One place cleans.** Rich text columns use the `CleanRichText` cast, so
  no controller can store uncleaned markup.
- **Pictures in a page's text** are stored as `<figure data-photo="N"></figure>`
  at the top level only: an id, never an address. The cast keeps only the
  page's own photographs that are not removed. Addresses are resolved when
  the text is rendered, by `App\Pages\PageBodyRenderer`: `forStudio()`
  through the private studio routes, `forSite()` only through the photo
  publisher, so a picture that is not public renders nothing. The editor
  feature is `picture` (prop `pictures`); `RichTextBlocks` renders the
  result. `img` is not accepted in page text (`D-133`).
- **The round trip is tested end to end** in `tests/Browser/pages.spec.ts`:
  editor, server, database, reload, read-only renderer, and an unchanged
  re-save that leaves the stored bytes alone.
