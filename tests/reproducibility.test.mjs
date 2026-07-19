import assert from "node:assert/strict";
import crypto from "node:crypto";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import test from "node:test";
import { execFileSync, spawnSync } from "node:child_process";
import { fileURLToPath } from "node:url";

const root = new URL("../", import.meta.url);
const config = JSON.parse(fs.readFileSync(new URL("../lightbot-source.json", import.meta.url), "utf8"));

function read(relative) {
  return fs.readFileSync(new URL(relative, root));
}

function sha256(value) {
  return crypto.createHash("sha256").update(value).digest("hex");
}

function expectGateFailure(arguments_, expected) {
  const result = spawnSync(
    "node",
    ["scripts/verify-generated.mjs", "--reuse-node-modules", ...arguments_],
    {cwd: new URL("../", import.meta.url), encoding: "utf8", stdio: "pipe"}
  );
  assert.notEqual(result.status, 0, "reproducibility gate unexpectedly passed");
  assert.match(`${result.stdout}\n${result.stderr}`, expected);
}

function withTemporaryDirectory(callback) {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), "lightbot-repro-test-"));
  try {
    callback(directory);
  } finally {
    fs.rmSync(directory, {recursive: true, force: true});
  }
}

function copyPlugin(directory) {
  const copy = path.join(directory, "lightbot");
  fs.cpSync(new URL("../mod/lightbot", import.meta.url), copy, {recursive: true});
  return copy;
}

test("tracked patch exactly represents the readable game source", () => {
  const expected = read(config.patch).toString("utf8");
  const actual = execFileSync(
    "git",
    ["-C", "Lightbot", "diff", "--binary", "--full-index", config.baseCommit],
    {cwd: new URL("../", import.meta.url), encoding: "utf8"}
  );
  assert.equal(actual, expected);
  assert.equal(sha256(read("Lightbot/package-lock.json")), config.packageLockSha256);
});

test("clean pinned checkout reproduces the complete game and AMD artifacts", () => {
  execFileSync(
    "node",
    ["scripts/verify-generated.mjs", "--reuse-node-modules"],
    {cwd: new URL("../", import.meta.url), encoding: "utf8", stdio: "pipe"}
  );
});

test("gate rejects readable source changes when shipped artifacts remain old", () => {
  withTemporaryDirectory((directory) => {
    const source = path.join(directory, "Lightbot");
    execFileSync("git", ["clone", "--no-hardlinks", "--no-checkout", "Lightbot", source], {
      cwd: new URL("../", import.meta.url),
      stdio: "pipe",
    });
    execFileSync("git", ["checkout", "--detach", config.baseCommit], {cwd: source, stdio: "pipe"});
    execFileSync("git", ["apply", fileURLToPath(new URL(`../${config.patch}`, import.meta.url))], {
      cwd: source,
      stdio: "pipe",
    });
    fs.appendFileSync(path.join(source, "src/main.js"), "\n// intentional stale-source fixture\n");
    fs.symlinkSync(path.resolve("Lightbot/node_modules"), path.join(source, "node_modules"), "dir");
    expectGateFailure([`--source-root=${source}`], /Tracked patch is stale/);
  });
});

test("gate rejects a stale generated media file", () => {
  withTemporaryDirectory((directory) => {
    const plugin = copyPlugin(directory);
    fs.appendFileSync(path.join(plugin, "game/img/pattern.png"), Buffer.from([0]));
    expectGateFailure([`--plugin-root=${plugin}`], /Stale generated artifact: img\/pattern\.png/);
  });
});

test("gate rejects a stale AMD build", () => {
  withTemporaryDirectory((directory) => {
    const plugin = copyPlugin(directory);
    fs.appendFileSync(path.join(plugin, "amd/build/bridge.min.js"), "\n// stale fixture\n");
    expectGateFailure([`--plugin-root=${plugin}`], /Stale AMD artifact: bridge\.min\.js/);
  });
});

test("gate rejects credit chrome and duplicate accessible names in a shipped build", () => {
  withTemporaryDirectory((directory) => {
    const plugin = copyPlugin(directory);
    const index = path.join(plugin, "game/index.html");
    const original = fs.readFileSync(index, "utf8");
    const regressed = original
      .replace("<body", '<div id="credits"></div><body')
      .replace("lb-instruction-add", 'lb-instruction-add" aria-label="Add instruction');
    fs.writeFileSync(index, regressed);
    expectGateFailure([`--plugin-root=${plugin}`], /Stale generated artifact: index\.html/);
  });
});

test("readable source retains Moodle storage and message hardening", () => {
  const main = read("Lightbot/src/main.js").toString("utf8");
  const game = read("Lightbot/src/lightbot/lightbot.view.canvas.game.js").toString("utf8");
  assert.match(main, /createMoodleRuntimeStorage/);
  assert.match(main, /sessionStorage/);
  assert.match(main, /e\.source !== window\.parent \|\| e\.origin !== window\.location\.origin/);
  assert.doesNotMatch(main, /postMessage\([^)]*,\s*["']\*["']/s);
  assert.match(game, /window\.location\.origin/);
  assert.doesNotMatch(game, /},\s*["']\*["']\)/);
});

test("shipped game has distinct visible palette names and no credit insets", () => {
  const index = read("mod/lightbot/game/index.html").toString("utf8");
  assert.equal((index.match(/class=["'][^"']*lb-instruction-add/g) || []).length, 6);
  assert.doesNotMatch(index, /class=["'][^"']*lb-instruction-add[^>]*\baria-label=/g);
  assert.doesNotMatch(index, /id=["']credits2?["']/);
  assert.doesNotMatch(index, /lb-screen[^"']*\btop-5\b/);
  assert.doesNotMatch(index, /lb-screen[^"']*\bbottom-4\b/);
});
