#!/usr/bin/env python3
"""Compare the owner-supplied v4 guide with this checkout without executing it.

The output is a structural inventory, not an acceptance or completion score.
Uses only the Python standard library; no dependencies, network or writes to source.
"""

import argparse
from collections import Counter
import csv
from fnmatch import fnmatchcase
import hashlib
from pathlib import Path
import re

ROOT = Path(__file__).resolve().parents[2]
STEP = re.compile(r"^(\d{3})--Step-(\d{2})--(\d{2}\.\d{2})--Part-(\d{2})--(.+)\.txt$")
ROW = re.compile(r"^\| `(\d\d\.\d\d)` \| ([^|]+) \| `([^|]+)` \| (.+?) \|$", re.M)
MAP = re.compile(r"^(\d\d\.\d\d) \| ([0-9–, ]+) \| (.+)$", re.M)


def require(condition, message):
    if not condition:
        raise SystemExit(f"FAIL: {message}")


def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def line_value(text, prefix):
    values = [line[len(prefix):].strip() for line in text.splitlines() if line.startswith(prefix)]
    require(len(values) == 1, f"expected exactly one {prefix!r} in step")
    return values[0]


def map_rows(path):
    rows = MAP.findall(path.read_text(encoding="utf-8"))
    require(len({row[0] for row in rows}) == len(rows), f"duplicate IDs in {path.name}")
    return {key: chapters for key, chapters, _target in rows}


def inspection_paths(pattern, root=ROOT):
    """Resolve live paths and documented relocation aliases without modifying prompts."""
    found = list(root.glob(pattern))
    if found:
        return found
    inventory_path = root / "docs/architecture/SOURCE-INVENTORY.tsv"
    if not inventory_path.is_file():
        return []
    matches = []
    with inventory_path.open(encoding="utf-8") as source:
        for row in csv.DictReader(source, delimiter="\t"):
            if not row["status"].startswith("MOVED"):
                continue
            old = row["original_path"]
            if fnmatchcase(old, pattern) or old.startswith(pattern.rstrip("/") + "/"):
                target = (root / row["current_path"]).resolve()
                if target.is_relative_to(root.resolve()) and target.is_file():
                    matches.append(target)
    return matches


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("prompt_dir", type=Path)
    parser.add_argument("--output", type=Path, required=True)
    args = parser.parse_args()
    prompts = args.prompt_dir.resolve()
    manifest = prompts / "SHA256SUMS.txt"
    entries = {}
    for record in manifest.read_text(encoding="utf-8").splitlines():
        digest, name = record.split("  ", 1)
        file = (prompts / name).resolve()
        require(file.is_relative_to(prompts), f"unsafe manifest entry: {name}")
        require(name not in entries, f"duplicate manifest entry: {name}")
        require(file.is_file() and sha(file) == digest, f"checksum mismatch: {name}")
        entries[name] = digest
    actual = {p.relative_to(prompts).as_posix() for p in prompts.rglob("*") if p.is_file()}
    require(actual == set(entries) | {"SHA256SUMS.txt"}, "manifest inventory mismatch")

    source_names = sorted(p.name for p in prompts.glob("Wi-Fi-Roam-*.txt"))
    require(len(source_names) == 7, "expected seven approved reference texts")
    for name in source_names:
        target = ROOT / "docs/governance" / name
        require(target.is_file() and sha(target) == entries[name], f"governance differs: {name}")
    for owner in ("OD-20261221-RELEASE-ACCESS", "OD-20261221-STOCK-FUNDING"):
        require(sha(ROOT / f"docs/governance/{owner}.md") == entries[f"{owner}.txt"], f"owner decision differs: {owner}")

    screen = map_rows(prompts / "04-SCREEN-INTEGRATION-MAP-v4.0.txt")
    safety = map_rows(prompts / "05-SAFETY-AND-QUALIFICATION-MAP-v4.0.txt")
    require(len(screen) == 184 and len(safety) == 160, "v4.0 chapter cross-reference counts differ")
    for name in ("04-SCREEN-INTEGRATION-MAP-v4.0.txt", "05-SAFETY-AND-QUALIFICATION-MAP-v4.0.txt",
                 "WiFiRoam-Complete-Screen-Implementation-Prompt-EN-v4.0.txt"):
        source = next(p for p in prompts.rglob(name) if p.is_file())
        require(sha(ROOT / "docs/governance/execution-v4" / name) == sha(source), f"integrated guide differs: {name}")

    rows = ROW.findall((ROOT / "docs/TRACEABILITY_MATRIX.md").read_text(encoding="utf-8"))
    by_id = {step: (status, historical_evidence) for step, _label, status, historical_evidence in rows}
    require(len(rows) == len(by_id) == 275, "project matrix must contain 275 unique step records")
    directories = sorted(p for p in prompts.glob("Phase-*") if p.is_dir())
    require([p.name[6:8] for p in directories] == [f"{n:02d}" for n in range(30)], "phase IDs differ")
    parts = set()
    data = []
    for phase in directories:
        require((phase / "00-PHASE-OVERVIEW.txt").is_file(), f"missing phase overview: {phase.name}")
        for file in sorted(phase.glob("*--Step-*.txt")):
            match = STEP.fullmatch(file.name)
            require(match is not None, f"invalid step filename: {file.name}")
            global_number, local_number, step, part, _title = match.groups()
            phase_id = step[:2]
            require(phase.name[6:8] == phase_id, f"wrong step phase: {file.name}")
            parts.add((phase_id, part))
            content = file.read_text(encoding="utf-8")
            title = line_value(content, "Title:")
            paths = line_value(content, "Inspect these current-repository locations first (examples, verify actual paths on pinned SHA; do not create missing files by assumption):").split("; ")
            missing = [path for path in paths if not inspection_paths(path)]
            require(not missing, f"{step} missing suggested inspection paths: {missing}")
            require(step in by_id, f"matrix lacks step {step}")
            status, historical_evidence = by_id[step]
            data.append({
                "sequence": global_number, "canonical_id": step, "phase_local_sequence": local_number,
                "part": part, "title": title,
                "prompt": file.relative_to(prompts).as_posix(), "sha256": sha(file),
                "direct_requirements": line_value(content, "Direct requirements:"),
                "required_deliverable": line_value(content, "Required deliverable (minimum, verbatim from canonical step):"),
                "primary_acceptance": line_value(content, "Required primary acceptance (minimum, verbatim from canonical step):"),
                "required_environment": line_value(content, "Required environment:"),
                "inspection_paths_present": "; ".join(paths), "screen_chapters": screen.get(step, ""),
                "safety_chapters": safety.get(step, ""), "historical_status": status,
                "historical_evidence": historical_evidence,
                "current_structural_result": "INDEX_AND_INSPECTION_PATHS_MATCH",
                "current_acceptance": "SEE_REMEDIATION_REPORT; NOT_PROVEN_BY_THIS_AUDIT",
            })

    data.sort(key=lambda row: row["sequence"])
    require([int(row["sequence"]) for row in data] == list(range(1, 276)), "global sequence differs")
    ids = [row["canonical_id"] for row in data]
    require(len(parts) == 91 and len(set(ids)) == 275 and set(ids) == set(by_id), "canonical IDs or part count differ")
    require(set(screen).issubset(by_id) and set(safety).issubset(by_id), "noncanonical chapter map")
    for preceding, successors in (("06.04", ("06.01", "06.02", "06.03")), ("12.05", ("12.02", "12.03", "12.04"))):
        require(all(ids.index(preceding) < ids.index(item) for item in successors), f"ordering gate differs: {preceding}")

    with args.output.open("w", newline="", encoding="utf-8") as target:
        writer = csv.DictWriter(target, fieldnames=list(data[0]), delimiter="\t")
        writer.writeheader()
        writer.writerows(data)
    counts = Counter(row["historical_status"] for row in data)
    print(f"V4_TRACEABILITY_PASS: {len(entries)} verified input checksums, 30 phases, 91 parts, 275 matched IDs, {len(screen)} screen mappings, {len(safety)} safety mappings; 0 missing suggested inspection paths.")
    print(f"Historical classifications (not current test results): {dict(counts)}")
    print("Acceptance and implementation correctness are NOT established by this check.")


if __name__ == "__main__":
    main()
