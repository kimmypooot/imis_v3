# csc-ui rollout to the remaining hub systems — design

## Intent and why

IMIS, ROOMS and ICT SRTS already depend on `@cscro8/ui` (`../csc-ui`) for
design tokens, dark mode, the `AppShell` layout and shared primitive
components, so they look and behave as one product. Several more systems
under the IMIS hub predate `csc-ui` and still carry their own hand-copied
"keep in sync" fork of the tokens and a near-duplicate set of primitive
components (`Button`, `Badge`, `Table`, `Card`, `Pagination`, form inputs,
`Alert`, `Modal`, `Spinner`). This rollout brings five of them onto the
shared kit the same way ROOMS and ICT SRTS already went, so a future token
or component change happens once, in `csc-ui`, instead of five more places.

## Scope

In scope, confirmed with the project owner:

- **JPortal** (`jportal`)
- **GAD Corner** (`gad-corner`)
- **CARES** (`psed-app` — APP_NAME="CSC RO VIII CARES")
- **HUMANS** (`psed-humans` — APP_NAME="CSC RO VIII HUMANS")
- **ETTS** (`etts`) — already uses IMIS's own look (same component names,
  same token-block convention), so the recipe applies directly. ETTS has
  107 staged files from an unrelated, in-flight feature
  (`docs/superpowers/specs/2026-11-13-process-transaction-design.md`).
  Checked the actual overlap: it touches `resources/js/Layouts/StaffLayout.vue`
  (one added nav-item line) and `resources/css/app.css` (row-highlight
  animation rules, outside the `@theme` token block) — small and
  non-conflicting with what this migration touches. Per the project owner
  ("apply what we can feasibly"): build on top of the staged changes rather
  than reverting them — carry the new nav item into the `AppShell` version
  of the layout, leave the row-highlight CSS alone. If a part of phase 1 or
  2 does turn out to collide with the in-flight feature in a way that can't
  be reconciled cleanly, do what's feasible and flag the rest rather than
  forcing it.

Explicitly out of scope:

- **ProCTAD** (`proctad_main`) — excluded per the project owner.
- `proctad` (remote `kimmypooot/proctad.git`, `testing-branch`) — a separate
  repo from `proctad_main`, also excluded.
- Any other sibling app under `public_html` not named above.
- `csc-ui` itself, unless a genuine gap is found while migrating one of the
  five (see Anti-goals).

The other four apps in scope carry only trivial local diffs (lockfile drift,
a couple of untracked junk files) — confirmed clean enough to proceed.

## Goals

- Each of the five apps imports `tokens.css` from `@cscro8/ui` instead of
  its own `@theme` block, with no visible color/spacing/typography change
  in light mode.
- Each app gets `theme.js` dark-mode support (`createTheme` / `useTheme` /
  `themeBootScript`), matching IMIS, with its own `localStorage` key — this
  is a net-new, visible feature for all five (none has dark mode today).
  Per the project owner, the toggle is exposed in each app's user menu
  immediately, not wired-but-hidden.
- Each app's authenticated staff layout becomes a thin wrapper around
  `@cscro8/ui`'s `AppShell` (brand, nav, search if the app has one, actions,
  overlays, footer slots), the way ROOMS's and ICT SRTS's `StaffLayout.vue`
  already do. Unauthenticated/public or kiosk layouts (gad-corner's
  `SiteLayout`, ETTS's `KioskLayout`) are **not** wrapped in `AppShell` —
  they keep their own chrome, but still pull `tokens.css` and the
  dark-mode plumbing for visual consistency. Builder's call, consistent
  with the anti-goal below about not forcing a shell onto a page it wasn't
  built for.
- Each app's hand-rolled duplicate primitives — `UI/Button`, `UI/Badge`,
  `UI/StatusBadge`, `UI/Table`, `UI/Card`, `UI/Pagination`, `UI/Spinner`,
  `Forms/TextInput`, `Forms/Select`, `Forms/InputLabel`, `Forms/InputError`,
  `Forms/FileInput`, `Feedback/Alert`, `Feedback/Modal` — are replaced at
  every call site with the `@cscro8/ui` component, then deleted.
- Genuinely app-specific components (ETTS's kiosk `KSelect`/`KButton`,
  domain badges like `TransactionStatusBadge`/`TransmittalStatusBadge`,
  dashboards) stay, restyled only where they currently hard-code a
  color/spacing value that `tokens.css` already provides.
- Each app still builds (`npm run build`) and its existing automated test
  suite still passes.
- Each repo gets its own commit(s) and is pushed to its own `main` (no PR
  step, per the project owner).

## Non-goals

- No new features, no backend/controller changes, no new permissions.
- No change to any app's own branding content (name, logo) beyond what the
  shared tokens already standardize.
- No change to how `csc-ui` is installed (`file:../csc-ui`) or packaged; the
  README's noted future move to a git dependency is not in scope.

## Anti-goals

- A build that looks "mostly the same" but silently drifts — a missed
  dark-mode class, a button that loses the loading/success morph, a table
  that loses sorting — the point is parity with IMIS/ROOMS, not an
  approximation.
- Breaking a working flow by forcing it into a generic `csc-ui` component
  that doesn't fit (e.g. ETTS's kiosk screens, or any public/kiosk-facing
  page forced into the authenticated `AppShell`). Where `csc-ui` has no
  equivalent, or the page isn't an authenticated staff screen, the
  component/layout stays app-specific rather than being forced.
- Reverting or fighting ETTS's in-flight, staged feature work instead of
  building on top of it.
- Extending `csc-ui` unilaterally mid-migration. If a real gap turns up,
  stop and report it instead of patching around it in one app only.

## Constraints

- `csc-ui` carries no Vue/Inertia of its own: each app's `vite.config.js`
  needs `resolve.dedupe: ['vue', '@inertiajs/vue3']` and
  `server.fs.allow: ['.', '../csc-ui']`.
- `csc-ui` is consumed via `"@cscro8/ui": "file:../csc-ui"`, which only
  resolves because the folder sits beside each app on this box.
- Each app's current tokens were hand-copied and may have drifted from
  `csc-ui/css/tokens.css` despite the "keep in sync" comment — diff before
  deleting, don't assume they match.
- ETTS carries 107 staged files from an unrelated in-flight feature. The
  parts of that diff touching `StaffLayout.vue` and `resources/css/app.css`
  are small and outside the `@theme` token block (confirmed above) — build
  the migration on top of them, don't revert or `git stash` them away.

## Approach

There is one sensible approach: replicate the pattern already proven on
ROOMS and ICT SRTS — both migrated already, both in active use — rather
than inventing a new integration style. All five target apps (jportal,
gad-corner, psed-app, psed-humans, etts) already mirror each other's
pre-migration token block and component names almost exactly — the same
two-phase recipe applies to all of them. ETTS additionally needs its
phase 1 layout/CSS edits made carefully on top of its staged, in-flight
changes rather than overwriting them.

**Phase 1 — infrastructure** (mechanical, per app):

1. Add `"@cscro8/ui": "file:../csc-ui"` to `package.json`; `npm install`.
2. Diff the app's `@theme` block against `csc-ui/css/tokens.css`. Where
   values match, delete the local block and
   `@import '@cscro8/ui/tokens.css';` instead. Where they differ, surface
   the difference before deciding — don't silently drop a real
   customization.
3. Wire up `useTheme` via `createTheme('<app>-theme')` (its own storage key)
   and the `themeBootScript()` snippet in `<head>`.
4. Update `vite.config.js`: add `dedupe` and `server.fs.allow`.
5. Rework the staff layout(s) to wrap `AppShell`, moving brand/nav/search/
   actions/footer into its slots, following ROOMS's `StaffLayout.vue` as
   the template.
6. `npm run build` and a visual smoke pass via the dev server before moving
   to phase 2.

**Phase 2 — component sweep** (judgment-heavy, per app):

1. Replace every call site of the app's local `UI/Button`, `UI/Badge`,
   `UI/StatusBadge`, `UI/Table`, `UI/Card`, `UI/Pagination`, `UI/Spinner`,
   `Forms/TextInput`, `Forms/Select`, `Forms/InputLabel`, `Forms/InputError`,
   `Forms/FileInput`, `Feedback/Alert`, `Feedback/Modal` with the matching
   `@cscro8/ui` import, per-file, as ROOMS does.
2. Delete the now-unused local duplicates.
3. Leave app-specific components in place; restyle only where they
   hard-code a value `tokens.css` already provides.
4. `npm run build` again, run the app's existing test suite, fix anything
   the sweep broke.

**Order**: smallest first to prove the recipe cheaply, ETTS last both
because it's the biggest (27 pages) and because of its in-flight staged
work — HUMANS (13 pages) → JPortal (16) → GAD Corner (19) → CARES (23) →
ETTS (27).

## Execution & verification

- Each app is an independent unit of work (its own repo) — plan to run one
  implementation pass per app rather than interleaving them.
- Per app, after phase 1 and phase 2: `npm run build`; run the PHP test
  suite that exists for it; and a manual click-through on the dev server
  of sign-in, dashboard, one list page, one form, one modal, and the
  dark-mode toggle — exercising the UI in a browser rather than trusting
  the build alone, per project convention.
- Commit per app describing the `csc-ui` migration; push straight to that
  repo's `main` (no PR, per the project owner).
- If a page needs something a `csc-ui` equivalent doesn't support (a prop,
  a slot, a behavior), stop and report it rather than forcing a mismatched
  replacement or silently extending `csc-ui`.

## What's left to the builder (per app)

- The exact mapping from each local component's props/slots to its
  `csc-ui` equivalent, file by file.
- Whether a given domain-specific component (e.g. a badge variant) is a
  true duplicate (delete) or genuinely bespoke (keep, restyle).
- The precise diff between the app's current tokens and `csc-ui`'s
  canonical `tokens.css`, and what to do with any real delta found.
