# The site's words

The seed package for the site's own pages (D-292, D-293): everything on
the site that is not a piece of art.

- `site.json`: the home page's headline and welcome, and for each page
  its title, the line under the title (`intro`) and the description search
  engines show (`meta`). A page with `policy` is chosen as that policy of
  the shop (shipping, returns or privacy).
- `pages/<address>.html`: each page's main text, in the few tags the
  studio's editor makes (p, br, h2, h3, strong, em, ul, ol, li,
  blockquote, a).

It sits with the seeders so that every release carries it. Two seeders
read it, both run on purpose (docs/staging-install.md):

- `SiteContentSeeder` fills only what is empty and never changes words
  that are there.
- `SiteContentReplaceSeeder` puts these words over what is there. It
  refuses on production.

The policies are first drafts for the owner to check, not legal advice.
