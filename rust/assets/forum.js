(() => {
  const root = document.documentElement;
  const sysDark = window.matchMedia('(prefers-color-scheme: dark)');

  function readThemeCookie() {
    const m = document.cookie.match(/(?:^|;\s*)apda_theme=(light|dark)(?:;|$)/);
    return m ? m[1] : null;
  }

  function writeThemeCookie(mode) {
    const host = window.location.hostname || '';
    const domain =
      host === 'apda.online' || host.endsWith('.apda.online')
        ? '; domain=.apda.online'
        : '';
    const secure = window.location.protocol === 'https:' ? '; Secure' : '';
    document.cookie = `apda_theme=${mode}${domain}; path=/; max-age=31536000; SameSite=Lax${secure}`;
  }

  function applyTheme(mode) {
    const resolved = mode === 'dark' || mode === 'light' ? mode : (sysDark.matches ? 'dark' : 'light');
    root.dataset.darkmode = resolved;
    const btn = document.getElementById('apda-theme-toggle');
    if (btn) {
      btn.setAttribute('aria-label', resolved === 'dark' ? 'Switch to light mode' : 'Switch to dark mode');
      btn.querySelectorAll('[data-theme-icon]').forEach((el) => {
        el.hidden = el.dataset.themeIcon !== resolved;
      });
    }
  }

  applyTheme(readThemeCookie());
  sysDark.addEventListener('change', () => {
    if (!readThemeCookie()) applyTheme(null);
  });

  document.addEventListener('DOMContentLoaded', () => {
    applyTheme(readThemeCookie());

    const themeBtn = document.getElementById('apda-theme-toggle');
    if (themeBtn) {
      themeBtn.addEventListener('click', () => {
        const next = root.dataset.darkmode === 'dark' ? 'light' : 'dark';
        writeThemeCookie(next);
        applyTheme(next);
      });
    }

    // Mobile drawer
    const toggle = document.getElementById('apda-mobile-toggle');
    const drawer = document.getElementById('apda-mobile-drawer');
    const backdrop = document.getElementById('apda-mobile-backdrop');
    const closeBtn = document.getElementById('apda-drawer-close');
    function setDrawer(open) {
      if (!drawer || !backdrop) return;
      drawer.classList.toggle('is-open', open);
      backdrop.classList.toggle('is-open', open);
      if (toggle) toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    if (toggle) toggle.addEventListener('click', () => setDrawer(!drawer.classList.contains('is-open')));
    if (closeBtn) closeBtn.addEventListener('click', () => setDrawer(false));
    if (backdrop) backdrop.addEventListener('click', () => setDrawer(false));

    // Classic Asgaros mobile forum sub-menu toggle
    const forumMenuBtn = document.getElementById('forum-navigation-mobile-btn');
    const forumNav = document.getElementById('forum-navigation');
    if (forumMenuBtn && forumNav) {
      forumMenuBtn.addEventListener('click', () => {
        const open = forumNav.classList.toggle('is-open');
        forumMenuBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
      });
    }

    // User menu dropdown
    const userMenu = document.querySelector('.apda-user-menu');
    const userBtn = document.getElementById('apda-user-pill');
    if (userMenu && userBtn) {
      userBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        userMenu.classList.toggle('is-open');
      });
      document.addEventListener('click', () => userMenu.classList.remove('is-open'));
    }

    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') {
        setDrawer(false);
        if (userMenu) userMenu.classList.remove('is-open');
        document.querySelectorAll('.af-react-picker[open]').forEach((d) => { d.open = false; });
      }
    });

    // Quote button inserts blockquote into quick-reply textarea
    document.querySelectorAll('[data-quote-post]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const area = document.getElementById('af-reply-textarea');
        if (!area) return;
        const author = btn.dataset.quoteAuthor || 'User';
        const excerpt = btn.dataset.quoteText || '';
        const quote = `<blockquote><strong>${author} wrote:</strong><br>${excerpt}</blockquote>\n\n`;
        area.value = (area.value ? area.value + '\n' : '') + quote;
        area.focus();
        area.scrollIntoView({ behavior: 'smooth', block: 'center' });
      });
    });

    // Instant AJAX emoji reaction toggle
    document.addEventListener('click', async (e) => {
      const btn = e.target.closest('[data-react-post][data-react-key]');
      if (!btn) return;
      const bar = btn.closest('.af-reactions');
      if (!bar) return;
      const postId = Number(btn.dataset.reactPost);
      const reaction = btn.dataset.reactKey;
      const csrf = bar.dataset.csrf || '';
      if (!postId || !reaction || !csrf) return;
      e.preventDefault();
      btn.disabled = true;
      try {
        const res = await fetch('/forum/api/react', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
          body: JSON.stringify({ post_id: postId, reaction }),
        });
        if (!res.ok) return;
        const data = await res.json();
        if (data.status !== 'ok') return;
        const picker = bar.querySelector('.af-react-picker');
        if (picker) picker.open = false;
        bar.querySelectorAll('.af-react-pill').forEach((el) => el.remove());
        for (const p of data.pills || []) {
          const pill = document.createElement('button');
          pill.type = 'button';
          pill.className = 'af-react-pill' + (p.active ? ' is-active' : '');
          pill.dataset.reactPost = String(postId);
          pill.dataset.reactKey = p.key;
          pill.title = p.tooltip || p.label;
          pill.setAttribute('aria-pressed', p.active ? 'true' : 'false');
          pill.textContent = `${p.emoji} ${p.count}`;
          if (picker) bar.insertBefore(pill, picker);
          else bar.appendChild(pill);
        }
      } finally {
        btn.disabled = false;
      }
    });
  });
})();
