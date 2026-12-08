#!/usr/bin/env python3
"""Compare what Plugin Check reports on the package with the lists of findings beside this script.

Usage: report.py full|wordpress-org RESULTS FINDINGS
       report.py without-annotations RESULTS ANNOTATED PACKAGE_RESULTS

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
- without-annotations: the scan with nothing set aside, as for "full", of a copy of the package
  with every annotation of PHP_CodeSniffer switched off (bin/copy-without-annotations.php), and
  PACKAGE_RESULTS the scan of the package. The scan of the copy must report every finding of the
  package's scan at the same place: a finding that it misses means that the copy differs in more
  than its annotations, and fails. What it reports beyond them is what the annotations hide.
  ANNOTATED lists those findings (annotated.txt beside this script): one line per file, code,
  type and severity, "<file> <code> <type> <severity> <number>". The reason for each stands at
  its annotation.

Each kind must report exactly the listed findings: a finding that the list does not name fails,
and so do a different number and a listed line that is not reported. Every finding that stays
is an error of severity 5 from a check of the plugin_repo category, which WordPress.org runs as
well, so its scan must report the same list. Output that does not read as above fails too: a
check that did not run must not pass.

Exit status: 0 when the findings are the listed ones and none would block a submission; 1 when
they are not, or when an output cannot be read; 2 when a file cannot be read, a list is not in
its format, or the arguments are wrong.
"""

import collections
import json
import os
import re
import sys

USAGE = """Usage: report.py full|wordpress-org RESULTS FINDINGS
       report.py without-annotations RESULTS ANNOTATED PACKAGE_RESULTS"""

# The number of arguments of each kind, the kind included.
ARGUMENTS = {"full": 3, "wordpress-org": 3, "without-annotations": 4}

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


def read_list(content, annotated=False):
    """The listed findings, as {(file, code): number}, or for the findings that annotations hide
    {(file, code, type, severity): number}. Raises ValueError for a malformed line."""
    form = "<file> <code> <type> <severity> <number>" if annotated else "<file> <code> <number>"
    expected = {}
    for number, line in enumerate(content.splitlines(), 1):
        text = line.strip()
        if not text or text.startswith("#"):
            continue
        fields = text.split()
        if (
            len(fields) != len(form.split())
            or not re.fullmatch(r"[1-9][0-9]*", fields[-1])
            or (annotated and (fields[2] not in TYPES["full"] or not re.fullmatch(r"[1-9]|10", fields[3])))
        ):
            raise ValueError(f"Line {number} is not \"{form}\": {text}")
        key = (fields[0], fields[1], fields[2], int(fields[3])) if annotated else (fields[0], fields[1])
        if key in expected:
            raise ValueError(f"Line {number} names {' '.join(fields[:-1])} a second time.")
        expected[key] = int(fields[-1])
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


def place(record):
    """A finding with where it stands."""
    return (record["file"], record["line"], record["column"], record["code"], record["type"], record["severity"])


def beyond(records, others):
    """The records that others has no finding for at the same place, each as often as it is beyond."""
    left = collections.Counter(place(record) for record in others)
    found = []
    for record in records:
        if left[place(record)]:
            left[place(record)] -= 1
        else:
            found.append(record)
    return found


def hidden_differences(hidden, expected, list_name):
    """One workflow command or log line per difference between the hidden findings and the list."""
    found = collections.defaultdict(list)
    for record in hidden:
        found[(record["file"], record["code"], record["type"], record["severity"])].append(record)
    lines = []
    for key in sorted(set(found) | set(expected)):
        records = found.get(key, [])
        listed = expected.get(key, 0)
        if len(records) == listed:
            continue
        file, code, kind, severity = key
        what = f"{code} ({kind} of severity {severity})"
        if not listed:
            for record in records:
                lines.append(annotation(record, f"An annotation hides {what}, which {list_name} does not list for this file: {record['message']}"))
        elif not records:
            lines.append(f"::error file={escape(file, True)}::{escape(f'{list_name} lists {what} {times(listed)} in this file, and no annotation hides it any more.')}")
        else:
            lines.append(f"::error file={escape(file, True)}::{escape(f'Annotations hide {what} {times(len(records))} in this file, and {list_name} lists it {times(listed)}.')}")
            lines.extend(f"  line {record['line']}, column {record['column']}: {record['message']}" for record in records)
    return lines


def without_annotations(records, package, expected, list_name, list_file):
    """Compares the scan of the copy without annotations with the scan of the package and the list."""
    print("Plugin Check with the annotations switched off: " + "\n".join(summary(records)))
    status = 0
    missing = beyond(package, records)
    for record in missing:
        print(annotation(record, f"The scan with the annotations switched off does not report this finding of the scan of the package: {record['code']}: {record['message']}"))
    if missing:
        print(f"::error::The scan with the annotations switched off misses {len(missing)} findings of the scan of the package: the copy differs from the package in more than its annotations.")
        status = 1
    hidden = beyond(records, package)
    kinds = collections.Counter((record["code"], record["type"], record["severity"]) for record in hidden)
    print(f"The annotations hide {len(hidden)} findings in {len({record['file'] for record in hidden})} files:")
    print("\n".join(f"  {count:4d} {code} ({kind} of severity {severity})" for (code, kind, severity), count in sorted(kinds.items(), key=lambda item: (-item[1], item[0]))))
    found = hidden_differences(hidden, expected, list_name)
    if found:
        print("\n".join(found))
        print(f"The findings that the annotations hide are not those that {list_file} lists. An annotation needs its reason where it stands; list what it hides, and remove a line as soon as no annotation hides it.")
        return 1
    print(f"They are the {sum(expected.values())} findings that {list_name} lists, in {len(expected)} lines.")
    return status


def summary(records):
    """How many findings of each type, severity and code there are."""
    files = len({record["file"] for record in records})
    kinds = collections.Counter((record["type"], record.get("severity")) for record in records)
    described = ", ".join(f"{count} {kind}" + ("" if severity is None else f" of severity {severity}") for (kind, severity), count in sorted(kinds.items()))
    lines = [f"{len(records)} findings in {files} files" + (f": {described}." if records else ".")]
    lines.extend(f"  {count:4d} {code}" for code, count in sorted(collections.Counter(record["code"] for record in records).items(), key=lambda item: (-item[1], item[0])))
    return lines


def main(arguments):
    kind = arguments[0] if arguments else ""
    if len(arguments) != ARGUMENTS.get(kind):
        print(USAGE, file=sys.stderr)
        return 2
    list_file = arguments[2]
    list_name = os.path.basename(list_file)
    try:
        outputs = []
        for name in arguments[1:]:
            with open(name, encoding="utf-8") as handle:
                outputs.append(handle.read())
        expected = read_list(outputs.pop(1), kind == "without-annotations")
    except (OSError, UnicodeDecodeError, ValueError) as error:
        print(f"::error::{escape(error)}")
        return 2
    output = outputs[0]
    try:
        records = read_full(output) if kind != "wordpress-org" else read_wordpress_org(output)
        if kind == "without-annotations":
            output = outputs[1]
            return without_annotations(records, read_full(output), expected, list_name, list_file)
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
