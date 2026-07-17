#!/usr/bin/env node

import assert from "node:assert/strict";
import crypto from "node:crypto";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import {spawnSync} from "node:child_process";

const root = path.resolve(import.meta.dirname, "..");
const config = JSON.parse(fs.readFileSync(path.join(root, "lightbot-source.json"), "utf8"));
const args = new Set(process.argv.slice(2));
const pluginOption = process.argv.find((arg) => arg.startsWith("--plugin-root="));
const sourceOption = process.argv.find((arg) => arg.startsWith("--source-root="));
const pluginRoot = path.resolve(pluginOption ? pluginOption.slice(14) : path.join(root, "mod/lightbot"));
const source = path.resolve(sourceOption ? sourceOption.slice(14) : path.join(root, config.defaultSource));
const patchPath = path.join(root, config.patch);
const temporary = fs.mkdtempSync(path.join(os.tmpdir(), "lightbot-repro-"));
const cleanSource = path.join(temporary, "Lightbot");
const amdOutput = path.join(temporary, "amd-output");

function run(command, commandArgs, cwd, options = {}) {
    const result = spawnSync(command, commandArgs, {
        cwd,
        encoding: "utf8",
        stdio: options.capture ? "pipe" : "inherit",
    });
    if (result.status !== 0) {
        throw new Error(result.stderr || result.stdout || `${command} ${commandArgs.join(" ")} failed`);
    }
    return result.stdout || "";
}

function sha256(file) {
    return crypto.createHash("sha256").update(fs.readFileSync(file)).digest("hex");
}

function filesUnder(directory, ignoredTopLevel = new Set()) {
    const files = [];
    function walk(current, relative = "") {
        for (const entry of fs.readdirSync(current, {withFileTypes: true})) {
            const nextRelative = relative ? `${relative}/${entry.name}` : entry.name;
            const topLevel = nextRelative.split("/")[0];
            if (entry.name === ".DS_Store" || ignoredTopLevel.has(topLevel)) continue;
            const absolute = path.join(current, entry.name);
            if (entry.isDirectory()) walk(absolute, nextRelative);
            else if (entry.isFile()) files.push(nextRelative);
            else throw new Error(`Unsupported generated entry: ${absolute}`);
        }
    }
    walk(directory);
    return files.sort();
}

function compareTrees(expectedRoot, actualRoot, ignoredActualTopLevel = new Set()) {
    const expectedFiles = filesUnder(expectedRoot);
    const actualFiles = filesUnder(actualRoot, ignoredActualTopLevel);
    assert.deepEqual(actualFiles, expectedFiles, `Generated file list differs in ${actualRoot}`);
    for (const relative of expectedFiles) {
        assert.deepEqual(
            fs.readFileSync(path.join(actualRoot, relative)),
            fs.readFileSync(path.join(expectedRoot, relative)),
            `Stale generated artifact: ${relative}`
        );
    }
}

try {
    if (!fs.existsSync(source)) throw new Error(`Readable source checkout is missing: ${source}`);
    const actualPatch = run(
        "git",
        ["diff", "--binary", "--full-index", config.baseCommit],
        source,
        {capture: true}
    );
    assert.equal(actualPatch, fs.readFileSync(patchPath, "utf8"), "Tracked patch is stale");

    run("git", ["clone", "--no-hardlinks", "--no-checkout", source, cleanSource], root);
    run("git", ["checkout", "--detach", config.baseCommit], cleanSource);
    run("git", ["apply", patchPath], cleanSource);
    assert.equal(
        sha256(path.join(cleanSource, "package-lock.json")),
        config.packageLockSha256,
        "Clean checkout lockfile hash differs from lightbot-source.json"
    );

    if (args.has("--reuse-node-modules")) {
        const nodeModules = path.join(source, "node_modules");
        if (!fs.existsSync(nodeModules)) throw new Error("Readable source node_modules is missing");
        fs.symlinkSync(nodeModules, path.join(cleanSource, "node_modules"), "dir");
    } else {
        run("npm", ["ci"], cleanSource);
    }
    run("npm", ["run", "lint"], cleanSource);
    run("npm", ["run", "build"], cleanSource);

    compareTrees(
        path.join(cleanSource, "dist"),
        path.join(pluginRoot, "game"),
        new Set(["LICENSE", "THIRD-PARTY-NOTICES.txt", "licenses"])
    );

    run("node", ["scripts/build-amd.mjs", `--output-root=${amdOutput}`], root);
    for (const file of ["bridge.min.js", "view_toggle.min.js", "fullscreen.min.js"]) {
        assert.deepEqual(
            fs.readFileSync(path.join(amdOutput, "mod/lightbot/amd/build", file)),
            fs.readFileSync(path.join(pluginRoot, "amd/build", file)),
            `Stale AMD artifact: ${file}`
        );
    }

    const built = fs.readFileSync(path.join(cleanSource, "dist/index.html"), "utf8");
    assert.doesNotMatch(built, /id=["']credits2?["']/, "Credit-strip chrome returned");
    assert.doesNotMatch(built, /lb-screen[^"']*\btop-5\b/, "A primary screen retains the top inset");
    assert.doesNotMatch(built, /lb-screen[^"']*\bbottom-4\b/, "A primary screen retains the bottom inset");
    assert.equal((built.match(/class=["'][^"']*lb-instruction-add/g) || []).length, 6);
    assert.doesNotMatch(
        built,
        /class=["'][^"']*lb-instruction-add[^>]*\baria-label=/g,
        "Palette accessible names are overridden"
    );

    process.stdout.write("clean game and AMD artifacts are reproducible\n");
} finally {
    if (args.has("--keep-temp")) {
        process.stdout.write(`kept ${temporary}\n`);
    } else {
        fs.rmSync(temporary, {recursive: true, force: true});
    }
}
