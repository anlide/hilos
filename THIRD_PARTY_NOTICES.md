# Third-party notices

## Unicode CLDR integer cardinal plural rules

`framework/tests/Fixtures/I18n/plurals.json` is an unchanged copy of
[Unicode CLDR 48.2, cldr-json tag 48.2.0](https://raw.githubusercontent.com/unicode-org/cldr-json/48.2.0/cldr-json/cldr-core/supplemental/plurals.json).
Its SHA-256 is `6c0a48e9bcfc25856f90202f703c2c7f89c105d6868f7712a943a6ed2dcbe8f4`.
The copy supplies the `supplemental.plurals-type-cardinal` data for
reproducible generation and tests.

Run `node framework/frontend/core/bin/generateIntegerForms.mjs` from the
repository root to regenerate `framework/backend/I18n/Catalog/IntegerFormRules.php`
and `framework/frontend/core/src/language/integerFormRules.ts`. Both files
derive their categories and selection rules from the same integer conditions.

The derivation uses absolute ordinary integers and omits fractional forms
and compact-number examples. It omits the `many` rule for nonzero multiples
of one million in `br`, `ca`, `es`, `fr`, `it`, `lld`, `pt`, `pt-PT`,
`scn`, and `vec`. Those counts select `other` in these languages. The
script-specific tag `kok-Latn` is outside the supported language and region
tag format and shares the rule for `kok`.

The [Unicode License v3 from tag 48.2.0](https://raw.githubusercontent.com/unicode-org/cldr-json/48.2.0/LICENSE)
applies to the source and derived rules.

```text
UNICODE LICENSE V3

COPYRIGHT AND PERMISSION NOTICE

Copyright © 2015-2024 Unicode, Inc.

NOTICE TO USER: Carefully read the following legal agreement. BY
DOWNLOADING, INSTALLING, COPYING OR OTHERWISE USING DATA FILES, AND/OR
SOFTWARE, YOU UNEQUIVOCALLY ACCEPT, AND AGREE TO BE BOUND BY, ALL OF THE
TERMS AND CONDITIONS OF THIS AGREEMENT. IF YOU DO NOT AGREE, DO NOT
DOWNLOAD, INSTALL, COPY, DISTRIBUTE OR USE THE DATA FILES OR SOFTWARE.

Permission is hereby granted, free of charge, to any person obtaining a
copy of data files and any associated documentation (the "Data Files") or
software and any associated documentation (the "Software") to deal in the
Data Files or Software without restriction, including without limitation
the rights to use, copy, modify, merge, publish, distribute, and/or sell
copies of the Data Files or Software, and to permit persons to whom the
Data Files or Software are furnished to do so, provided that either (a)
this copyright and permission notice appear with all copies of the Data
Files or Software, or (b) this copyright and permission notice appear in
associated Documentation.

THE DATA FILES AND SOFTWARE ARE PROVIDED "AS IS", WITHOUT WARRANTY OF ANY
KIND, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF
MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT OF
THIRD PARTY RIGHTS.

IN NO EVENT SHALL THE COPYRIGHT HOLDER OR HOLDERS INCLUDED IN THIS NOTICE
BE LIABLE FOR ANY CLAIM, OR ANY SPECIAL INDIRECT OR CONSEQUENTIAL DAMAGES,
OR ANY DAMAGES WHATSOEVER RESULTING FROM LOSS OF USE, DATA OR PROFITS,
WHETHER IN AN ACTION OF CONTRACT, NEGLIGENCE OR OTHER TORTIOUS ACTION,
ARISING OUT OF OR IN CONNECTION WITH THE USE OR PERFORMANCE OF THE DATA
FILES OR SOFTWARE.

Except as contained in this notice, the name of a copyright holder shall
not be used in advertising or otherwise to promote the sale, use or other
dealings in these Data Files or Software without prior written
authorization of the copyright holder.

SPDX-License-Identifier: Unicode-3.0
```

## Unicode CLDR country currencies

The 51 country-to-ISO-4217 currency-code mappings in
`framework/backend/I18n/Catalog/BuiltInI18nCatalog.php` are derived from the
current tender currency for each region in
[Unicode CLDR 48.2 supplementalData.xml](https://github.com/unicode-org/cldr/blob/release-48-2/common/supplemental/supplementalData.xml).
Copyright © 1991–2026 Unicode, Inc. Used under the
[Unicode License v3](https://www.unicode.org/license.txt).

The languages, country currency symbols, locales, country default locales and
country names in that catalog are ported from the hleb catalog.

## Unicode CLDR external catalog updates

Production external CLDR catalog fetches retrieve one consistent
[Unicode CLDR JSON](https://github.com/unicode-org/cldr-json) release from
[`https://registry.npmjs.org`](https://registry.npmjs.org)
(`CldrRegistryEndpoint::npm()` in
`framework/backend/I18n/Cldr/CldrRegistryEndpoint.php`) across the three npm
packages `cldr-core`, `cldr-localenames-full` and `cldr-numbers-full`
(`CldrPackage`).

For each package, `CldrReleaseFetcher`
(`framework/backend/I18n/Cldr/CldrReleaseFetcher.php`) validates the `/latest`
package manifest first (`CldrPackageManifest`), requiring matching release
versions (including `peerDependencies.cldr-core` on the dependent packages),
an exact tarball URL, `license` set to `Unicode-3.0`, and a `sha512`
`dist.integrity` digest. Before unpacking any tarball in memory, it verifies
the downloaded `.tgz` archive bytes against that package's `dist.integrity`
SHA-512 digest. After in-memory extraction, it verifies that the archive's
`package/package.json` declares `license` as `Unicode-3.0` (with matching name,
version and, on dependent packages, `peerDependencies.cldr-core`) and that
`package/LICENSE` carries the complete
[Unicode License v3](https://www.unicode.org/license.txt) copyright, permission
and disclaimer notice for each of the three packages without an unsupported
SPDX identifier.

Each completed fetch returns a `CldrReleaseBundle`
(`framework/backend/I18n/Cldr/CldrReleaseBundle.php`) carrying that release's
`version`, `source`, `license` (`Unicode-3.0`) and `licenseNotices` — the
unmodified `package/LICENSE` notice texts from all three packages, including
any addenda (`Additional Licenses`). When a fetched release changes, the
bundle retains that release's own notice texts; the CLDR 48.2 notice published
above for the built-in data and test fixtures does not replace them.

## Common passwords

`framework/data/common-passwords.txt` is derived from the UK NCSC's 2019
“100k most used passwords” list, based on Have I Been Pwned Pwned Passwords
by Troy Hunt. HIBP password data is attributed under
[Creative Commons Attribution 4.0](https://creativecommons.org/licenses/by/4.0/).

The source distributed by [SecLists](https://github.com/danielmiessler/SecLists)
is pinned to commit `1a7bb9127eca9e6ff2fc0301c597fe6e16a0cb56`, file
[Passwords/Common-Credentials/100k-most-used-passwords-NCSC.txt](https://github.com/danielmiessler/SecLists/blob/1a7bb9127eca9e6ff2fc0301c597fe6e16a0cb56/Passwords/Common-Credentials/100k-most-used-passwords-NCSC.txt).

Hilos removes trailing CR/LF, keeps passwords at least
`PasswordPolicy::MIN_LENGTH` bytes long, lowercases with PHP `mb_strtolower()`,
removes duplicates, sorts with `SORT_STRING`, and writes one password per line
with LF endings and a final LF. The framework maintains this derived list;
projects do not configure it. The update procedure is documented on
`Hilos\Auth\PasswordPolicy`.

SecLists is distributed under the following
[MIT license](https://github.com/danielmiessler/SecLists/blob/1a7bb9127eca9e6ff2fc0301c597fe6e16a0cb56/LICENSE):

MIT License

Copyright (c) 2018 Daniel Miessler

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.

## MaxMind DB test data

The test databases in `framework/tests/Fixtures/Mmdb/` — `GeoIP2-Country-Test.mmdb`,
`MaxMind-DB-test-ipv4-24.mmdb`, `MaxMind-DB-test-ipv6-24.mmdb`,
`MaxMind-DB-test-ipv6-28.mmdb` and `MaxMind-DB-test-ipv6-32.mmdb` — are copied
unchanged from the `test-data/` directory of
[MaxMind DB](https://github.com/maxmind/MaxMind-DB), pinned to commit
`5c972a8a85df5557c122f79d6e172c7a5cfe93c5`
([test-data/](https://github.com/maxmind/MaxMind-DB/tree/5c972a8a85df5557c122f79d6e172c7a5cfe93c5/test-data)).
The tests of the framework's MaxMind DB reader take their addresses and expected
records from `source-data/` and `pkg/writer/maxmind.go` of the same commit.

Copyright (c) 2013 - 2026 by MaxMind, Inc. Licensed under the
[Apache License, Version 2.0](https://github.com/maxmind/MaxMind-DB/blob/5c972a8a85df5557c122f79d6e172c7a5cfe93c5/LICENSE-APACHE)
or the
[MIT License](https://github.com/maxmind/MaxMind-DB/blob/5c972a8a85df5557c122f79d6e172c7a5cfe93c5/LICENSE-MIT),
at your option.

## Bootstrap

The following SDK stylesheets are derived from the official `bootstrap.min.css`
and `bootstrap.rtl.min.css` builds of [Bootstrap](https://getbootstrap.com/), at
the version locked in `framework/frontend/package-lock.json`. The generator
`framework/frontend/scripts/bootstrap-bidi.mjs` merges both builds into each copy.

- `framework/frontend/angular/src/bootstrap.bidi.min.css`
- `framework/frontend/react/src/bootstrap.bidi.min.css`
- `framework/frontend/vue/src/bootstrap.bidi.min.css`

The MIT License (MIT)

Copyright (c) 2011-2025 The Bootstrap Authors

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in
all copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
THE SOFTWARE.

## Bootstrap Icons

The 36 pictures in `demo/ecommerce-shop/backend/Database/Migration/Seed/001_hilos_flowers/` — six category
pictures and thirty product pictures of the Hilos Flowers catalog — are derived from icons of
[Bootstrap Icons](https://icons.getbootstrap.com/) 1.13.2, the version of the npm package `bootstrap-icons` that the
demos' frontends lock, as in `demo/polls/frontend/package-lock.json`.

The icons used are `award`, `basket3`, `brightness-high`, `bucket`, `bucket-fill`, `bug`, `cloud-rain`, `cup`,
`cup-fill`, `droplet`, `droplet-fill`, `droplet-half`, `feather`, `flower1`, `flower2`, `flower3`, `gem`,
`hourglass-split`, `leaf`, `leaf-fill`, `moisture`, `recycle`, `scissors`, `sun`, `tags`, `tree`, `tree-fill` and
`water`. Each picture is one icon recolored in the color of its category's family and set on a plain background — the
family's own for a category, a shade of it for a product — as a 1200 × 900 PNG.

Bootstrap Icons is distributed under the following MIT license:

The MIT License (MIT)

Copyright (c) 2019-2024 The Bootstrap Authors

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in
all copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
THE SOFTWARE.
