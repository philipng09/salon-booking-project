/*
 * SALONBOOK
 * TH10.5 - Customer Notification UI
 */

(function () {
    "use strict";

    const api = window.API;

    let filter = "all";
    let currentPage = 1;
    let lastPage = 1;
    let unreadCount = 0;
    let loading = false;

    let panel;
    let message;
    let list;
    let allButton;
    let unreadButton;
    let readAllButton;
    let pagination;
    let previousButton;
    let nextButton;
    let pageLabel;

    const icons = {
        booking_created: "📅",
        booking_confirmed: "✅",
        booking_completed: "⭐",
        booking_cancelled: "❌",
        booking_reminder: "⏰",
        payment_paid: "💳",
        payment_failed: "⚠️",
        payment_cancelled: "❌",
        payment_expired: "⌛"
    };

    function create(tag, className, text) {
        const element = document.createElement(tag);

        if (className) {
            element.className = className;
        }

        if (text !== undefined) {
            element.textContent = String(text);
        }

        return element;
    }

    function button(text, callback) {
        const element = create(
            "button",
            "sb-notification-button",
            text
        );

        element.type = "button";
        element.addEventListener("click", callback);

        return element;
    }

    function formatDate(value) {
        if (!value) return "";

        const date = new Date(value);

        if (Number.isNaN(date.getTime())) {
            return "";
        }

        return new Intl.DateTimeFormat("vi-VN", {
            timeZone: "Asia/Ho_Chi_Minh",
            hour: "2-digit",
            minute: "2-digit",
            day: "2-digit",
            month: "2-digit",
            year: "numeric"
        }).format(date);
    }

    function showMessage(text) {
        message.textContent = text;
        message.hidden = !text;
    }

    function updateCount(value) {
        unreadCount = Math.max(
            0,
            Number(value) || 0
        );

        unreadButton.textContent =
            `Chưa đọc (${unreadCount})`;

        window.dispatchEvent(
            new CustomEvent(
                "salonbook:notifications-updated",
                {
                    detail: {
                        unread_count: unreadCount
                    }
                }
            )
        );

        updateControls();
    }

    function updateControls() {
        allButton.classList.toggle(
            "is-active",
            filter === "all"
        );

        unreadButton.classList.toggle(
            "is-active",
            filter === "unread"
        );

        allButton.setAttribute(
            "aria-pressed",
            String(filter === "all")
        );

        unreadButton.setAttribute(
            "aria-pressed",
            String(filter === "unread")
        );

        allButton.disabled = loading;
        unreadButton.disabled = loading;

        readAllButton.disabled =
            loading || unreadCount === 0;

        previousButton.disabled =
            loading || currentPage <= 1;

        nextButton.disabled =
            loading || currentPage >= lastPage;

        pageLabel.textContent =
            `Trang ${currentPage}/${lastPage}`;

        pagination.hidden = lastPage <= 1;
    }

    async function markRead(id) {
        return api.patch(
            `/notifications/${encodeURIComponent(id)}/read`,
            {}
        );
    }

    async function readNotification(notification) {
        if (loading || notification.is_read) {
            return;
        }

        loading = true;
        updateControls();

        try {
            const result = await markRead(
                notification.id
            );

            updateCount(result.unread_count);
        } catch (error) {
            showMessage(
                error.message ||
                "Không thể cập nhật thông báo."
            );

            return;
        } finally {
            loading = false;
            updateControls();
        }

        await loadNotifications();
    }

    async function readAll() {
        if (loading || unreadCount === 0) {
            return;
        }

        loading = true;
        updateControls();

        try {
            const result = await api.patch(
                "/notifications/read-all",
                {}
            );

            updateCount(result.unread_count);
            currentPage = 1;
        } catch (error) {
            showMessage(
                error.message ||
                "Không thể cập nhật thông báo."
            );

            return;
        } finally {
            loading = false;
            updateControls();
        }

        await loadNotifications();
    }

    function renderNotification(notification) {
        const item = create(
            "article",
            "sb-notification-item"
        );

        if (!notification.is_read) {
            item.classList.add("is-unread");
        }

        const icon = create(
            "div",
            "sb-notification-icon",
            icons[notification.type] || "🔔"
        );

        icon.setAttribute("aria-hidden", "true");

        const content = create(
            "div",
            "sb-notification-content"
        );

        const title = create(
            "h3",
            "sb-notification-title",
            notification.title || "Thông báo"
        );

        const description = create(
            "p",
            "sb-notification-description",
            notification.message || ""
        );

        const time = create(
            "div",
            "sb-notification-time",
            formatDate(notification.created_at)
        );

        const actions = create(
            "div",
            "sb-notification-actions"
        );

        if (!notification.is_read) {
            actions.append(
                button(
                    "Đánh dấu đã đọc",
                    () => readNotification(notification)
                )
            );
        }

        if (notification.booking_id) {
            actions.append(
                button(
                    "Xem lịch hẹn",
                    async () => {
                        if (loading) return;

                        if (!notification.is_read) {
                            loading = true;
                            updateControls();

                            try {
                                const result =
                                    await markRead(notification.id);

                                updateCount(
                                    result.unread_count
                                );
                            } catch (error) {
                                showMessage(error.message);
                                return;
                            } finally {
                                loading = false;
                                updateControls();
                            }
                        }

                        if (
                            typeof window.SalonBookOpenBooking
                                === "function"
                        ) {
                            window.SalonBookOpenBooking(
                                notification.booking_id
                            );
                        } else {
                            document.querySelector(
                                '[data-panel="bookings"]'
                            )?.click();
                        }
                    }
                )
            );
        }

        content.append(
            title,
            description,
            time
        );

        if (actions.childElementCount > 0) {
            content.append(actions);
        }

        item.append(icon, content);

        if (!notification.is_read) {
            const dot = create(
                "span",
                "sb-notification-dot"
            );

            dot.setAttribute(
                "aria-label",
                "Thông báo chưa đọc"
            );

            item.append(dot);
        }

        return item;
    }

    async function loadNotifications() {
        if (loading || !panel) return;

        loading = true;

        updateControls();

        list.replaceChildren();

        showMessage("Đang tải thông báo...");

        try {
            const result = await api.get(
                "/notifications",
                {
                    filter: filter,
                    page: currentPage,
                    per_page: 20
                }
            );

            const notifications =
                Array.isArray(result.data)
                    ? result.data
                    : [];

            updateCount(result.unread_count);

            lastPage = Math.max(
                1,
                Number(result.pagination?.last_page) || 1
            );

            if (currentPage > lastPage) {
                currentPage = lastPage;
                loading = false;

                return loadNotifications();
            }

            showMessage("");

            if (!notifications.length) {
                showMessage(
                    filter === "unread"
                        ? "Bạn không có thông báo chưa đọc."
                        : "Bạn chưa có thông báo nào."
                );
            } else {
                notifications.forEach(notification => {
                    list.append(
                        renderNotification(notification)
                    );
                });
            }
        } catch (error) {
            showMessage(
                error.message ||
                "Không thể tải thông báo."
            );

            const retry = button(
                "Thử lại",
                loadNotifications
            );

            list.append(retry);
        } finally {
            loading = false;
            updateControls();
        }
    }

    function changeFilter(value) {
        if (loading) return;

        filter = value;
        currentPage = 1;

        loadNotifications();
    }

    function init() {
        panel = document.getElementById(
            "panel-notifications"
        );

        message = document.getElementById(
            "notifications-message"
        );

        list = document.getElementById(
            "notifications-list"
        );

        if (!panel || !message || !list || !api) {
            return;
        }

        if (
            document.getElementById(
                "sb-notification-toolbar"
            )
        ) {
            return;
        }

        message.setAttribute("role", "status");
        message.setAttribute("aria-live", "polite");

        list.classList.add("sb-notification-list");

        const toolbar = create(
            "div",
            "sb-notification-toolbar"
        );

        toolbar.id = "sb-notification-toolbar";

        const filters = create(
            "div",
            "sb-notification-filters"
        );

        allButton = button(
            "Tất cả",
            () => changeFilter("all")
        );

        unreadButton = button(
            "Chưa đọc",
            () => changeFilter("unread")
        );

        readAllButton = button(
            "Đánh dấu tất cả đã đọc",
            readAll
        );

        filters.append(
            allButton,
            unreadButton
        );

        toolbar.append(
            filters,
            readAllButton
        );

        message.before(toolbar);

        pagination = create(
            "div",
            "sb-notification-pagination"
        );

        previousButton = button(
            "Trang trước",
            () => {
                if (
                    !loading &&
                    currentPage > 1
                ) {
                    currentPage--;
                    loadNotifications();
                }
            }
        );

        nextButton = button(
            "Trang sau",
            () => {
                if (
                    !loading &&
                    currentPage < lastPage
                ) {
                    currentPage++;
                    loadNotifications();
                }
            }
        );

        pageLabel = create("span", "", "");

        pagination.append(
            previousButton,
            pageLabel,
            nextButton
        );

        list.after(pagination);

        updateControls();

        window.SalonBookNotifications = {
            load: loadNotifications
        };

        if (!panel.hidden) {
            loadNotifications();
        }
    }

    if (document.readyState === "loading") {
        document.addEventListener(
            "DOMContentLoaded",
            init
        );
    } else {
        init();
    }
})();