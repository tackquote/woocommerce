# Vendored TackQuote widget catalogue

These files are a COPY of tack `packages/widget/locales/` (en, de, es, fr, it, ja, nl,
pt-BR and `machine-translated.json`) at commit

    a922a881b94a109b0e67b6be94a450ecbf7cb13a

(2026-12-31, "feat(bigcommerce): show visitors the store's own price in the option grid, with a
switch"), taken
with `git show <sha>:packages/widget/locales/<file>` from that commit (checked byte
for byte on 2026-12-31). The plugin build reads
only this copy; it never reaches into a tack checkout, so a release builds the same way
anywhere.

To refresh: copy the files again from a newer tack commit, replace the sha above, run
`php bin/build-translations.php` and commit the regenerated `languages/` files with it.
Do not edit translations here; fix them in tack, where every storefront shares them.
