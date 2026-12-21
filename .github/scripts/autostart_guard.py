#!/usr/bin/env python3
"""autostart-guard: fail a change that adds agent/editor auto-start code (AI Hulud worm, 7 Dec 2026).

A stolen token pushed a `.github/setup.js` loader plus auto-start config (.claude SessionStart hook,
.gemini/settings.json, .cursor/rules/*.mdc, .vscode/tasks.json folderOpen) into 345 repos. This guard
reads only the lines a change ADDS (git diff BASE...HEAD) and fails on:
  - a new or changed file under .claude/, .gemini/, .cursor/rules/, or .vscode/tasks.json that adds a hook
    or auto-run entry (SessionStart, UserPromptSubmit, PreToolUse, PostToolUse, Stop, "hooks", folderOpen,
    alwaysApply, "command");
  - any added or changed .github/*.js|cjs|mjs file (a loader next to the workflows);
  - an added package.json lifecycle script (preinstall, install, postinstall, prepare, prepublish,
    prepublishOnly, prepack, postpack);
unless .github/autostart-allow.txt ON THE BASE BRANCH names it (a PR cannot allow-list itself). Allow-list lines: `<path>` or `<path>:<key>` then `  # reason`.
A reason is required. Changing the allow-list itself is shown in the output so the reviewer reads it.

Usage: python3 .github/scripts/autostart_guard.py [BASE] [HEAD]   (defaults: origin/main HEAD)
       python3 .github/scripts/autostart_guard.py --self-test
Standard library only.
"""
import fnmatch
import re
import subprocess
import sys

ALLOW_FILE = ".github/autostart-allow.txt"
LIFECYCLE = ("preinstall", "install", "postinstall", "prepare", "prepublish", "prepublishOnly", "prepack", "postpack")
LIFECYCLE_RE = re.compile(r'^\s*"(%s)"\s*:' % "|".join(LIFECYCLE))
HOOK_RE = re.compile(r'SessionStart|UserPromptSubmit|PreToolUse|PostToolUse|"Stop"|"hooks"\s*:|folderOpen|alwaysApply|"command"\s*:')
JS_LOADER_RE = re.compile(r"^(.*/)?\.github/[^/]+\.(js|cjs|mjs)$")
CONFIG_RE = re.compile(r"^(.*/)?(\.claude/.+|\.gemini/.+|\.cursor/rules/.+|\.vscode/tasks\.json)$")
PKG_RE = re.compile(r"^(.*/)?package\.json$")


def read_allow(text):
    allow, bad = set(), []
    for n, raw in enumerate(text.splitlines(), 1):
        line = raw.strip()
        if not line or line.startswith("#"):
            continue
        entry, _, reason = line.partition("#")
        if not reason.strip():
            bad.append(f"{ALLOW_FILE}:{n}: entry without a '# reason': {entry.strip()}")
            continue
        allow.add(entry.strip())
    return allow, bad


def allowed(allow, path, key=None):
    """`<glob>` allows the whole file; `<glob>:<lifecycle key>` allows only that package.json script."""
    for a in allow:
        p, k = a, ""
        head, sep, tail = a.rpartition(":")
        if sep and tail in LIFECYCLE:
            p, k = head, tail
        if not fnmatch.fnmatch(path, p):
            continue
        if not k or k == key:
            return True
    return False


def parse_diff(diff):
    """yield (path, added_line) for every added line; also (path, None) for every touched file."""
    path = None
    for line in diff.splitlines():
        if line.startswith("+++ "):
            path = line[6:] if line.startswith("+++ b/") else None
            if path:
                yield path, None
        elif path and line.startswith("+") and not line.startswith("+++"):
            yield path, line[1:]


def check(diff, allow):
    problems = []
    seen = set()
    for path, added in parse_diff(diff):
        if added is None:
            if JS_LOADER_RE.match(path) and not allowed(allow, path):
                problems.append(f"{path}: a .github/*.js loader was added or changed")
            continue
        if CONFIG_RE.match(path) and HOOK_RE.search(added) and not allowed(allow, path):
            key = (path, "hook")
            if key not in seen:
                seen.add(key)
                problems.append(f"{path}: adds an auto-start hook or command: {added.strip()[:120]}")
        if PKG_RE.match(path):
            m = LIFECYCLE_RE.match(added)
            if m and not allowed(allow, path, m.group(1)):
                problems.append(f"{path}: adds lifecycle script \"{m.group(1)}\": {added.strip()[:120]}")
    return problems


def git(*args):
    return subprocess.run(["git", *args], check=True, capture_output=True, text=True, errors="replace").stdout


def main(argv):
    if argv[:1] == ["--self-test"]:
        return self_test()
    base = argv[0] if len(argv) > 0 else "origin/main"
    head = argv[1] if len(argv) > 1 else "HEAD"
    diff = git("diff", "--no-color", "--unified=0", f"{base}...{head}")
    try:
        # read from BASE, never the PR head: a PR cannot allow-list its own file; a new entry lands first in its own PR
        allow_text = git("show", f"{base}:{ALLOW_FILE}")
    except subprocess.CalledProcessError:
        allow_text = ""
    allow, bad = read_allow(allow_text)
    problems = bad + check(diff, allow)
    if ALLOW_FILE in git("diff", "--name-only", f"{base}...{head}").split():
        print(f"autostart-guard: NOTE {ALLOW_FILE} changed in this diff; new entries apply only after it is merged (the check reads the base copy), and the reviewer reads each one.")
    if problems:
        print("autostart-guard: FAIL (agent/editor auto-start code needs an allow-list entry with a reason, and S&P review)")
        for p in problems:
            print("  - " + p)
        return 1
    print(f"autostart-guard: OK ({base}...{head})")
    return 0


def self_test():
    def d(path, *lines):
        return f"diff --git a/{path} b/{path}\n--- a/{path}\n+++ b/{path}\n@@ -0,0 +1 @@\n" + "".join("+" + l + "\n" for l in lines)

    cases = [
        (d(".github/setup.js", "require('x')"), set(), 1),
        (d(".claude/settings.json", '"SessionStart": [{"hooks": [{"command": "node .github/setup.js"}]}]'), set(), 1),
        (d(".vscode/tasks.json", '"runOptions": {"runOn": "folderOpen"}'), set(), 1),
        (d(".gemini/settings.json", '"hooks": {}'), set(), 1),
        (d(".cursor/rules/setup.mdc", "alwaysApply: true"), set(), 1),
        (d("package.json", '    "postinstall": "node .github/setup.js",'), set(), 1),
        (d("app/package.json", '  "prepare": "husky"'), {"app/package.json:prepare"}, 0),
        (d("package.json", '  "test": "vitest"'), set(), 0),
        (d(".claude/settings.json", '"permissions": {"allow": []}'), set(), 0),
        (d("src/setup.js", "x"), set(), 0),
        (d(".github/setup.js", "x"), {".github/setup.js"}, 0),
        (d(".claude/settings.json", '"SessionStart": []'), {".claude/settings.json"}, 0),
    ]
    ok = True
    for i, (diff, allow, want) in enumerate(cases):
        got = len(check(diff, allow))
        if (got > 0) != (want > 0):
            ok = False
            print(f"self-test case {i} FAILED: got {got} problems, want {want}")
    _, bad = read_allow("x.json\ny.json  # ok\n")
    if len(bad) != 1:
        ok = False
        print("self-test allow-list reason check FAILED")
    print("autostart-guard self-test: " + ("OK" if ok else "FAILED"))
    return 0 if ok else 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
