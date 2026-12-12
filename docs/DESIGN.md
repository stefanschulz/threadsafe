# ThreadSafe design: colours and type

The look of the web interface (`public/app.css`) and of the restore wizard (`src/Web/Html.php`, one file with its style inline). It follows the palette of [DESIGN-theLoom.md](DESIGN-theLoom.md): a "workshop panel" - charcoal surfaces, **one** accent (brass), cool blue-grey text, monospace for labels. That sheet covers a dark theme only; this page says what was added: a **light theme**, the **status colours**, a few tokens for controls, the **menu on the left** and the **switch for the colour scheme**.

**Keep the two stylesheets in step.** `public/app.css` and `Html::css()` define the same tokens with the same values (the wizard in a shorter form). A change of a colour is made in both.

## Tokens

Names are those of the-loom (`--ink`, `--panel`, `--brass` ...) plus the additions marked *new*.

| Token | Dark | Light | Role |
|---|---|---|---|
| `--ink` | `#14191f` | `#eef0f2` | page background |
| `--panel` | `#1b232c` | `#ffffff` | header, boxes, tables, dialogs |
| `--panel-2` | `#212a33` | `#f6f7f8` | cards, messages, secondary buttons |
| `--recess` | `#0f1318` | `#e5e8eb` | inset: form fields, code, the progress bar |
| `--border` | `#303b47` | `#cdd3d9` | 1px lines; separates, carries no information |
| `--border-strong` *new* | `#6a7784` | `#7f8a95` | the boundary of a control (form field, secondary button) |
| `--text` | `#e9ebe8` | `#14191f` | headings, main text |
| `--text-soft` | `#9aa2a8` | `#434e58` | running copy, hints, navigation |
| `--text-faint` | `#838b92` | `#56616b` | table headings, footer, the version under the name in the menu (4.59:1 on the panel in the dark scheme, 6.33:1 in the light one; the colour of the text on hover and on the About page) |
| `--brass` | `#e0a13d` | `#8a5a08` | links, the focus ring, the current navigation entry - the accent **as text** |
| `--brass-bright` | `#f0b75a` | `#6b4506` | hover of a link |
| `--brass-fill` *new* | `#e0a13d` | `#e0a13d` | the primary button, the progress bar, the current step |
| `--brass-fill-hover` *new* | `#f0b75a` | `#f0b75a` | hover of the fill |
| `--brass-edge` *new* | `#e0a13d` | `#a8740f` | the edge of a brass fill (on white it needs one) |
| `--on-brass` *new* | `#14191f` | `#14191f` | text on the brass fill |
| `--ok` *new* | `#5cb87a` | `#1a7339` | success |
| `--warning` *new* | `#e6c84f` | `#8f4a00` | something to read |
| `--error` *new* | `#e87065` | `#b3382c` | failure, a problem |
| `--danger-fill`, `--on-danger` *new* | `#e87065`, `#14191f` | `#b3382c`, `#ffffff` | the button that deletes |

The dark column is the-loom's own (`--ok` is its `#5cb87a`; `--error` is its `#e2685c` made a little lighter so that it keeps 4.5:1 on a card). The light column is derived: the surfaces are the dark panel turned inside out (cool greys, white boxes, a darker inset), the text is the dark panel's colour, and brass is **two colours**, because the brass of the dark theme is 2.2:1 on white: the **fill** of the primary button stays brass (dark text on it is 7.9:1), the **text** of links and focus rings is a dark brass.

**Status colours.** Green for success, a yellow (dark) or burnt orange (light) for warnings, red for errors. A warning is kept away from the brass of the accent by hue and by use: brass is interactive (links, buttons, the focus ring), a status colour is never a link. A **note** (the level "info" of a check) is neutral, in `--text-soft`: it says something, it asks for nothing, and brass would make it look more urgent than a warning. Colour is never the only carrier: every status has a word ("OK", "Warning", "Problem", "faulty", "incomplete"), and messages and cards have a coloured **left edge** plus text in the normal text colour, not coloured text.

## Contrast (WCAG)

Text on the surfaces it is used on; everything readable is at least 4.5:1.

| Text | Dark: ink / panel / panel-2 | Light: ink / panel / panel-2 |
|---|---|---|
| `--text` | 14.7 / 13.2 / 12.1 | 15.5 / 17.7 / 16.5 |
| `--text-soft` | 6.8 / 6.1 / 5.6 | 7.4 / 8.5 / 7.9 |
| `--text-faint` | 5.1 / 4.6 / **4.2** | 5.5 / 6.3 / 5.9 |
| `--brass` (links) | 7.9 / 7.1 / 6.5 | 5.2 / 5.9 / 5.5 |
| `--ok` | 7.2 / 6.5 / 6.0 | 5.2 / 5.9 / 5.5 |
| `--warning` | 10.7 / 9.6 / 8.8 | 5.8 / 6.7 / 6.2 |
| `--error` | 5.8 / 5.2 / 4.8 | 5.2 / 6.0 / 5.6 |

Other pairs: `--on-brass` on `--brass-fill` 7.9; `--on-danger` on `--danger-fill` 5.8 (dark) and 6.0 (light); `--border-strong` against the surfaces 3.2 to 3.9 (dark) and 3.1 to 3.5 (light), the 3:1 that the boundary of a control needs; `--text` on `--recess` 15.5 and 14.4.

Rules that keep it so: `--text-faint` only on `--ink`, `--panel` and `--recess`, not on `--panel-2` in the dark theme (4.2); never dim text with `opacity`; `--border` is deliberately low (1.4 to 1.5:1) and carries no information.

## Layout and the switch

- **The menu** is a panel on the left (`--panel`, 14.5rem, sticky, full height): at the top the logo (see "The logo" below) and the wordmark; directly under it the **fold button** (an arrow and *Fold the menu*, above the entries); then one entry per page with an **icon and a name**; at the bottom the switch for the colour scheme and **Log out**. The current page has `--panel-2` and a 2px brass edge on the left. **Folded**, the menu is 3.75rem wide and shows the icons only (the names stay in the page for screen readers and in the tooltips); on a screen narrower than 40rem it is always folded and the fold button is hidden. The pages before the login have no menu: a bar on top with the mark and the switch.
- **Icons** are inline SVG, 24 x 24, a line of 1.5 in the colour of the text around them, round ends, no fill (`src/Admin/Icons.php`); they stand next to a name or inside a button that has one.
- **The switch** has three positions - **Auto** (monitor), **Light** (sun), **Dark** (moon) - as three buttons in a recessed group; the pressed one is brass (`aria-pressed`). Auto follows `prefers-color-scheme`; Light and Dark set `data-theme` on the `html` element, which wins over the system. The script writes the choice into a cookie (`threadsafe_theme`; for the menu `threadsafe_nav`) and the server draws the page with it, so there is no flash and no script in the head (the content security policy forbids inline script). What needs script is hidden until the script has run (`.js-only`).
- The dark tokens are therefore in the stylesheet **twice**: once for the system's choice (`:root:not([data-theme="light"])` inside `prefers-color-scheme: dark`) and once for the switch (`:root[data-theme="dark"]`). Change both.

## Type

Two families, as in the-loom: **IBM Plex Sans** for prose, headings and form labels, **IBM Plex Mono** for anything that reads like an instrument label - the wordmark, the navigation, buttons, table headings, badges, the steps of the wizard, the footer, code - small, uppercase and letter-spaced where it is a label.

The fonts are **part of the program**: seven WOFF2 files (Sans 400, 500, 600, 700; Mono 400, 500, 600; the Latin set, which has the German umlauts and the usual punctuation) in `public/fonts/` with their license (`OFL.txt`, the SIL Open Font License), declared by `@font-face` in `app.css` (`font-display: swap`) and allowed by `font-src 'self'` in the content security policy. The interface sends no request to another server, and a backup tool does not tell a font service that it was opened. About 125 KB in all, cached by the browser. The stacks are `"IBM Plex Sans", ui-sans-serif, system-ui, ...` and `"IBM Plex Mono", ui-monospace, ...`.

**The restore wizard has no fonts of its own**: it is one file with nothing next to it and uses the system fonts of the stacks. (Embedding the fonts in `threadsafe-restore.php` would make the tool about 170 KB larger.)

Sizes: body 1rem / 1.55; `h1` 1.375rem; `h2` 1.15rem; labels in mono 0.7 to 0.78rem.

## Components

- **Primary button:** `--brass-fill` with `--on-brass` text, 1px `--brass-edge`, mono uppercase, radius 6px; hover `--brass-fill-hover`. **Secondary:** `--panel-2`, 1px `--border-strong`, `--text`; hover edge brass. **Danger:** `--danger-fill`. A link that looks like text (`button.link`) is a brass underlined link.
- **Links:** brass and underlined (they are in running text, tables and lists); the navigation, the wordmark and the buttons are not underlined. The focus ring is 2px brass with a 2px offset, on every control; it is never removed.
- **Form fields:** `--recess` fill, 1px `--border-strong`, radius 6px; brass edge on focus.
- **Box, card:** `--panel` (box) or `--panel-2` (card) with a 1px `--border` and radius 8px; no shadow, no gradient. A card and a message have a 4 to 5px coloured left edge for the status; a **message** (ok, warning, error) also has a faint tint of that colour as its background - 12 % over `--panel-2` - and its text stays in `--text` (the audit finds no text below 4.5:1 on it, in either scheme).
- **The card** (dashboard): `--panel-2`, the name in 1.15rem bold - text, not a link - with an **icon button** beside it, the state badge at the right, then at most the newest backup, the next backup and the warnings, and two buttons (the filled *Back up now*, the secondary *Profile*). The **icon button** is 2.25rem square with a 1.5rem icon (line 1.75), no label, in `--text` (brass on hover, with a `--border-strong` edge), with a tooltip (`title`) and an accessible name (`aria-label`); the pencil edits the profile.
- **The strip of figures** (top of the dashboard): one panel (`--panel`, 1px `--border`, radius 8px) cut into cells by 1px lines (the gap of a grid shows the border colour); in each cell the label in mono uppercase 0.7rem `--text-faint` above the value in 1.75rem semi-bold; the value of *Needs a look* turns `--warning` or `--error` when it is not zero. The cells wrap on a narrow screen (a flex row; the cells of the last row grow, so that no empty cell shows the line colour).
- **The form of a profile:** a card for each theme (`--panel-2`, 1px `--border`, radius 8px; the section name `h2` 1.05rem). Needed sections are open cards; the others are `<details>` cards whose summary has the name, a chevron that turns (not with reduced motion) and the present value in `--text-soft` 0.9rem, and which open themselves when a mistake is reported. The buttons are one bar, `position: sticky; bottom: 0`, `--panel` with a `--border-strong` line above it, the checkbox *Save without testing* at its right end.
- **The head of a profile** (page of a profile): a card like the dashboard's with the status colour on the left edge, the type and the state as badges, the paths in one line each with their label, and the warnings; the name (`h1`) has the pencil beside it and the one filled button (*Back up now*) stands at the right; every other button on the page is secondary, only *Remove the profile* is red and stands apart at the bottom of the *Settings* section.
- **The sections of a page** (System page, page of a profile): links side by side under the title - mono uppercase 0.78rem, `--text-soft`, a thin `--border` line under all of them; the one that is shown is in `--text` with a 2px brass line (`aria-current="page"`), hover gives a grey line. They are links (`?tab=...`), not buttons: the choice is in the address and nothing needs script.
- **The filter** above the tiles (website types): a row of chips - mono uppercase 0.75rem, `--panel` fill, 1px `--border-strong`, radius 6px, the number in bold - with a small label *Website type*; the chosen chip is brass like the pressed button of the switch (`aria-current="true"`); the chips are links.
- **The title with its action:** the main action of a page (*New profile* on the profiles page) is a filled button at the right of the `h1`; it wraps below the title on a narrow screen.
- **The table of schedules** (`table.schedule`, the Schedule page): the first column a tick box (the one in the head ticks all lines), the name of the profile as the header of its row in normal text (not the small head style), the heads *Profile*, *Type* and *Runs* are links in the colour of the head text with a triangle for the sorted one (`aria-sort` says it too), a paused schedule has a `.badge.paused` in `--warning` next to its words (the word is there, the colour is not the only carrier), the distance of the next run is a hint on its own line, and the small buttons in a line (`.small`) are the secondary ones. The fields of a schedule are grouped in fieldsets (`.schedule-group`) that the script shows only for the chosen choice. Checked with `tools/a11y-audit.js` in both schemes, no finding.
- **The profile card** (profiles page, one under the other): `--panel-2` with a grey left edge (`--border-strong`; no status; red for a damaged file); the head has the name (1.15rem bold; it wraps where the card is narrow, and one longer than 80 characters is cut), the *eye* and the *pencil* icon buttons and the type as a neutral badge at the right, with a line under it; below, a grid of facts, each in **one line**: the two paths take the whole width, with the label (small mono style, `--text-soft`: `--text-faint` is 4.2:1 on a card in the dark scheme) in a 5rem column in front of the value, and may break after a slash; the options (schedule, retention, encryption) are in columns of at least 16rem, with a 1.35rem icon in `--text` in place of the label (a tooltip and a hidden text name it). Options that are not set are left out.
- **The empty tile** (*New profile*, last in the grid of the dashboard): a card with a grey left edge (`--border-strong`; no status), a plus icon and the name in mono, centred; the whole surface is one link, and hover turns the edge brass.
- **Badge:** mono uppercase 0.68rem, the status colour as text, a 12 % tint of it as fill and a 45 % one as edge (`color-mix`).
- **Table:** `--panel`, 1px `--border` rules, headings in mono uppercase `--text-faint`.
- **Code and key blocks:** `--recess` with a 1px `--border`, mono, radius 4px.
- **Print:** the page that shows a new key prints black on white and only the key; its rules are in the `@media print` block of `app.css`.

## Accessibility

Checked against WCAG 2.2 level AA, in the light and in the dark scheme, with `tools/a11y-audit.js` (it composes the real background of every piece of text, layers and alpha included) and by hand:

| Criterion | How it is met | Result |
|---|---|---|
| 1.4.3 contrast of text (4.5:1, large text 3:1) | the tokens above; the audit looks at every text and every field of the pages | no text below 4.5:1 on the dashboard, the profile list, a profile, the profile form, the System page, the details of a backup, the result of a check, the keys page, the restore help, the login page and a sample page of the wizard - in both schemes |
| 1.4.11 contrast of controls (3:1) | `--border-strong` for fields, secondary buttons and the colour switch; the primary button has its own edge; the focus ring is brass | all controls at 3:1 or more |
| 1.4.1 colour is not the only carrier | every status has a word; the current page is marked by `aria-current`, a fill and an edge; the pressed button of the switch is marked by `aria-pressed` and a fill | as designed |
| 1.4.10 reflow | the content is one column, tables scroll inside their own box, the dashboard cards shrink | no sideways scrolling at 320 px on the pages tried |
| 1.3.1 / 4.1.2 structure and names | landmarks `aside` (named *Menu*), `nav` (*Main*), `main`, `footer`; one `h1`, no skipped heading level; every button, link and field has a name (the names of the icon buttons are in the page and hidden visually only); `aria-expanded`, `aria-controls`, `aria-pressed` on the fold button and the switch | the audit finds none missing |
| 2.4.1 bypass blocks | a link *Skip to the content* is the first thing the Tab key reaches and shows itself when it has the focus; `main` can take the focus | yes, also before the login |
| 2.4.7 focus visible | 2px brass outline with a 2px offset on every control, never removed | seen in both schemes on the skip link, the fold button, the entries and the switch |
| 2.5.8 size of targets (24 px) | entries and the fold button are 40 px high, the switch buttons 34 px | yes |
| 2.3.3 motion | the only transitions (the arrow of the fold button, the progress bar of the wizard) are switched off under `prefers-reduced-motion` | yes |
| placeholders | `--text-faint`, at least 5.1:1 on the field | yes |

What the audit found and this page's change fixed: no way past the menu for the keyboard; unnamed `aside`; the dashboard cards started at `h3` below the `h1`; the dashboard cards were wider than a 320 px screen; the default colour of placeholders (3.75:1); the border of the switch was decoration only; no reduced-motion rule.

**Not checked:** a screen reader (NVDA, VoiceOver); a high-contrast mode of the system (`forced-colors`); a user's own text spacing; zoom beyond what a 320 px screen shows; touch use on a device. The badges use `color-mix` for their tint; a browser without it shows the text and the border in the status colour and no tint, which keeps the contrast. Run the audit again after a change of a colour or of the markup of a page.

## The logo

The logo follows the grammar of the other applications of the author (SetLister): a graphite tile (`#1b232c`, the dark `--panel`) with brass (`#e0a13d`, `--brass-fill`) on it. It shows a needle and its thread: the thread loops through the eye and runs round as an almost closed ring (the thread is kept safe inside it). The needle and the front of the loop have a graphite rim that lifts them off the thread behind. The files are in `.design/`: `logo.svg` (the logo), `logo-icon.svg` (24 px, `currentColor`: needle with its eye, the thread, the ring), `logo-icon-simple.svg` (16 px: a solid needle and the ring) and `favicon.svg` (needle and ring on the tile); [`.design/README.md`](../.design/README.md) lists them.

In the program the logo is **markup in the code** (`Web\Logo`), in the form of the favicon (needle and ring, `favicon.svg`): the lines of the full logo are too thin at the size it gets there. It is the mark of the menu and of the bar before the login (2.25 rem), the heading of the wizards (`threadsafe-restore.php`, `threadsafe-install.php`; single files, so inline), and the favicon (a file `public/favicon.svg` for the interface, a data address for the wizards). It is written with **presentation attributes only** - never a `style` attribute or element - because the interface is served with `style-src 'self'` and the wizards with a nonce, and both refuse inline styles. `LogoTest` keeps three things true: no `style`, the same shapes as `.design/favicon.svg` (so a change is made there and in `Web\Logo` together), and `public/favicon.svg` equal to `Logo::favicon()`. On the dark scheme the tile has the colour of the panel, so only the brass shows; that is meant.

## The QR code

The section *Passkeys* of the *Security* page uses the tokens as they are: the list is the ordinary table (the forms of a row are `form.inline`, their fields have no visible label, so each carries an `aria-label` and the password field a placeholder), the form for a new key and the button on the login page are shown only with a script (`.needs-js`; `.no-js-only` is the sentence that takes their place), and the message of the script is a `.flash` that the script fills (`role="status"` in the form, `role="alert"` on the login page). The pages are in the audit of `tests/stack/passkey-browser.mjs`.

The QR code on the *Security* page (`Auth\QrCode::svg()`) is the one picture that does **not** follow the tokens: it is **black on white with a quiet zone of four modules in both colour schemes**, because a scanner needs the contrast and a camera does not know the theme. It is an inline `<svg class="qr">` with presentation attributes only (no `style`, like the logo), 15 rem wide and never wider than its column (`svg.qr` in `public/app.css`). It is not text, so the contrast audit does not measure it; the key is always printed beside it, as text that does.

## Where it is used

`public/app.css` and `public/fonts/` (all pages of the interface), `src/Admin/View.php` and `Icons.php` (the menu, the switch), `src/Web/Html.php` (`css()`, the restore wizard; it has no menu and no switch and follows the system). The tests do not look at colours; contrast was computed from the values above with the formula of WCAG 2.x and the pages were looked at in both themes at desktop width and at 375 px.
