#!/usr/bin/env python3
"""
Insert two security location blocks into every server{} block of every
nginx site config under /etc/nginx/sites-enabled:

  1. deny hidden files/dirs (/.git, /.env ...), except /.well-known
  2. deny direct access to DB dump / backup files (.sql, .sql.gz, .dump, .bak ...)
  3. lock down /files/: deny dumps and any PHP-like script, serve static only

Idempotent: files that already contain the marker are skipped.
Server blocks that already define a `/files/` location are skipped (a
duplicate prefix location would make `nginx -t` fail).
No backup is written; the original content is kept in memory and restored
automatically if `nginx -t` fails. Nothing is reloaded automatically.

Usage:
    sudo python3 scripts/block_sql_dump_files.py [--dry-run]
"""
import argparse
import datetime
import glob
import os
import re
import sys

MARKER = "sql dump / files security block"
DOTFILE_MARKER = "hidden files security block"

DOTFILE_TEMPLATE = r"""
    # {marker} (auto-inserted {ts})
    location ~ /\.(?!well-known) {{ deny all; }}
"""

BLOCK_TEMPLATE = r"""
    # {marker} (auto-inserted {ts})
    location ~* \.(sql|sql\.gz|sql\.zip|sql\.bz2|dump|bak)$ {{
        deny all;
    }}

    location ^~ /files/ {{
        location ~* \.(sql|sql\.gz|sql\.zip|sql\.bz2|dump|bak)$ {{ deny all; }}
        location ~* \.(php[0-9]?|phtml|phar|pht|phps)(/|$) {{
            deny all;
        }}
        try_files $uri =404;
    }}
"""

# an existing `location /files/`, `location ^~ /files/`, `location = /files/` ...
FILES_LOCATION_RE = re.compile(r"^\s*location\s+(\^~\s+|=\s+)?/files/?\s*\{", re.M)


def find_server_blocks(text):
    """Return a list of (start, end) index pairs, the positions of the opening
    '{' and closing '}' of each top-level `server { ... }` block, ignoring
    braces inside comments/strings."""
    blocks = []
    i = 0
    n = len(text)
    in_comment = False
    in_squote = False
    in_dquote = False
    depth_stack = []  # stack of ('server'|'other', start_idx) while inside a block
    while i < n:
        c = text[i]
        if in_comment:
            if c == "\n":
                in_comment = False
            i += 1
            continue
        if in_squote:
            if c == "'" and text[i - 1] != "\\":
                in_squote = False
            i += 1
            continue
        if in_dquote:
            if c == '"' and text[i - 1] != "\\":
                in_dquote = False
            i += 1
            continue
        if c == "#":
            in_comment = True
            i += 1
            continue
        if c == "'":
            in_squote = True
            i += 1
            continue
        if c == '"':
            in_dquote = True
            i += 1
            continue
        if c == "{":
            # look backwards to see if this opens a `server` block
            j = i - 1
            while j >= 0 and text[j] in " \t\n":
                j -= 1
            k = j
            while k >= 0 and (text[k].isalnum() or text[k] == "_"):
                k -= 1
            word = text[k + 1:j + 1]
            depth_stack.append(("server" if word == "server" else "other", i))
            i += 1
            continue
        if c == "}":
            if depth_stack:
                kind, start = depth_stack.pop()
                if kind == "server":
                    blocks.append((start, i))
            i += 1
            continue
        i += 1
    return blocks


def process_file(path, dry_run):
    """Return (result message, original text or None if not written)."""
    with open(path, "r") as f:
        text = f.read()

    need_dotfile = DOTFILE_MARKER not in text
    need_main = MARKER not in text
    if not need_dotfile and not need_main:
        return "skipped (already present)", None

    blocks = find_server_blocks(text)
    if not blocks:
        return "skipped (no server{} block found)", None

    ts = datetime.datetime.now().isoformat(timespec="seconds")
    dotfile_block = DOTFILE_TEMPLATE.format(marker=DOTFILE_MARKER, ts=ts) if need_dotfile else ""
    main_block = BLOCK_TEMPLATE.format(marker=MARKER, ts=ts) if need_main else ""

    # index -> text to insert there. The dotfile rule goes right after
    # `server {` so it is matched before any other regex location (first
    # matching regex wins); the main blocks go before the closing brace.
    inserts = {}
    conflicts = 0
    for start, end in blocks:
        if dotfile_block:
            inserts[start + 1] = dotfile_block
        if main_block:
            if FILES_LOCATION_RE.search(text[start:end]):
                conflicts += 1
            else:
                inserts[end] = main_block

    note = f", {conflicts} block(s) skipped /files/: location already exists" if conflicts else ""
    touched = len(blocks) if dotfile_block else len(blocks) - conflicts
    if not inserts:
        return f"skipped (all server blocks already define /files/{note})", None

    added = ", ".join(name for name, need in (("hidden files", need_dotfile),
                                               ("sql dump / files", need_main)) if need)

    # insert working from the end so earlier offsets stay valid
    new_text = text
    for idx in sorted(inserts, reverse=True):
        new_text = new_text[:idx] + inserts[idx] + new_text[idx:]

    if dry_run:
        return f"would update ({touched} server block(s): {added}{note})", None

    with open(path, "w") as f:
        f.write(new_text)

    return f"updated ({touched} server block(s): {added}{note})", text


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--sites-enabled", default="/etc/nginx/sites-enabled")
    ap.add_argument("--dry-run", action="store_true")
    args = ap.parse_args()

    if os.geteuid() != 0 and not args.dry_run:
        sys.exit("Run this with sudo (writing to /etc/nginx requires root). "
                  "Use --dry-run to preview without sudo.")

    entries = sorted(glob.glob(os.path.join(args.sites_enabled, "*")))
    if not entries:
        sys.exit(f"No files found in {args.sites_enabled}")

    seen_targets = {}
    originals = {}  # path -> original text, for rollback if nginx -t fails
    touched = 0
    for entry in entries:
        real = os.path.realpath(entry)
        if not os.path.isfile(real):
            continue
        if real in seen_targets:
            print(f"{entry} -> {real}: skipped (same target as {seen_targets[real]})")
            continue
        seen_targets[real] = entry
        result, original = process_file(real, args.dry_run)
        print(f"{entry} -> {real}: {result}")
        if original is not None:
            originals[real] = original
        if result.startswith("updated") or result.startswith("would update"):
            touched += 1

    print(f"\n{touched} file(s) {'would be' if args.dry_run else ''} updated out of {len(seen_targets)} unique config file(s).")

    if not args.dry_run and touched:
        print("\nValidating with `nginx -t`...")
        rc = os.system("nginx -t")
        if rc != 0:
            for path, original in originals.items():
                with open(path, "w") as f:
                    f.write(original)
                print(f"restored {path}")
            sys.exit("\nnginx -t FAILED. All changed files were restored to their "
                      "original content. Nginx was NOT reloaded.")
        print("\nConfig OK. Nginx was NOT reloaded automatically.")
        print("Reload when ready with: sudo systemctl reload nginx")


if __name__ == "__main__":
    main()
