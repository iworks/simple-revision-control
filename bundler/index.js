#!/usr/bin/env bun
/**
 * Bundler entry point — replaces the old Grunt pipeline.
 *
 * Modes:
 *   dev (default) — watcher, compile on change (no ZIP, no i18n)
 *   compile       — one-shot asset compile (old `grunt` default task)
 *   build         — both flavors: build:github + build:wporg
 *   build:wporg   — production build → release/wporg/{name}.zip
 *   build:github  — production build + .mo → release/github/{name}.zip
 *   plugin-check  — Plugin Check (PCP) on the built wporg release,
 *                   full report saved to plugin-check.log
 *   build:github  — production build + .mo → release/github/{name}.zip
 *   make-pot      — translations only (.pot + .po update)
 *   test          — PHPUnit (tests/php/phpunit.xml)
 *   update-libs   — update iWorks library submodules
 */

import { dirname, join, resolve } from "node:path";
import { existsSync, watch, writeFileSync } from "node:fs";
import { executionTime, log } from "./consoleHelpers.mjs";
import { ProgressBar } from "./progressBar.mjs";
import { spawnAsync } from "./spawnAsync.mjs";
import { config } from "./config.mjs";
import { buildJS, formatSources, cleanCompiled } from "./pipelines.mjs";
import { prettierFile } from "./tools.mjs";
import { makeZip } from "./makeZip.mjs";
import { makePot } from "./makePot.mjs";
import { pluginCheck } from "./pluginCheck.mjs";

const root = resolve(dirname(new URL(import.meta.url).pathname), "..");

/**
 * Friendly error printer — one-liners, no stack traces.
 *
 * @param {*} error Thrown error.
 */
function printError(error) {
  const message = error?.friendly
    ? error.message
    : error?.stack || String(error);
  log(message, "e");
}

/**
 * One-shot asset compile (CSS + JS).
 *
 * @param {object} options
 * @param {boolean} options.format Run the prettier pass first.
 */
async function compileAssets({ format = false } = {}) {
  if (format) {
    await formatSources();
  }
  await buildJS();
}

/**
 * Production build for one flavor.
 *
 * @param {string} flavor "wporg" or "github".
 * @param {boolean} runTests Gate the build on PHPUnit first. The combined
 *   `build` mode runs both flavors — tests then execute once up front, not
 *   per flavor (pass false for subsequent flavors).
 */
async function build(flavor, runTests = true) {
  const start = Date.now();
  try {
    const steps = runTests ? 7 : 6;
    const bar = new ProgressBar(steps);
    // bun-compile-tests rule: tests are the FIRST build task on Linux and
    // gate the build — a red suite aborts before any compiling/packaging.
    if (runTests && process.platform === "linux") {
      bar.tick("test");
      const code = await test(true);
      if (code !== 0) {
        log("BUILD FAILED (tests)", "e");
        process.exit(code);
      }
    }
    bar.tick("clean");
    await cleanCompiled();
    bar.tick("prettier");
    await formatSources();
    bar.tick("js");
    await buildJS();
    bar.tick("i18n");
    await makePot(flavor === "github");
    bar.tick("zip");
    await makeZip(flavor);
    bar.tick("done");
    log(
      `BUILD OK (${flavor}) in ${((Date.now() - start) / 1000).toFixed(2)}s`,
      "s",
    );
  } catch (error) {
    log("BUILD FAILED", "e");
    printError(error);
    process.exit(1);
  }
}

/**
 * Dev watcher — compile changed assets, no ZIP, no i18n.
 */
function dev() {
  const exitAfterMs = Bun.env.DEV_EXIT_AFTER_MS || "";
  if (exitAfterMs) {
    setTimeout(() => {
      log(`dev — exiting after ${exitAfterMs} ms (DEV_EXIT_AFTER_MS)`, "i");
      process.exit(0);
    }, Number(exitAfterMs));
  }
  log(
    "dev — watching for changes (no auto browser reload, refresh manually)",
    "i",
  );

  let timer = null;
  const queue = new Set();

  const processQueue = async () => {
    timer = null;
    const changed = [...queue];
    queue.clear();
    const js = changed.some(
      (f) => f.startsWith("assets/scripts/src/admin/") && f.endsWith(".js"),
    );
    if (!js) {
      return;
    }
    try {
      for (const file of changed.filter(
        (f) => f.startsWith("assets/scripts/src/admin/") && f.endsWith(".js"),
      )) {
        await prettierFile(join(root, file));
      }
      await compileAssets();
      log(`dev — rebuilt (${changed.length} changed)`, "s");
    } catch (error) {
      printError(error);
    }
  };

  watch(root, { recursive: true }, (event, filename) => {
    if (!filename) {
      return;
    }
    const rel = filename.replace(/\\/g, "/");
    const relevant =
      rel.startsWith("assets/scripts/src/admin/") && rel.endsWith(".js");
    if (!relevant) {
      return;
    }
    queue.add(rel);
    if (!timer) {
      timer = setTimeout(processQueue, 200);
    }
  });
}

/**
 * PHPUnit.
 *
 * Standalone runs use --testdox so results appear grouped by class, with
 * each test's human-readable title. Build-gate runs (quiet) use dot-style
 * output — one dot per test, no per-test lines (bun-compile-tests rule).
 * A non-zero exit prints the failures in full and the caller stops the build.
 *
 * @param {boolean} quiet Compact dot-style output for the build pipeline.
 * @return {number} PHPUnit exit code.
 */
async function test(quiet = false) {
  const phpunit = join(root, "vendor/bin/phpunit");
  const command = existsSync(phpunit) ? phpunit : "phpunit";
  const result = await spawnAsync(
    command,
    [
      "--configuration",
      "tests/php/phpunit.xml",
      "--colors=always",
      quiet ? "" : "--testdox",
    ].filter(Boolean),
    "PHPUnit",
    false,
  );
  if (result.code !== 0) {
    // Failures must be visible in full, even in quiet mode.
    if (result.stdout.trim()) {
      console.log(result.stdout.trim());
    }
    if (result.stderr.trim()) {
      console.error(result.stderr.trim());
    }
    log(
      "If phpunit is not installed, run `composer install` (dev dependencies).",
      "w",
    );
    return result.code;
  }
  if (quiet) {
    // Dot-style gate: keep only the dots line and the summary. PHPUnit
    // prints the dots progress on STDERR, the summary on STDOUT.
    const lines = `${result.stderr}\n${result.stdout}`
      .split("\n")
      .map((line) => line.replace(/\x1b\[[0-9;]*K/g, ""))
      .map((line) => line.replace(/\x1b\[[0-9;]*m/g, ""))
      .map((line) => line.trimEnd())
      .filter(
        (line) =>
          /\.{3,}\s+\d+/.test(line) ||
          /^(OK|FAILURES|ERRORS|WARNINGS)/.test(line.trim()),
      );
    if (lines.length) {
      console.log(lines.join("\n"));
    }
  } else if (result.stdout.trim()) {
    console.log(result.stdout.trim());
  }
  log("PHPUnit passed", "s");
  return 0;
}

/**
 * Update the vendored iWorks libraries (git submodules).
 */
async function updateLibraries() {
  const submodules = [
    { path: "includes/iworks/options", label: "iWorks Options" },
    { path: "includes/iworks/rate", label: "iWorks Rate" },
    {
      path: "includes/iworks/simple-revision-control",
      label: "iWorks Simple Revision Control",
    },
  ];
  let failed = false;
  for (const { path, label } of submodules) {
    if (!existsSync(join(root, path))) {
      log(`update-libs — ${path} not found, skipped`, "w");
      continue;
    }
    log(`update-libs — updating ${label} (${path})`, "i");
    const result = await spawnAsync("git", ["-C", path, "pull"], label, false);
    if (result.stdout.trim()) {
      console.log(result.stdout.trim());
    }
    if (result.stderr.trim()) {
      console.log(result.stderr.trim());
    }
    if (result.code !== 0) {
      failed = true;
    }
  }
  if (failed) {
    log("update-libs — one or more submodules failed to update", "e");
    process.exit(1);
  }
  log("update-libs — all iWorks libraries updated", "s");
}

// ─── Mode dispatch ────────────────────────────────────────────────────────────

/**
 * Standalone Plugin Check (PCP) — runs against the last built wporg release
 * and saves the full report to plugin-check.log.
 */
async function runPluginCheck() {
  const start = Date.now();
  const result = await pluginCheck(config.name, config.version);
  const stamp = new Date().toISOString().replace("T", " ").slice(0, 19);
  const lines = [
    `# Plugin Check (PCP) — ${config.name} ${config.version}`,
    `# ${stamp} — exit ${result.code}, ${result.errors} error(s), ${result.warnings} warning(s)`,
    "",
    result.stdout.trim(),
  ];
  if (result.stderr.trim()) {
    lines.push("", "## stderr", "", result.stderr.trim());
  }
  writeFileSync(join(root, "plugin-check.log"), lines.join("\n") + "\n");
  log("plugin-check — log saved to plugin-check.log", "i");
  log(`plugin-check finished in ${((Date.now() - start) / 1000).toFixed(2)}s`);
  if (result.code !== 0) {
    process.exit(result.code);
  }
}

const mode = process.argv[2] || "dev";

const modes = {
  dev: () => dev(),
  compile: () =>
    executionTime("compile", () => compileAssets({ format: false })),
  build: async () => {
    // bun-compile-tests rule: gate the whole build once, before any flavor.
    if (process.platform === "linux") {
      const code = await test(true);
      if (code !== 0) {
        log("BUILD FAILED (tests)", "e");
        process.exit(code);
      }
    }
    await build("github", false);
    await build("wporg", false);
  },
  "build:wporg": () => build("wporg"),
  "build:github": () => build("github"),
  "plugin-check": () => runPluginCheck(),
  "make-pot": () => executionTime("make-pot", () => makePot(false)),
  test: (quiet) => test(quiet),
  "update-libs": () => updateLibraries(),
};

if (!modes[mode]) {
  log(
    `Unknown mode "${mode}". Available: ${Object.keys(modes).join(", ")}`,
    "e",
  );
  process.exit(1);
}

try {
  await modes[mode]();
} catch (error) {
  printError(error);
  process.exit(1);
}
