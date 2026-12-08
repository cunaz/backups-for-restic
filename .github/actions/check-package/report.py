#!/usr/bin/env python3
"""Compare what Plugin Check reports on the package with the findings that stay.

Usage: report.py full|wordpress-org RESULTS FINDINGS

RESULTS is what Plugin Check printed on its standard output. FINDINGS lists the findings that
stay (findings.txt beside this script; docs/04-development-and-quality.md §5.8 gives their
reasons): one line per file and code, "<file> <code> <number>", where the number says how many
times the scanner reports the code in the file. Lines that start with # are comments.

- full: the scan with nothing set aside, `wp plugin check --format=strict-json` with the fields
  file, line, column, type, severity, code and message. Plugin Check prints one line
  "Success: ..." when it finds nothing, and otherwise one JSON array of its findings.
- wordpress-org: the command with which WordPress.org scans a submitted ZIP (the plugin
  directory's Plugin_Scan::run_plugin_check(), --format=json). For each file Plugin Check
  prints a line "FILE: <path>", a JSON array of the file's findings and an empty line; it prints
  "Success: ..." when it finds nothing, and nothing at all when its severity filter leaves
  nothing. The output is read as WordPress.org reads it: the codes readme_parser_warnings_* are
  left out, and a finding of type ERROR blocks the submission, which fails the job. With
  --error-severity=7 that is an error of severity 7 or more; one below comes as
  ERROR_LOW_SEVERITY, and a reviewer sees it marked as a possible false positive.

Both kinds must report exactly the listed findings: a pair of file and code that the list does
not name fails, and so do a different number and a listed pair that is not reported. Every
finding that stays is an error of severity 5 from a check of the plugin_repo category, which
WordPress.org runs as well, so its scan must report the same list. Output that does not read as
above fails too: a check that did not run must not pass.

Exit status: 0 when the findings are the listed ones and none would block a submission; 1 when
they are not, or when the output cannot be read; 2 when a file cannot be read, the list is not
in its format, or the arguments are wrong.
"""

import collections
import json
import os
import re
import sys

USAGE = "Usage: report.py full|wordpress-org RESULTS FINDINGS"

# The types that each kind of output can hold.
TYPES = {
    "full": ("ERROR", "WARNING"),
    "wordpress-org": ("ERROR", "WARNING", "ERROR_LOW_SEVERITY", "WARNING_LOW_SEVERITY"),
}


class Unreadable(Exception):
    """Plugin Check's output does not read as its results."""


def escape(text, property_value=False):
    """Escape a value for a workflow command, as GitHub's toolkit does."""
    text = str(text).replace("%", "%25").replace("\r", "%0D").replace("\n", "%0A")
    return text.replace(":", "%3A").replace(",", "%2C") if property_value else text


def annotation(record, text):
    """A workflow command that marks one finding as an error where it stands."""
    location = ",".join(f"{key}={escape(record[field], True)}" for key, field in (("file", "file"), ("line", "line"), ("col", "column")))
    return f"::error {location}::{escape(text)}"


def read_list(content):
    """The findings that stay, as {(file, code): number}. Raises ValueError for a malformed line."""
    expected = {}
    for number, line in enumerate(content.splitlines(), 1):
        text = line.strip()
        if not text or text.startswith("#"):
            continue
        fields = text.split()
        if len(fields) != 3 or not re.fullmatch(r"[1-9][0-9]*", fields[2]):
            raise ValueError(f"Line {number} is not \"<file> <code> <number>\": {text}")
        pair = (fields[0], fields[1])
        if pair in expected:
            raise ValueError(f"Line {number} names {fields[0]} {fields[1]} a second time.")
        expected[pair] = int(fields[2])
    return expected


def finding(item, kind, file=None):
    """One finding, checked for the fields that the comparison and the annotations need."""
    if not isinstance(item, dict):
        raise Unreadable()
    record = dict(item) if file is None else dict(item, file=file)
    numbers = ("line", "column", "severity") if kind == "full" else ("line", "column")
    if (
        record.get("type") not in TYPES[kind]
        or not all(isinstance(record.get(field), str) and record[field] for field in ("file", "code"))
        or not all(type(record.get(field)) is int for field in numbers)
        or not isinstance(record.get("message"), str)
    ):
        raise Unreadable()
    return record


def read_full(output):
    """The findings of `--format=strict-json`."""
    lines = [line.strip() for line in output.splitlines() if line.strip()]
    if len(lines) == 1 and lines[0].startswith("Success:"):
        return []
    if len(lines) != 1 or not lines[0].startswith("["):
        raise Unreadable()
    try:
        items = json.loads(lines[0])
    except ValueError:
        raise Unreadable() from None
    if not isinstance(items, list):
        raise Unreadable()
    return [finding(item, "full") for item in items]


def read_wordpress_org(output):
    """The findings of `--format=json`, as WordPress.org's plugin directory reads them."""
    text = output.strip()
    if text == "" or ("\n" not in text and text.startswith("Success:")):
        return []
    lines = output.split("\n")
    # The last line ends with a line break too.
    if lines[-1] == "":
        lines.pop()
    if len(lines) % 3:
        raise Unreadable()
    records = []
    for start in range(0, len(lines), 3):
        head, body, gap = lines[start:start + 3]
        if not head.startswith("FILE: ") or gap != "":
            raise Unreadable()
        try:
            items = json.loads(body)
        except ValueError:
            raise Unreadable() from None
        if not isinstance(items, list) or not items:
            raise Unreadable()
        for item in items:
            record = finding(item, "wordpress-org", head[len("FILE: "):].strip())
            if not record["code"].startswith("readme_parser_warnings_"):
                records.append(record)
    return records


def times(number):
    """How often, in words."""
    return "once" if number == 1 else f"{number} times"


def differences(records, expected, list_name):
    """One workflow command or log line per difference between the findings and the list."""
    reported = collections.defaultdict(list)
    for record in records:
        reported[(record["file"], record["code"])].append(record)
    lines = []
    for pair in sorted(set(reported) | set(expected)):
        found = reported.get(pair, [])
        listed = expected.get(pair, 0)
        if len(found) == listed:
            continue
        file, code = pair
        if not listed:
            for record in found:
                lines.append(annotation(record, f"{code}, which {list_name} does not list for this file: {record['message']}"))
        elif not found:
            lines.append(f"::error file={escape(file, True)}::{escape(f'{list_name} lists {code} {times(listed)} in this file, and Plugin Check no longer reports it.')}")
        else:
            lines.append(f"::error file={escape(file, True)}::{escape(f'Plugin Check reports {code} {times(len(found))} in this file, and {list_name} lists it {times(listed)}.')}")
            lines.extend(f"  line {record['line']}, column {record['column']}: {record['message']}" for record in found)
    return lines


def summary(records):
    """How many findings of each type, severity and code there are."""
    files = len({record["file"] for record in records})
    kinds = collections.Counter((record["type"], record.get("severity")) for record in records)
    described = ", ".join(f"{count} {kind}" + ("" if severity is None else f" of severity {severity}") for (kind, severity), count in sorted(kinds.items()))
    lines = [f"{len(records)} findings in {files} files" + (f": {described}." if records else ".")]
    lines.extend(f"  {count:4d} {code}" for code, count in sorted(collections.Counter(record["code"] for record in records).items(), key=lambda item: (-item[1], item[0])))
    return lines


def main(arguments):
    if len(arguments) != 3 or arguments[0] not in TYPES:
        print(USAGE, file=sys.stderr)
        return 2
    kind, results_file, list_file = arguments
    list_name = os.path.basename(list_file)
    try:
        with open(results_file, encoding="utf-8") as handle:
            output = handle.read()
        with open(list_file, encoding="utf-8") as handle:
            expected = read_list(handle.read())
    except (OSError, UnicodeDecodeError, ValueError) as error:
        print(f"::error::{escape(error)}")
        return 2
    try:
        records = read_full(output) if kind == "full" else read_wordpress_org(output)
    except Unreadable:
        print("::error::Plugin Check printed something other than its results; see the log.")
        print("\n".join(output.splitlines()[:50]))
        return 1
    print(("Plugin Check with nothing set aside: " if kind == "full" else "Plugin Check as WordPress.org runs it on a submission: ") + "\n".join(summary(records)))
    status = 0
    if kind == "wordpress-org":
        blocking = [record for record in records if record["type"] == "ERROR"]
        for record in blocking:
            print(annotation(record, f"This would block a submission to WordPress.org: {record['code']}: {record['message']}"))
        if blocking:
            print(f"{len(blocking)} of the findings are errors that block a submission to WordPress.org.")
            status = 1
        else:
            print("None of them blocks a submission to WordPress.org.")
    found = differences(records, expected, list_name)
    if found:
        print("\n".join(found))
        print(f"The findings are not those that {list_file} lists. List a finding only if it stays, with its reason in docs/04 §5.8, and remove a line as soon as the scanner no longer reports it.")
        return 1
    print(f"They are the {sum(expected.values())} findings that {list_name} lists, in {len(expected)} pairs of file and code.")
    return status


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
