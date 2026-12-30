# Roadmap

**Now: v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Replace\Validator`, `Replace\Staging`, `Versions\Store` with PHPUnit. Milestone 2: `Replace\Journal`, `Replace\Swapper`, `Sizes\Regenerator`, `Sizes\OldNames`, with the interrupted-swap tests. Milestone 3: `Replace\Preview`, `Admin\Links`, `Admin\ReplaceScreen`. Milestone 4: `Versions\Restorer`, `Cache\Notifier`. Milestone 5: `Api`. Milestone 6: `Lifecycle`, Site Health, Copy diagnostics, the multisite and uninstall suites (§14).

**Next:** feedback from the first users, then the **later** rows of the parity table, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).

**Decided (#103):** replace from a URL is not doing (SPEC §7, §13). More than one previous version and bulk replace from a zip are Pro candidates, not free v0.2; neither is built in v0.1 or v0.3.

**Banked: v0.3** (`priority:3`, factory#1218): the attachment's modified date on a replace or restore (SPEC §4, §9 step 7). Not in v0.1.
