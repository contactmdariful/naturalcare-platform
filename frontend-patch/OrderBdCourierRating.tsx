import type React from 'react';
import { RefreshCw, Loader2 } from 'lucide-react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Button } from '@/components/ui/button';
import { supabase } from '@/integrations/supabase/client';

type Row = { phone: string; rating: number | null; total_deliveries: number | null; successful_deliveries: number | null; failed_deliveries: number | null; source: string | null; courier_data: Record<string, { success: number; cancel: number; total: number }> | null; expires_at: string | null };

// Courier lookups run one-by-two so opening a long Orders page never floods the BD Courier API.
let chain: Promise<unknown> = Promise.resolve();
const queue = <T,>(fn: () => Promise<T>): Promise<T> => { const p = chain.then(fn, fn); chain = p.catch(() => undefined); return p; };

const num = (v: unknown) => { const n = Number(v); return Number.isFinite(n) ? n : 0; };
/** courier_data may come back as an object keyed by courier, a list, or a JSON string; show only entries we can read. */
const splitText = (raw: unknown): string => {
  let d: unknown = raw;
  if (typeof d === 'string') { try { d = JSON.parse(d); } catch { return ''; } }
  if (!d || typeof d !== 'object') return '';
  const entries: [string, any][] = Array.isArray(d)
    ? (d as any[]).map((v, i) => [String(v?.name ?? v?.courier ?? v?.provider ?? ''), v] as [string, any]).filter(([n], i) => n !== '' || i < 0)
    : Object.entries(d as Record<string, any>);
  return entries.filter(([n, v]) => n && v && typeof v === 'object')
    .map(([n, v]) => `${n}: ${num(v.success ?? v.success_parcel ?? v.delivered)}✓ ${num(v.cancel ?? v.cancelled_parcel ?? v.cancelled)}✕`).join(' · ');
};

const read = async (phone: string): Promise<Row | null> => {
  const { data } = await supabase.from('fraud_check_cache').select('phone, rating, total_deliveries, successful_deliveries, failed_deliveries, source, courier_data, expires_at').eq('phone', phone).maybeSingle();
  return (data as unknown as Row | null) ?? null;
};
const lookup = (phone: string) => queue(async () => { await supabase.functions.invoke('check-courier-history', { body: { phone } }); return read(phone); });

export const useBdCourierRating = (phone: string) => {
  const qc = useQueryClient();
  const q = useQuery({
    queryKey: ['bd-courier-rating', phone],
    staleTime: 5 * 60 * 1000,
    enabled: !!phone,
    queryFn: async () => {
      const cached = await read(phone);
      if (cached) return cached;
      try { return await lookup(phone); } catch { return null; }
    },
  });
  const reload = async () => { const r = await lookup(phone); qc.setQueryData(['bd-courier-rating', phone], r); return r; };
  return { ...q, reload };
};

const splitRows = (raw: unknown): { name: string; success: number; cancel: number }[] => {
  let d: unknown = raw;
  if (typeof d === 'string') { try { d = JSON.parse(d); } catch { return []; } }
  if (!d || typeof d !== 'object') return [];
  const entries: [string, any][] = Array.isArray(d) ? (d as any[]).map((v) => [String(v?.name ?? v?.courier ?? v?.provider ?? ''), v] as [string, any]) : Object.entries(d as Record<string, any>);
  return entries.filter(([n, v]) => n && v && typeof v === 'object').map(([n, v]) => ({ name: n, success: num(v.success ?? v.success_parcel ?? v.delivered), cancel: num(v.cancel ?? v.cancelled_parcel ?? v.cancelled) }));
};

export function OrderBdCourierRating({ phone, onDetails, expanded }: { phone: string; onDetails?: () => void; expanded?: boolean }) {
  const { data, isLoading, isFetching, reload } = useBdCourierRating(phone);
  const total = data?.total_deliveries ?? 0;
  const rating = data?.rating ?? null;
  const fresh = !data || data.source === 'new_customer' || total === 0;
  const good = rating != null && rating >= 80;
  const mid = rating != null && rating >= 60 && !good;
  const verdict = good ? 'Reliable customer' : mid ? 'Medium risk' : 'High return risk';
  const rateCls = good ? 'bg-emerald-100 text-emerald-800' : mid ? 'bg-amber-100 text-amber-800' : 'bg-rose-100 text-rose-800';
  const split = splitText(data?.courier_data);
  const reloadBtn = (
    <Button type="button" variant="ghost" size="icon" className="h-5 w-5 shrink-0" disabled={isFetching}
      onClick={async (e) => { e.stopPropagation(); try { await reload(); } catch { /* shown as no history */ } }} aria-label="Reload BD Courier rating" title="Reload BD Courier rating">
      {isFetching ? <Loader2 className="h-3 w-3 animate-spin" /> : <RefreshCw className="h-3 w-3" />}
    </Button>
  );
  const rows = splitRows(data?.courier_data);
  const open = (e: React.MouseEvent) => { e.stopPropagation(); onDetails?.(); };
  return <div className={`bd-rate mt-1.5 text-[11px] ${onDetails ? 'cursor-pointer' : ''}`} onClick={onDetails ? open : (e) => e.stopPropagation()} title={onDetails ? 'Click for courier details' : (split || 'BD Courier rating')}>
    {isLoading ? <Loader2 className="h-3 w-3 animate-spin" /> : fresh ? (
      <div className="flex items-center gap-1.5 text-muted-foreground"><span className="font-medium">BD Courier:</span><span>New customer · no history</span>{reloadBtn}</div>
    ) : (
      <>
        <div className="flex flex-wrap items-center gap-1">
          <span className="text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">BD</span>
          <span className="rounded-full bg-emerald-100 px-2 py-0.5 font-semibold tabular-nums text-emerald-800">✓ {data?.successful_deliveries ?? 0} Success</span>
          <span className="rounded-full bg-rose-100 px-2 py-0.5 font-semibold tabular-nums text-rose-800">✕ {data?.failed_deliveries ?? 0} Failed</span>
          <span className={`rounded-full px-2 py-0.5 font-bold tabular-nums ${rateCls}`}>{rating}%</span>
          {reloadBtn}
        </div>
        <div className="mt-0.5 text-[10px] leading-snug text-muted-foreground">{verdict}{split ? ` · ${split}` : ''}{onDetails ? ' · Details ›' : ''}</div>
        {expanded && rows.length > 0 && (
          <div className="mt-2 overflow-hidden rounded-md border border-border">
            <table className="w-full text-xs"><thead className="bg-muted/50 text-muted-foreground"><tr><th className="p-2 text-left">Courier (BD Courier data)</th><th className="p-2 text-right">Received</th><th className="p-2 text-right">Cancelled</th><th className="p-2 text-right">Success</th></tr></thead>
              <tbody>{rows.map((r) => { const t = r.success + r.cancel; return <tr key={r.name} className="border-t border-border"><td className="p-2 font-medium capitalize">{r.name}</td><td className="p-2 text-right tabular-nums text-emerald-700">{r.success}</td><td className="p-2 text-right tabular-nums text-rose-700">{r.cancel}</td><td className="p-2 text-right tabular-nums">{t ? `${Math.round((r.success / t) * 100)}%` : '—'}</td></tr>; })}</tbody></table>
          </div>
        )}
      </>
    )}
  </div>;
}
