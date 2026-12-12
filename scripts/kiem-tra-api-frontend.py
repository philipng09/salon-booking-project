#!/usr/bin/env python3
"""SalonBook - đối chiếu lời gọi API trong frontend với route Laravel (Phi).
Chạy: python scripts/kiem-tra-api-frontend.py   (cần đã chạy composer install trong backend/)
"""
import glob, json, os, re, subprocess, sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
os.chdir(ROOT)

# Danh sách route từ Laravel
out = subprocess.run(["php", "artisan", "route:list", "--json"], cwd="backend", capture_output=True, text=True)
if out.returncode != 0:
    print("❌ php artisan route:list lỗi:\n" + out.stdout[-600:] + out.stderr[-600:])
    sys.exit(1)
routes = []
for r in json.loads(out.stdout):
    uri = "/" + r["uri"].lstrip("/")
    if "{fallbackPlaceholder}" in uri:
        continue
    pattern = "^" + re.sub(r"\\\{[^}]+\\\}", "[^/]+", re.escape(uri)) + "$"
    for m in r["method"].split("|"):
        if m != "HEAD":
            routes.append((m, re.compile(pattern), uri))

CALL = re.compile(r"""\bAPI\.(get|post|put|patch|delete|upload)\(\s*(['"`])(/[^'"`]*)\2""")
FETCH = re.compile(r"""fetch\(\s*(?:`\$\{[^}]+\}|['"`])(/[^'"`$]*(?:\$\{[^}]+\}[^'"`$]*)*)['"`]""")
calls = []
for f in sorted(glob.glob("js/*.js") + glob.glob("*.html")):
    text = open(f, encoding="utf-8", errors="ignore").read()
    for m in CALL.finditer(text):
        method = {"upload": "POST"}.get(m.group(1), m.group(1).upper())
        line = text.count("\n", 0, m.start()) + 1
        # "/admin/refunds/" + id + "/" + action -> chỉ biết phần đầu, so khớp theo tiền tố
        concat = text[m.end():m.end() + 40].lstrip().startswith("+")
        calls.append((f, line, method, m.group(3), concat))

missing = []
for f, line, method, path, concat in calls:
    path = re.sub(r"\$\{[^}]+\}", "1", path.split("?")[0])
    if f == "js/api.js":
        continue  # ví dụ trong chú thích
    if concat:
        ok = any(m == method and uri.startswith(path) for m, _, uri in routes)
    else:
        ok = any(m == method and p.match(path) for m, p, _ in routes)
    if not ok:
        missing.append(f"{f}:{line}  {method} {path}")

print(f"Lời gọi API trong frontend: {len(calls)}")
print(f"Không có route tương ứng: {len(missing)}")
for m in missing:
    print("  ❌ " + m)
sys.exit(1 if missing else 0)
