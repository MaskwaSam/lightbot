#!/usr/bin/env node

import crypto from "node:crypto";
import fs from "node:fs";
import path from "node:path";
import { spawnSync } from "node:child_process";

const root = path.resolve(import.meta.dirname, "..");
const config = JSON.parse(fs.readFileSync(path.join(root, "lightbot-source.json"), "utf8"));
const args = new Set(process.argv.slice(2));
const sourceOption = process.argv.find((arg) => arg.startsWith("--source="));
const source = path.resolve(root, sourceOption ? sourceOption.slice(9) : config.defaultSource);
const patchPath = path.join(root, config.patch);
const output = path.join(root, config.output);

function run(command, commandArgs, cwd) {
  const result = spawnSync(command, commandArgs, {
    cwd,
    stdio: "inherit",
    encoding: "utf8",
  });
  if (result.status !== 0) {
    throw new Error(`${command} ${commandArgs.join(" ")} failed with status ${result.status}`);
  }
}

function capture(command, commandArgs, cwd) {
  const result = spawnSync(command, commandArgs, {cwd, encoding: "utf8"});
  if (result.status !== 0) throw new Error(result.stderr || `${command} failed`);
  return result.stdout;
}

function sha256(file) {
  return crypto.createHash("sha256").update(fs.readFileSync(file)).digest("hex");
}

if (!fs.existsSync(source)) {
  run("git", ["clone", config.remote, source], root);
  run("git", ["checkout", "--detach", config.baseCommit], source);
  run("git", ["apply", patchPath], source);
}

const lockHash = sha256(path.join(source, "package-lock.json"));
if (lockHash !== config.packageLockSha256) {
  throw new Error(`package-lock.json hash mismatch: ${lockHash}`);
}

const actualPatch = capture(
  "git",
  ["diff", "--binary", "--full-index", config.baseCommit],
  source
);
if (args.has("--update-patch")) {
  fs.writeFileSync(patchPath, actualPatch, "utf8");
  process.stdout.write(`updated ${path.relative(root, patchPath)}\n`);
}
const expectedPatch = fs.readFileSync(patchPath, "utf8");
if (actualPatch !== expectedPatch) {
  throw new Error("Readable Lightbot source differs from the tracked Moodle patch");
}

if (args.has("--verify-only")) {
  process.stdout.write(`verified ${source}\n`);
  process.exit(0);
}

if (!args.has("--skip-install")) run("npm", ["ci"], source);
run("npm", ["run", "lint"], source);
run("npm", ["run", "build"], source);

for (const generated of ["index.html", "img", "media"]) {
  fs.rmSync(path.join(output, generated), {recursive: true, force: true});
}
for (const entry of fs.readdirSync(path.join(source, "dist"))) {
  if (entry === ".DS_Store") continue;
  fs.cpSync(path.join(source, "dist", entry), path.join(output, entry), {recursive: true});
}

run("node", ["scripts/build-amd.mjs"], root);
process.stdout.write(`game index sha256 ${sha256(path.join(output, "index.html"))}\n`);
