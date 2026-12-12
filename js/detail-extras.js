/**
 * SALONBOOK - BỔ SUNG TRANG CHI TIẾT SALON (js/detail-extras.js)
 * Phụ trách: Phi. Chạy SAU js/product-detail.js (xem danh sách loadScripts trong product-detail.html).
 *
 *  1. Ưu đãi đang áp dụng: voucher còn hiệu lực lấy từ GET /salons/{id} (cùng điều kiện với lúc đặt lịch),
 *     nút "Sao chép mã".
 *  2. Giá ưu đãi trên từng thẻ dịch vụ: giá gốc gạch ngang + giá sau giảm của voucher có lợi nhất
 *     mà riêng dịch vụ đó đủ điều kiện. Giá thật vẫn do Booking API tính lại khi đặt lịch.
 *  3. Dịch vụ liên quan: cùng nhóm dịch vụ ở các salon khác (ưu tiên cùng quận, điểm cao).
 *  4. Ghi salon đang xem vào "Đã xem gần đây" (SalonBookHistory, hiển thị ở trang chủ).
 * Không sửa code render cũ: chỉ bổ sung vào các phần tử product-detail.js đã vẽ.
 */
(function () {
  "use strict";

  const CATEGORY_LABEL = {
    "cat-tao-kieu": "Cắt & tạo kiểu",
    "nhuom-toc": "Nhuộm tóc",
    "goi-thu-gian": "Gội & thư giãn",
    "phuc-hoi-toc": "Phục hồi tóc"
  };

  const esc = value => String(value ?? "").replace(/[&<>"']/g, ch =>
    ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[ch]);
  const money = value => Number(value || 0).toLocaleString("vi-VN") + " ₫";

  function currentSalon() {
    const params = new URLSearchParams(window.location.search);
    const id = params.get("salonId") || params.get("id") || params.get("salon") || "1";
    if (window.SalonStore) return window.SalonStore.findSalon(id);
    return (typeof products !== "undefined" ? products : []).find(s => String(s.id) === String(id)) || null;
  }

  // ---------- 1 + 2. ƯU ĐÃI & GIÁ ƯU ĐÃI ----------
  /** Số tiền giảm của 1 voucher cho 1 mức giá (giống Voucher::calculateDiscount ở backend) */
  function discountFor(voucher, price) {
    if (price < Number(voucher.min_order_value || 0)) return 0;
    let discount = voucher.discount_type === "percent"
      ? price * Number(voucher.discount_value) / 100
      : Number(voucher.discount_value);
    if (voucher.max_discount != null) discount = Math.min(discount, Number(voucher.max_discount));
    return Math.max(0, Math.min(discount, price));
  }

  function bestVoucher(vouchers, price) {
    let best = null;
    vouchers.forEach(v => {
      const amount = discountFor(v, price);
      if (amount > 0 && (!best || amount > best.amount)) best = { voucher: v, amount };
    });
    return best;
  }

  function voucherText(v) {
    const value = v.discount_type === "percent"
      ? `Giảm ${Number(v.discount_value)}%` + (v.max_discount ? ` (tối đa ${money(v.max_discount)})` : "")
      : `Giảm ${money(v.discount_value)}`;
    const min = Number(v.min_order_value) > 0 ? `đơn từ ${money(v.min_order_value)}` : "mọi đơn";
    const until = v.expires_at ? ` · HSD ${new Date(v.expires_at).toLocaleDateString("vi-VN")}` : "";
    return `${value} cho ${min}${until}`;
  }

  function renderOffers(salon) {
    const vouchers = Array.isArray(salon.vouchers) ? salon.vouchers : [];
    const grid = document.getElementById("detail-service-grid");
    if (!grid || !vouchers.length) return;

    // Khối mã ưu đãi phía trên bảng giá
    const box = document.createElement("div");
    box.className = "sb-offer-box";
    box.setAttribute("aria-label", "Ưu đãi đang áp dụng");
    box.innerHTML = `
      <p class="sb-offer-title">🎁 Ưu đãi đang áp dụng tại salon</p>
      <ul class="sb-offer-list">
        ${vouchers.map(v => `
          <li class="sb-offer-item">
            <span class="sb-offer-code">${esc(v.code)}</span>
            <span class="sb-offer-desc">${esc(voucherText(v))}${v.scope === "salon" ? " · Ưu đãi riêng của salon" : ""}</span>
            <button type="button" class="sb-offer-copy" data-code="${esc(v.code)}" aria-label="Sao chép mã ${esc(v.code)}">Sao chép mã</button>
          </li>`).join("")}
      </ul>
      <p class="sb-offer-note">Nhập mã ở bước đặt lịch. Hệ thống tính lại theo tổng đơn thực tế.</p>`;
    grid.parentNode.insertBefore(box, grid);

    box.addEventListener("click", async e => {
      const btn = e.target.closest(".sb-offer-copy");
      if (!btn) return;
      try {
        await navigator.clipboard.writeText(btn.dataset.code);
        btn.textContent = "Đã sao chép ✓";
      } catch (_) {
        btn.textContent = btn.dataset.code;   // trình duyệt chặn clipboard: hiện mã để khách tự chép
      }
      btn.classList.add("is-done");
      setTimeout(() => { btn.textContent = "Sao chép mã"; btn.classList.remove("is-done"); }, 1800);
    });

    // Giá ưu đãi trên từng thẻ dịch vụ
    grid.querySelectorAll(".detail-service-card[data-service-id]").forEach(card => {
      const service = (salon.servicesList || []).find(s => String(s.id) === card.dataset.serviceId);
      const priceEl = card.querySelector(".detail-service-bottom > span");
      if (!service || !priceEl || card.querySelector(".sb-price-sale")) return;
      const best = bestVoucher(vouchers, Number(service.price));
      if (!best) return;
      priceEl.innerHTML = `
        <span class="sb-price-sale">${money(Number(service.price) - best.amount)}</span>
        <span class="sb-price-old">${money(service.price)}</span>
        <span class="sb-price-tag">Mã ${esc(best.voucher.code)}</span>`;
      priceEl.classList.add("sb-price-wrap");
    });
  }

  // ---------- 3. DỊCH VỤ LIÊN QUAN ----------
  function renderRelated(salon) {
    const anchor = document.querySelector(".detail-services");
    const catalog = typeof products !== "undefined" ? products : [];
    if (!anchor || !catalog.length || document.getElementById("sb-related")) return;

    const categories = new Set((salon.servicesList || []).map(s => s.value).filter(Boolean));
    const ownNames = new Set((salon.servicesList || []).map(s => s.name.toLowerCase()));
    const picks = [];
    catalog.forEach(other => {
      if (String(other.id) === String(salon.id)) return;
      (other.servicesList || []).forEach(service => {
        if (!categories.has(service.value)) return;
        picks.push({
          salon: other,
          service,
          score: (other.district === salon.district ? 2 : 0) + (Number(other.rating) || 0) / 5
            + (ownNames.has(service.name.toLowerCase()) ? 0.5 : 0)
        });
      });
    });

    // Mỗi salon tối đa 1 dịch vụ, mỗi nhóm dịch vụ tối đa 2 gợi ý, lấy 4 gợi ý tốt nhất
    const seen = new Set();
    const perCategory = {};
    const list = picks
      .sort((a, b) => b.score - a.score || a.service.price - b.service.price)
      .filter(p => {
        const cat = p.service.value;
        if (seen.has(p.salon.id) || (perCategory[cat] || 0) >= 2) return false;
        seen.add(p.salon.id);
        perCategory[cat] = (perCategory[cat] || 0) + 1;
        return true;
      })
      .slice(0, 4);
    if (!list.length) return;

    const section = document.createElement("section");
    section.className = "container sb-related";
    section.id = "sb-related";
    section.setAttribute("aria-labelledby", "sb-related-title");
    section.innerHTML = `
      <div class="detail-heading">
        <p class="detail-label">CÓ THỂ BẠN CŨNG QUAN TÂM</p>
        <h2 id="sb-related-title">Dịch vụ liên quan <span>✳</span></h2>
        <p>Cùng nhóm dịch vụ với salon này, ưu tiên salon gần khu vực và được đánh giá cao.</p>
      </div>
      <div class="sb-related-grid">
        ${list.map(({ salon: s, service }) => `
          <a class="sb-related-card" href="product-detail.html?salonId=${encodeURIComponent(s.id)}#detail-services">
            <img src="${esc(s.image)}" alt="${esc(s.name)}" loading="lazy" onerror="this.src='images/salonbook-mark.png';">
            <span class="sb-related-cat">${esc(CATEGORY_LABEL[service.value] || "Dịch vụ")} · ${esc(s.districtName)}</span>
            <strong>${esc(service.name)}</strong>
            <span class="sb-related-salon">${esc(s.name)}${typeof s.rating === "number" ? ` · ⭐ ${s.rating.toLocaleString("vi-VN")}` : ""}</span>
            <span class="sb-related-price">${money(service.price)}${service.duration ? ` · ${service.duration} phút` : ""}</span>
          </a>`).join("")}
      </div>`;
    anchor.insertAdjacentElement("afterend", section);
  }

  function run() {
    const salon = currentSalon();
    if (!salon) return;
    renderOffers(salon);
    // Ghi vào "Đã xem gần đây" ở trang chủ (trước đây chỉ ghi khi tìm kiếm, mở chi tiết thì không)
    if (window.SalonBookHistory) window.SalonBookHistory.addSalons([salon]);
    // Gợi ý cần đủ danh sách salon: chờ SalonStore tải xong (chạy song song với trang chi tiết)
    const ready = window.SalonStore && window.SalonStore.ready ? window.SalonStore.ready : Promise.resolve();
    ready.catch(() => null).then(() => renderRelated(currentSalon() || salon));
  }

  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", run);
  else run();
})();
