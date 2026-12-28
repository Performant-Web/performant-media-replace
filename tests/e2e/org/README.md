# Org pain suite

The shared end-to-end tests every Performant plugin runs. They encode the factory's trust rules (STANDARDS.md §1) and the most common failure patterns from wordpress.org reviews. The full list, with what each test does and when it fails, is in the factory's [QUALITY.md §3](https://github.com/Performant-Web/factory/blob/main/QUALITY.md).

| Spec | Checks | Here |
| --- | --- | --- |
| `lifecycle.spec.ts` | activate → main flow → deactivate → uninstall with a clean `debug.log` and nothing left behind | present |
| `no-nags.spec.ts` | no notices from us outside our own screens | present |
| `menus.spec.ts` | only the menu entries SPEC declares (Media (the Replace file links; no menu item)) | present; none until the screen exists |
| `no-outbound.spec.ts` | no outbound request from our files with default settings, and no front-end request to a host the site doesn't ask without us | present |
| `security.spec.ts` | every entry point of ours refuses anonymous users, subscribers and missing or wrong nonces | present; no entry point yet, and a new one fails the spec until it is added |
| `autoload.spec.ts` | autoloaded options grow by at most 2 KB from before a first activation to after the main flow | present |
| `frontend-zero.spec.ts` | no added front-end queries; time recorded, not gated (row 109) | present |
| `textdomain.spec.ts` | no early text-domain loading notices in a non-English locale; our screen's heading translated | present |
| `a11y.spec.ts` | axe-core on each of our screens: no serious or critical violations | present |
| `admin-visual.spec.ts` | screenshots of our screens, left-to-right and right-to-left | present |
| `no-email.spec.ts` | no `wp_mail()` call SPEC does not name | present |
| `upgrade.spec.ts` | upgrading from every released version keeps data and settings | after the first release; not applicable to 0.1.0 (no earlier version), due with the release after it |

The test-only fixtures in `tests/e2e/fixtures/` are copied into the tests site's `mu-plugins` by the spec that needs them, and removed after it. `no-outbound.spec.ts`, `autoload.spec.ts` and `lifecycle.spec.ts` share the main flow in `tests/e2e/utils/main-flow.ts`.

## Shown failing by

A new test is shown failing before it is trusted (QUALITY §8.1). To repeat the proof, make the one temporary change below, run the spec with `bin/check --gate` after touching it (the gate runs the specs that changed), read the failing line, then revert.

| Spec | Temporary change | Fails on |
| --- | --- | --- |
| `no-email.spec.ts` | `add_action( 'admin_init', static function () { wp_mail( 'a@example.com', 'x', 'y' ); } );` in the main plugin file | `wp_mail() calls made from our files (SPEC names no email)` |
| `a11y.spec.ts` | an `<img>` without `alt` inside the replace screen's `<h1>` (not a removed label: the other specs find the field by its label and would stop first) | `serious or critical axe violations on replace-screen` (`image-alt`, critical) |
| `textdomain.spec.ts` | `__( 'Temporary', 'performant-media-replace' );` at the end of the main plugin file, so it runs before `init` | `translations of ours loaded before init` |
| `admin-visual.spec.ts` | `style="color:red"` on the replace screen's `<h1>` | the `toHaveScreenshot` comparison, 324 pixels different against a limit of 100 |

The visual limit is an absolute 100 pixels (`maxDiffPixels`). It was a 1% ratio of the whole screen, and the red heading passed under it, so the spec could not fail on a small change.

Run it with the rest of the e2e suite: `bin/check --full`.
