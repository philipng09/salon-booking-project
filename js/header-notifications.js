/*
 * SALONBOOK
 * TH10.6 - Header Notification
 */

(function () {
    "use strict";

    if (window.SalonBookHeaderNotifications) {
        return;
    }

    window.SalonBookHeaderNotifications = true;

    const auth = window.SalonBookAuth;

    if (!auth) return;

    let unreadCount = null;
    let loading = false;
    let currentUserKey = null;
    let generation = 0;
    let timer = null;

    const notificationUrl =
        "/profile.html?tab=notifications";

    function getCustomer() {
        const user = auth.currentUser();

        return user && user.role === "customer"
            ? user
            : null;
    }

    function ensureStylesheet() {
        const existing = Array.from(
            document.querySelectorAll(
                'link[rel="stylesheet"]'
            )
        ).some(link => {
            return link.href.includes(
                "/css/notification-ui.css"
            );
        });

        if (existing) return;

        const style = document.createElement("link");

        style.rel = "stylesheet";
        style.href = "/css/notification-ui.css";

        document.head.appendChild(style);
    }

    function removeNotificationLinks() {
        document.querySelectorAll(
            ".sb-notification-bell, " +
            ".sb-mobile-notification-link"
        ).forEach(element => {
            element.remove();
        });
    }

    function renderCount() {
        document.querySelectorAll(
            ".sb-notification-badge"
        ).forEach(badge => {
            const visible =
                unreadCount !== null &&
                unreadCount > 0;

            const text = visible
                ? unreadCount > 99
                    ? "99+"
                    : String(unreadCount)
                : "";

            if (badge.textContent !== text) {
                badge.textContent = text;
            }

            badge.hidden = !visible;
        });

        const mobileLink = document.querySelector(
            ".sb-mobile-notification-link"
        );

        if (mobileLink) {
            const label =
                unreadCount > 0
                    ? `Thông báo (${unreadCount})`
                    : "Thông báo";

            if (mobileLink.textContent !== label) {
                mobileLink.textContent = label;
            }
        }

        const desktopLink = document.querySelector(
            ".sb-notification-bell"
        );

        if (desktopLink) {
            desktopLink.setAttribute(
                "aria-label",
                unreadCount === null
                    ? "Thông báo"
                    : `Thông báo, ${unreadCount} chưa đọc`
            );
        }
    }

    function createDesktopLink(row) {
        if (
            row.querySelector(
                ".sb-notification-bell"
            )
        ) {
            return;
        }

        const link = document.createElement("a");

        link.href = notificationUrl;
        link.className = "sb-notification-bell";
        link.title = "Thông báo";

        link.setAttribute(
            "aria-label",
            "Thông báo"
        );

        link.innerHTML = `
            <svg viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="1.7"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true">
                <path d="M18 8a6 6 0 0 0-12 0
                    c0 7-3 7-3 9h18
                    c0-2-3-2-3-9"/>
                <path d="M10 21h4"/>
            </svg>

            <span
                class="sb-notification-badge"
                hidden>
            </span>
        `;

        row.prepend(link);
    }

    function createMobileLink(nav) {
        if (
            nav.querySelector(
                ".sb-mobile-notification-link"
            )
        ) {
            return;
        }

        const link = document.createElement("a");

        link.href = notificationUrl;

        link.className =
            "sb-mobile-account-link " +
            "sb-mobile-notification-link";

        link.textContent = "Thông báo";

        nav.appendChild(link);
    }

    function syncHeader() {
        const user = getCustomer();

        if (!user) {
            unreadCount = null;
            currentUserKey = null;
            generation++;

            removeNotificationLinks();

            return;
        }

        const userKey = String(
            user.id ?? user.email ?? "customer"
        );

        if (currentUserKey !== userKey) {
            currentUserKey = userKey;
            unreadCount = null;
            generation++;
        }

        const row = document.querySelector(
            "#auth-action-container " +
            ".auth-header-actions"
        );

        const nav = document.querySelector(
            ".site-header .main-nav"
        );

        if (row) {
            createDesktopLink(row);
        }

        if (nav) {
            createMobileLink(nav);
        }

        renderCount();
    }

    async function refreshCount() {
        if (
            loading ||
            document.hidden ||
            !getCustomer() ||
            !window.API
        ) {
            return;
        }

        syncHeader();

        const requestGeneration = generation;

        loading = true;

        try {
            const result = await window.API.get(
                "/notifications/unread-count"
            );

            if (
                generation !== requestGeneration ||
                !getCustomer()
            ) {
                return;
            }

            unreadCount = Math.max(
                0,
                Number(result.unread_count) || 0
            );

            renderCount();
        } catch (error) {
            if (
                generation === requestGeneration
            ) {
                unreadCount = null;
                renderCount();
            }

            if (
                error.status !== 401 &&
                error.status !== 403
            ) {
                console.warn(
                    "Không tải được thông báo:",
                    error.message
                );
            }
        } finally {
            loading = false;
        }
    }

    function init() {
        const holder = document.getElementById(
            "auth-action-container"
        );

        if (!holder) return;

        ensureStylesheet();

        const observer = new MutationObserver(
            syncHeader
        );

        observer.observe(holder, {
            childList: true,
            subtree: true
        });

        window.addEventListener(
            "salonbook:auth-changed",
            () => {
                syncHeader();
                refreshCount();
            }
        );

        window.addEventListener(
            "salonbook:notifications-updated",
            event => {
                if (!getCustomer()) return;

                generation++;

                unreadCount = Math.max(
                    0,
                    Number(
                        event.detail?.unread_count
                    ) || 0
                );

                renderCount();
            }
        );

        window.addEventListener(
            "salonbook:unauthorized",
            () => {
                unreadCount = null;
                generation++;
                removeNotificationLinks();
            }
        );

        window.addEventListener(
            "focus",
            refreshCount
        );

        document.addEventListener(
            "visibilitychange",
            () => {
                if (!document.hidden) {
                    refreshCount();
                }
            }
        );

        syncHeader();

        Promise.resolve(
            auth.refreshSession()
        ).then(() => {
            syncHeader();
            refreshCount();
        }).catch(() => {});

        timer = window.setInterval(
            refreshCount,
            30000
        );

        window.addEventListener(
            "pagehide",
            () => {
                window.clearInterval(timer);
            }
        );

        window.addEventListener(
            "pageshow",
            event => {
                if (event.persisted) {
                    window.clearInterval(timer);

                    timer = window.setInterval(
                        refreshCount,
                        30000
                    );

                    syncHeader();
                    refreshCount();
                }
            }
        );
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