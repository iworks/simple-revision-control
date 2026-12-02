# Classes — Simple Revision Control

> Reference for work on PHP classes: base class, main class, revision control,
> options, AJAX, and the vendored iworks frameworks.
> Read only when the task involves these areas.

## Class hierarchy

```
iWorks_Simple_Revision_Control_Base           (abstract, class-…-base.php)
├── iWorks_Simple_Revision_Control            (main class, class-…-control.php)
└── iworks_simple_revision_control_github     (self-updater, class-…-github.php)
```

## Base class (class-simple-revision-control-base.php)

`iWorks_Simple_Revision_Control_Base` — abstract, singleton-ish
(protected constructor): sets `$debug` (true under `WP_DEBUG`), stores shared
state for the main and github classes.

## Main class (class-simple-revision-control.php)

`iWorks_Simple_Revision_Control extends iWorks_Simple_Revision_Control_Base` —
required once from `simple-revision-control.php` (guarded by
`class_exists( 'iWorks_Simple_Revision_Control' )`).

- `__construct()` — resolves `$file` (plugin main file path via nested
  `dirname()`), sets `$this->plugin_file`, registers hooks:
    - `admin_notices` → `action_maybe_show_notice_after_delete_revisions()`
      (feedback after bulk/AJAX revision deletion);
    - `init` (PHP_INT_MAX) → `change_post_type_revision_support()` — applies the
      per-post-type revision configuration from options;
    - `wp_ajax_simple_revision_control_delete_revisions` →
      `action_ajax_delete_revisions()` (nonce'd per-post revision deletion);
    - `handle_bulk_actions-edit-post` → `filter_delete_revisions()` — bulk
      "delete revisions" action on the post list table;
    - `post_row_actions` (PHP_INT_MAX) → `filter_maybe_add_post_row_actions()` —
      per-post "delete revisions" link when revisions exist;
    - `wp_revisions_to_keep` (PHP_INT_MAX) → `wp_revisions_to_keep()` — enforces
      the per-post-type limit (-1 unlimited, 0 none, N custom). In `unlimited`
      mode: forces -1, unless the `respect_wp_post_revisions` option is on,
      in which case core's value (computed from the `WP_POST_REVISIONS`
      constant in wp-config.php) flows through untouched;
    - `iworks_plugin_get_options` → `filter_add_post_types_options()` — injects
      per-custom-post-type settings into the iworks options page, grouped by
      post type: a `heading` with the post-type label followed by its rows
      (Mode radio / number / age select); post and page do the same statically
      in `etc/options.php`. When `WP_POST_REVISIONS` actually limits
      revisions (false, 0, or N — core defines it as true when wp-config.php
      does not set it, so a plain defined() check is meaningless), a notice
      shows right after the page title (before the tabs) via
      `action_show_wp_post_revisions_notice()` on the
      `iworks/options/show_page/form/before` hook: it reports the constant's
      value and whether the plugin respects it (toggle on — constant wins,
      plugin's number settings not applied) or overrides it (toggle off).
      Reads the toggle via `get_option()` directly — calling
      `$this->options->get_option()` here would recurse (default-value
      computation re-applies this filter). The toggle itself is removed
      from the Info & Tools tab when the constant is not limiting
      (not defined, or core default true) — it would have no effect;
    - `simple_revision_control_utilization` → `filter_get_utilization()` —
      DB utilization report (revision counts per post type) shown on the
      options page;
    - `iworks_rate_notice_logo_style` → `filter_plugin_logo()` — plugin logo in
      the rate-me notice.
    - `simple_revision_control_delete_old_revisions` (cron) →
      `action_cron_delete_old_revisions()` — daily cleanup of revisions older
      than the configured age limit (see below).
- Assets: enqueues `simple-revision-control-admin` on its admin page —
  `assets/scripts/admin.js` (`.min.js` in production; unminified with
  `filemtime()` version under `WP_DEBUG`).
- Settings link on the Plugins screen (`plugin_action_links_…`).

### Revision age limit (2.3.0)

Second dimension of revision control: "keep revisions for N days" per post
type. Options `post_age` / `page_age` (group `post_type_age`, plus
`{cpt}_age` for custom post types injected by `filter_add_post_types_options()`),
select values `always` (default, no cleanup) / 7 / 30 / 90 / 180 / 365.

- `schedule_age_cron()` (called from `admin_init()`) — schedules the daily
  `simple_revision_control_delete_old_revisions` cron when any post type has a
  numeric limit, unschedules when none does.
- `get_age_limits()` — returns `{post_type: days}` for active limits only.
- `action_cron_delete_old_revisions()` — per limited post type, one prepared
  `select ID … where post_type = 'revision' and post_date_gmt < %s` query,
  then per ID: passes through the `iworks/simple-revision-control/delete`
  filter and matches the parent post's type before `wp_delete_post()`.
  Runs without a logged-in user — authorization comes from the stored
  configuration (limits exist), not `current_user_can()` (cron-security rule).

## GitHub self-updater (class-simple-revision-control-github.php)

`iworks_simple_revision_control_github` — updates the plugin from the GitHub
repository (`plugin_popup` / `modify_transient` style hooks, textdomain load
on `init`). Loaded conditionally by the main class when the file exists.
**Excluded from the WordPress.org release ZIP** (wporg releases must not
self-update from GitHub).

## Options layer (etc/options.php + iworks_options)

- One options page (`index`) under Settings → "Revisions"
  (`page_title` "Revisions configuration", `menu: 'options'`),
  enqueues `simple-revision-control-admin` scripts.
- Per-post-type revision settings are injected at runtime by
  `filter_add_post_types_options()` (not stored statically in options.php):
  unlimited (-1) / none (0) / custom N per post type with `revisions` support.
- Misc options (rate notice copy, message titles) for the iworks rate framework.

## Vendored frameworks (includes/iworks/)

- `options/` — `iworks_options`: settings pages, option storage and upgrade
  routines. Configured from `etc/options.php`; option names get the
  `simple_revision_control_` prefix. Separate git repo (submodule) —
  treat as vendor, do not refactor.
- `rate/` — rate-it / "enjoying this plugin?" admin notices and templates,
  wired via the `IWORKS_RATE_TEXTDOMAIN` placeholder. Separate git repo
  (submodule) — vendor.
- `simple-revision-control/` — the plugin's own classes; also a submodule —
  update with `bun run update-libs`.

## Known pitfalls (do not fix without approval)

- `assets/scripts/src/admin/options.js` is in the concat order but missing
  from the repo (grunt-era leftover) — the bundler concatenates only
  existing files.
- `etc/options.php` has no ABSPATH guard (Plugin Check error) — vendor-style
  file, fix only with approval.
- The GitHub updater is loaded whenever its file exists, so the wporg
  copy rules must keep excluding it (see `build.md`).
