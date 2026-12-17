import { useEffect } from 'react';

/** Phones: tables with 3+ columns are shown as stacked cards (CSS in admin-orange.css). Labels come from the header cells, no data/handlers touched. */
export function labelStackTables(root: ParentNode = document) {
  root.querySelectorAll('.admin-shell table').forEach((t) => {
    if (t.closest('.orders-table') || t.hasAttribute('data-no-stack')) return;
    const ths = Array.from(t.querySelectorAll(':scope > thead th'));
    if (ths.length < 3) return;
    t.setAttribute('data-stack', '1');
    const labels = ths.map((h) => (h.textContent || '').trim());
    t.querySelectorAll(':scope > tbody > tr').forEach((tr) => {
      Array.from(tr.children).forEach((td, i) => {
        const l = labels[i] || '';
        if (td.getAttribute('data-label') !== l) td.setAttribute('data-label', l);
      });
    });
  });
}

export function useStackTables(enabled: boolean) {
  useEffect(() => {
    if (!enabled) return;
    let raf = 0;
    const run = () => { cancelAnimationFrame(raf); raf = requestAnimationFrame(() => labelStackTables()); };
    const mo = new MutationObserver(run);
    mo.observe(document.body, { childList: true, subtree: true });
    labelStackTables();
    return () => { mo.disconnect(); cancelAnimationFrame(raf); };
  }, [enabled]);
}
