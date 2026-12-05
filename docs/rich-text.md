# Rich text

One editor and one renderer, reused for artwork descriptions, the bio and
other content pages. They live in `resources/js/components/rich-text/`.

```tsx
import { RichTextContent, RichTextEditor } from '@/components/rich-text';
```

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
(`strip_tags(RichText::clean($value))`).

## RichTextEditor

Controlled by `value` (HTML string) and `onChange(html)`. An empty document is
reported as `''`, never `<p></p>`.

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
`orderedList`, `blockquote`, `link`, `image`, `undoRedo`.

- `'default'`: all of them. The Picture button still needs `onImageUpload`.
- `'minimal'`: `bold`, `italic`, `link`. For short fields such as captions.

```tsx
<RichTextEditor features="minimal" minHeight={96} value={v} onChange={set} />
<RichTextEditor features={['bold', 'italic', 'bulletList']} value={v} onChange={set} />
```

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
- Pictures are never embedded as base64.

## RichTextContent

```tsx
<RichTextContent html={artwork.description} className="max-w-prose" />
```

Renders nothing for empty input. Uses the same `.rich-text` class as the
editor (`rich-text.css`), so text looks identical when written and when
published. The styles use design tokens only. `html` must be sanitized on the
server (see above).

## Demo

`RichTextDemo` shows the default, minimal, character-limited and disabled
editors plus a live `RichTextContent` preview. It is exported for the
styleguide page and has no route of its own.
