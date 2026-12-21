#!/usr/bin/env python3
"""Compiles a gettext .po into a GNU .mo without GNU gettext installed.

Unlike a naive writer it keeps msgctxt (key = context + "\\x04" + msgid, as _x() looks it up)
and plural forms (msgid + "\\0" + msgid_plural, msgstr[n] joined by "\\0"). Fuzzy and
untranslated entries are skipped, like msgfmt does.

Usage: python3 -I bin/po2mo.py languages/motored-core-es_AR.po languages/motored-core-es_AR.mo
"""
import ast
import struct
import sys


def parse(path):
    entries = []
    cur = {}
    last = None
    fuzzy = False

    def flush():
        nonlocal cur, fuzzy
        if 'msgid' in cur and not fuzzy:
            entries.append(cur)
        cur = {}
        fuzzy = False

    with open(path, encoding='utf-8') as fh:
        for raw in fh:
            line = raw.strip()
            if not line:
                flush()
                last = None
                continue
            if line.startswith('#,') and 'fuzzy' in line:
                fuzzy = True
                continue
            if line.startswith('#'):
                continue
            if line.startswith('"'):
                cur[last] += ast.literal_eval(line)
                continue
            key, _, rest = line.partition(' ')
            if key == 'msgctxt' and 'msgid' in cur:
                flush()
            cur[key] = ast.literal_eval(rest)
            last = key
    flush()
    return entries


def compile_mo(entries):
    table = {}
    for e in entries:
        msgid = e['msgid']
        if 'msgid_plural' in e:
            forms = [e[k] for k in sorted(k for k in e if k.startswith('msgstr['))]
            if msgid and not all(forms):
                continue
            key = msgid + '\0' + e['msgid_plural']
            value = '\0'.join(forms)
        else:
            value = e.get('msgstr', '')
            if msgid and not value:
                continue
            key = msgid
        if 'msgctxt' in e:
            key = e['msgctxt'] + '\x04' + key
        table[key.encode('utf-8')] = value.encode('utf-8')

    keys = sorted(table)
    n = len(keys)
    ids = strs = b''
    offsets = []
    for k in keys:
        offsets.append((len(ids), len(k), len(strs), len(table[k])))
        ids += k + b'\0'
        strs += table[k] + b'\0'
    header = 7 * 4
    ids_start = header + n * 16
    strs_start = ids_start + len(ids)
    out = struct.pack('<7I', 0x950412DE, 0, n, header, header + n * 8, 0, 0)
    out += b''.join(struct.pack('<2I', ln, ids_start + o) for o, ln, _, _ in offsets)
    out += b''.join(struct.pack('<2I', ln, strs_start + o) for _, _, o, ln in offsets)
    return out + ids + strs


if __name__ == '__main__':
    if len(sys.argv) != 3:
        sys.exit(__doc__)
    with open(sys.argv[2], 'wb') as fh:
        fh.write(compile_mo(parse(sys.argv[1])))
