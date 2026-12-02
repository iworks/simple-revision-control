/**
 * Asset pipeline — JS only (concat → terser); this plugin has no CSS sources.
 * Output paths and file names mirror the old Grunt pipeline exactly
 * (the PHP code enqueues these files — never change them).
 */

import { dirname, join, resolve } from "node:path";
import { log } from "./consoleHelpers.mjs";
import { config } from "./config.mjs";
import {
  concatFiles,
  minifyJS,
  writeFileAtomic,
  prettierSources,
  cleanGlob,
} from "./tools.mjs";

const root = resolve(dirname(new URL(import.meta.url).pathname), "..");

/**
 * Banner prepended to concatenated bundles (grunt `concat` template).
 *
 * @return {string}
 */
function concatBanner() {
  return [
    `/*! ${config.title} - ${config.version}`,
    ` * ${config.homepage}`,
    ` * Copyright (c) ${config.buildYear}`,
    ` * Licensed ${config.license} */`,
    "",
  ].join("\n");
}

/**
 * Banner prepended to minified bundles (grunt `uglify` template — note the `;`).
 *
 * @return {string}
 */
function minBanner() {
  return [
    `/*! ${config.title} - ${config.version}`,
    ` * ${config.homepage}`,
    ` * Copyright (c) ${config.buildYear};`,
    ` * Licensed ${config.license} */`,
    "",
  ].join("\n");
}

/**
 * JS pipeline: concat admin sources → admin.js → terser minify → admin.min.js.
 */
export async function buildJS() {
  const srcDir = join(root, config.jsSrcDir);
  const files = [];
  for (const file of config.jsFiles) {
    const path = join(srcDir, file);
    if (await Bun.file(path).exists()) {
      files.push(path);
    }
  }
  if (!files.length) {
    log(`js — ${config.jsSrcDir}/ has no sources, bundle skipped`, "w");
    return;
  }
  const concat = await concatFiles(files, concatBanner());
  const outFile = join(root, config.scriptsDir, config.jsBundle);
  writeFileAtomic(outFile, concat);
  const min = await minifyJS(concat, minBanner());
  writeFileAtomic(outFile.replace(/\.js$/, ".min.js"), min);
  log("js — bundles concatenated and minified", "s");
}

/**
 * Prettier pass over the JS/JSON sources (build pipelines run it first).
 */
export async function formatSources() {
  await prettierSources([
    "assets/scripts/src/**/*.js",
    "bundler/**/*.js",
    "bundler/**/*.mjs",
    "*.js",
  ]);
  log("prettier — sources formatted", "s");
}

/**
 * Remove built files (grunt `clean` semantics).
 */
export async function cleanCompiled() {
  await cleanGlob("assets/scripts/*.js");
  await cleanGlob("assets/scripts/*.map");
  await cleanGlob("languages/*.mo");
  log("clean — built JS and languages/*.mo removed", "i");
}
