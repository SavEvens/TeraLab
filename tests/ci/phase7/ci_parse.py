#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
"""Parsers for the Phase 7 CI-parity cases.

Read-only: every command only reads the files named on the command line and
writes to stdout. Standard library only; PyYAML is used for the workflow file
when it is importable, with a structural fallback otherwise.

Subcommands:
  list-ids FILE            suite ids from `test-all.sh --list`
  run-ids FILE             suite ids from a gate log's `== id: ...` sections
  shellcheck-testall FILE  path arguments of the shellcheck call in test-all.sh
  shellcheck-workflow FILE path arguments of the workflow shellcheck step
  jobs FILE                job names from a GitHub Actions workflow
  inventory PHASE7 [OTHER] validate the phase 7 inventory and print metrics
  shellcheck-coverage ROOT shellcheck reach of the workflow vs the local gate
  aggregate AGG [FRAG...]  aggregate/fragment inventory consistency metrics
"""
import fnmatch
import glob
import os
import re
import sys
from collections import Counter

PATHISH = re.compile(r"/")
ID_RE = re.compile(r"^P7-(PRE|MODE|CI)-\d{3}$")
GROUPS = ("PRE", "MODE", "CI")


def read(path):
    with open(path, encoding="utf-8") as handle:
        return handle.read()


def list_ids(path):
    ids = []
    for line in read(path).splitlines():
        stripped = line.strip()
        if not stripped or stripped.startswith("#") or stripped.startswith("-"):
            continue
        ids.append(stripped.split()[0])
    return ids


def run_ids(path):
    ids = []
    for line in read(path).splitlines():
        if not line.startswith("== "):
            continue
        body = line[3:]
        ident = body.split(":", 1)[0].strip()
        if ident:
            ids.append(ident)
    return ids


def block_after(lines, predicate):
    for index, line in enumerate(lines):
        if predicate(line):
            return lines[index:]
    return []


def path_tokens(lines, stop):
    tokens = []
    for line in lines:
        if stop(line):
            break
        for token in line.replace("\\", " ").split():
            if PATHISH.search(token):
                tokens.append(token)
    return tokens


def shellcheck_testall(path):
    lines = read(path).splitlines()
    block = block_after(lines, lambda line: 'run_argv "shellcheck"' in line)
    return path_tokens(block, lambda line: line.strip() == "else")


def shellcheck_workflow(path):
    lines = read(path).splitlines()
    block = block_after(
        lines, lambda line: "name: ShellCheck TeraLab scripts" in line)
    return path_tokens(block[1:], lambda line: re.match(r"^\s*- name:", line))


def jobs(path):
    text = read(path)
    if "\t" in text:
        print("problem=tab-indentation", file=sys.stderr)
        return 1
    try:
        import yaml  # noqa: PLC0415 - optional, keeps the stdlib-only path
    except ImportError:
        yaml = None
    if yaml is not None:
        try:
            document = yaml.safe_load(text)
        except Exception as error:  # noqa: BLE001 - report any parse failure
            print("problem=%s" % error, file=sys.stderr)
            return 1
        names = sorted((document or {}).get("jobs") or {})
        for name in names:
            print(name)
        return 0 if names else 1
    print("# PyYAML unavailable; structural fallback", file=sys.stderr)
    names = []
    inside = False
    for line in text.splitlines():
        if line.rstrip() == "jobs:":
            inside = True
            continue
        if not inside:
            continue
        if line and not line.startswith(" "):
            break
        match = re.match(r"^  ([A-Za-z0-9_-]+):\s*$", line)
        if match:
            names.append(match.group(1))
    for name in sorted(names):
        print(name)
    return 0 if names else 1


def load_rows(path):
    rows = []
    for line in read(path).splitlines():
        if not line.strip() or line.startswith("#"):
            continue
        fields = line.rstrip("\n").split("\t")
        if fields[0] == "ID":
            continue
        rows.append(fields)
    return rows


def inventory(paths):
    rows = load_rows(paths[0])
    groups = Counter()
    ids = []
    bad_columns = 0
    bad_ids = 0
    for fields in rows:
        if len(fields) != 9:
            bad_columns += 1
            continue
        ident, phase, group = fields[0], fields[1], fields[2]
        ids.append(ident)
        groups[group] += 1
        match = ID_RE.match(ident)
        if phase != "7" or not match or match.group(1) != group:
            bad_ids += 1
    unique = len(set(ids)) == len(ids)
    all_ids = list(ids)
    for extra in paths[1:]:
        all_ids.extend(fields[0] for fields in load_rows(extra))
    global_unique = len(set(all_ids)) == len(all_ids)
    print("count=%d" % len(rows))
    for group in GROUPS:
        print("group=%s=%d" % (group, groups.get(group, 0)))
    print("columns_ok=%d" % (1 if bad_columns == 0 else 0))
    print("ids_ok=%d" % (1 if bad_ids == 0 else 0))
    print("unique=%d" % (1 if unique else 0))
    print("global_unique=%d" % (1 if global_unique else 0))
    return 0 if (bad_columns == 0 and bad_ids == 0 and unique and
                 global_unique) else 1


# ---------------------------------------------------------------------------
# Shellcheck coverage
# ---------------------------------------------------------------------------
# The local gate and the workflow may express the same reach differently (an
# explicit list, a glob, or a `find ... | xargs shellcheck` step). These helpers
# resolve every form to the set of files it actually lints, so the parity check
# can assert coverage instead of literal text.
SHELL_PATHS = ("*/shims/*", "*/bin/npm", "*/bin/iptables")


def expand_path(root, token):
    """Resolve one shell word (path, glob, or directory) to repo-relative files.

    A directory expands to the shell files under it, using the same selection
    as ``stability_files`` so ``find tests/ci tests/vm ...`` in the local gate
    compares equal to the workflow's explicit list.
    """
    if any(char in token for char in "*?["):
        hits = glob.glob(os.path.join(root, token))
        return {os.path.relpath(hit, root) for hit in hits if os.path.isfile(hit)}
    if os.path.isdir(os.path.join(root, token)):
        found = set()
        for dirpath, _dirs, filenames in os.walk(os.path.join(root, token)):
            for filename in filenames:
                rel = os.path.relpath(os.path.join(dirpath, filename), root)
                if fnmatch.fnmatch(filename, "*.sh"):
                    found.add(rel)
                elif any(fnmatch.fnmatch(rel, path) for path in SHELL_PATHS):
                    found.add(rel)
        return found
    return {token}


def run_blocks(text):
    """Split a workflow into the bodies of its `run:` steps."""
    lines = text.splitlines()
    blocks = []
    index = 0
    while index < len(lines):
        match = re.match(r"^(\s*)run:\s*(.*)$", lines[index])
        if not match:
            index += 1
            continue
        indent = len(match.group(1))
        rest = match.group(2).strip()
        body = []
        index += 1
        if rest in ("|", "|-", ">", ">-"):
            while index < len(lines):
                line = lines[index]
                if line.strip() and (len(line) - len(line.lstrip())) <= indent:
                    break
                body.append(line)
                index += 1
        else:
            body.append(rest)
        blocks.append("\n".join(body))
    return blocks


def find_files(root, block):
    """Evaluate a `find ... | xargs shellcheck` step against the tree."""
    words = block.replace("\\", " ").split()
    args = words[words.index("find") + 1:]
    roots = []
    for arg in args:
        if arg.startswith("-") or arg == "(":
            break
        roots.append(arg)
    names = []
    paths = []
    index = 0
    while index < len(args):
        if args[index] == "-name" and index + 1 < len(args):
            names.append(args[index + 1].strip("'\""))
            index += 2
            continue
        if args[index] == "-path" and index + 1 < len(args):
            paths.append(args[index + 1].strip("'\""))
            index += 2
            continue
        index += 1
    found = set()
    for base in roots:
        for dirpath, _dirs, filenames in os.walk(os.path.join(root, base)):
            for filename in filenames:
                rel = os.path.relpath(os.path.join(dirpath, filename), root)
                if any(fnmatch.fnmatch(filename, name) for name in names):
                    found.add(rel)
                elif any(fnmatch.fnmatch(rel, path) for path in paths):
                    found.add(rel)
    return found


def workflow_shellcheck_files(root, path):
    files = set()
    for block in run_blocks(read(path)):
        if "shellcheck" not in block:
            continue
        if re.search(r"\bfind\b", block) and "xargs" in block:
            files |= find_files(root, block)
            continue
        for token in block.replace("\\", " ").split():
            if "/" in token and not token.startswith("-"):
                files |= expand_path(root, token)
    return files


def testall_shellcheck_files(root, path):
    lines = read(path).splitlines()
    block = block_after(lines, lambda line: 'run_argv "shellcheck"' in line)
    files = set()
    for line in block:
        if line.strip() == "else":
            break
        for token in line.replace("\\", " ").split():
            if "/" in token and not token.startswith("-"):
                files |= expand_path(root, token)
    return files


def stability_files(root):
    """Shell files under tests/ci and tests/vm that CI must lint."""
    found = set()
    for base in ("tests/ci", "tests/vm"):
        for dirpath, _dirs, filenames in os.walk(os.path.join(root, base)):
            for filename in filenames:
                rel = os.path.relpath(os.path.join(dirpath, filename), root)
                if fnmatch.fnmatch(filename, "*.sh"):
                    found.add(rel)
                elif any(fnmatch.fnmatch(rel, path) for path in SHELL_PATHS):
                    found.add(rel)
    return found


def shellcheck_coverage(root):
    workflow = workflow_shellcheck_files(
        root, os.path.join(root, ".github/workflows/ci.yml"))
    testall = testall_shellcheck_files(
        root, os.path.join(root, "scripts/test-all.sh"))
    stability = stability_files(root)
    unknown = sorted(stability - workflow)
    local_gap = sorted(testall - workflow)
    for name in unknown:
        print("problem=stability-not-linted:%s" % name, file=sys.stderr)
    for name in local_gap:
        print("problem=local-gate-not-linted:%s" % name, file=sys.stderr)
    print("stability=%d" % len(stability))
    print("workflow=%d" % len(workflow))
    print("testall=%d" % len(testall))
    print("stability_not_workflow=%d" % len(unknown))
    print("testall_not_workflow=%d" % len(local_gap))
    return 0


# ---------------------------------------------------------------------------
# Aggregate inventory
# ---------------------------------------------------------------------------
def aggregate(paths):
    aggregate_rows = load_rows(paths[0])
    fragment_rows = []
    for path in paths[1:]:
        fragment_rows.extend(load_rows(path))
    aggregate_ids = [fields[0] for fields in aggregate_rows]
    fragment_ids = [fields[0] for fields in fragment_rows]
    known = set(fragment_ids)
    present = set(aggregate_ids)
    missing_fragment = sorted(set(aggregate_ids) - known)
    missing_aggregate = sorted(set(fragment_ids) - present)
    duplicates = len(aggregate_ids) != len(present)
    for ident in missing_fragment:
        print("problem=no-fragment-row:%s" % ident, file=sys.stderr)
    for ident in missing_aggregate:
        print("problem=not-in-aggregate:%s" % ident, file=sys.stderr)
    print("rows=%d" % len(aggregate_rows))
    print("phase7=%d" % sum(1 for ident in aggregate_ids
                            if ident.startswith("P7-")))
    print("unique=%d" % (0 if duplicates else 1))
    print("missing_fragment=%d" % len(missing_fragment))
    print("missing_aggregate=%d" % len(missing_aggregate))
    return 0


def main(argv):
    if len(argv) < 3:
        print(__doc__, file=sys.stderr)
        return 2
    command = argv[1]
    if command == "list-ids":
        for ident in list_ids(argv[2]):
            print(ident)
        return 0
    if command == "run-ids":
        for ident in run_ids(argv[2]):
            print(ident)
        return 0
    if command == "shellcheck-testall":
        for token in shellcheck_testall(argv[2]):
            print(token)
        return 0
    if command == "shellcheck-workflow":
        for token in shellcheck_workflow(argv[2]):
            print(token)
        return 0
    if command == "jobs":
        return jobs(argv[2])
    if command == "inventory":
        return inventory(argv[2:])
    if command == "shellcheck-coverage":
        return shellcheck_coverage(argv[2])
    if command == "aggregate":
        return aggregate(argv[2:])
    print("unknown subcommand: %s" % command, file=sys.stderr)
    return 2


if __name__ == "__main__":
    sys.exit(main(sys.argv))
