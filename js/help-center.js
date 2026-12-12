document.addEventListener('DOMContentLoaded', () => {
  // 1. Xử lý đóng/mở Accordion FAQ
  const accordionTriggers = document.querySelectorAll('.hc-accordion-trigger');

  accordionTriggers.forEach((trigger) => {
    trigger.addEventListener('click', () => {
      const item = trigger.closest('.hc-accordion-item');
      if (!item) return;

      const isOpen = item.classList.contains('is-open');
      item.classList.toggle('is-open', !isOpen);
      trigger.setAttribute('aria-expanded', String(!isOpen));

      const icon = trigger.querySelector('.hc-accordion-icon');
      if (icon) {
        icon.textContent = isOpen ? '+' : '−';
      }
    });
  });

  // 2. Scrollspy: Đồng bộ trạng thái active của mục lục với section đang xem
  const sections = Array.from(document.querySelectorAll('.hc-section[id]'));
  const tocLinks = Array.from(document.querySelectorAll('.hc-toc-link[data-section]'));

  function setActiveLink(sectionId) {
    tocLinks.forEach((link) => {
      const isMatch = link.dataset.section === sectionId;
      link.classList.toggle('is-active', isMatch);
      if (isMatch) {
        link.setAttribute('aria-current', 'true');
      } else {
        link.removeAttribute('aria-current');
      }
    });
  }

  function handleScrollSpy() {
    if (!sections.length) return;
    const offset = 150;
    let activeId = sections[0].id;

    for (const section of sections) {
      const rect = section.getBoundingClientRect();
      if (rect.top <= offset) {
        activeId = section.id;
      }
    }

    setActiveLink(activeId);
  }

  window.addEventListener('scroll', handleScrollSpy, { passive: true });

  // 3. Xử lý Anchor Link khi mở trực tiếp URL có hash hoặc tải lại trang
  function scrollToHashTarget(hash) {
    if (!hash) return;
    const targetId = hash.replace(/^#/, '');
    const targetEl = document.getElementById(targetId);
    if (!targetEl) return;

    targetEl.scrollIntoView();
    setActiveLink(targetId);
  }

  if (window.location.hash) {
    // Chờ header/footer động render xong để tính đúng vị trí cuộn
    setTimeout(() => {
      scrollToHashTarget(window.location.hash);
    }, 150);
  } else {
    handleScrollSpy();
  }

  window.addEventListener('hashchange', () => {
    scrollToHashTarget(window.location.hash);
  });
});