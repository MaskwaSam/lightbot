#!/usr/bin/env node

import fs from "node:fs/promises";
import path from "node:path";
import { transform } from "../Lightbot/node_modules/esbuild/lib/main.js";

const root = path.resolve(import.meta.dirname, "..");
const outputOption = process.argv.find((arg) => arg.startsWith("--output-root="));
const outputRoot = outputOption ? path.resolve(outputOption.slice(14)) : root;
const modules = [
  {
    name: "mod_lightbot/bridge",
    source: "mod/lightbot/amd/src/bridge.js",
    output: "mod/lightbot/amd/build/bridge.min.js",
    dependencies: ["core/ajax", "core/notification"],
    parameters: ["Ajax", "Notification"],
    imports: [
      /^import Ajax from 'core\/ajax';\s*$/m,
      /^import Notification from 'core\/notification';\s*$/m,
    ],
    exports: ["init", "onProgressUpdate"],
  },
  {
    name: "mod_lightbot/view_toggle",
    source: "mod/lightbot/amd/src/view_toggle.js",
    output: "mod/lightbot/amd/build/view_toggle.min.js",
    dependencies: ["core/ajax", "core/notification", "mod_lightbot/bridge"],
    parameters: ["Ajax", "Notification", "Bridge"],
    imports: [
      /^import Ajax from 'core\/ajax';\s*$/m,
      /^import Notification from 'core\/notification';\s*$/m,
      /^import \{onProgressUpdate\} from 'mod_lightbot\/bridge';\s*$/m,
    ],
    prelude: "const onProgressUpdate = Bridge.onProgressUpdate;",
    exports: ["init"],
  },
  {
    name: "mod_lightbot/fullscreen",
    source: "mod/lightbot/amd/src/fullscreen.js",
    output: "mod/lightbot/amd/build/fullscreen.min.js",
    dependencies: [],
    parameters: [],
    imports: [],
    exports: ["init"],
  },
];

for (const module of modules) {
  let source = await fs.readFile(path.join(root, module.source), "utf8");
  for (const pattern of module.imports) source = source.replace(pattern, "");
  source = source.replace(/export const ([A-Za-z0-9_]+)\s*=/g, "const $1 =");
  if (/^\s*(?:import|export)\s/m.test(source)) {
    throw new Error(`Unsupported module syntax remains in ${module.source}`);
  }

  const dependencies = JSON.stringify(module.dependencies);
  const parameters = module.parameters.join(", ");
  const returned = module.exports.map((name) => `${name}: ${name}`).join(", ");
  const wrapped = [
    `define(${JSON.stringify(module.name)}, ${dependencies}, function(${parameters}) {`,
    `"use strict";`,
    module.prelude || "",
    source,
    `return {${returned}};`,
    `});`,
  ].join("\n");

  const built = await transform(wrapped, {
    minify: true,
    target: "es2018",
    legalComments: "none",
  });
  const outputPath = path.join(outputRoot, module.output);
  await fs.mkdir(path.dirname(outputPath), {recursive: true});
  await fs.writeFile(outputPath, built.code.trim() + "\n", "utf8");
  process.stdout.write(`${module.output}\n`);
}
