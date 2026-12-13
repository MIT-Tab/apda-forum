(() => {
  // A restored history entry can still show the colors from before a visit.
  window.addEventListener('pageshow', event => {
    if (event.persisted && document.querySelector('.topic-element, .forum-poster-topic, .af-row .forum-title[href^="/forum/topic/"]')) {
      window.location.reload();
    }
  });

  // Unified APDA top nav, mobile drawer, and dark/light theme sync live in /forum/assets/apda-nav.js.
  document.addEventListener('DOMContentLoaded', () => {
    // Classic Asgaros mobile forum sub-menu toggle
    const forumMenuBtn = document.getElementById('forum-navigation-mobile-btn');
    const forumNav = document.getElementById('forum-navigation');
    if (forumMenuBtn && forumNav) {
      forumMenuBtn.addEventListener('click', () => {
        const open = forumNav.classList.toggle('is-open');
        forumMenuBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
      });
    }

    document.addEventListener('click', (e) => {
      document.querySelectorAll('.af-react-picker[open], .af-page-jump[open]').forEach((menu) => {
        if (!menu.contains(e.target)) menu.open = false;
      });
    });

    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') {
        document.querySelectorAll('.af-react-picker[open], .af-page-jump[open]').forEach((d) => {
          if (d.contains(document.activeElement)) d.querySelector('summary').focus();
          d.open = false;
        });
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
