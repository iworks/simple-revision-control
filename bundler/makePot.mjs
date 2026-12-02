/**
 * Translations — wp-cli i18n make-pot / update-po / make-mo.
 * Replaces grunt-wp-i18n (makepot) and grunt-potomo.
 *
 * Churn guard: .pot/.po files are only written when translatable content
 * actually changed. wp-cli stamps fresh POT-Creation-Date / PO-Revision-Date
 * headers (and re-derives Project-Id-Version from the headers) on every run,
 * so raw output is compared with dates, version and generator stripped —
 * a date-only or version-only diff is discarded (the i18n no-noise rule).
 */

import { dirname, join, resolve } from "node:path";
import {
  copyFileSync,
  existsSync,
  readdirSync,
  readFileSync,
  renameSync,
  rmSync,
} from "node:fs";
import { log } from "./consoleHelpers.mjs";
import { config } from "./config.mjs";
import { spawnAsync } from "./spawnAsync.mjs";

const root = resolve(dirname(new URL(import.meta.url).pathname), "..");
const WP_CLI_URL =
  "https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar";

/**
 * Headers that change on every wp-cli run without any string change.
 * Project-Id-Version carries the plugin version, X-Generator the wp-cli
 * version — both are stripped so version bumps alone don't dirty the files.
 */
const NOISE_HEADERS =
  /^"?(POT-Creation-Date|PO-Revision-Date|Project-Id-Version|X-Generator):.*$/gm;

/**
 * Strip churn-only headers for comparison.
 *
 * @param {string} content POT/PO content.
 * @return {string} Content without noise headers.
 */
function stripNoise(content) {
  return content.replace(NOISE_HEADERS, "");
}

/**
 * Make sure wp-cli.phar is available; download it when missing.
 */
async function ensureWpCli() {
  const phar = join(root, config.wpCli);
  if (existsSync(phar)) {
    return phar;
  }
  log("wp-cli.phar not found — downloading…", "w");
  const result = await spawnAsync(
    "curl",
    ["-sSfL", WP_CLI_URL, "-o", config.wpCli],
    "wp-cli download",
    false,
  );
  if (result.code !== 0 || !existsSync(phar)) {
    const err = new Error(
      "wp-cli.phar is missing and the download failed. Download it manually from https://wp-cli.org/ and place it in the project root.",
    );
    err.friendly = true;
    throw err;
  }
  return phar;
}

/**
 * Run a wp-cli i18n command.
 *
 * @param {string[]} args Command arguments.
 * @param {string}   label Log label.
 */
async function wpCliI18n(args, label) {
  const phar = await ensureWpCli();
  const result = await spawnAsync(
    "php",
    [config.wpCli, "i18n", ...args, "--no-color"],
    label,
    false,
  );
  if (result.code !== 0) {
    const err = new Error(
      `${label}\n${result.stderr.trim() || result.stdout.trim()}`,
    );
    err.friendly = true;
    throw err;
  }
}

/**
 * Overwrite `target` with `generated` only when translatable content
 * (date/version-stripped) actually differs.
 *
 * @param {string} target    Final file path (e.g. languages/*.pot).
 * @param {string} generated Freshly generated file path (temp location).
 * @param {string} label     Log label.
 * @return {boolean} True when the file was updated.
 */
function writeIfChanged(target, generated, label) {
  const fresh = stripNoise(readFileSync(generated, "utf8"));
  if (existsSync(target)) {
    const current = stripNoise(readFileSync(target, "utf8"));
    if (current === fresh) {
      log(`${label} — no translatable changes, skipped`, "i");
      rmSync(generated);
      return false;
    }
  }
  renameSync(generated, target);
  return true;
}

/**
 * Build the .pot file and update all .po files.
 *
 * @param {boolean} makeMo Also compile .mo files (build:github).
 */
export async function makePot(makeMo = false) {
  const potFile = join(root, config.languagesDir, `${config.textdomain}.pot`);
  const tmpPot = `${potFile}.tmp`;
  const excludes = "release,node_modules,.git,.opencode,bundler,tests";
  await wpCliI18n(
    [
      "make-pot",
      ".",
      tmpPot,
      `--exclude=${excludes}`,
      `--slug=${config.textdomain}`,
      // The vendored iWorks submodules (options framework, rate notice)
      // use IWORKS_*_TEXTDOMAIN constants as their text domain, which
      // wp-cli cannot match by slug — it would silently drop those
      // strings and the .po translations for them. Grunt's makepot
      // (type: wp-plugin) included them; --ignore-domain keeps parity.
      "--ignore-domain",
    ],
    "make-pot",
  );
  const potChanged = writeIfChanged(potFile, tmpPot, "make-pot");

  const poFiles = existsSync(join(root, config.languagesDir))
    ? readdirSync(join(root, config.languagesDir)).filter((f) =>
        f.endsWith(".po"),
      )
    : [];
  /**
   * Only pl_PL is maintained in-repo by the author (the only language
   * whose proposals they can verify). Other .po files (e.g. sv_SE) are
   * left untouched: update-po would mechanically rewrite them (new
   * empty entries, reordered references), which nobody here can review.
   * They still ship as-is and get compiled to .mo on build:github.
   */
  const authorLanguages = ["pl_PL"];
  let poChanged = 0;
  if (potChanged) {
    for (const po of poFiles) {
      const locale = po.replace(/\.po$/, "");
      if (!authorLanguages.includes(locale)) {
        continue;
      }
      const poPath = join(root, config.languagesDir, po);
      const tmpPo = `${poPath}.tmp`;
      // update-po's <source> is the POT (what to merge in) and
      // <destination> is the PO file to update in place. Copy the
      // PO to the tmp path and update it there, then write-if-changed.
      copyFileSync(poPath, tmpPo);
      await wpCliI18n(["update-po", potFile, tmpPo], `update-po ${po}`);
      if (writeIfChanged(poPath, tmpPo, po)) {
        poChanged++;
      }
    }
  } else if (poFiles.length) {
    log("update-po — .pot unchanged, .po files skipped", "i");
  }
  if (makeMo) {
    // Always compile .mo files for the GitHub release: the self-updater
    // ships translations, and .mo must exist even when no .po changed
    // (missing/stale .mo on disk would silently drop translations).
    await wpCliI18n(["make-mo", config.languagesDir], "make-mo");
  }
  const parts = [
    potChanged ? potFile : null,
    poChanged ? `${poChanged} .po updated` : null,
    makeMo ? ".mo compiled" : null,
  ].filter(Boolean);
  log(parts.length ? `i18n — ${parts.join(" + ")}` : "i18n — up to date", "s");
}
