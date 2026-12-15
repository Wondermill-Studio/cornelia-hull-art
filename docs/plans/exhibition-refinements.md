# Theme compatibility and exhibition refinements

The owner's brief of 15 December 2026, "Public Site — Theme Compatibility
and Exhibition Refinements" (`D-303`). This says what was found, what was
built and why that way; [decisions.md](../decisions.md) has the approvals
and [project-status.md](../project-status.md) what was verified.

## The washed-out hero text

The report came with no screenshot that reached the steward, so what its
browser did is not known. Contrast was measured from the pixels of
rendered pages, not from computed styles, on the build that was on `main`:

| Case                                                                          | Headline's contrast | Finding                                                                                                                                       |
| ----------------------------------------------------------------------------- | ------------------- | --------------------------------------------------------------------------------------------------------------------------------------------- |
| Morning Mist, as designed                                                     | 10.8                | Fine                                                                                                                                          |
| A light theme in a browser that darkens pages by itself (Chromium's own mode) | 1.3                 | **Washed out.** The words are turned pale, the painting is left. Computed styles do not change, so no earlier check could see it              |
| A theme whose stylesheet is slow or fails                                     | 2.6                 | **Unreadable.** The look was changed all the same: the new painting behind the fallback palette's ink, in the wrong typeface, on a white page |
| Back, Forward and changes of look in mid-transition, three engines            | 9.8 or more         | No defect. Opacity always settled at 1                                                                                                        |

Pale words on a light painting are the first cause, dark words on a dark
painting the second. Both are corrected; which of them was seen is for
whoever has the screenshot to say.

## What was built

1. **One palette, declared.** `color-scheme: only light` or `only dark` in
   each theme, in the document's meta and when the look changes. A
   browser's own darkening then leaves the page alone.
2. **A look arrives whole or not at all.** A theme's tokens are text in the
   page and in the answer for a change of look, not a file that can fail
   by itself ([theming.md](../theming.md)).
3. **The device's scheme.** With nothing chosen, a browser that asks for
   dark pages gets the dark look before the first paint, and the page
   follows the device if it changes. Nothing is stored. Site settings
   says which dark look, or the same for everyone.
4. **Marks on photographs.** The dots and the new "i" share four tokens
   per theme ([components.md](../components.md)).
5. **The gallery without its labels**, with a placard for each piece.
6. **Zoom** closes on a press anywhere, and the picture is never picked up.
7. **Arrival.** The theme's background and, if it takes a moment, three
   pebbles and a ripple over a page being loaded for the first time
   ([motion.md](../motion.md)).

## Alternatives shown to the owner

Built is A in each; the others are a few lines of CSS away.

| Part       | A (built)                               | B                             | C                    |
| ---------- | --------------------------------------- | ----------------------------- | -------------------- |
| Indicators | Loose translucent dots with a fine edge | A frosted capsule behind them | —                    |
| Placard    | A solid mounted card                    | Frosted glass                 | —                    |
| Arrival    | Pebbles settling, with a ripple         | The signature revealed        | Ripples on the water |

A was chosen in each because: loose dots cover least of a picture; a solid
card is readable over any photograph; and the pebbles are the home page's
own, while the signature would appear twice, there and then in the header.
