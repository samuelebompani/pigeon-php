/* Dashboard admin: navigazione a tab con miglioramento progressivo.
   Senza JavaScript tutte le sezioni restano visibili e i link funzionano. */
(() => {
  const nav = document.querySelector('.admin-nav');
  if (!nav) return;

  const tabs = Array.from(nav.querySelectorAll('a[href^="#admin-"]'));
  const panels = tabs.map((tab) => document.querySelector(tab.getAttribute('href')));
  if (tabs.length === 0 || panels.some((panel) => !panel)) return;

  nav.setAttribute('role', 'tablist');

  tabs.forEach((tab, index) => {
    const panel = panels[index];
    const tabId = 'admin-tab-' + panel.id.replace(/^admin-/, '');
    tab.id = tabId;
    tab.setAttribute('role', 'tab');
    tab.setAttribute('aria-controls', panel.id);
    tab.setAttribute('aria-selected', index === 0 ? 'true' : 'false');
    tab.tabIndex = index === 0 ? 0 : -1;
    panel.setAttribute('role', 'tabpanel');
    panel.setAttribute('aria-labelledby', tabId);
  });

  const activate = (index, updateHash = true) => {
    tabs.forEach((tab, current) => {
      const selected = current === index;
      tab.setAttribute('aria-selected', selected ? 'true' : 'false');
      tab.tabIndex = selected ? 0 : -1;
      panels[current].hidden = !selected;
    });

    if (updateHash) {
      history.replaceState(history.state, '', tabs[index].getAttribute('href'));
    }
  };

  const indexFromHash = () => tabs.findIndex((tab) => tab.getAttribute('href') === location.hash);

  tabs.forEach((tab, index) => {
    tab.addEventListener('click', (event) => {
      event.preventDefault();
      activate(index);
    });
  });

  nav.addEventListener('keydown', (event) => {
    const current = tabs.indexOf(document.activeElement);
    if (current === -1) return;

    let next = null;
    if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
      next = (current + 1) % tabs.length;
    } else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
      next = (current - 1 + tabs.length) % tabs.length;
    } else if (event.key === 'Home') {
      next = 0;
    } else if (event.key === 'End') {
      next = tabs.length - 1;
    }

    if (next === null) return;
    event.preventDefault();
    activate(next);
    tabs[next].focus();
  });

  window.addEventListener('hashchange', () => {
    const index = indexFromHash();
    if (index !== -1) activate(index, false);
  });

  const initial = indexFromHash();
  activate(initial === -1 ? 0 : initial, false);
})();
