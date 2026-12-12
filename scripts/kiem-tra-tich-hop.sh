#!/usr/bin/env bash
# =====================================================================
# SalonBook - KIỂM TRA TÍCH HỢP TRƯỚC KHI MERGE PULL REQUEST (PH12)
#
# Cách dùng (Git Bash / Terminal, đứng ở thư mục gốc repo):
#   git fetch origin
#   git checkout feature/<branch-can-kiem-tra>
#   git merge origin/main          # gộp main mới nhất vào để lộ xung đột sớm
#   bash scripts/kiem-tra-tich-hop.sh
#
# Script KHÔNG sửa file, KHÔNG đụng database. Kết quả:
#   ✅ đạt · ⚠️ nên xem lại · ❌ phải sửa trước khi merge
# =====================================================================

cd "$(dirname "$0")/.." || exit 1
FAIL=0
WARN=0
ok()   { echo "  ✅ $1"; }
warn() { echo "  ⚠️  $1"; WARN=$((WARN + 1)); }
bad()  { echo "  ❌ $1"; FAIL=$((FAIL + 1)); }

echo "== 1. Dấu xung đột Git còn sót (<<<<<<< ======= >>>>>>>)"
CONFLICTS=$(grep -rlE '^(<<<<<<<|>>>>>>>)( |$)' --include='*.php' --include='*.js' --include='*.html' --include='*.css' --include='*.json' . 2>/dev/null | grep -v '/vendor/\|node_modules')
if [ -n "$CONFLICTS" ]; then bad "Còn dấu xung đột trong: $(echo $CONFLICTS)"; else ok "Không còn dấu xung đột"; fi

echo "== 2. Cú pháp PHP"
if command -v php >/dev/null 2>&1; then
  PHP_ERR=0
  while IFS= read -r f; do
    if ! php -l "$f" >/dev/null 2>&1; then bad "Lỗi cú pháp: $f"; PHP_ERR=1; fi
  done < <(find backend/app backend/routes backend/config backend/database backend/lang backend/bootstrap -name '*.php' 2>/dev/null)
  [ $PHP_ERR -eq 0 ] && ok "Toàn bộ file PHP hợp lệ"
else
  warn "Máy chưa có php trong PATH, bỏ qua"
fi

echo "== 3. Cú pháp JavaScript"
if command -v node >/dev/null 2>&1; then
  JS_ERR=0
  for f in js/*.js; do
    if ! node --check "$f" >/dev/null 2>&1; then bad "Lỗi cú pháp: $f"; JS_ERR=1; fi
  done
  [ $JS_ERR -eq 0 ] && ok "Toàn bộ js/*.js hợp lệ"
else
  warn "Máy chưa có node, bỏ qua kiểm tra JS"
fi

echo "== 4. Route Laravel (routes/web.php)"
if command -v php >/dev/null 2>&1 && [ -f backend/vendor/autoload.php ]; then
  ROUTES=$(cd backend && php artisan route:list --json 2>/dev/null)
  if [ -z "$ROUTES" ]; then
    bad "php artisan route:list lỗi (chạy 'cd backend && php artisan route:list' để xem chi tiết)"
  else
    echo "$ROUTES" | php -r '
      $routes = json_decode(stream_get_contents(STDIN), true) ?: [];
      $seen = []; $names = []; $dup = []; $dupName = [];
      foreach ($routes as $r) {
        $key = str_replace("|HEAD", "", $r["method"]) . " /" . ltrim($r["uri"], "/");
        if (isset($seen[$key])) $dup[] = $key;
        $seen[$key] = true;
        if (!empty($r["name"])) {
          if (isset($names[$r["name"]])) $dupName[] = $r["name"];
          $names[$r["name"]] = true;
        }
      }
      // Route chung bắt buộc phải còn sau khi merge (mỗi module một nhóm)
      $required = [
        "GET /", "GET /salons", "GET /salons/{id}", "GET /csrf-token",
        "POST /login", "POST /register", "POST /logout", "GET /profile", "PUT /profile",
        "GET /booking", "POST /booking", "GET /my-bookings", "POST /my-bookings/{id}/cancel",
        "POST /my-bookings/{id}/vnpay", "POST /my-bookings/{id}/cash",
        "GET /payments/vnpay/return", "GET /payments/vnpay/ipn",
        "GET /owner/dashboard", "PATCH /owner/bookings/{id}/status",
        "GET /admin/dashboard", "PATCH /admin/salons/{id}/status",
        "GET /blogs", "POST /consultation/ai", "GET /up",
        // 24 route khôi phục ngày 12/12 (fix/restore-missing-routes)
        "GET /booking/available-slots", "GET /booking/available-vouchers", "POST /booking/voucher-preview",
        "GET /my-bookings/{id}/refund", "POST /my-bookings/{id}/refund",
        "GET /admin/refunds", "GET /admin/refunds/{id}", "POST /admin/refunds/{id}/approve", "POST /admin/refunds/{id}/reject",
        "GET /owner/bookings", "PATCH /owner/bookings/{id}/cash-paid", "PUT /owner/stylists/{id}",
        "DELETE /owner/stylists/{id}", "PATCH /owner/stylists/{id}/schedule", "PATCH /owner/services/{id}/availability",
        "GET /owner/hair-models/{id}/applications", "PATCH /owner/applications/{id}/status", "POST /owner/applications/{id}/booking",
        "GET /admin/users", "GET /admin/salons", "GET /admin/bookings", "GET /admin/payments", "GET /admin/blogs", "GET /admin/reviews",
      ];
      $missing = array_values(array_filter($required, fn ($k) => !isset($seen[$k])));
      // Route khai báo 2 lần cùng method + URI: Laravel lặng lẽ giữ cái sau, cái trước mất luôn tên.
      // Kiểm tra tên route để phát hiện route của module khác bị ghi đè.
      $requiredNames = [
        "home", "salons.index", "salons.show", "csrf.token", "login.post", "register.post", "logout",
        "profile.index", "profile.update", "booking.create", "booking.store", "bookings.index",
        "bookings.cancel", "payments.vnpay.create", "payments.cash.create", "payments.vnpay.return",
        "payments.vnpay.ipn", "owner.dashboard", "owner.bookings.status", "admin.dashboard",
        "admin.salons.status", "blogs.index", "consultation.ai",
        "refunds.customer.show", "refunds.customer.store", "admin.refunds.index", "admin.refunds.approve", "admin.refunds.reject",
      ];
      foreach ($requiredNames as $n) if (!isset($names[$n])) $missing[] = "tên route \"$n\" (có thể đã bị route khác cùng URL ghi đè)";
      foreach ($dup as $d) echo "  ❌ Trùng route: $d\n";
      foreach ($dupName as $n) echo "  ❌ Trùng tên route: $n\n";
      foreach ($missing as $m) echo "  ❌ Mất route bắt buộc: $m\n";
      if (!$dup && !$dupName && !$missing) echo "  ✅ " . count($routes) . " route, không trùng, đủ route chung bắt buộc\n";
      exit(($dup || $dupName || $missing) ? 1 : 0);
    ' || FAIL=$((FAIL + 1))
  fi
  # Route::fallback phục vụ giao diện phải nằm CUỐI web.php, nếu không sẽ nuốt route phía sau
  LAST_ROUTE=$(grep -nE '^\s*Route::' backend/routes/web.php | tail -1)
  if echo "$LAST_ROUTE" | grep -q 'Route::fallback'; then ok "Route::fallback vẫn ở cuối web.php"; else bad "Route::fallback không còn ở cuối web.php (dòng cuối: $LAST_ROUTE)"; fi
else
  warn "Chưa có backend/vendor (chạy composer install) hoặc chưa có php, bỏ qua kiểm tra route"
fi

echo "== 4b. Route trỏ tới Controller/method có thật"
if command -v php >/dev/null 2>&1 && [ -f backend/vendor/autoload.php ]; then
  if php scripts/kiem-tra-route.php > /tmp/salonbook-route-check.txt 2>&1; then
    ok "Mọi route đều có Controller/method, không trùng ($(head -1 /tmp/salonbook-route-check.txt))"
  else
    grep "❌" /tmp/salonbook-route-check.txt | sed 's/^ */  /'; FAIL=$((FAIL + 1))
  fi
fi

echo "== 4c. Lời gọi API trong frontend có route tương ứng"
PY=$(command -v python3 || command -v python)
if [ -n "$PY" ] && [ -f backend/vendor/autoload.php ]; then
  if "$PY" scripts/kiem-tra-api-frontend.py > /tmp/salonbook-api-check.txt 2>&1; then
    ok "Frontend không gọi route không tồn tại ($(head -1 /tmp/salonbook-api-check.txt))"
  else
    grep "❌" /tmp/salonbook-api-check.txt | sed 's/^ */  /'; FAIL=$((FAIL + 1))
  fi
else
  warn "Máy chưa có python hoặc chưa composer install, bỏ qua"
fi

echo "== 5. File dùng chung không bị ghi đè sai"
grep -q 'window.API = {' js/api.js 2>/dev/null && ok "js/api.js còn nguyên API client" || bad "js/api.js bị mất hoặc bị ghi đè"
grep -q 'window.SalonStore = {' js/salon-store.js 2>/dev/null && ok "js/salon-store.js còn nguyên" || bad "js/salon-store.js bị mất hoặc bị ghi đè"
for page in index.html products.html product-detail.html cart.html booking-select.html; do
  if ! grep -q 'js/api.js' "$page" || ! grep -q 'js/salon-store.js' "$page"; then
    bad "$page không còn nạp js/api.js + js/salon-store.js"
  fi
done
grep -q "function salons(Request" backend/app/Http/Controllers/PublicController.php && ok "PublicController còn API salon" || bad "PublicController mất hàm salons()"

echo "== 6. Bảo mật và quy tắc nghiệp vụ"
if git ls-files --error-unmatch backend/.env >/dev/null 2>&1; then bad "backend/.env đang bị commit, xóa khỏi Git ngay"; else ok "Không commit backend/.env"; fi
if git ls-files | grep -q '^backend/vendor/'; then bad "Đang commit thư mục backend/vendor"; fi
SECRETS=$(grep -rnE "sk-[A-Za-z0-9_-]{20,}|VNPAY_HASH_SECRET=[A-Z0-9]{8,}" --include='*.php' --include='*.js' --include='*.html' --include='*.example' --include='*.json' . 2>/dev/null | grep -v '/vendor/\|node_modules')
if [ -n "$SECRETS" ]; then bad "Có thể lộ khóa bí mật:\n$SECRETS"; else ok "Không thấy API key / HashSecret trong source"; fi
PAYOS=$(grep -rciE "payos" --include='*.html' --include='*.js' --include='*.php' . 2>/dev/null | grep -v ':0$' | grep -v '/vendor/\|node_modules\|/migrations/\|PaymentSeeder')
if [ -n "$PAYOS" ]; then warn "Còn chữ PayOS (đã chuyển VNPAY), số dòng theo file:"; echo "$PAYOS" | sed 's/^\.\///; s/:/ → /; s/^/       /'; else ok "Không còn PayOS"; fi
LOCAL_ROLE=$(grep -rnE "localStorage\.setItem\(\s*['\"](role|password|userRole|isAdmin)" js/*.js *.html 2>/dev/null | cut -c1-110)
if [ -n "$LOCAL_ROLE" ]; then warn "Đang lưu role/mật khẩu vào localStorage (phải lấy từ session Laravel):"; echo "$LOCAL_ROLE" | sed 's/^/       /'; else ok "Không lưu role/mật khẩu vào localStorage"; fi

echo
if [ $FAIL -gt 0 ]; then
  echo "KẾT QUẢ: ❌ $FAIL lỗi phải sửa, ⚠️ $WARN cảnh báo → CHƯA merge."
  exit 1
fi
echo "KẾT QUẢ: ✅ Đạt (⚠️ $WARN cảnh báo cần xem lại). Tiếp tục: cd backend && php artisan migrate && php artisan serve, rồi thử trang của module."
