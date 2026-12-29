# Vendored TackQuote widget catalogue

These files are a COPY of tack `packages/widget/locales/` (en, de, es, fr, it, ja, nl,
pt-BR and `machine-translated.json`) at commit

    90f527215a5770fec83325b3feab418e85823fd0

(2026-12-29, "fix(widget): translation review fixes in seven storefront languages"), taken
with `git show <sha>:packages/widget/locales/<file>` from the head of tack PR #1874, not yet
from `origin/main`: that PR carries the shopping-list wording fix this copy needs. Once it
merges, refresh from its merge commit on `origin/main` (the text is identical) and replace the
sha. The plugin build reads
only this copy; it never reaches into a tack checkout, so a release builds the same way
anywhere.

To refresh: copy the files again from a newer tack commit, replace the sha above, run
`php bin/build-translations.php` and commit the regenerated `languages/` files with it.
Do not edit translations here; fix them in tack, where every storefront shares them.
