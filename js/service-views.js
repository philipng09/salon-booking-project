/*
 * SALONBOOK - RECENTLY VIEWED SERVICES
 * Customer Service View History
 */

(() => {
    "use strict";

    const endpoint = "/api/service-views";

    let recordQueue = Promise.resolve();

    function record(serviceId) {
        const id = Number(serviceId);

        if (!Number.isSafeInteger(id) || id <= 0) {
            return;
        }

        recordQueue = recordQueue
            .then(async () => {
                const auth = window.SalonBookAuth;
                const api = window.API;

                if (!auth || !api) return;

                const user = await auth.refreshSession();

                if (!user || user.role !== "customer") {
                    return;
                }

                await api.post(endpoint, {
                    service_id: id
                });
            })
            .catch(error => {
                console.warn(
                    "Không thể ghi nhận dịch vụ đã xem:",
                    error.message
                );
            });
    }

    function create(tag, text, className) {
        const element = document.createElement(tag);

        if (text !== undefined) {
            element.textContent = String(text ?? "");
        }

        if (className) {
            element.className = className;
        }

        return element;
    }

    function formatPrice(value) {
        const price = Number(value);

        if (!Number.isFinite(price)) {
            return "Đang cập nhật";
        }

        return new Intl.NumberFormat("vi-VN", {
            style: "currency",
            currency: "VND"
        }).format(price);
    }

    function formatDate(value) {
        const date = new Date(value);

        if (Number.isNaN(date.getTime())) {
            return "";
        }

        return date.toLocaleString("vi-VN", {
            dateStyle: "short",
            timeStyle: "short"
        });
    }

    function renderCard(item) {
        const card = create(
            "article",
            undefined,
            "service-view-card"
        );

        const category = create(
            "span",
            item.category || "Dịch vụ salon",
            "service-view-category"
        );

        const title = create(
            "h3",
            item.service_name
        );

        const salon = create(
            "p",
            item.salon_name,
            "service-view-salon"
        );

        const address = create(
            "p",
            item.salon_address || "",
            "service-view-address"
        );

        const price = create(
            "strong",
            formatPrice(item.price),
            "service-view-price"
        );

        const duration = create(
            "span",
            `${Number(item.duration) || 0} phút`,
            "service-view-duration"
        );

        const meta = create(
            "div",
            undefined,
            "service-view-meta"
        );

        meta.append(price, duration);

        const date = create(
            "small",
            "Đã xem: " + formatDate(item.viewed_at),
            "service-view-date"
        );

        const link = create(
            "a",
            "Xem lại dịch vụ",
            "service-view-link"
        );

        const params = new URLSearchParams({
            salonId: String(item.salon_id),
            serviceId: String(item.service_id)
        });

        link.href =
            "product-detail.html?" + params.toString();

        card.append(
            category,
            title,
            salon,
            address,
            meta,
            date,
            link
        );

        return card;
    }

    async function loadHistory() {
        const list = document.getElementById(
            "service-view-list"
        );

        const status = document.getElementById(
            "service-view-status"
        );

        if (!list || !status) return;

        list.replaceChildren();

        status.hidden = false;
        status.textContent = "Đang tải dịch vụ đã xem...";

        try {
            const result = await window.API.get(endpoint);

            const items = Array.isArray(result?.data)
                ? result.data
                : [];

            if (!items.length) {
                status.textContent =
                    "Bạn chưa xem dịch vụ nào. Hãy khám phá các salon trên SalonBook.";

                const explore = create(
                    "a",
                    "Khám phá dịch vụ",
                    "service-view-link"
                );

                explore.href = "products.html";

                list.append(explore);

                return;
            }

            status.textContent =
                `Hiển thị ${items.length} dịch vụ đã xem gần đây.`;

            items.forEach(item => {
                list.append(renderCard(item));
            });

        } catch (error) {
            status.textContent =
                error.message ||
                "Không thể tải lịch sử xem. Vui lòng thử lại.";
        }
    }

    function initProfile() {
        const button = document.querySelector(
            '[data-panel="service-views"]'
        );

        if (button) {
            button.addEventListener(
                "click",
                loadHistory
            );
        }
    }

    window.SalonBookServiceViews = {
        record,
        loadHistory
    };

    if (document.readyState === "loading") {
        document.addEventListener(
            "DOMContentLoaded",
            initProfile,
            { once: true }
        );
    } else {
        initProfile();
    }
})();