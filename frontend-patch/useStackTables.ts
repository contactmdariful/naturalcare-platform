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
    let timer: number | undefined;
    const schedule = () => { if (timer) return; timer = window.setTimeout(() => { timer = undefined; labelStackTables(); }, 250); };
    const mo = new MutationObserver((muts) => {
      for (const m of muts) {
        for (const n of Array.from(m.addedNodes)) {
          if (n.nodeType === 1 && ((n as Element).tagName === 'TABLE' || (n as Element).querySelector?.('table'))) { schedule(); return; }
        }
      }
    });
    mo.observe(document.body, { childList: true, subtree: true });
    labelStackTables();
    return () => { mo.disconnect(); if (timer) clearTimeout(timer); };
  }, [enabled]);
}
