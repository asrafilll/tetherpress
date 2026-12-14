# Design

`tetherpress.lembar` holds every TetherPress screen, drawn in Lembar before any code is written.

- One row per page, top to bottom. States (empty, error, confirm, mobile) sit to the right in the same row.
- Each row ends with the newest version (`v2`, `v3`). Build from the newest one.
- `exports/` has PNGs of the main screens; `exports/v2/` has the current polished versions.

Screens: Home, Connect an AI, sign-in page, Activity, change detail, Abilities, Connected apps, Settings, Health check.
