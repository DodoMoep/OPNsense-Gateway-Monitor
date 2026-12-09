#!/usr/bin/env python3
"""Turn test results and formatter diffs into GitHub Actions annotations.

Usage:
  annotate.py junit <file.xml> [path-prefix]   PHPUnit JUnit report
  annotate.py gotest <file.json>               go test -json output
  annotate.py diff <title> <path-prefix>       unified diff on stdin (Pint / gofmt)
"""
import json
import sys
import xml.etree.ElementTree as ET


def esc(text: str) -> str:
    return text.replace("%", "%25").replace("\r", "").replace("\n", "%0A")[:4000]


def junit(path: str, prefix: str) -> int:
    count = 0
    for case in ET.parse(path).getroot().iter("testcase"):
        for kind in ("failure", "error"):
            for node in case.findall(kind):
                msg = (node.get("message") or "") + "\n" + (node.text or "")
                file = case.get("file", "")
                if prefix and file and "/server/" in file:
                    file = prefix + file.split("/server/", 1)[1]
                line = case.get("line", "1")
                print(f"::error file={file},line={line},title={case.get('class')}::{case.get('name')}: {esc(msg)}")
                count += 1
    return count


def gotest(path: str) -> int:
    output: dict = {}
    count = 0
    with open(path, encoding="utf-8", errors="replace") as fh:
        for raw in fh:
            try:
                ev = json.loads(raw)
            except json.JSONDecodeError:
                print(raw.rstrip())
                continue
            key = (ev.get("Package"), ev.get("Test"))
            if ev.get("Action") == "output":
                output.setdefault(key, []).append(ev.get("Output", ""))
            if ev.get("Action") == "fail":
                text = "".join(output.get(key, []))
                print(f"::error title=go test {ev.get('Package')} {ev.get('Test') or ''}::{esc(text)}")
                count += 1
    return count


def diff(title: str, prefix: str) -> int:
    count = 0
    current, chunk = None, []

    def flush():
        nonlocal count
        if current and chunk:
            print(f"::error file={prefix}{current},title={title}::{esc(''.join(chunk))}")
            count += 1

    for line in sys.stdin:
        if line.startswith("diff "):
            flush()
            current = line.split()[-1]
            current = current[2:] if current.startswith("b/") else current
            chunk = []
        chunk.append(line)
    flush()
    return count


def text(title: str, where: str = "tail") -> int:
    """Command output as up to 10 annotations (GitHub shows max. 10 errors per step)."""
    data = sys.stdin.read()
    if not data.strip():
        return 0
    limit = 10 * 3500
    part = data[:limit] if where == "head" else data[-limit:]
    for i in range(0, len(part), 3500):
        print(f"::error title={title} ({i // 3500 + 1})::{esc(part[i:i + 3500])}")
    return 1


if __name__ == "__main__":
    mode = sys.argv[1]
    if mode == "text":
        n = text(sys.argv[2], sys.argv[3] if len(sys.argv) > 3 else "tail")
    elif mode == "junit":
        n = junit(sys.argv[2], sys.argv[3] if len(sys.argv) > 3 else "")
    elif mode == "gotest":
        n = gotest(sys.argv[2])
    else:
        n = diff(sys.argv[2], sys.argv[3])
    sys.exit(1 if n else 0)
