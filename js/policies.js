
/* =====================================================
   SALONBOOK - POLICIES PAGE
   Issue #47
   Xử lý tương tác riêng của trang chính sách
   ===================================================== */

(() => {
    "use strict";

    function initPoliciesPage() {

        const page = document.querySelector(".policies-page");

        if (!page) {
            return;
        }

        const header = document.querySelector(".site-header");

        const toc = page.querySelector("#policies-toc");

        const links = Array.from(
            page.querySelectorAll(".policies-toc-link")
        );

        const sections = Array.from(
            page.querySelectorAll(".policies-section")
        );

        const backTop = page.querySelector("#policies-back-top");

        const mobileQuery = window.matchMedia(
            "(max-width: 767px)"
        );

        const reducedMotion = window.matchMedia(
            "(prefers-reduced-motion: reduce)"
        );

        let headerOffset = 100;
        let ticking = false;
        let activeId = "";
        let navigationVersion = 0;

        /* =========================
           ĐO CHIỀU CAO HEADER
           ========================= */

        function updateHeaderOffset() {

            let height = 0;

            if (header) {

                const position = window
                    .getComputedStyle(header)
                    .position;

                if (
                    position === "fixed" ||
                    position === "sticky"
                ) {
                    height = header
                        .getBoundingClientRect()
                        .height;
                }
            }

            headerOffset = Math.ceil(height) + 24;

            page.style.setProperty(
                "--policies-header-offset",
                `${headerOffset}px`
            );
        }

        /* =========================
           HIGHLIGHT MỤC LỤC
           ========================= */

        function setActiveSection(id) {

            if (activeId === id) {
                return;
            }

            activeId = id;

            links.forEach((link) => {

                const isActive =
                    link.getAttribute("href") === `#${id}`;

                link.classList.toggle(
                    "is-active",
                    isActive
                );

                if (isActive) {

                    link.setAttribute(
                        "aria-current",
                        "location"
                    );

                } else {

                    link.removeAttribute(
                        "aria-current"
                    );
                }
            });
        }

        /* =========================
           THEO DÕI VỊ TRÍ CUỘN
           ========================= */

        function updateScrollState() {

            if (!sections.length) {
                return;
            }

            const readingLine = headerOffset + 40;

            let currentSection = sections[0];

            sections.forEach((section) => {

                const position = section
                    .getBoundingClientRect()
                    .top;

                if (position <= readingLine) {
                    currentSection = section;
                }
            });

            const nearBottom =
                window.innerHeight + window.scrollY >=
                document.documentElement.scrollHeight - 8;

            if (nearBottom) {
                currentSection =
                    sections[sections.length - 1];
            }

            setActiveSection(currentSection.id);

            if (backTop) {
                backTop.hidden = window.scrollY < 450;
            }
        }

        function requestScrollUpdate() {

            if (ticking) {
                return;
            }

            ticking = true;

            window.requestAnimationFrame(() => {

                updateScrollState();

                ticking = false;
            });
        }

        /* =========================
           MỤC LỤC RESPONSIVE
           ========================= */

        function syncTocLayout() {

            if (!toc) {
                return;
            }

            toc.open = !mobileQuery.matches;

            updateHeaderOffset();
            requestScrollUpdate();
        }

        /* =========================
           TÌM SECTION TỪ HASH
           ========================= */

        function getTarget(hash) {

            if (!hash || hash === "#") {
                return null;
            }

            let id;

            try {
                id = decodeURIComponent(hash.slice(1));
            } catch (error) {
                return null;
            }

            const target = document.getElementById(id);

            if (!target || !page.contains(target)) {
                return null;
            }

            const validTarget =
                target.classList.contains("policies-section") ||
                target.id === "policies-top";

            return validTarget ? target : null;
        }

        /* =========================
           CUỘN ĐẾN SECTION
           ========================= */

        function scrollToTarget(hash, smooth = false) {

            const target = getTarget(hash);

            if (!target) {
                return;
            }

            updateHeaderOffset();

            target.scrollIntoView({
                behavior:
                    smooth && !reducedMotion.matches
                        ? "smooth"
                        : "auto",
                block: "start"
            });

            if (
                target.classList.contains(
                    "policies-section"
                )
            ) {
                setActiveSection(target.id);
            }

            requestScrollUpdate();
        }

        /* =========================
           CLICK MỤC LỤC
           ========================= */

        links.forEach((link) => {

            link.addEventListener("click", (event) => {

                const hash = link.getAttribute("href");

                if (!getTarget(hash)) {
                    return;
                }

                event.preventDefault();

                navigationVersion++;

                if (toc && mobileQuery.matches) {
                    toc.open = false;
                }

                if (window.location.hash !== hash) {

                    window.history.pushState(
                        null,
                        "",
                        hash
                    );
                }

                window.requestAnimationFrame(() => {
                    scrollToTarget(hash, true);
                });
            });
        });

        /* =========================
           QUAY VỀ ĐẦU TRANG
           ========================= */

        if (backTop) {

            backTop.addEventListener("click", (event) => {

                event.preventDefault();

                navigationVersion++;

                const hash = "#policies-top";

                if (window.location.hash !== hash) {

                    window.history.pushState(
                        null,
                        "",
                        hash
                    );
                }

                scrollToTarget(hash, true);

                const heading =
                    page.querySelector("#policies-title");

                if (heading) {

                    heading.setAttribute("tabindex", "-1");

                    heading.focus({
                        preventScroll: true
                    });
                }
            });
        }

        /* =========================
           URL HASH / BACK / FORWARD
           ========================= */

        function handleHistoryChange() {

            navigationVersion++;

            const hash = window.location.hash;

            if (getTarget(hash)) {
                scrollToTarget(hash, false);
            } else {
                requestScrollUpdate();
            }
        }

        window.addEventListener(
            "hashchange",
            handleHistoryChange
        );

        window.addEventListener(
            "popstate",
            handleHistoryChange
        );

        /* =========================
           SCROLL VÀ RESIZE
           ========================= */

        window.addEventListener(
            "scroll",
            requestScrollUpdate,
            { passive: true }
        );

        window.addEventListener("resize", () => {

            updateHeaderOffset();

            requestScrollUpdate();

        }, { passive: true });

        if (
            typeof mobileQuery.addEventListener === "function"
        ) {

            mobileQuery.addEventListener(
                "change",
                syncTocLayout
            );

        } else if (
            typeof mobileQuery.addListener === "function"
        ) {

            mobileQuery.addListener(syncTocLayout);
        }

        /* Theo dõi Header khi nội dung Header thay đổi */

        if (
            header &&
            typeof ResizeObserver !== "undefined"
        ) {

            const observer = new ResizeObserver(() => {

                updateHeaderOffset();

                requestScrollUpdate();
            });

            observer.observe(header);
        }

        /* =========================
           KHỞI TẠO
           ========================= */

        syncTocLayout();

        updateHeaderOffset();

        updateScrollState();

        const initialHash = window.location.hash;

        const initialVersion = navigationVersion;

        function restoreInitialHash() {

            if (
                navigationVersion !== initialVersion ||
                window.location.hash !== initialHash
            ) {
                return;
            }

            if (getTarget(initialHash)) {
                scrollToTarget(initialHash, false);
            }
        }

        if (getTarget(initialHash)) {

            window.requestAnimationFrame(
                restoreInitialHash
            );

            if (document.readyState !== "complete") {

                window.addEventListener(
                    "load",
                    restoreInitialHash,
                    { once: true }
                );
            }
        }
    }

    if (document.readyState === "loading") {

        document.addEventListener(
            "DOMContentLoaded",
            initPoliciesPage,
            { once: true }
        );

    } else {

        initPoliciesPage();
    }

})();
