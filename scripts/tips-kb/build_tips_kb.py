"""Build the shared Agent and AI snapshot from reviewed public Markdown."""
import hashlib
import json
import re
from datetime import datetime, timezone
from pathlib import Path

OUT = Path(__file__).resolve().parent / "tips-kb.json"
SOURCE = OUT.parents[2] / "docs/knowledge-base/public/help.md"
VERSION = "v20261231.1"


def build():
    chunks = []
    ids = set()
    source = SOURCE.read_text(encoding="utf-8")
    if not source.startswith("---\nsecurity_class: public\n---\n"):
        raise ValueError("Only reviewed public help is allowed")
    for section in source.split("\n## ")[1:]:
        heading, body = section.split("\n", 1)
        key, tags, title = heading.split(" | ")
        body = body.strip() + "\n"
        if key in ids or not re.fullmatch("[a-z0-9]+(-[a-z0-9]+)*", key):
            raise ValueError(key)
        ids.add(key)
        if not title or not body.strip() or len(body) > 1500 or not 1 <= len(tags.split()) <= 8:
            raise ValueError(heading)
        if any(not re.fullmatch("[a-z0-9]+(-[a-z0-9]+)*", tag) for tag in tags.split()):
            raise ValueError(tags)
        chunks.append(dict(id=key, title=title, tags=tags.split(), body=body,
                           source=dict(file="mynet_ctl/docs/knowledge-base/public/help.md", section=title),
                           sha256=hashlib.sha256(body.encode()).hexdigest()))
    if not chunks:
        raise ValueError("Empty help source")
    previous = json.loads(OUT.read_text()) if OUT.exists() else {}
    if previous.get("version") == VERSION:
        if previous["chunks"] != chunks:
            raise ValueError("Bump VERSION before changing a published snapshot")
        timestamp = previous["generated_at"]
    else:
        timestamp = datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
    doc = dict(version=VERSION, generated_at=timestamp,
               lang="zh-CN", chunks=chunks)
    # Existing Agents persist via Go encoding/json. Match bytes for release-lock SHA.
    raw = json.dumps(doc, ensure_ascii=False, separators=(",", ":"))
    for char in "<>&\u2028\u2029":
        raw = raw.replace(char, f"\\u{ord(char):04x}")
    if len(raw.encode()) > 1048576:
        raise ValueError("Agent payload limit exceeded")
    if previous and previous["version"] != VERSION:
        archive = OUT.parent / "releases" / previous["version"] / OUT.name
        archive.parent.mkdir(parents=True, exist_ok=True)
        if archive.exists() and archive.read_bytes() != OUT.read_bytes():
            raise ValueError("Archived version already exists with different bytes")
        archive.write_bytes(OUT.read_bytes())
    OUT.write_bytes(raw.encode())


if __name__ == "__main__":
    build()
